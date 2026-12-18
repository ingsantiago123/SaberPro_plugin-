<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_saberpro_rag\api;

defined('MOODLE_INTERNAL') || die();

use local_saberpro_rag\local\recursos;

/**
 * Cliente HTTP hacia la API de Google AI Studio (Gemini): chunking semantico
 * de documentos, generacion de embeddings, diseno del examen y generacion de
 * bloques de preguntas. Usa core\http_client (Guzzle), el cliente
 * recomendado en Moodle 4.5 - ver plan_saberpro_rag.md.
 *
 * Modelos confirmados manualmente contra la cuenta real el 2026-09-22 (ver
 * avance_saberpro_rag.md): text-embedding-004 y gemini-2.5-flash ya no
 * existen para cuentas nuevas. Se usan gemini-embedding-001 (embeddings,
 * truncado a EMBEDDING_DIMENSIONS con outputDimensionality porque pgvector
 * no permite indexar con HNSW columnas de mas de 2000 dimensiones) y
 * gemini-3.5-flash-lite (texto/multimodal, elegido por su cupo diario mucho
 * mayor que el de los modelos flash completos - ver comentario en TEXT_MODEL).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class gemini_client {

    /**
     * @var string Modelo de generacion de texto/multimodal, usado solo para
     * extraer y trocear documentos (chunk_document()). Se eligio la variante
     * "lite" deliberadamente: en el plan gratuito de Google AI Studio, los
     * modelos flash completos (gemini-3.5/3.6-flash) tienen un limite de
     * apenas 20 solicitudes/dia (RPD), mientras que flash-lite permite 500/dia
     * - 25 veces mas cupo para la misma tarea de extraccion/chunking. No hay
     * ganancia en usar el modelo completo aqui: la extraccion/chunking no
     * necesita el razonamiento mas profundo del modelo grande, solo entender
     * el documento y dividirlo en fragmentos coherentes.
     */
    const TEXT_MODEL = 'gemini-3.5-flash-lite';

    /**
     * @var string[] Modelos de respaldo para generacion de texto/multimodal
     * (chunk_document() y generate_questions_batch()), en orden de
     * preferencia, usados SOLO cuando TEXT_MODEL agota su cuota diaria en
     * TODAS las llaves configuradas (ver call_generate_content_with_fallback()
     * - nunca ante un timeout de conexion, cambiar de modelo no arregla un
     * problema de red). Confirmados como modelos reales contra la cuenta de
     * este proyecto el 2026-09-24 via GET /v1beta/models (llamada de solo
     * lectura, no gasta cuota de generacion - ver avance_saberpro_rag.md).
     * gemini-3.1-flash-lite va primero porque su cuota diaria (500 RPD segun
     * el panel de cuotas de AI Studio de esta cuenta) es comparable a la del
     * modelo primario; gemini-2.5-flash-lite es mucho mas limitado (20 RPD)
     * asi que solo se usa como ultimo recurso. Deliberadamente NO incluye
     * los modelos Gemma disponibles en esta cuenta (gemma-4-31b-it,
     * gemma-4-26b-a4b-it): no esta confirmado que honren responseSchema
     * (salida JSON forzada) con la misma fiabilidad que la familia Gemini
     * para el contrato estructurado que exige generate_questions_batch, y
     * ese riesgo (contenido mal formado silencioso) es peor que esperar un
     * poco mas por cuota - se puede agregar mas adelante si se confirma que
     * funcionan bien para esto.
     */
    const FALLBACK_TEXT_MODELS = ['gemini-3.1-flash-lite', 'gemini-2.5-flash-lite'];

    /**
     * @var string Modelo de embeddings. Fijo a proposito - NUNCA debe haber
     * un modelo de respaldo automatico aqui (a diferencia de TEXT_MODEL):
     * mezclar vectores generados por dos modelos de embedding distintos en
     * el mismo indice de Supabase invalidaria la similitud de coseno para
     * TODO lo ya ingerido con el modelo original, de forma silenciosa (sin
     * ningun error visible - la busqueda semantica simplemente empezaria a
     * devolver resultados peores). gemini-embedding-2 existe como modelo
     * mas nuevo en esta cuenta, pero cambiar a el es una migracion
     * deliberada (reingestar todo) - no un failover en caliente.
     */
    const EMBEDDING_MODEL = 'gemini-embedding-001';

    /** @var int Dimension de embedding solicitada (limite de indexacion HNSW de pgvector: 2000). */
    const EMBEDDING_DIMENSIONS = 768;

    /** @var string Base de la API de Google AI Studio. */
    const API_BASE = 'https://generativelanguage.googleapis.com/v1beta/models';

    /** @var string Raiz de la API (Files API: subida y borrado de archivos). */
    const API_ROOT = 'https://generativelanguage.googleapis.com';

    /** @var \core\http_client */
    private \core\http_client $client;

    /** @var int Peticiones a generateContent que hizo este proceso (cada intento HTTP cuenta: consume cuota). */
    private static int $requests = 0;

    /** @var string Proposito con que se anotan las llamadas en el contador diario (local\usage). */
    private static string $purpose = \local_saberpro_rag\local\usage::OTROS;

    /** @var int Tope diario de llamadas POR LLAVE para el proposito banco (0 = sin tope); ver set_key_cap(). */
    private static int $keycap = 0;

    public function __construct() {
        $this->client = new \core\http_client();
    }

    /**
     * @return int Peticiones a generateContent hechas por este proceso hasta ahora (para medir lo que gasta un lote).
     */
    public static function requests_made(): int {
        return self::$requests;
    }

    /**
     * Cambia el proposito con que se anotan las llamadas (la generacion automatica del banco usa "banco" para que su
     * tope diario no cuente los retos de los estudiantes).
     *
     * @param string $purpose local\usage::BANCO | local\usage::OTROS
     * @return string El proposito anterior, para restaurarlo.
     */
    public static function set_purpose(string $purpose): string {
        $previous = self::$purpose;
        self::$purpose = $purpose;
        return $previous;
    }

    /**
     * Pone el tope diario de llamadas POR LLAVE que aplica a las llamadas del banco (proposito banco): una llave que ya
     * llego al tope hoy deja de ofrecerse y se usa la siguiente (la secundaria); si todas llegaron, se lanza
     * bank_cap_exception. Los demas propositos (retos de estudiantes, ingesta) no tienen tope aqui.
     *
     * @param int $cap Llamadas por llave y por dia; 0 = sin tope.
     * @return int El tope anterior, para restaurarlo.
     */
    public static function set_key_cap(int $cap): int {
        $previous = self::$keycap;
        self::$keycap = max(0, $cap);
        return $previous;
    }

    /**
     * @return int[] Numeros de las llaves configuradas: 1 = principal, 2 = secundaria (siempre al menos [1]).
     */
    public static function key_slots(): array {
        $slots = array_keys(self::configured_keys());
        return $slots ?: [1];
    }

    /**
     * Extrae y trocea un documento en fragmentos semanticos usando Gemini,
     * con salida forzada a JSON estructurado (responseSchema) en vez de
     * confiar en un parseo por expresiones regulares.
     *
     * @deprecated 0.9.0 La ingesta ya no usa esta llamada: leer y trocear un documento entero en una sola respuesta
     *             tiene un techo de ~20 paginas (65 mil tokens de salida y 150 s) y gasto 12 intentos sin resultado con la
     *             Constitucion del 91. Ahora el texto lo lee PHP (local\extractor), lo trocea local\chunker y, para las
     *             paginas sin texto, transcribe_pages() lee por ventanas. Se conserva solo por compatibilidad.
     *
     * @param string $content Bytes crudos del archivo, o texto plano ya decodificado.
     * @param string $mimetype Mimetype del archivo, tal como lo reporta el File API de Moodle.
     * @param int $maxwordsperchunk Limite de palabras por fragmento.
     * @return array Lista de ['text' => string, 'word_count' => int].
     * @throws \moodle_exception Si Gemini no responde un JSON valido o no hay fragmentos.
     */
    public function chunk_document(string $content, string $mimetype, int $maxwordsperchunk = 200): array {
        // Instruccion reforzada tras un hallazgo real: con una instruccion mas
        // corta, Gemini devolvia finishReason=STOP habiendo leido el
        // documento completo (confirmado por usageMetadata: el PDF entero
        // esta en el prompt) pero generaba solo 3-4 chunks de un documento de
        // 22 paginas - se detenia solo, como si diera una muestra
        // representativa en vez de una extraccion exhaustiva. No es un
        // limite de tokens de salida (finishReason no era MAX_TOKENS), es
        // que el modelo interpretaba la tarea como "dame ejemplos" en vez de
        // "procesa el documento completo, de la primera a la ultima pagina".
        // Se agregan instrucciones explicitas de exhaustividad + se sube
        // maxOutputTokens por si un documento realmente largo si necesita
        // mas espacio una vez que el modelo deja de auto-limitarse.
        $instruction = "Eres un sistema de extraccion de contenido educativo para un banco de preguntas tipo "
            . "SaberPro/ICFES. Recibiras un documento, posiblemente de varias paginas. Tu tarea es una "
            . "EXTRACCION EXHAUSTIVA Y COMPLETA, no un resumen ni una muestra representativa.\n\n"
            . "Reglas obligatorias:\n"
            . "1. Debes procesar el documento COMPLETO, desde la primera hasta la ultima pagina, sin "
            . "detenerte antes de llegar al final. Un documento de varias paginas debe producir muchos "
            . "fragmentos (uno cada aproximadamente {$maxwordsperchunk} palabras de contenido real) - si el "
            . "documento tiene mucho contenido, la respuesta debe tener muchos fragmentos. No hay limite "
            . "maximo de fragmentos.\n"
            . "2. NUNCA resumas, condenses ni selecciones solo una parte del documento como si fuera "
            . "suficiente. Omitir secciones, paginas o capitulos completos es un error grave, incluso si ya "
            . "generaste varios fragmentos - continua hasta el final real del documento.\n"
            . "3. Ignora unicamente elementos puramente decorativos (encabezados de pagina, pies de pagina, "
            . "numeros de pagina) - todo el contenido textual sustantivo (parrafos, secciones, ejemplos, "
            . "tablas descritas como texto) debe convertirse en fragmentos.\n"
            . "4. Cada fragmento debe ser semanticamente coherente, centrado en un solo concepto, de un "
            . "maximo de {$maxwordsperchunk} palabras.\n"
            . "5. No inventes contenido que no este en el documento.\n\n"
            . "Responde solo con el JSON solicitado, incluyendo TODOS los fragmentos del documento completo.";

        $parts = [];
        if (str_starts_with($mimetype, 'text/')) {
            $parts[] = ['text' => $instruction . "\n\n---DOCUMENTO---\n" . $content];
        } else {
            $parts[] = ['text' => $instruction];
            $parts[] = [
                'inline_data' => [
                    'mime_type' => $mimetype,
                    'data' => base64_encode($content),
                ],
            ];
        }

        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'chunks' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'text' => ['type' => 'STRING'],
                            'word_count' => ['type' => 'INTEGER'],
                        ],
                        'required' => ['text', 'word_count'],
                    ],
                ],
            ],
            'required' => ['chunks'],
        ];

        $body = [
            'contents' => [['parts' => $parts]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => $schema,
                // Un documento largo y realmente exhaustivo puede necesitar
                // muchos fragmentos - dejar margen amplio para que, ahora que
                // el prompt exige completitud, no se trunque por limite de
                // tokens de salida en vez de por decision del modelo.
                'maxOutputTokens' => 65536,
            ],
        ];

        // Timeout largo: confirmado en pruebas reales que una extraccion
        // exhaustiva de un documento de varias decenas de paginas puede
        // tardar bastante mas que los 20s por defecto de una llamada corta
        // (generar una pregunta, un embedding) - con 20s la llamada fallaba
        // por timeout antes de que Google terminara de procesar.
        //
        // Con respaldo de llave/modelo (ver FALLBACK_TEXT_MODELS): si el
        // modelo principal agota su cuota diaria en todas las llaves
        // configuradas, se prueban los modelos de respaldo antes de
        // rendirse - un timeout de conexion real (no cuota) NO cae en este
        // respaldo, se propaga de inmediato (ver docblock del metodo).
        $response = $this->call_generate_content_with_fallback(
            array_merge([self::TEXT_MODEL], self::FALLBACK_TEXT_MODELS),
            $body,
            150
        );
        $finishreason = $response['candidates'][0]['finishReason'] ?? '';
        $text = $response['candidates'][0]['content']['parts'][0]['text'] ?? '';
        $decoded = json_decode($text, true);

        if ($finishreason === 'MAX_TOKENS' && (!is_array($decoded) || empty($decoded['chunks']))) {
            // Se corto por limite de tokens antes de completar un JSON
            // valido - distinto de "el modelo decidio parar solo" (STOP).
            // Vale la pena que el mensaje de error lo diga explicitamente,
            // en vez de un generico "JSON invalido".
            throw new \moodle_exception(
                'geminitruncated',
                'local_saberpro_rag',
                '',
                "maxOutputTokens alcanzado antes de completar la extraccion."
            );
        }

        if (!is_array($decoded) || !isset($decoded['chunks']) || !is_array($decoded['chunks'])) {
            throw new \moodle_exception('geminiinvalidjson', 'local_saberpro_rag');
        }

        if (empty($decoded['chunks'])) {
            throw new \moodle_exception('geminiemptychunks', 'local_saberpro_rag');
        }

        return $decoded['chunks'];
    }

    /** @var string Sentinela para "esta opcion es la correcta, no es un distractor" en tipo_errores. */
    const NO_ERROR_SENTINEL = 'ninguno';

    /**
     * Fase de diseno del examen: pide a la IA el tema, la descripcion del
     * estimulo y la evidencia de cada pregunta para un esqueleto de bloques
     * que el servidor ya decidio (ver local\exam_blueprint). La IA NO elige la
     * estructura ni los recursos: solo llena de contenido un esqueleto fijo.
     *
     * Devuelve la respuesta decodificada SIN validar - quien llama
     * (exam_blueprint::merge_design) valida indices, cantidades y evidencias y
     * cae al plan de respaldo ante cualquier dato malo. Cualquier excepcion se
     * propaga tal cual: el orquestador la atrapa porque un diseno fallido
     * nunca debe frenar el intento.
     *
     * @param string $prompt Prompt ya armado (prompt_builder::diseno()).
     * @param int $nblocks Cantidad de bloques del esqueleto.
     * @return array ['bloques' => [['indice', 'tema', 'descripcion_estimulo', 'preguntas' => [['evidencia_id', 'intencion']]]]]
     * @throws \moodle_exception
     */
    public function design_blocks(string $prompt, int $nblocks): array {
        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'bloques' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'indice' => ['type' => 'INTEGER'],
                            'tema' => ['type' => 'STRING'],
                            'descripcion_estimulo' => ['type' => 'STRING'],
                            'preguntas' => [
                                'type' => 'ARRAY',
                                'items' => [
                                    'type' => 'OBJECT',
                                    'properties' => [
                                        'evidencia_id' => ['type' => 'INTEGER'],
                                        'intencion' => ['type' => 'STRING'],
                                    ],
                                    'required' => ['evidencia_id', 'intencion'],
                                ],
                            ],
                        ],
                        'required' => ['indice', 'tema', 'descripcion_estimulo', 'preguntas'],
                    ],
                ],
            ],
            'required' => ['bloques'],
        ];

        $body = [
            'contents' => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => $schema,
            ],
        ];

        // Llamada corta (la respuesta son unas decenas de lineas): 60s bastan y, si Google no responde, el
        // diseno cae a su plan de respaldo en vez de esperar. Con el mismo respaldo de llave/modelo que las
        // demas llamadas de generacion.
        $response = $this->call_generate_content_with_fallback(
            array_merge([self::TEXT_MODEL], self::FALLBACK_TEXT_MODELS),
            $body,
            60
        );
        $decoded = json_decode($response['candidates'][0]['content']['parts'][0]['text'] ?? '', true);

        if (!is_array($decoded) || !isset($decoded['bloques']) || !is_array($decoded['bloques'])) {
            throw new \moodle_exception('geminiinvalidjson', 'local_saberpro_rag');
        }

        return $decoded;
    }

    /**
     * Verifica claves: la IA resuelve un lote de preguntas SIN ver la clave declarada y dice cual opcion elige y si
     * le parece que hay mas de una defendible. Quien llama (rag_orchestrator) compara con la clave real y trata la
     * discrepancia como clave dudosa.
     *
     * Llamada corta (la respuesta son unas lineas por pregunta), con el mismo respaldo de llave/modelo que las demas.
     * Cualquier excepcion se propaga tal cual: el orquestador decide si una verificacion fallida frena el paquete
     * (no lo frena: sin verificacion el paquete se acepta, solo pierde la red de seguridad).
     *
     * @param string $prompt Prompt ya armado (prompt_builder::verificacion()).
     * @return array Lista de ['id' => int, 'opcion' => A|B|C|D, 'ambigua' => bool].
     * @throws \moodle_exception
     */
    public function verify_keys(string $prompt): array {
        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'respuestas' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'id' => ['type' => 'INTEGER'],
                            'opcion' => ['type' => 'STRING', 'enum' => ['A', 'B', 'C', 'D']],
                            'ambigua' => ['type' => 'BOOLEAN'],
                        ],
                        'required' => ['id', 'opcion', 'ambigua'],
                    ],
                ],
            ],
            'required' => ['respuestas'],
        ];

        $body = [
            'contents' => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => $schema,
            ],
        ];

        $response = $this->call_generate_content_with_fallback(
            array_merge([self::TEXT_MODEL], self::FALLBACK_TEXT_MODELS),
            $body,
            60
        );
        $decoded = json_decode($response['candidates'][0]['content']['parts'][0]['text'] ?? '', true);

        if (!is_array($decoded) || !isset($decoded['respuestas']) || !is_array($decoded['respuestas'])) {
            throw new \moodle_exception('geminiinvalidjson', 'local_saberpro_rag');
        }

        $out = [];
        foreach ($decoded['respuestas'] as $r) {
            if (is_array($r) && isset($r['id'], $r['opcion'])) {
                $out[] = [
                    'id' => (int) $r['id'],
                    'opcion' => strtoupper(trim((string) $r['opcion'])),
                    'ambigua' => !empty($r['ambigua']),
                ];
            }
        }
        return $out;
    }

    /**
     * Genera un paquete de bloques en UNA sola llamada (mas economico en
     * cupo diario que una llamada por bloque - la leccion de los limites RPD
     * aplica igual aqui). Un bloque es un grupo de preguntas que comparten
     * estimulo o una pregunta individual; el paquete nunca parte un bloque.
     *
     * El responseSchema se arma SOLO con lo que la llamada necesita: el
     * objeto 'estimulo' lleva unicamente los sub-objetos de los recursos
     * presentes (ver recursos::estimulo_schema()), y estimulo.recurso es un
     * enum de los recursos de esta llamada - el esqueleto ya decidio cual
     * lleva cada bloque, y quien llama (rag_orchestrator) verifica que el
     * modelo respeto esa asignacion. Cada pregunta debe anclarse a una
     * evidencia (evidencia_id, lo valida el llamador contra el plan) y cada
     * distractor tipificarse con un codigo de la taxonomia cerrada
     * (tipo_errores: enum del schema + el centinela "ninguno").
     *
     * Baraja la posicion de la opcion correcta despues de recibir la
     * respuesta (ver shuffle_option_positions()).
     *
     * @param string $prompt Prompt ya armado (prompt_builder::generacion()).
     * @param string[] $recursos Codigos de recurso de los bloques de la llamada (uno por bloque, con repetidos).
     * @param string[] $distractorcodigos Codigos de la taxonomia activa para la competencia.
     * @return array Lista de bloques tal como los devolvio la IA: ['indice', 'estimulo'?, 'preguntas' => [...]],
     *               con las opciones de cada pregunta ya barajadas. Sin validar.
     * @throws \moodle_exception
     */
    public function generate_blocks_batch(string $prompt, array $recursos, array $distractorcodigos): array {
        $errortypeproperty = ['type' => 'STRING', 'enum' => array_merge($distractorcodigos, [self::NO_ERROR_SENTINEL])];

        $questionschema = [
            'type' => 'OBJECT',
            'properties' => [
                'evidencia_id' => ['type' => 'INTEGER'],
                'enunciado' => ['type' => 'STRING'],
                'opciones' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'A' => ['type' => 'STRING'],
                        'B' => ['type' => 'STRING'],
                        'C' => ['type' => 'STRING'],
                        'D' => ['type' => 'STRING'],
                    ],
                    'required' => ['A', 'B', 'C', 'D'],
                ],
                'respuesta_correcta' => ['type' => 'STRING', 'enum' => ['A', 'B', 'C', 'D']],
                'retroalimentacion' => ['type' => 'STRING'],
                'tipo_errores' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'A' => $errortypeproperty,
                        'B' => $errortypeproperty,
                        'C' => $errortypeproperty,
                        'D' => $errortypeproperty,
                    ],
                    'required' => ['A', 'B', 'C', 'D'],
                ],
            ],
            'required' => ['evidencia_id', 'enunciado', 'opciones', 'respuesta_correcta', 'retroalimentacion',
                'tipo_errores'],
        ];

        // El estimulo va ANTES de las preguntas en el schema: el orden de las propiedades influye en el orden real
        // de generacion token por token, y las preguntas tienen que escribirse ya viendo el estimulo.
        $blockproperties = ['indice' => ['type' => 'INTEGER']];
        $conestimulo = array_values(array_filter($recursos, [recursos::class, 'is_stimulus']));
        if (!empty($conestimulo)) {
            // No es 'required': un bloque autocontenido no lleva estimulo. Que uno con recurso de estimulo
            // lo traiga lo exige recurso_validator.
            $blockproperties['estimulo'] = recursos::estimulo_schema($conestimulo);
        }
        $blockproperties['preguntas'] = ['type' => 'ARRAY', 'items' => $questionschema];

        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'bloques' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => $blockproperties,
                        'required' => ['indice', 'preguntas'],
                    ],
                ],
            ],
            'required' => ['bloques'],
        ];

        $body = [
            'contents' => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => $schema,
            ],
        ];

        // Timeout de 100s (subido de 45s el 2026-09-24): generateContent es SINCRONA y sin ID de trabajo que se
        // pueda consultar despues, asi que un timeout corto no distingue "Gemini fallo" de "Gemini seguia
        // generando" y perderia lo ya generado. Corre en segundo plano (tarea adhoc), nunca bloquea al
        // estudiante. Con respaldo de llave/modelo (ver call_generate_content_with_fallback()).
        $response = $this->call_generate_content_with_fallback(
            array_merge([self::TEXT_MODEL], self::FALLBACK_TEXT_MODELS),
            $body,
            100
        );
        $decoded = json_decode($response['candidates'][0]['content']['parts'][0]['text'] ?? '', true);

        if (!is_array($decoded) || empty($decoded['bloques']) || !is_array($decoded['bloques'])) {
            throw new \moodle_exception('geminiinvalidquestion', 'local_saberpro_rag');
        }

        // Baraja la posicion de la opcion correcta: hallazgo real del 2026-09-24, sobre 195 preguntas la B era la
        // correcta el 46% de las veces (deberia ser ~25%). Es el sesgo conocido de los modelos al armar una
        // opcion multiple; corregirlo por prompt es fragil y barajar del lado del servidor SI garantiza una
        // distribucion pareja.
        foreach ($decoded['bloques'] as $i => $bloque) {
            if (is_array($bloque) && is_array($bloque['preguntas'] ?? null)) {
                $decoded['bloques'][$i]['preguntas'] = array_map(
                    [self::class, 'shuffle_option_positions'],
                    $bloque['preguntas']
                );
            }
        }

        return $decoded['bloques'];
    }

    /**
     * Reasigna aleatoriamente que letra (A/B/C/D) recibe el contenido de
     * cada opcion, preservando el emparejamiento opcion-texto <-> tipo de
     * error <-> si es la correcta - solo cambia EN QUE LETRA aparece cada
     * una. Todo el resto del pipeline (mod_saberpro, rag_orchestrator) lee
     * opciones/tipo_errores/respuesta_correcta siempre por llave (A/B/C/D),
     * nunca por posicion, asi que este cambio es transparente para el resto
     * del sistema.
     *
     * @param mixed $question Un item del array 'questions' devuelto por Gemini (se espera array).
     * @return mixed El mismo item, con opciones/tipo_errores/respuesta_correcta ya barajados.
     */
    private static function shuffle_option_positions($question) {
        if (!is_array($question) || !isset($question['opciones']) || !is_array($question['opciones'])) {
            // Defensivo: un item mal formado se deja tal cual - lo detectara
            // (y rechazara) la validacion normal del llamador, no este metodo.
            return $question;
        }

        $letras = ['A', 'B', 'C', 'D'];
        $origen = $letras;
        shuffle($origen);

        $nuevasopciones = [];
        $nuevostipoerrores = [];
        $nuevacorrecta = null;
        $correctaoriginal = (string) ($question['respuesta_correcta'] ?? '');

        foreach ($letras as $i => $destino) {
            $letraorigen = $origen[$i];
            $nuevasopciones[$destino] = $question['opciones'][$letraorigen] ?? '';
            $nuevostipoerrores[$destino] = $question['tipo_errores'][$letraorigen] ?? self::NO_ERROR_SENTINEL;
            if ($letraorigen === $correctaoriginal) {
                $nuevacorrecta = $destino;
            }
        }

        $question['opciones'] = $nuevasopciones;
        if (isset($question['tipo_errores'])) {
            $question['tipo_errores'] = $nuevostipoerrores;
        }
        if ($nuevacorrecta !== null) {
            $question['respuesta_correcta'] = $nuevacorrecta;
        }
        // Si $nuevacorrecta quedo null, respuesta_correcta original no
        // coincidia con ninguna letra real de opciones - se deja tal cual
        // (ya era un dato invalido de Gemini antes de barajar, este metodo
        // no debe inventar una respuesta correcta que no vino de el).

        return $question;
    }

    /**
     * Genera el vector de embedding de un texto.
     *
     * @param string $text
     * @return float[] Vector de EMBEDDING_DIMENSIONS componentes.
     * @throws \moodle_exception
     */
    public function embed_text(string $text): array {
        $url = self::API_BASE . '/' . self::EMBEDDING_MODEL . ':embedContent';
        $body = [
            'content' => ['parts' => [['text' => $text]]],
            'outputDimensionality' => self::EMBEDDING_DIMENSIONS,
        ];

        // Mismo margen extra que las demas llamadas (ver comentarios en
        // chunk_document/generate_questions_batch): esta tambien corre
        // siempre en segundo plano (ingesta o generacion de preguntas),
        // nunca bloqueando al usuario.
        //
        // Respaldo SOLO de llave, nunca de modelo (ver docblock de
        // EMBEDDING_MODEL) - post_json_with_key_fallback() prueba la llave
        // secundaria si la principal agota su cuota, sin cambiar el modelo.
        $result = $this->post_json_with_key_fallback($url, $body, 30);
        $values = $result['embedding']['values'] ?? null;

        if (!is_array($values) || count($values) !== self::EMBEDDING_DIMENSIONS) {
            throw new \moodle_exception('geminiinvalidembedding', 'local_saberpro_rag');
        }

        return $values;
    }

    /**
     * Vectoriza varios textos en UNA peticion (batchEmbedContents), con el mismo modelo y las mismas 768 dimensiones que
     * embed_text(): los vectores son identicos (coseno 1,000000 medido el 2026-10-06), asi que se pueden mezclar con los ya
     * guardados. Cada texto cuenta en el contador diario (proposito embed).
     *
     * Con tope diario, solo se ofrecen las llaves a las que todavia les cabe el lote; si ninguna, ingest_cap_exception.
     * Mismo respaldo de llave que embed_text() y nunca de modelo (ver EMBEDDING_MODEL).
     *
     * @param string[] $texts
     * @param int $dailycap Tope diario de textos por llave (0 = sin tope).
     * @return float[][] Un vector por texto, en el mismo orden.
     * @throws \moodle_exception
     */
    public function embed_texts(array $texts, int $dailycap = 0): array {
        $texts = array_values($texts);
        if (empty($texts)) {
            return [];
        }
        $keys = self::keys_with_room($dailycap, \local_saberpro_rag\local\usage::EMBED, count($texts));
        if (empty($keys) && $dailycap > 0 && !empty(self::configured_keys())) {
            throw new ingest_cap_exception('embed');
        }

        $requests = [];
        foreach ($texts as $text) {
            $requests[] = [
                'model' => 'models/' . self::EMBEDDING_MODEL,
                'content' => ['parts' => [['text' => (string) $text]]],
                'outputDimensionality' => self::EMBEDDING_DIMENSIONS,
            ];
        }
        $url = self::API_BASE . '/' . self::EMBEDDING_MODEL . ':batchEmbedContents';
        $result = $this->post_json_with_key_fallback($url, ['requests' => $requests], 60, array_values($keys));

        $embeddings = $result['embeddings'] ?? null;
        if (!is_array($embeddings) || count($embeddings) !== count($texts)) {
            throw new \moodle_exception('geminiinvalidembedding', 'local_saberpro_rag');
        }
        $out = [];
        foreach ($embeddings as $embedding) {
            $values = $embedding['values'] ?? null;
            if (!is_array($values) || count($values) !== self::EMBEDDING_DIMENSIONS) {
                throw new \moodle_exception('geminiinvalidembedding', 'local_saberpro_rag');
            }
            $out[] = $values;
        }
        return $out;
    }

    /**
     * @param int $dailycap Tope diario por llave (0 = sin tope).
     * @param string $purpose local\usage::EMBED | local\usage::IA
     * @param int $needed Llamadas que se van a hacer.
     * @return string[] Numero de llave => llave, solo las que todavia tienen margen hoy.
     */
    private static function keys_with_room(int $dailycap, string $purpose, int $needed = 1): array {
        $keys = self::configured_keys();
        if ($dailycap > 0) {
            foreach (array_keys($keys) as $slot) {
                if (\local_saberpro_rag\local\usage::today($purpose, $slot) + $needed > $dailycap) {
                    unset($keys[$slot]);
                }
            }
        }
        return $keys;
    }

    /**
     * Quita de un mensaje de error la llave de la API: Guzzle y cURL copian la URL completa de la peticion en sus excepciones y
     * Gemini lleva la llave en la URL (?key=...). Ese mensaje termina en la base de datos (estado de un documento, registro de
     * tareas) y en pantalla, asi que NUNCA debe guardarse tal cual.
     *
     * @param string $text
     * @return string
     */
    public static function redact(string $text): string {
        return preg_replace('/([?&]key=)[^&\s"\')]+/i', '$1[oculta]', $text) ?? $text;
    }

    /**
     * @param int $slot Numero de llave (1 = principal, 2 = secundaria).
     * @param int $dailycap Tope diario por llave (0 = sin tope).
     * @param string $purpose local\usage::EMBED | local\usage::IA
     * @return bool Si a esa llave todavia le cabe una llamada mas hoy.
     */
    public static function key_has_room(int $slot, int $dailycap, string $purpose): bool {
        return isset(self::keys_with_room($dailycap, $purpose)[$slot]);
    }

    /**
     * Sube un PDF a la Files API de Gemini (subida reanudable: se abre la sesion, se mandan los bytes y se espera a que
     * quede ACTIVE). El archivo vive 48 h en el proyecto de la llave que lo subio: las lecturas por ventanas de paginas lo
     * reutilizan por su uri en vez de mandar el PDF en cada llamada, y solo esa llave lo ve (por eso se devuelve su numero).
     *
     * @param string $path Ruta local del archivo (se manda por flujo, sin cargarlo en memoria).
     * @param string $mimetype
     * @param string $displayname Nombre que se ve en la consola de Google.
     * @param int $dailycap Tope diario de lecturas con IA por llave: se sube con la primera llave con margen.
     * @return array ['uri' => string, 'name' => string, 'slot' => int, 'expires' => int timestamp]
     * @throws \moodle_exception
     */
    public function upload_file(string $path, string $mimetype, string $displayname, int $dailycap = 0): array {
        $keys = self::keys_with_room($dailycap, \local_saberpro_rag\local\usage::IA);
        if (empty($keys)) {
            if (!empty(self::configured_keys())) {
                throw new ingest_cap_exception('ia');
            }
            throw new \moodle_exception('geminimissingkey', 'local_saberpro_rag');
        }
        $slot = (int) array_key_first($keys);
        $apikey = $keys[$slot];
        $bytes = (int) filesize($path);
        $file = [];

        try {
            $start = $this->client->post(self::API_ROOT . '/upload/v1beta/files', [
                'query' => ['key' => $apikey],
                'headers' => [
                    'X-Goog-Upload-Protocol' => 'resumable',
                    'X-Goog-Upload-Command' => 'start',
                    'X-Goog-Upload-Header-Content-Length' => (string) $bytes,
                    'X-Goog-Upload-Header-Content-Type' => $mimetype,
                    'Content-Type' => 'application/json',
                ],
                'body' => json_encode(['file' => ['display_name' => $displayname]]),
                'http_errors' => false,
                'timeout' => 30,
                'force_ip_resolve' => 'v4',
            ]);
            $uploadurl = $start->getHeaderLine('x-goog-upload-url');
            if ($start->getStatusCode() !== 200 || $uploadurl === '') {
                $this->throw_file_error($start, 'iniciar la subida');
            }

            $handle = fopen($path, 'rb');
            if ($handle === false) {
                throw new \moodle_exception('ingestfileunreadable', 'local_saberpro_rag');
            }
            try {
                $up = $this->client->post($uploadurl, [
                    'headers' => [
                        'Content-Length' => (string) $bytes,
                        'X-Goog-Upload-Offset' => '0',
                        'X-Goog-Upload-Command' => 'upload, finalize',
                    ],
                    'body' => $handle,
                    'http_errors' => false,
                    'timeout' => 180,
                    'force_ip_resolve' => 'v4',
                ]);
            } finally {
                // Guzzle cierra el recurso cuando termina de enviarlo: cerrarlo otra vez es un error (hallazgo real).
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
            if ($up->getStatusCode() !== 200) {
                $this->throw_file_error($up, 'subir el archivo');
            }
            $file = json_decode((string) $up->getBody(), true)['file'] ?? [];

            // Un PDF suele quedar ACTIVE al instante; si no, se espera un poco.
            for ($i = 0; $i < 8 && ($file['state'] ?? '') === 'PROCESSING'; $i++) {
                sleep(2);
                $get = $this->client->get(self::API_ROOT . '/v1beta/' . $file['name'], [
                    'query' => ['key' => $apikey], 'http_errors' => false, 'timeout' => 20, 'force_ip_resolve' => 'v4',
                ]);
                $file = json_decode((string) $get->getBody(), true) ?: $file;
            }
            if (($file['state'] ?? '') !== 'ACTIVE' || empty($file['uri']) || empty($file['name'])) {
                throw new \moodle_exception('geminiapierror', 'local_saberpro_rag', '',
                    'El archivo subido no quedo activo en Gemini (estado: ' . ($file['state'] ?? 'desconocido') . ').');
            }
        } catch (\Throwable $e) {
            // Si el archivo ya estaba subido pero algo fallo despues, no se deja huerfano en Gemini (vive 48 h y cuenta en el
            // almacenamiento del proyecto).
            if (!empty($file['name'])) {
                $this->delete_file(['name' => $file['name'], 'slot' => $slot]);
            }
            if ($e instanceof \GuzzleHttp\Exception\TransferException) {
                throw new \moodle_exception('geminiapierror', 'local_saberpro_rag', '',
                    'Fallo de conexion al subir el archivo: ' . self::redact($e->getMessage()));
            }
            throw $e;
        }

        $expires = !empty($file['expirationTime']) ? (int) strtotime((string) $file['expirationTime']) : time() + 47 * HOURSECS;
        return ['uri' => (string) $file['uri'], 'name' => (string) $file['name'], 'slot' => $slot, 'expires' => $expires];
    }

    /**
     * @param \Psr\Http\Message\ResponseInterface $response
     * @param string $what Lo que se estaba haciendo, para el mensaje.
     * @return void
     * @throws \moodle_exception
     */
    private function throw_file_error($response, string $what): void {
        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true);
        $message = $decoded['error']['message'] ?? substr((string) $response->getBody(), 0, 300);
        if ($status === 429) {
            [$retryafter, $scope] = self::parse_quota_error(is_array($decoded) ? $decoded : [], (string) $message);
            throw new quota_exceeded_exception((string) $message, $retryafter, $scope);
        }
        if ($status >= 500) {
            throw new service_unavailable_exception("HTTP {$status} al {$what}: {$message}");
        }
        throw new \moodle_exception('geminiapierror', 'local_saberpro_rag', '', "HTTP {$status} al {$what}: {$message}");
    }

    /**
     * Borra un archivo de la Files API (el de un documento que se elimina o ya termino de leerse). Es un favor a la cuota
     * de almacenamiento: Google lo borra solo a las 48 h, asi que un fallo aqui se ignora.
     *
     * @param array $file Lo que devolvio upload_file() (basta 'name' y 'slot').
     * @return void
     */
    public function delete_file(array $file): void {
        $keys = self::configured_keys();
        $slot = (int) ($file['slot'] ?? 1);
        if (!isset($keys[$slot]) || empty($file['name'])) {
            return;
        }
        try {
            $this->client->delete(self::API_ROOT . '/v1beta/' . $file['name'], [
                'query' => ['key' => $keys[$slot]], 'http_errors' => false, 'timeout' => 20, 'force_ip_resolve' => 'v4',
            ]);
        } catch (\Throwable $e) {
            debugging('saberpro_rag: no se pudo borrar el archivo de Gemini: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * @param array $file ['slot' => int, 'uri' => string, 'name' => string]
     * @return string Forma corta para guardar en knowledge_asset.aifileuri ("1|https://.../files/abc").
     */
    public static function pack_file(array $file): string {
        return (int) $file['slot'] . '|' . $file['uri'];
    }

    /**
     * @param string $stored Valor de knowledge_asset.aifileuri.
     * @return array|null ['slot', 'uri', 'name'] o null si no tiene el formato esperado.
     */
    public static function unpack_file(string $stored): ?array {
        if (!preg_match('~^(\d)\|(https://\S+/(files/[\w-]+))$~', $stored, $m)) {
            return null;
        }
        return ['slot' => (int) $m[1], 'uri' => $m[2], 'name' => $m[3]];
    }

    /**
     * Pide a Gemini la transcripcion literal de una ventana de paginas de un PDF ya subido (uri de la Files API). Medido el
     * 2026-10-06 con la Constitucion (108 paginas, cifrada): pidiendo las paginas 50 a 52 devuelve justo esas tres y
     * total_pages correcto; cada llamada vuelve a "leer" el documento entero (~520 tokens de entrada por pagina), por eso las
     * ventanas son de varias paginas.
     *
     * Solo se usa la llave que subio el archivo; si el modelo principal agota su cuota se prueban los de respaldo con esa
     * misma llave. Las paginas que vuelvan fuera de la ventana pedida se descartan.
     *
     * @param array $file ['uri' => string, 'slot' => int] (upload_file / unpack_file).
     * @param int $from Primera pagina de la ventana (la 1 es la primera del archivo, no el numero impreso).
     * @param int $to Ultima pagina de la ventana.
     * @return array ['total' => int (paginas del PDF segun el modelo, 0 si no lo dijo), 'pages' => [pagina => texto]]
     * @throws \moodle_exception
     */
    public function transcribe_pages(array $file, int $from, int $to): array {
        $keys = self::configured_keys();
        $slot = (int) ($file['slot'] ?? 1);
        if (!isset($keys[$slot])) {
            throw new \moodle_exception('ingestaikeygone', 'local_saberpro_rag');
        }

        $prompt = "Eres un sistema de transcripcion de documentos para un banco de preguntas tipo SaberPro/ICFES. "
            . "Transcribe LITERALMENTE el texto de las paginas {$from} a {$to} de este PDF. La pagina 1 es la primera del "
            . "archivo, no el numero impreso en la hoja.\n\n"
            . "Reglas obligatorias:\n"
            . "1. No resumas, no omitas, no traduzcas ni corrijas nada: copia el texto tal cual, en orden de lectura.\n"
            . "2. Ignora los encabezados y pies de pagina que se repiten y los numeros de pagina.\n"
            . "3. Si una pagina tiene una figura, un grafico o una tabla, transcribe el texto que contenga y describe lo "
            . "demas en una sola linea entre corchetes, por ejemplo [Grafico de barras: ventas por mes].\n"
            . "4. Si una pagina no tiene texto, devuelvela con el texto vacio.\n"
            . "5. Devuelve solo las paginas pedidas.\n\n"
            . "Responde solo con el JSON solicitado: total_pages (paginas que tiene el PDF) y pages con una entrada "
            . "{page, text} por cada pagina pedida.";

        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'total_pages' => ['type' => 'INTEGER'],
                'pages' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => ['page' => ['type' => 'INTEGER'], 'text' => ['type' => 'STRING']],
                        'required' => ['page', 'text'],
                    ],
                ],
            ],
            'required' => ['total_pages', 'pages'],
        ];
        $body = [
            'contents' => [['parts' => [
                ['file_data' => ['mime_type' => 'application/pdf', 'file_uri' => $file['uri']]],
                ['text' => $prompt],
            ]]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => $schema,
                'maxOutputTokens' => 32768,
            ],
        ];

        $response = $this->call_generate_content_with_fallback(
            array_merge([self::TEXT_MODEL], self::FALLBACK_TEXT_MODELS),
            $body,
            100,
            [$keys[$slot]]
        );
        $candidate = $response['candidates'][0] ?? [];
        $decoded = json_decode((string) ($candidate['content']['parts'][0]['text'] ?? ''), true);
        if (!is_array($decoded) || !isset($decoded['pages']) || !is_array($decoded['pages'])) {
            if (($candidate['finishReason'] ?? '') === 'MAX_TOKENS') {
                throw new \moodle_exception('geminitruncated', 'local_saberpro_rag', '',
                    "la ventana de paginas {$from}-{$to} es demasiado grande para una sola respuesta");
            }
            throw new \moodle_exception('geminiinvalidjson', 'local_saberpro_rag');
        }

        $pages = [];
        foreach ($decoded['pages'] as $p) {
            $n = (int) ($p['page'] ?? 0);
            if ($n >= $from && $n <= $to && is_string($p['text'] ?? null)) {
                $pages[$n] = (string) $p['text'];
            }
        }
        return ['total' => (int) ($decoded['total_pages'] ?? 0), 'pages' => $pages];
    }

    /**
     * @param string $model
     * @param array $body
     * @param int $timeout Segundos - las llamadas de extraccion exhaustiva de documentos largos necesitan
     *              mucho mas que una generacion de pregunta corta o un embedding.
     * @param string|null $apikey Llave especifica a usar (ver call_generate_content_with_fallback());
     *              null usa la principal configurada (comportamiento historico, para quien llame directo).
     * @return array Respuesta decodificada de generateContent.
     */
    private function call_generate_content(string $model, array $body, int $timeout = 20, ?string $apikey = null): array {
        $url = self::API_BASE . '/' . $model . ':generateContent';
        return $this->post_json($url, $body, $timeout, $apikey);
    }

    /**
     * Prueba generateContent contra una lista de modelos (en orden), y para
     * cada modelo, contra las llaves API configuradas (principal primero,
     * luego la secundaria si existe) - ver secrets::get_gemini_api_key_secondary().
     *
     * Avanza al siguiente candidato ante cualquier respuesta RAPIDA de
     * Google que indique "no puedo ahora" - cuota agotada (HTTP 429,
     * quota_exceeded_exception) o sobrecarga/alta demanda/no disponible
     * (HTTP 5xx, service_unavailable_exception, pedido explicito del
     * usuario 2026-09-24). En ambos casos Google SI responde, casi de
     * inmediato, asi que probar el siguiente candidato es barato.
     *
     * Un fallo de CONEXION real (timeout, "0 bytes received" - Google NUNCA
     * llega a responder nada dentro del plazo) se deja propagar tal cual,
     * sin probar mas candidatos: cambiar de llave o de modelo no arregla un
     * problema de red hacia Google, y encadenar varios timeouts largos (cada
     * uno de hasta ~100s, ver generate_questions_batch) en una misma
     * ejecucion es exactamente lo que causo el bug real de "Maximum
     * execution time exceeded" que se corrigio del lado de mod_saberpro (ver
     * avance_saberpro_rag.md 2026-09-24) - ese nivel de tarea, con su propio
     * diferimiento y espera, es quien debe decidir cuando reintentar un
     * fallo de red, no este cliente reintentando en caliente con otro
     * candidato.
     *
     * @param string[] $models En orden de preferencia (el modelo principal primero).
     * @param array $body
     * @param int $timeout
     * @param string[]|null $apikeys Llaves a probar, en orden; null = las configuradas (con el tope del banco si aplica).
     *              La lectura de un archivo de la Files API pasa SOLO la llave que lo subio: un archivo pertenece al
     *              proyecto de Google de esa llave y las otras no lo ven.
     * @return array
     * @throws \moodle_exception Si ningun candidato respondio bien, o no hay ninguna llave configurada.
     */
    private function call_generate_content_with_fallback(array $models, array $body, int $timeout,
            ?array $apikeys = null): array {
        $apikeys = $apikeys ?? $this->api_key_candidates();
        if (empty($apikeys)) {
            throw new \moodle_exception('geminimissingkey', 'local_saberpro_rag');
        }

        $lastexception = null;
        foreach ($models as $model) {
            foreach ($apikeys as $apikey) {
                try {
                    return $this->call_generate_content($model, $body, $timeout, $apikey);
                } catch (quota_exceeded_exception | service_unavailable_exception $e) {
                    $lastexception = $e;
                    continue;
                }
            }
        }

        throw $lastexception;
    }

    /**
     * Igual que call_generate_content_with_fallback() pero SOLO prueba
     * llaves, nunca cambia de modelo - para embed_text(), donde el modelo
     * debe quedar fijo (ver docblock de EMBEDDING_MODEL: mezclar modelos de
     * embedding distintos en el mismo indice de Supabase invalidaria la
     * busqueda semantica de todo lo ya ingerido).
     *
     * @param string $url
     * @param array $body
     * @param int $timeout
     * @param string[]|null $apikeys Llaves a probar, en orden; null = las configuradas.
     * @return array
     * @throws \moodle_exception
     */
    private function post_json_with_key_fallback(string $url, array $body, int $timeout, ?array $apikeys = null): array {
        $apikeys = $apikeys ?? $this->api_key_candidates();
        if (empty($apikeys)) {
            throw new \moodle_exception('geminimissingkey', 'local_saberpro_rag');
        }

        $lastexception = null;
        foreach ($apikeys as $apikey) {
            try {
                return $this->post_json($url, $body, $timeout, $apikey);
            } catch (quota_exceeded_exception | service_unavailable_exception $e) {
                $lastexception = $e;
                continue;
            }
        }

        throw $lastexception;
    }

    /**
     * Llaves API configuradas, en orden de preferencia (principal primero,
     * luego la secundaria si existe y es distinta de la principal).
     *
     * @return string[]
     */
    private function api_key_candidates(): array {
        $keys = self::configured_keys();
        $banco = \local_saberpro_rag\local\usage::BANCO;
        if (!empty($keys) && self::$purpose === $banco && self::$keycap > 0) {
            // Tope por llave del banco: la que ya lo alcanzo hoy no se ofrece, y se sigue con la siguiente.
            foreach (array_keys($keys) as $slot) {
                if (\local_saberpro_rag\local\usage::today($banco, $slot) >= self::$keycap) {
                    unset($keys[$slot]);
                }
            }
            if (empty($keys)) {
                throw new bank_cap_exception();
            }
        }
        return array_values($keys);
    }

    /**
     * @return string[] Llaves configuradas por numero: 1 = principal, 2 = secundaria (solo si existe y es distinta).
     */
    private static function configured_keys(): array {
        $keys = [];
        $primary = secrets::get_gemini_api_key();
        if ($primary !== '') {
            $keys[1] = $primary;
        }
        $secondary = secrets::get_gemini_api_key_secondary();
        if ($secondary !== '' && $secondary !== $primary) {
            $keys[2] = $secondary;
        }
        return $keys;
    }

    /**
     * @param string $url
     * @param array $body
     * @return array|null [proposito, cantidad] con que se anota la llamada en el contador diario, o null si esta llamada no
     *         se cuenta. Las generaciones usan el proposito en curso (set_purpose); los embeddings siempre "embed" y se
     *         cuentan por texto (la cuota de Google se mide por solicitud y no esta documentado si un lote cuenta como una).
     */
    private static function counted_call(string $url, array $body): ?array {
        if (strpos($url, ':generateContent') !== false) {
            return [self::$purpose, 1];
        }
        if (strpos($url, ':batchEmbedContents') !== false) {
            return [\local_saberpro_rag\local\usage::EMBED, max(1, count($body['requests'] ?? []))];
        }
        if (strpos($url, ':embedContent') !== false) {
            return [\local_saberpro_rag\local\usage::EMBED, 1];
        }
        return null;
    }

    /**
     * Lee de un 429 de Google cuanto esperar y cual limite se agoto: RetryInfo.retryDelay ("34s") y los
     * QuotaFailure.violations[].quotaId ("...PerMinute..." o "...PerDay..."). Sin esos detalles, intenta con el texto
     * del mensaje ("Please retry in 11.7s").
     *
     * @param array $decoded Cuerpo del error ya decodificado.
     * @param string $message Mensaje del error.
     * @return array [int|null $retryafter, string $scope] segundos sugeridos y quota_exceeded_exception::SCOPE_*
     */
    private static function parse_quota_error(array $decoded, string $message): array {
        $retryafter = null;
        $scope = quota_exceeded_exception::SCOPE_UNKNOWN;
        foreach ($decoded['error']['details'] ?? [] as $detail) {
            $type = (string) ($detail['@type'] ?? '');
            if (substr($type, -9) === 'RetryInfo' && preg_match('/^([\d.]+)s$/', (string) ($detail['retryDelay'] ?? ''), $m)) {
                $retryafter = (int) ceil((float) $m[1]);
            }
            if (substr($type, -12) === 'QuotaFailure') {
                foreach ($detail['violations'] ?? [] as $violation) {
                    $id = strtolower((string) ($violation['quotaId'] ?? '') . ' ' . (string) ($violation['quotaMetric'] ?? ''));
                    if (strpos($id, 'perday') !== false || strpos($id, 'per_day') !== false) {
                        $scope = quota_exceeded_exception::SCOPE_DAY;
                    } else if ($scope !== quota_exceeded_exception::SCOPE_DAY
                            && (strpos($id, 'perminute') !== false || strpos($id, 'per_minute') !== false)) {
                        $scope = quota_exceeded_exception::SCOPE_MINUTE;
                    }
                }
            }
        }
        if ($retryafter === null && preg_match('/retry in ([\d.]+)\s*s/i', $message, $m)) {
            $retryafter = (int) ceil((float) $m[1]);
        }
        return [$retryafter, $scope];
    }

    /**
     * POST JSON autenticado con la API key de Gemini (va en query string, como exige esta API).
     *
     * @param string $url
     * @param array $body
     * @param int $timeout Segundos por intento.
     * @param string|null $apikey Llave especifica a usar; null usa la principal configurada
     *              (comportamiento historico, para quien llame directo sin pasar por el respaldo).
     * @return array
     * @throws \moodle_exception
     */
    private function post_json(string $url, array $body, int $timeout = 20, ?string $apikey = null): array {
        $apikey = $apikey ?? secrets::get_gemini_api_key();
        if ($apikey === '') {
            throw new \moodle_exception('geminimissingkey', 'local_saberpro_rag');
        }

        // UN SOLO reintento inmediato (no 3): confirmado con un caso real que
        // 3 intentos x hasta 45s + esperas dejaba una sola ejecucion de tarea
        // bloqueada hasta ~2-4 minutos - eso bloqueaba el cron entero de
        // Moodle ese tiempo (el lock global de cron.php impide que corra
        // cualquier otra cosa, incluido el SIGUIENTE reintento diferido de
        // esta misma tarea) durante una sobrecarga sostenida de Gemini. Con
        // el diferimiento a nivel de tarea ya existente (ver
        // mod_saberpro\task\generate_questions y
        // local_saberpro_rag\services\ingestion_service, que reintentan sin
        // bloquear el proceso), ya no hace falta insistir tanto aqui adentro -
        // un solo reintento corto alcanza para los blips mas transitorios, y
        // todo lo demas se deja para el nivel de tarea, que es mucho mas
        // amigable con el cron.
        //
        // 429 (cuota agotada) es la excepcion deliberada: confirmado con el
        // usuario que el plan gratuito tiene limites RPD (solicitudes por dia)
        // muy bajos (20/dia en los modelos flash) y ya se agotaron en pruebas.
        // Reintentar de inmediato ante un 429 no sirve de nada - solo gasta mas
        // cupo del que ya no hay - asi que NO se reintenta aqui, se corta al
        // primer intento y se deja que ingestion_service decida diferir el
        // reprocesamiento hasta que la cuota se reinicie.
        $attempts = 0;
        $maxattempts = 2;
        $lastexception = null;
        $status = null;
        $decoded = null;
        $raw = null;

        while ($attempts < $maxattempts) {
            $attempts++;
            $counted = self::counted_call($url, $body);
            if ($counted !== null) {
                if (strpos($url, ':generateContent') !== false) {
                    self::$requests++;
                }
                try {
                    \local_saberpro_rag\local\usage::add($counted[0], $counted[1],
                        array_search($apikey, self::configured_keys(), true) === 2 ? 2 : 1);
                } catch (\Throwable $e) {
                    // Contar nunca debe impedir una generacion.
                    debugging('saberpro_rag: no se pudo anotar la llamada: ' . $e->getMessage(), DEBUG_DEVELOPER);
                }
            }
            try {
                $response = $this->client->post($url, [
                    'query' => ['key' => $apikey],
                    'json' => $body,
                    'http_errors' => false,
                    'timeout' => $timeout,
                    'force_ip_resolve' => 'v4',
                ]);
                $lastexception = null;
                $status = $response->getStatusCode();
                $raw = (string) $response->getBody();
                $decoded = json_decode($raw, true);

                if ($status === 200 || $status === 429) {
                    break;
                }
                // Cualquier 4xx que no sea 429 es un error real de la solicitud
                // (llave invalida, payload malo, etc.) - no tiene sentido
                // reintentar. Solo los 5xx son sobrecarga transitoria del lado
                // de Google, ahi si vale la pena reintentar.
                if ($status < 500) {
                    break;
                }
            } catch (\GuzzleHttp\Exception\TransferException $e) {
                // TransferException, NO RequestException: se confirmo por
                // codigo fuente (lib/guzzlehttp/guzzle/src/Exception/) que en
                // la version de Guzzle empaquetada aqui ConnectException NO
                // hereda de RequestException - son clases HERMANAS, ambas
                // hijas directas de TransferException:
                //   TransferException extends \RuntimeException
                //   RequestException  extends TransferException
                //   ConnectException  extends TransferException
                // Un intento anterior de "ampliar" este catch de
                // ConnectException a RequestException (para cubrir un
                // "Recv failure: Connection was reset" a mitad de respuesta)
                // en realidad DEJO DE cubrir los timeouts de conexion puros
                // (curl error 28, "0 bytes received") - justo el error mas
                // frecuente contra este servidor. Confirmado reproduciendo un
                // timeout real (sin tocar la API de Gemini) contra una IP
                // publica no asignada (192.0.2.1, TEST-NET-1): la excepcion
                // resultante es ConnectException y NO es instanceof
                // RequestException. TransferException es el ancestro comun
                // real de ambas, y sigue siendo seguro: http_errors=false ya
                // evita que Guzzle lance nada por un simple 4xx/5xx, asi que
                // este catch solo absorbe fallos de transporte genuinos.
                $lastexception = $e;
            }

            if ($attempts < $maxattempts) {
                sleep(2); // Un solo reintento (maxattempts=2), un solo hueco de espera.
            }
        }

        if ($lastexception !== null) {
            throw new \moodle_exception(
                'geminiapierror',
                'local_saberpro_rag',
                '',
                "Fallo de conexion tras {$maxattempts} intentos: " . self::redact($lastexception->getMessage())
            );
        }

        if ($status === 429) {
            $message = $decoded['error']['message'] ?? $raw;
            [$retryafter, $scope] = self::parse_quota_error(is_array($decoded) ? $decoded : [], (string) $message);
            throw new quota_exceeded_exception((string) $message, $retryafter, $scope);
        }

        if ($status >= 500) {
            // Google SI respondio (sobrecargado/"alta demanda"/no disponible),
            // solo que con un error - distinto de un timeout de conexion
            // donde nunca llega respuesta alguna. Ver docblock de
            // service_unavailable_exception para por que esta distincion
            // importa para el respaldo de llave/modelo.
            $message = $decoded['error']['message'] ?? $raw;
            throw new service_unavailable_exception("HTTP {$status} tras {$attempts} intento(s): {$message}");
        }

        if ($status < 200 || $status >= 300) {
            $message = $decoded['error']['message'] ?? $raw;
            throw new \moodle_exception(
                'geminiapierror',
                'local_saberpro_rag',
                '',
                "HTTP {$status} tras {$attempts} intento(s): {$message}"
            );
        }

        if (!is_array($decoded)) {
            throw new \moodle_exception('geminiinvalidjson', 'local_saberpro_rag');
        }

        return $decoded;
    }
}
