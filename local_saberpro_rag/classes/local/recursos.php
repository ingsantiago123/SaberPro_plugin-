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

namespace local_saberpro_rag\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Catalogo de recursos (herramientas) con los que un agente puede presentar
 * el estimulo de un bloque de preguntas: texto, tabla, graficos, linea de
 * tiempo, codigo, diagrama de Venn... y la capacidad de escribir formulas.
 *
 * Vive en codigo y no en la base de datos a proposito: un recurso nuevo
 * necesita un renderer en mod_saberpro (plantilla, config de Chart.js) y un
 * validador de datos, asi que agregarlo es siempre un cambio de codigo. Lo
 * que SI vive en la base de datos es cual recurso tiene habilitado cada
 * agente y con que prioridad (local_saberpro_rag_agent_recurso).
 *
 * Cada entrada declara:
 *  - familia: agrupa el recurso en el formulario y decide como se pinta.
 *  - contrato: el sub-objeto del estimulo donde la IA pone los datos
 *    (texto | tabla | grafico | puntos | eventos | codigo | venn | null).
 *  - si / no: la guia de cuando usarlo y cuando no. Va al prompt SOLO para
 *    los recursos que el esqueleto asigno al examen, y se muestra tal cual
 *    en el formulario del agente. Se escribe sin ejemplos concretos (nada de
 *    "ventas mensuales"): el sesgo a barras de la version anterior salio en
 *    parte de un ejemplo dentro del prompt.
 *  - datos: como llenar el contrato (tambien va al prompt).
 *  - limites: topes que usa recurso_validator y que el prompt repite.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recursos {

    /** @var int Prioridad de un recurso: cuanto pesa al repartir los bloques del examen. */
    const PRIORIDAD_BAJA = 1;
    /** @var int */
    const PRIORIDAD_MEDIA = 2;
    /** @var int */
    const PRIORIDAD_ALTA = 3;

    /** @var string El enunciado ya trae todo: no hay material aparte. */
    const FAMILIA_SIN_ESTIMULO = 'sin_estimulo';
    /** @var string */
    const FAMILIA_TEXTO = 'texto';
    /** @var string */
    const FAMILIA_TABLA = 'tabla';
    /** @var string Graficos dibujados con Chart.js (core/chartjs). */
    const FAMILIA_GRAFICO = 'grafico';
    /** @var string Materiales HTML/SVG propios: linea de tiempo, codigo, Venn. */
    const FAMILIA_OTROS = 'otros';
    /** @var string Capacidades del texto (formulas): no ocupan un bloque, cambian como se escribe. */
    const FAMILIA_CAPACIDAD = 'capacidad';

    /** @var string Recurso "sin estimulo": el unico que no aporta material. */
    const AUTOCONTENIDO = 'enunciado_autocontenido';

    /** @var string Recurso que es una capacidad (formulas en LaTeX), no un tipo de estimulo. */
    const FORMULAS = 'formulas';

    /** @var array|null Cache por peticion de las definiciones. */
    private static ?array $defs = null;

    /**
     * Familias en el orden en que se muestran en el formulario del agente.
     *
     * @return string[]
     */
    public static function familias(): array {
        return [
            self::FAMILIA_SIN_ESTIMULO,
            self::FAMILIA_TEXTO,
            self::FAMILIA_TABLA,
            self::FAMILIA_GRAFICO,
            self::FAMILIA_OTROS,
            self::FAMILIA_CAPACIDAD,
        ];
    }

    /**
     * @return string[] Todos los codigos de recurso, en el orden del catalogo.
     */
    public static function codes(): array {
        return array_keys(self::definitions());
    }

    /**
     * @param string $codigo
     * @return bool
     */
    public static function exists(string $codigo): bool {
        return isset(self::definitions()[$codigo]);
    }

    /**
     * @param string $codigo
     * @return array Definicion completa (familia, contrato, si, no, datos, limites).
     * @throws \coding_exception Si el codigo no existe en el catalogo.
     */
    public static function get(string $codigo): array {
        $defs = self::definitions();
        if (!isset($defs[$codigo])) {
            throw new \coding_exception("Recurso desconocido: {$codigo}");
        }
        return $defs[$codigo] + ['codigo' => $codigo];
    }

    /**
     * @return array familia => lista de codigos, en el orden del catalogo.
     */
    public static function by_familia(): array {
        $out = [];
        foreach (self::familias() as $familia) {
            $out[$familia] = [];
        }
        foreach (self::definitions() as $codigo => $def) {
            $out[$def['familia']][] = $codigo;
        }
        return $out;
    }

    /**
     * @param string $codigo
     * @return string
     */
    public static function familia_of(string $codigo): string {
        return self::get($codigo)['familia'];
    }

    /**
     * Un recurso "de estimulo" aporta material que el estudiante lee (texto,
     * tabla, grafico...). El enunciado autocontenido no lo aporta y las
     * formulas son una capacidad, no un bloque.
     *
     * @param string $codigo
     * @return bool
     */
    public static function is_stimulus(string $codigo): bool {
        return !in_array(self::familia_of($codigo), [self::FAMILIA_SIN_ESTIMULO, self::FAMILIA_CAPACIDAD], true);
    }

    /**
     * Las capacidades (formulas) se habilitan como un recurso mas pero nunca
     * se asignan a un bloque.
     *
     * @param string $codigo
     * @return bool
     */
    public static function is_capability(string $codigo): bool {
        return self::familia_of($codigo) === self::FAMILIA_CAPACIDAD;
    }

    /**
     * @param string $codigo
     * @return bool True si el recurso se asigna a bloques (todo menos las capacidades).
     */
    public static function is_assignable(string $codigo): bool {
        return !self::is_capability($codigo);
    }

    /**
     * @param string $codigo
     * @return string|null texto | tabla | grafico | puntos | eventos | codigo | venn, o null si no aporta datos.
     */
    public static function contrato(string $codigo): ?string {
        return self::get($codigo)['contrato'];
    }

    /**
     * Nombre legible (cadena de idioma).
     *
     * @param string $codigo
     * @return string
     */
    public static function label(string $codigo): string {
        return get_string('recurso_' . $codigo, 'local_saberpro_rag');
    }

    /**
     * @param string $familia
     * @return string
     */
    public static function familia_label(string $familia): string {
        return get_string('familia_' . $familia, 'local_saberpro_rag');
    }

    /**
     * @param int $prioridad
     * @return string Baja | Media | Alta.
     */
    public static function prioridad_label(int $prioridad): string {
        $key = [self::PRIORIDAD_BAJA => 'baja', self::PRIORIDAD_MEDIA => 'media', self::PRIORIDAD_ALTA => 'alta'];
        return get_string('prioridad_' . ($key[$prioridad] ?? 'media'), 'local_saberpro_rag');
    }

    /**
     * Guia de un recurso tal como va al prompt: cuando si, cuando no y como
     * se llenan sus datos.
     *
     * @param string $codigo
     * @param int $cantidad Preguntas del bloque (ajusta el largo pedido a los textos).
     * @param int[]|null $palabras [min, max] de palabras del estimulo de texto segun el nivel del examen (ver
     *              niveles::palabras()); null = el rango general de antes de los niveles.
     * @return string
     */
    public static function guia_prompt(string $codigo, int $cantidad = 1, ?array $palabras = null): string {
        $def = self::get($codigo);
        $lines = [];
        $lines[] = "Cuando usarlo: {$def['si']}";
        $lines[] = "Cuando NO usarlo: {$def['no']}";

        $datos = $def['datos'];
        if ($def['contrato'] === 'texto') {
            if ($palabras !== null) {
                [$min, $max] = $palabras;
            } else {
                [$min, $max] = [80, 160 + 30 * max(0, $cantidad - 1)];
            }
            $datos = "Escribe el texto completo en 'contenido' (entre {$min} y {$max} palabras: NO menos de {$min}, el "
                . "largo es parte de la dificultad del nivel; con los parrafos separados por una linea en blanco). "
                . "'titulo' es opcional: un titulo breve. No agregues tablas ni graficos.";
        }
        if ($datos !== '') {
            $lines[] = "Como llenarlo: {$datos}";
        }
        return implode("\n", $lines);
    }

    /**
     * Traduce el 'tipo_texto' de un estimulo generado por la version anterior
     * al codigo de recurso equivalente (los intentos viejos siguen abriendo).
     *
     * @param string $tipotexto
     * @return string Codigo de recurso, o cadena vacia si no se reconoce.
     */
    public static function from_legacy_type(string $tipotexto): string {
        $map = [
            'narrativo_literario' => 'narrativo_literario',
            'expositivo' => 'expositivo',
            'argumentativo_opinion' => 'argumentativo_opinion',
            'caso_ciudadano' => 'caso_situacion',
            'tabla' => 'tabla',
            'grafico_barras' => 'barras_verticales',
            'grafico_lineas' => 'lineas',
        ];
        return $map[$tipotexto] ?? '';
    }

    /**
     * Esquema JSON (formato responseSchema de Gemini) del objeto 'estimulo'
     * de un bloque, con SOLO los sub-objetos que necesitan los recursos que
     * van en la llamada: un paquete de solo textos no recibe ni el esquema de
     * tabla ni el de Venn, y el modelo no puede inventar datos en un
     * contrato que no le corresponde.
     *
     * @param string[] $codigos Recursos de los bloques de la llamada.
     * @return array Esquema del objeto 'estimulo'.
     */
    public static function estimulo_schema(array $codigos): array {
        $codigos = array_values(array_unique($codigos));
        $contratos = [];
        foreach ($codigos as $codigo) {
            $contrato = self::contrato($codigo);
            if ($contrato !== null && $contrato !== 'texto') {
                $contratos[$contrato] = true;
            }
        }

        $properties = [
            'recurso' => ['type' => 'STRING', 'enum' => $codigos],
            'titulo' => ['type' => 'STRING'],
            'contenido' => ['type' => 'STRING'],
        ];

        $combinado = in_array('combinado_barras_lineas', $codigos, true);
        $burbujas = in_array('burbujas', $codigos, true);

        if (isset($contratos['tabla'])) {
            $properties['tabla'] = [
                'type' => 'OBJECT',
                'properties' => [
                    'columnas' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                    'filas' => [
                        'type' => 'ARRAY',
                        'items' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                    ],
                ],
                'required' => ['columnas', 'filas'],
            ];
        }

        if (isset($contratos['grafico'])) {
            $serie = [
                'nombre' => ['type' => 'STRING'],
                'datos' => ['type' => 'ARRAY', 'items' => ['type' => 'NUMBER']],
            ];
            if ($combinado) {
                $serie['tipo'] = ['type' => 'STRING', 'enum' => ['barras', 'linea']];
            }
            $properties['grafico'] = [
                'type' => 'OBJECT',
                'properties' => [
                    'etiquetas' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                    'series' => [
                        'type' => 'ARRAY',
                        'items' => ['type' => 'OBJECT', 'properties' => $serie, 'required' => ['nombre', 'datos']],
                    ],
                    'eje_x' => ['type' => 'STRING'],
                    'eje_y' => ['type' => 'STRING'],
                    'unidad' => ['type' => 'STRING'],
                ],
                'required' => ['etiquetas', 'series'],
            ];
        }

        if (isset($contratos['puntos'])) {
            $punto = [
                'x' => ['type' => 'NUMBER'],
                'y' => ['type' => 'NUMBER'],
            ];
            if ($burbujas) {
                $punto['r'] = ['type' => 'NUMBER'];
            }
            $properties['puntos'] = [
                'type' => 'OBJECT',
                'properties' => [
                    'series' => [
                        'type' => 'ARRAY',
                        'items' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'nombre' => ['type' => 'STRING'],
                                'puntos' => [
                                    'type' => 'ARRAY',
                                    'items' => [
                                        'type' => 'OBJECT',
                                        'properties' => $punto,
                                        'required' => ['x', 'y'],
                                    ],
                                ],
                            ],
                            'required' => ['nombre', 'puntos'],
                        ],
                    ],
                    'eje_x' => ['type' => 'STRING'],
                    'eje_y' => ['type' => 'STRING'],
                ],
                'required' => ['series'],
            ];
        }

        if (isset($contratos['eventos'])) {
            $properties['eventos'] = [
                'type' => 'ARRAY',
                'items' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'fecha' => ['type' => 'STRING'],
                        'descripcion' => ['type' => 'STRING'],
                    ],
                    'required' => ['fecha', 'descripcion'],
                ],
            ];
        }

        if (isset($contratos['codigo'])) {
            $properties['codigo'] = [
                'type' => 'OBJECT',
                'properties' => [
                    'lenguaje' => ['type' => 'STRING'],
                    'codigo' => ['type' => 'STRING'],
                ],
                'required' => ['lenguaje', 'codigo'],
            ];
        }

        if (isset($contratos['venn'])) {
            $properties['venn'] = [
                'type' => 'OBJECT',
                'properties' => [
                    'conjuntos' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                    'regiones' => [
                        'type' => 'ARRAY',
                        'items' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'conjuntos' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                                'valor' => ['type' => 'STRING'],
                            ],
                            'required' => ['conjuntos', 'valor'],
                        ],
                    ],
                ],
                'required' => ['conjuntos', 'regiones'],
            ];
        }

        return [
            'type' => 'OBJECT',
            'properties' => $properties,
            'required' => ['recurso', 'contenido'],
        ];
    }

    /**
     * Definiciones del catalogo. Solo texto en espanol neutro sin tildes: es
     * lo que lee el modelo y lo que ve quien configura el agente.
     *
     * @return array codigo => definicion
     */
    private static function definitions(): array {
        if (self::$defs !== null) {
            return self::$defs;
        }

        $chartdatos = "Llena el objeto 'grafico': 'etiquetas' (categorias o valores del eje horizontal, textos cortos), "
            . "'series' (cada una con 'nombre' y 'datos': UN numero por etiqueta, mismo largo que 'etiquetas'), "
            . "'eje_x' (que representan las etiquetas), 'eje_y' (que magnitud se mide) y 'unidad' (unidad del eje "
            . "vertical, puede ir vacia). 'contenido' es solo una frase breve que presenta el grafico (maximo 30 "
            . "palabras), nunca los datos. Deja vacios los demas objetos.";
        $piedatos = "Llena el objeto 'grafico' con UNA sola serie: 'etiquetas' son las categorias (2 a 6) y 'datos' su "
            . "valor (numeros positivos; pueden ser porcentajes o cantidades), 'unidad' indica la unidad. "
            . "'contenido' es solo una frase breve que presenta el grafico (maximo 30 palabras). Deja vacios los "
            . "demas objetos.";

        $d = [];

        // --- Sin estimulo ---------------------------------------------------
        $d['enunciado_autocontenido'] = [
            'familia' => self::FAMILIA_SIN_ESTIMULO,
            'contrato' => null,
            'si' => 'Preguntas cuyo enunciado ya trae toda la informacion necesaria (datos, contexto y consigna) '
                . 'y no requieren un texto, tabla o grafico aparte.',
            'no' => 'No lo uses si la pregunta necesita que el estudiante lea o interprete un material previo.',
            'datos' => 'No lleva estimulo: deja vacio el objeto \'estimulo\'. Todo lo necesario va en el enunciado.',
            'limites' => [],
        ];

        // --- Texto ----------------------------------------------------------
        $d['narrativo_literario'] = [
            'familia' => self::FAMILIA_TEXTO,
            'contrato' => 'texto',
            'si' => 'Fragmentos narrativos o literarios (cuento, cronica, relato, novela) con personajes, voz '
                . 'narrativa o recursos expresivos; sirven para sentido global, intencion, voz y relacion entre partes.',
            'no' => 'No lo uses para presentar datos numericos ni informacion tecnica o normativa.',
            'datos' => '',
            'limites' => ['min_palabras' => 60, 'max_palabras' => 700],
        ];
        $d['expositivo'] = [
            'familia' => self::FAMILIA_TEXTO,
            'contrato' => 'texto',
            'si' => 'Textos informativos o explicativos (divulgacion cientifica, historica, tecnica o social) con '
                . 'una estructura clara de ideas y una intencion de informar.',
            'no' => 'No lo uses si el texto debe defender una postura (eso es argumentativo) ni para relatos.',
            'datos' => '',
            'limites' => ['min_palabras' => 60, 'max_palabras' => 700],
        ];
        $d['argumentativo_opinion'] = [
            'familia' => self::FAMILIA_TEXTO,
            'contrato' => 'texto',
            'si' => 'Textos con una tesis y argumentos que la sostienen (columna de opinion, ensayo breve, '
                . 'editorial); sirven para evaluar postura, argumentos, falacias y validez.',
            'no' => 'No lo uses si no hay una postura clara del autor ni para exponer datos sin tomar posicion.',
            'datos' => '',
            'limites' => ['min_palabras' => 60, 'max_palabras' => 700],
        ];
        $d['caso_situacion'] = [
            'familia' => self::FAMILIA_TEXTO,
            'contrato' => 'texto',
            'si' => 'Descripcion de un caso o situacion concreta y realista del contexto colombiano (un dilema, un '
                . 'conflicto, una decision, un problema profesional o tecnico) sobre la que se hacen varias preguntas.',
            'no' => 'No lo uses como simple pretexto para un calculo aislado ni incluyas personas reales, partidos '
                . 'politicos o marcas.',
            'datos' => '',
            'limites' => ['min_palabras' => 60, 'max_palabras' => 700],
        ];
        $d['dialogo_entrevista'] = [
            'familia' => self::FAMILIA_TEXTO,
            'contrato' => 'texto',
            'si' => 'Conversacion o entrevista entre dos o mas voces; cada turno va en una linea nueva con el '
                . 'nombre del hablante y dos puntos. Sirve para distinguir voces, posturas e intenciones.',
            'no' => 'No lo uses para exposiciones largas de un solo hablante ni para textos sin interlocutores.',
            'datos' => '',
            'limites' => ['min_palabras' => 60, 'max_palabras' => 700],
        ];
        $d['fragmento_normativo'] = [
            'familia' => self::FAMILIA_TEXTO,
            'contrato' => 'texto',
            'si' => 'Fragmento de una norma, reglamento, manual o principio constitucional, redactado en lenguaje '
                . 'normativo; sirve para aplicar reglas a casos, interpretar derechos y deberes.',
            'no' => 'No inventes numeros de leyes o articulos reales: usa un reglamento ficticio o parafrasea '
                . 'principios generales de la Constitucion Politica de 1991 sin citar numeros dudosos.',
            'datos' => '',
            'limites' => ['min_palabras' => 50, 'max_palabras' => 700],
        ];

        // --- Tabla ----------------------------------------------------------
        $d['tabla'] = [
            'familia' => self::FAMILIA_TABLA,
            'contrato' => 'tabla',
            'si' => 'Datos organizados por categorias con varias variables que se leen, comparan u operan '
                . '(calculos sencillos sobre celdas, ordenamientos, proporciones).',
            'no' => 'No la uses para mostrar tendencias con muchos puntos en el tiempo (eso es una linea) ni para '
                . 'partes de un todo con pocas categorias (eso es una torta o dona).',
            'datos' => "Llena el objeto 'tabla': 'columnas' (2 a 6 encabezados cortos) y 'filas' (2 a 8 filas; cada "
                . "fila con EXACTAMENTE el mismo numero de celdas que columnas; celdas como texto, con la unidad "
                . "cuando aplique). 'contenido' es solo una frase breve que presenta la tabla (maximo 30 palabras). "
                . "Deja vacios los demas objetos.",
            'limites' => ['min_columnas' => 2, 'max_columnas' => 6, 'min_filas' => 2, 'max_filas' => 8],
        ];

        // --- Graficos (Chart.js) ---------------------------------------------
        $d['barras_verticales'] = [
            'familia' => self::FAMILIA_GRAFICO,
            'contrato' => 'grafico',
            'si' => 'Comparar magnitudes entre pocas categorias discretas (2 a 8) o entre grupos, con 1 a 3 series.',
            'no' => 'No lo uses para series largas en el tiempo (eso es una linea) ni para partes de un total.',
            'datos' => $chartdatos,
            'limites' => ['min_etiquetas' => 2, 'max_etiquetas' => 8, 'min_series' => 1, 'max_series' => 3],
        ];
        $d['barras_horizontales'] = [
            'familia' => self::FAMILIA_GRAFICO,
            'contrato' => 'grafico',
            'si' => 'Comparar categorias con etiquetas largas o armar un ordenamiento (ranking) de 2 a 8 elementos.',
            'no' => 'No lo uses para evolucion en el tiempo ni para distribuciones de una variable continua.',
            'datos' => $chartdatos,
            'limites' => ['min_etiquetas' => 2, 'max_etiquetas' => 8, 'min_series' => 1, 'max_series' => 3],
        ];
        $d['barras_apiladas'] = [
            'familia' => self::FAMILIA_GRAFICO,
            'contrato' => 'grafico',
            'si' => 'Mostrar de que partes se compone cada categoria (2 a 4 subcategorias) y comparar los totales.',
            'no' => 'No lo uses si solo hay una serie ni cuando las series no se pueden sumar entre si.',
            'datos' => $chartdatos . " Cada serie es una subcategoria que se apila (usa entre 2 y 4 series).",
            'limites' => ['min_etiquetas' => 2, 'max_etiquetas' => 8, 'min_series' => 2, 'max_series' => 4],
        ];
        $d['histograma'] = [
            'familia' => self::FAMILIA_GRAFICO,
            'contrato' => 'grafico',
            'si' => 'Distribucion de frecuencias de una variable continua agrupada en intervalos consecutivos '
                . '(edades, tiempos, notas, medidas).',
            'no' => 'No lo uses para categorias sin orden ni para comparar grupos distintos.',
            'datos' => "Llena el objeto 'grafico' con UNA sola serie: 'etiquetas' son los intervalos en orden "
                . "creciente (4 a 10, ej. '0-10', '10-20'), 'datos' la frecuencia de cada intervalo; 'eje_x' es la "
                . "variable medida y 'eje_y' la frecuencia. 'contenido' es solo una frase breve (maximo 30 "
                . "palabras). Deja vacios los demas objetos.",
            'limites' => ['min_etiquetas' => 4, 'max_etiquetas' => 10, 'min_series' => 1, 'max_series' => 1],
        ];
        $d['lineas'] = [
            'familia' => self::FAMILIA_GRAFICO,
            'contrato' => 'grafico',
            'si' => 'Evolucion en el tiempo o variable ordenada continua (4 a 12 puntos): tendencias, aumentos, '
                . 'disminuciones y comparacion de 1 a 3 series.',
            'no' => 'No lo uses para categorias sin orden natural ni para pocos datos aislados.',
            'datos' => $chartdatos,
            'limites' => ['min_etiquetas' => 4, 'max_etiquetas' => 12, 'min_series' => 1, 'max_series' => 3],
        ];
        $d['area'] = [
            'familia' => self::FAMILIA_GRAFICO,
            'contrato' => 'grafico',
            'si' => 'Evolucion en el tiempo cuando importa el volumen o el acumulado (4 a 12 puntos, 1 a 3 series).',
            'no' => 'No lo uses para categorias sin orden ni cuando las series se tapan entre si de forma confusa.',
            'datos' => $chartdatos,
            'limites' => ['min_etiquetas' => 4, 'max_etiquetas' => 12, 'min_series' => 1, 'max_series' => 3],
        ];
        $d['torta'] = [
            'familia' => self::FAMILIA_GRAFICO,
            'contrato' => 'grafico',
            'si' => 'Partes de un todo (proporciones o porcentajes) con 2 a 6 categorias.',
            'no' => 'No lo uses con mas de 6 categorias, con valores que no forman un total ni para comparar '
                . 'magnitudes entre grupos.',
            'datos' => $piedatos,
            'limites' => ['min_etiquetas' => 2, 'max_etiquetas' => 6, 'min_series' => 1, 'max_series' => 1,
                'no_negativos' => true],
        ];
        $d['dona'] = [
            'familia' => self::FAMILIA_GRAFICO,
            'contrato' => 'grafico',
            'si' => 'Partes de un todo (proporciones o porcentajes) con 2 a 6 categorias, cuando el total se '
                . 'quiere destacar en el centro.',
            'no' => 'No lo uses con mas de 6 categorias ni con valores que no forman un total.',
            'datos' => $piedatos,
            'limites' => ['min_etiquetas' => 2, 'max_etiquetas' => 6, 'min_series' => 1, 'max_series' => 1,
                'no_negativos' => true],
        ];
        $d['area_polar'] = [
            'familia' => self::FAMILIA_GRAFICO,
            'contrato' => 'grafico',
            'si' => 'Comparar de forma visual la magnitud de 3 a 8 categorias donde importa el radio de cada sector.',
            'no' => 'No lo uses si hace falta leer valores exactos ni con valores negativos.',
            'datos' => "Llena el objeto 'grafico' con UNA sola serie: 'etiquetas' (3 a 8 categorias) y 'datos' "
                . "(numeros positivos), 'unidad' si aplica. 'contenido' es solo una frase breve (maximo 30 "
                . "palabras). Deja vacios los demas objetos.",
            'limites' => ['min_etiquetas' => 3, 'max_etiquetas' => 8, 'min_series' => 1, 'max_series' => 1,
                'no_negativos' => true],
        ];
        $d['radar'] = [
            'familia' => self::FAMILIA_GRAFICO,
            'contrato' => 'grafico',
            'si' => 'Perfil de uno o varios elementos en 4 a 8 dimensiones comparables, todas en la misma escala.',
            'no' => 'No lo uses con pocas dimensiones ni cuando las dimensiones tienen escalas o unidades distintas.',
            'datos' => $chartdatos . " Las etiquetas son las dimensiones (4 a 8) y todas comparten la misma escala.",
            'limites' => ['min_etiquetas' => 4, 'max_etiquetas' => 8, 'min_series' => 1, 'max_series' => 3],
        ];
        $d['dispersion'] = [
            'familia' => self::FAMILIA_GRAFICO,
            'contrato' => 'puntos',
            'si' => 'Relacion entre dos variables numericas (tendencia, correlacion, valores atipicos) con 6 a 20 '
                . 'puntos.',
            'no' => 'No lo uses con categorias no numericas ni con muy pocos puntos.',
            'datos' => "Llena el objeto 'puntos': 'series' (1 a 2; cada una con 'nombre' y 'puntos', una lista de "
                . "objetos con 'x' e 'y' numericos), 'eje_x' y 'eje_y' (que mide cada eje, con su unidad). "
                . "'contenido' es solo una frase breve (maximo 30 palabras). Deja vacios los demas objetos.",
            'limites' => ['min_series' => 1, 'max_series' => 2, 'min_puntos' => 6, 'max_puntos' => 20],
        ];
        $d['burbujas'] = [
            'familia' => self::FAMILIA_GRAFICO,
            'contrato' => 'puntos',
            'si' => 'Relacion entre tres variables numericas: posicion (x, y) y tamano de la burbuja (r), con 4 a 12 '
                . 'burbujas.',
            'no' => 'No lo uses si solo hay dos variables ni con tamanos casi iguales.',
            'datos' => "Llena el objeto 'puntos': 'series' (1 a 2; cada una con 'nombre' y 'puntos', una lista de "
                . "objetos con 'x', 'y' y 'r' numericos, donde 'r' es el tamano relativo entre 1 y 20), 'eje_x' y "
                . "'eje_y'. Aclara en 'contenido' que representa el tamano (maximo 30 palabras). Deja vacios los "
                . "demas objetos.",
            'limites' => ['min_series' => 1, 'max_series' => 2, 'min_puntos' => 4, 'max_puntos' => 12,
                'requiere_r' => true],
        ];
        $d['combinado_barras_lineas'] = [
            'familia' => self::FAMILIA_GRAFICO,
            'contrato' => 'grafico',
            'si' => 'Una magnitud por categoria (barras) junto con una referencia en LA MISMA UNIDAD dibujada como '
                . 'linea (un promedio, una meta, un tope o una media movil).',
            'no' => 'No mezcles magnitudes de unidades distintas (por ejemplo cantidades y porcentajes): el grafico '
                . 'tiene un solo eje vertical y una de las series quedaria aplastada.',
            'datos' => $chartdatos . " Cada serie lleva 'tipo': 'barras' para la magnitud y 'linea' para la "
                . "referencia (al menos una de cada tipo, 2 o 3 series en total). Todas las series comparten la "
                . "misma unidad y el mismo eje.",
            'limites' => ['min_etiquetas' => 3, 'max_etiquetas' => 8, 'min_series' => 2, 'max_series' => 3,
                'requiere_tipo' => true],
        ];

        // --- Otros materiales -------------------------------------------------
        $d['linea_de_tiempo'] = [
            'familia' => self::FAMILIA_OTROS,
            'contrato' => 'eventos',
            'si' => 'Secuencia de hechos con fechas (un proceso historico, un cronograma, las etapas de un '
                . 'proyecto) de 4 a 8 eventos en orden.',
            'no' => 'No lo uses para hechos sin orden temporal ni para datos numericos.',
            'datos' => "Llena 'eventos': lista de 4 a 8 objetos con 'fecha' (texto corto: un ano, una fecha, una "
                . "etapa) y 'descripcion' (una frase), en orden cronologico. 'contenido' es solo una frase breve "
                . "(maximo 30 palabras). Deja vacios los demas objetos.",
            'limites' => ['min_eventos' => 4, 'max_eventos' => 8],
        ];
        $d['fragmento_codigo'] = [
            'familia' => self::FAMILIA_OTROS,
            'contrato' => 'codigo',
            'si' => 'Fragmento corto de codigo (5 a 25 lineas) para analizar, depurar o predecir su resultado, en un '
                . 'lenguaje comun (Python, JavaScript, SQL, Java, PHP, C#).',
            'no' => 'No uses codigo de mas de 40 lineas, con librerias poco conocidas o que dependa de servicios '
                . 'externos.',
            'datos' => "Llena el objeto 'codigo': 'lenguaje' (nombre del lenguaje) y 'codigo' (el fragmento, con "
                . "saltos de linea y sangria reales). 'contenido' es una frase breve que presenta el fragmento "
                . "(maximo 30 palabras). Deja vacios los demas objetos.",
            'limites' => ['min_lineas' => 3, 'max_lineas' => 40],
        ];
        $d['diagrama_venn'] = [
            'familia' => self::FAMILIA_OTROS,
            'contrato' => 'venn',
            'si' => 'Clasificacion o interseccion de 2 o 3 conjuntos con la cantidad de elementos de cada region.',
            'no' => 'No lo uses con mas de 3 conjuntos ni sin cantidades o elementos por region.',
            'datos' => "Llena el objeto 'venn': 'conjuntos' (2 o 3 nombres cortos) y 'regiones': una lista donde cada "
                . "region indica en 'conjuntos' los nombres de TODOS los conjuntos a los que pertenece exactamente "
                . "esa region (region exclusiva: por ejemplo, solo A; A y B pero no C; A, B y C) y en 'valor' su "
                . "cantidad o elemento. Incluye todas las regiones necesarias para las preguntas. 'contenido' es "
                . "una frase breve (maximo 30 palabras). Deja vacios los demas objetos.",
            'limites' => ['min_conjuntos' => 2, 'max_conjuntos' => 3, 'min_regiones' => 2],
        ];

        // --- Capacidades ------------------------------------------------------
        $d['formulas'] = [
            'familia' => self::FAMILIA_CAPACIDAD,
            'contrato' => null,
            'si' => 'Permite escribir expresiones matematicas (fracciones, potencias, raices, sumatorias, '
                . 'desigualdades) en LaTeX dentro de los textos, enunciados, opciones y retroalimentacion.',
            'no' => 'No la habilites si la competencia no usa notacion matematica: el LaTeX innecesario ensucia los '
                . 'enunciados.',
            'datos' => '',
            'limites' => [],
        ];

        self::$defs = $d;
        return $d;
    }
}
