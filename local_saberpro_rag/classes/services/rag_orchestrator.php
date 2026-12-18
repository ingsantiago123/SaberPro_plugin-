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

namespace local_saberpro_rag\services;

defined('MOODLE_INTERNAL') || die();

use local_saberpro_rag\api\gemini_client;
use local_saberpro_rag\api\supabase_client;
use local_saberpro_rag\local\bank_assembler;
use local_saberpro_rag\local\exam_blueprint;
use local_saberpro_rag\local\item_auditor;
use local_saberpro_rag\local\niveles;
use local_saberpro_rag\local\overview;
use local_saberpro_rag\local\prompt_builder;
use local_saberpro_rag\local\recurso_validator;
use local_saberpro_rag\local\recursos;

/**
 * Punto de entrada publico del motor RAG - es la UNICA clase que
 * mod_saberpro debe llamar (nunca SQL directo sobre las tablas de este
 * plugin).
 *
 * El examen se construye por bloques en dos tiempos:
 *  1. design_attempt(): fase de DISENO. Devuelve la estructura completa del
 *     examen (que bloques hay, de que tamano, con que recurso, sobre que
 *     tema y evidencia) sin generar ninguna pregunta. El esqueleto lo arma el
 *     servidor con la configuracion del agente (exam_blueprint) y la IA solo
 *     lo llena de temas; si la IA falla, el esqueleto sigue valido.
 *  2. generate_blocks(): genera un paquete de bloques ya disenados en una
 *     sola llamada, sin partir nunca un bloque, y devuelve estimulo +
 *     preguntas ya validados (recurso_validator).
 *
 * Fase de calidad: cada pregunta se ancla a una evidencia real del marco MBE
 * (local_saberpro_rag_marco_evidencia) y cada distractor se tipifica con la
 * taxonomia cerrada. La personalizacion ("prioriza lo que el estudiante
 * domina menos") no vive aqui - el perfil de habilidades
 * (saberpro_skill_profile) es de mod_saberpro, y por la regla de no-SQL-
 * cruzado este plugin no puede leerlo directo. En su lugar, mod_saberpro
 * calcula sus propias evidencias debiles y las pasa como
 * $preferredevidenciaids.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rag_orchestrator {

    /**
     * @var int Cuantos fragmentos se piden a Supabase por bloque. Se piden de mas a proposito: parte se descarta aqui
     * (material de otro nivel, portadas y avisos legales de los cuadernillos) y hay que quedarse con unos pocos buenos.
     */
    const RAG_MATCH_COUNT = 12;

    /** @var int Ejemplares de preguntas reales (materialkind = preguntas) que van a la seccion de un bloque. */
    const RAG_MAX_EJEMPLARES = 2;

    /** @var int Fragmentos de marco o guia (base conceptual) que van a la seccion de un bloque. */
    const RAG_MAX_MARCO = 2;

    /** @var int Palabras maximas de un ejemplar en el prompt. */
    const RAG_PALABRAS_EJEMPLAR = 450;

    /** @var int Palabras maximas de un fragmento de marco en el prompt. */
    const RAG_PALABRAS_MARCO = 250;

    /** @var int Veces que se pide un bloque a la IA antes de rendirse (el primer intento + un reintento). */
    const MAX_INTENTOS_BLOQUE = 2;

    // ------------------------------------------------------------------
    // Fase de diseno
    // ------------------------------------------------------------------

    /**
     * Disena un examen de $total preguntas: esqueleto de bloques + tema y
     * evidencia de cada uno. No genera preguntas ni estimulos.
     *
     * La IA participa solo en el llenado (tema, descripcion del estimulo,
     * evidencia por pregunta) y su respuesta se valida completa. Cualquier
     * falla de esa llamada (cuota, red, JSON raro) se ignora a proposito: el
     * esqueleto ya es valido y el plan de respaldo reparte las evidencias en
     * ronda con las debiles primero - el diseno nunca frena el intento.
     *
     * @param string $competencytag
     * @param int $total Preguntas a disenar.
     * @param int[] $preferredevidenciaids Evidencias debiles del estudiante (de la mas debil a la mas fuerte),
     *              calculadas por el llamador.
     * @param bool $onlyindividual Fuerza bloques individuales (bloques de relleno tras un deficit).
     * @param bool $usemodel False = sin llamar a la IA (relleno, pruebas): temas vacios y evidencias en ronda.
     * @param int|null $seed Semilla del esqueleto, para reproducirlo en pruebas.
     * @param string $nivel Nivel del examen (niveles::TYT | niveles::PRO): filtra los recursos, fija la mezcla de
     *              dificultad y el registro del diseno.
     * @param string $preset Exigencia de la actividad (niveles::PRESET_*): mueve la mezcla de dificultad del nivel.
     * @return array Lista de bloques ['orden', 'tipo' => grupo|individual, 'recurso', 'cantidad', 'dificultades' =>
     *               int[] (banda 1 a 3 de cada pregunta), 'plan' => ['tema', 'descripcion_estimulo', 'preguntas' =>
     *               [['evidencia_id', 'intencion', 'dificultad', 'bloom']]]].
     * @throws \moodle_exception Si no hay agente activo, recursos habilitados (para el nivel), evidencias o distractores.
     */
    public static function design_attempt(string $competencytag, int $total, array $preferredevidenciaids = [],
            bool $onlyindividual = false, bool $usemodel = true, ?int $seed = null,
            string $nivel = niveles::PRO, string $preset = niveles::PRESET_ESTANDAR): array {
        $nivel = niveles::normalize($nivel);
        $agent = self::get_active_agent($competencytag);
        $recursos = self::get_agent_recursos((int) $agent->id, $nivel);
        $perfil = self::get_perfil((int) $agent->id, $nivel);

        $evidencias = self::get_evidencias_for_competency($competencytag);
        if (empty($evidencias)) {
            throw new \moodle_exception('noevidenciasforcompetency', 'local_saberpro_rag', '', $competencytag);
        }
        if (empty(self::get_active_distractor_tipos($competencytag))) {
            throw new \moodle_exception('nodistractorsforcompetency', 'local_saberpro_rag', '', $competencytag);
        }

        $evidenciaids = array_map(static fn(\stdClass $e): int => (int) $e->id, $evidencias);
        $preferred = array_values(array_intersect(array_map('intval', $preferredevidenciaids), $evidenciaids));
        $pesos = exam_blueprint::pesos_evidencias($evidencias);

        $mix = niveles::mix(
            $nivel,
            $perfil ? [(int) $perfil['mix1'], (int) $perfil['mix2'], (int) $perfil['mix3']] : null,
            $preset
        );
        $esqueleto = exam_blueprint::esqueleto($agent, $recursos, $total, $seed, $onlyindividual, $mix);

        $design = null;
        if ($usemodel && !empty($esqueleto)) {
            try {
                $candidatas = array_map(static function (\stdClass $e) use ($preferred, $nivel): array {
                    return [
                        'id' => (int) $e->id,
                        'texto' => $e->evidencia,
                        'prioritaria' => in_array((int) $e->id, $preferred, true),
                        'afirmacion' => $e->afirmacion,
                        'peso' => (int) $e->peso,
                        'enfoque' => trim((string) ($nivel === niveles::TYT ? $e->enfoquetyt : $e->enfoquepro)),
                    ];
                }, $evidencias);

                $prompt = prompt_builder::diseno(
                    $agent->systemprompt,
                    overview::label($competencytag),
                    $esqueleto,
                    $candidatas,
                    isset($recursos[recursos::FORMULAS]),
                    $nivel,
                    $perfil
                );
                $design = (new gemini_client())->design_blocks($prompt, count($esqueleto));
            } catch (\Throwable $e) {
                // El diseno nunca frena el intento (ver docblock del metodo).
                debugging('saberpro_rag: el diseno con IA fallo, se usa el plan de respaldo: ' . $e->getMessage(),
                    DEBUG_DEVELOPER);
                $design = null;
            }
        }

        $plans = exam_blueprint::merge_design($esqueleto, $evidenciaids, $preferred, $design, $pesos);
        foreach ($esqueleto as $i => $bloque) {
            // La dificultad y el nivel cognitivo los decide el servidor (el esqueleto), nunca la IA.
            foreach ($plans[$i]['preguntas'] as $k => $pregunta) {
                $banda = (int) ($bloque['dificultades'][$k] ?? 0);
                if ($banda > 0) {
                    $plans[$i]['preguntas'][$k]['dificultad'] = $banda;
                    $plans[$i]['preguntas'][$k]['bloom'] = niveles::bloom($nivel, $banda);
                }
            }
            $esqueleto[$i]['plan'] = $plans[$i];
        }

        return $esqueleto;
    }

    // ------------------------------------------------------------------
    // Generacion por bloques
    // ------------------------------------------------------------------

    /**
     * Genera un paquete de bloques ya disenados en UNA llamada a la IA y los
     * devuelve validados y auditados. Nunca parte un bloque: o cada bloque sale
     * completo o el bloque se pide de nuevo (una vez); si sigue invalido, se
     * lanza una excepcion y quien llama no guarda nada del paquete.
     *
     * Tres filtros en orden, todos con la misma salida (pedir el bloque otra vez
     * con una correccion en el prompt):
     *  1. recurso_validator: el bloque esta bien formado (datos del estimulo,
     *     cuatro opciones, clave valida, largo del texto segun el nivel).
     *  2. item_auditor (sin IA): opciones de evasion, distractores sin tipo o con
     *     los tres iguales, y la pista de longitud cuando afecta a media
     *     paquete.
     *  3. Verificacion de claves con IA (ajuste verifyclaves: off | pro | all):
     *     una segunda llamada resuelve las preguntas sin ver la clave; si no
     *     coincide o ve mas de una opcion defendible, la clave es dudosa.
     * En el ULTIMO intento las preguntas que siguen fallando 2 y 3 no frenan el
     * paquete: se descartan (puede quedar un bloque con menos preguntas o con
     * ninguna) y mod_saberpro cubre el faltante con bloques de relleno. Solo un
     * bloque mal formado (1) sigue lanzando la excepcion.
     *
     * @param string $competencytag
     * @param array $bloques Lista de ['recurso', 'tipo', 'cantidad', 'plan' => [tema, descripcion_estimulo, preguntas[]]].
     *              Un paquete de a lo sumo 5 preguntas en total (lo garantiza mod_saberpro).
     * @param array $exclusiones ['enunciados' => string[], 'temas' => string[]] ya generados en el intento,
     *              para que el modelo no los repita.
     * @param string $nivel Nivel del examen (niveles::TYT | niveles::PRO).
     * @param array $opciones 'verificacion_obligatoria' => bool: la clave de TODAS las preguntas se verifica con IA
     *              (sin importar el ajuste verifyclaves) y si la verificacion misma falla el paquete no se entrega.
     *              Lo usa la generacion del banco: una pregunta del banco la ven miles de estudiantes, asi que no se
     *              acepta ninguna sin verificar. Sin la opcion, todo igual que antes.
     * @return array Un resultado por bloque, en el mismo orden: ['estimulo' => array|null, 'preguntas' => [...]],
     *               donde estimulo es el objeto normalizado (recurso, titulo, contenido y el contrato del recurso)
     *               y cada pregunta trae enunciado, opciones, respuesta_correcta, retroalimentacion, tipo_errores,
     *               evidenciaid, dificultad (banda del plan) y, si el auditor tuvo avisos, qa. Puede haber menos
     *               preguntas que las planeadas e incluso ninguna en un bloque (descartadas por la auditoria).
     * @throws \moodle_exception Si no hay agente activo, o un bloque sigue mal formado tras el reintento, o Gemini
     *         falla (incluidas quota_exceeded_exception y service_unavailable_exception, que quien llama distingue).
     */
    public static function generate_blocks(string $competencytag, array $bloques, array $exclusiones = [],
            string $nivel = niveles::PRO, array $opciones = []): array {
        if (empty($bloques)) {
            return [];
        }
        $nivel = niveles::normalize($nivel);
        $obligatoria = !empty($opciones['verificacion_obligatoria']);

        $agent = self::get_active_agent($competencytag);
        $recursos = self::get_agent_recursos((int) $agent->id, $nivel);
        $perfil = self::get_perfil((int) $agent->id, $nivel);

        $evidencias = self::get_evidencias_for_competency($competencytag);
        if (empty($evidencias)) {
            throw new \moodle_exception('noevidenciasforcompetency', 'local_saberpro_rag', '', $competencytag);
        }
        $distractortipos = self::get_active_distractor_tipos($competencytag);
        if (empty($distractortipos)) {
            throw new \moodle_exception('nodistractorsforcompetency', 'local_saberpro_rag', '', $competencytag);
        }

        $evidenciaids = array_map(static fn(\stdClass $e): int => (int) $e->id, $evidencias);
        $evidenciainfo = [];
        foreach ($evidencias as $e) {
            $evidenciainfo[(int) $e->id] = [
                'texto' => $e->evidencia,
                'afirmacion' => $e->afirmacion,
                'enfoque' => trim((string) ($nivel === niveles::TYT ? $e->enfoquetyt : $e->enfoquepro)),
            ];
        }
        $distractorcodigos = array_map(static fn(array $d): string => $d['codigo'], $distractortipos);
        $formulas = isset($recursos[recursos::FORMULAS]);
        $verificar = $obligatoria || self::debe_verificar($nivel);

        $gemini = new gemini_client();

        // Contexto RAG por bloque: la consulta es el tema, la descripcion del estimulo y las evidencias del bloque.
        // Un solo fallo de red desactiva el RAG para el resto del paquete (ver build_context_block()).
        $ragdisponible = true;
        $contextos = [];
        foreach ($bloques as $i => $bloque) {
            $plan = $bloque['plan'] ?? [];
            $textos = [];
            foreach ($plan['preguntas'] ?? [] as $pregunta) {
                $texto = $evidenciainfo[(int) ($pregunta['evidencia_id'] ?? 0)]['texto'] ?? '';
                if ($texto !== '') {
                    $textos[$texto] = true;
                }
            }
            $contextos[$i] = self::build_context_block(
                $gemini,
                $competencytag,
                trim(($plan['tema'] ?? '') . ' ' . ($plan['descripcion_estimulo'] ?? '') . ' '
                    . implode('. ', array_keys($textos))),
                $ragdisponible,
                $nivel
            );
        }

        $pendientes = array_keys($bloques);
        $resultados = [];
        $errorespor = [];

        for ($intento = 1; $intento <= self::MAX_INTENTOS_BLOQUE && !empty($pendientes); $intento++) {
            $ultimo = $intento === self::MAX_INTENTOS_BLOQUE;

            // Dentro de la llamada los bloques se numeran 1..k (indice), aunque sean los pendientes de un reintento.
            $enllamada = [];
            $correcciones = [];
            foreach ($pendientes as $pos => $i) {
                $enllamada[] = [
                    'indice' => $pos + 1,
                    'recurso' => $bloques[$i]['recurso'],
                    'tipo' => $bloques[$i]['tipo'],
                    'cantidad' => (int) $bloques[$i]['cantidad'],
                    'plan' => $bloques[$i]['plan'] ?? [],
                    'contexto' => $contextos[$i],
                ];
                if (!empty($errorespor[$i])) {
                    $correcciones[] = 'Bloque ' . ($pos + 1) . " ({$bloques[$i]['recurso']}): "
                        . implode('; ', $errorespor[$i]);
                }
            }

            $prompt = prompt_builder::generacion(
                $agent->systemprompt,
                $agent->userprompttemplate,
                $enllamada,
                $evidenciainfo,
                $distractortipos,
                $formulas,
                $exclusiones,
                $correcciones,
                $nivel,
                $perfil
            );
            $devueltos = $gemini->generate_blocks_batch(
                $prompt,
                array_column($enllamada, 'recurso'),
                $distractorcodigos
            );

            $porindice = [];
            foreach ($devueltos as $devuelto) {
                if (is_array($devuelto) && isset($devuelto['indice'])) {
                    $porindice[(int) $devuelto['indice']] = $devuelto;
                }
            }

            $siguen = [];
            $errorespor = [];
            $candidatos = [];
            foreach ($pendientes as $pos => $i) {
                // Si el modelo omitio o repitio el indice pero devolvio tantos bloques como se le pidieron, se
                // confia en el orden.
                $devuelto = $porindice[$pos + 1]
                    ?? (count($devueltos) === count($pendientes) ? ($devueltos[$pos] ?? null) : null);

                $cantidad = (int) $bloques[$i]['cantidad'];
                [$normalizado, $errores] = recurso_validator::validar_bloque(
                    $bloques[$i]['recurso'],
                    $devuelto,
                    $cantidad,
                    $formulas,
                    niveles::palabras($nivel, $perfil, $cantidad),
                    $ultimo
                );
                if ($normalizado === null) {
                    $siguen[] = $i;
                    $errorespor[$i] = $errores ?: ['el bloque no vino en la respuesta'];
                    continue;
                }

                $hayvisual = in_array(recursos::contrato($bloques[$i]['recurso']), ['tabla', 'grafico', 'puntos'], true);
                [$buenas, $errorespreguntas, $severas] = self::auditar_bloque($normalizado, $distractorcodigos, $hayvisual);
                if (!empty($errorespreguntas) && !$ultimo) {
                    $siguen[] = $i;
                    $errorespor[$i] = $errorespreguntas;
                    continue;
                }
                // En el ultimo intento las preguntas con errores duros se descartan y el resto del bloque sigue.
                if (!empty($errorespreguntas)) {
                    debugging('saberpro_rag: se descartaron preguntas de un bloque ' . $bloques[$i]['recurso']
                        . ' tras la auditoria: ' . implode(' | ', $errorespreguntas), DEBUG_DEVELOPER);
                }
                $candidatos[$i] = ['estimulo' => $normalizado['estimulo'], 'preguntas' => $buenas, 'severas' => $severas];
            }

            // La pista de longitud pesa por paquete: solo reintenta cuando afecta a la mitad de las preguntas, que
            // significa que el prompt fallo de forma general (un caso suelto se guarda con su aviso en payload.qa).
            if (!$ultimo && !empty($candidatos)) {
                $totalpreguntas = array_sum(array_map(static fn(array $c): int => count($c['preguntas']), $candidatos));
                $totalsevera = array_sum(array_column($candidatos, 'severas'));
                if ($totalpreguntas > 0 && $totalsevera * 2 >= $totalpreguntas) {
                    foreach ($candidatos as $i => $candidato) {
                        if ($candidato['severas'] > 0) {
                            $siguen[] = $i;
                            $errorespor[$i] = ['en ' . $candidato['severas'] . ' pregunta(s) la opcion correcta es '
                                . 'notablemente mas larga que las otras: iguala la longitud y el detalle de las cuatro '
                                . 'opciones'];
                            unset($candidatos[$i]);
                        }
                    }
                }
            }

            // Verificacion de claves con IA (una llamada para todo el paquete).
            if ($verificar && !empty($candidatos)) {
                $fallas = self::verificar_claves($gemini, $candidatos, $obligatoria);
                foreach ($fallas as $i => $porpregunta) {
                    if (!$ultimo) {
                        $mensajes = [];
                        foreach ($porpregunta as $k => $mensaje) {
                            $mensajes[] = 'pregunta ' . ($candidatos[$i]['preguntas'][$k]['_pos'] + 1) . ': ' . $mensaje;
                        }
                        $siguen[] = $i;
                        $errorespor[$i] = $mensajes;
                        unset($candidatos[$i]);
                    } else {
                        debugging('saberpro_rag: se descartaron ' . count($porpregunta) . ' pregunta(s) de un bloque '
                            . $bloques[$i]['recurso'] . ' por clave dudosa: ' . implode(' | ', $porpregunta),
                            DEBUG_DEVELOPER);
                        foreach (array_keys($porpregunta) as $k) {
                            unset($candidatos[$i]['preguntas'][$k]);
                        }
                        $candidatos[$i]['preguntas'] = array_values($candidatos[$i]['preguntas']);
                    }
                }
            }

            foreach ($candidatos as $i => $candidato) {
                $resultados[$i] = self::terminar_bloque(
                    ['estimulo' => $candidato['estimulo'], 'preguntas' => $candidato['preguntas']],
                    $bloques[$i],
                    $evidenciaids,
                    $distractorcodigos
                );
            }

            sort($siguen);
            $pendientes = $siguen;
        }

        if (!empty($pendientes)) {
            $detalle = [];
            foreach ($pendientes as $i) {
                $detalle[] = "{$bloques[$i]['recurso']}: " . implode('; ', $errorespor[$i] ?? []);
            }
            throw new \moodle_exception('geminiinvalidblocks', 'local_saberpro_rag', '', implode(' | ', $detalle));
        }

        ksort($resultados);
        return array_values($resultados);
    }

    /**
     * Si este examen pide verificar las claves con IA: ajuste verifyclaves (off | pro | all; inicial pro).
     *
     * @param string $nivel
     * @return bool
     */
    private static function debe_verificar(string $nivel): bool {
        $modo = (string) get_config('local_saberpro_rag', 'verifyclaves');
        if ($modo === '') {
            $modo = 'pro';
        }
        return $modo === 'all' || ($modo === 'pro' && $nivel === niveles::PRO);
    }

    /**
     * Pasa item_auditor por las preguntas de un bloque validado.
     *
     * @param array $normalizado ['estimulo' => ..., 'preguntas' => [... con '_pos']]
     * @param string[] $distractorcodigos
     * @param bool $hayvisual Si el bloque lleva tabla o grafico.
     * @return array [preguntas sin errores duros (con 'qa' si hubo avisos), string[] errores duros por pregunta,
     *               int cuantas tienen la pista de longitud severa]
     */
    private static function auditar_bloque(array $normalizado, array $distractorcodigos, bool $hayvisual): array {
        $buenas = [];
        $errores = [];
        $severas = 0;
        foreach ($normalizado['preguntas'] as $pregunta) {
            $auditoria = item_auditor::auditar_pregunta($pregunta, $distractorcodigos, $hayvisual);
            if (!empty($auditoria['hard'])) {
                $errores[] = 'pregunta ' . ((int) $pregunta['_pos'] + 1) . ': ' . implode('; ', $auditoria['hard']);
                continue;
            }
            $corregida = $auditoria['pregunta'];
            if (!empty($auditoria['soft'])) {
                $corregida['qa'] = $auditoria['soft'];
            }
            if (!empty($auditoria['severa'])) {
                $severas++;
            }
            $buenas[] = $corregida;
        }
        return [$buenas, $errores, $severas];
    }

    /**
     * Verifica las claves de los bloques candidatos con UNA llamada: la IA resuelve cada pregunta sin ver la clave.
     * Si la verificacion misma falla (cuota, red, JSON raro) se acepta el paquete sin verificar: es una red de
     * seguridad, no una condicion para entregar. Con $propagar (generacion del banco) el fallo se lanza y el paquete
     * no se entrega: nada entra al banco sin verificar.
     *
     * @param gemini_client $gemini
     * @param array $candidatos i => ['estimulo' => array|null, 'preguntas' => array]
     * @param bool $propagar Si un fallo de la verificacion debe lanzarse en vez de aceptar el paquete.
     * @return array i => [posicion de la pregunta en el bloque => motivo] solo de las dudosas
     */
    private static function verificar_claves(gemini_client $gemini, array $candidatos, bool $propagar = false): array {
        $items = [];
        $mapa = [];
        $n = 0;
        foreach ($candidatos as $i => $candidato) {
            $primero = null;
            $estimulo = prompt_builder::estimulo_texto($candidato['estimulo']);
            foreach ($candidato['preguntas'] as $k => $pregunta) {
                $n++;
                $mapa[$n] = [$i, $k];
                if ($primero === null) {
                    $primero = $n;
                    $material = $estimulo;
                } else {
                    $material = "(el mismo material de la PREGUNTA {$primero})";
                }
                $items[] = [
                    'id' => $n,
                    'estimulo' => $material,
                    'enunciado' => $pregunta['enunciado'],
                    'opciones' => $pregunta['opciones'],
                ];
            }
        }
        if (empty($items)) {
            return [];
        }

        try {
            $respuestas = $gemini->verify_keys(prompt_builder::verificacion($items));
        } catch (\Throwable $e) {
            if ($propagar) {
                throw $e;
            }
            debugging('saberpro_rag: la verificacion de claves fallo, se acepta el paquete sin verificar: '
                . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }

        $fallas = [];
        foreach ($respuestas as $respuesta) {
            if (!isset($mapa[$respuesta['id']])) {
                continue;
            }
            [$i, $k] = $mapa[$respuesta['id']];
            $clave = $candidatos[$i]['preguntas'][$k]['respuesta_correcta'];
            if ($respuesta['opcion'] !== $clave) {
                $fallas[$i][$k] = "un revisor resolvio la pregunta sin ver la clave y eligio la opcion "
                    . "{$respuesta['opcion']} en lugar de {$clave}: comprueba que la opcion correcta sea la unica "
                    . "defendible y que el calculo o la lectura se pueda verificar con el material";
            } else if ($respuesta['ambigua']) {
                $fallas[$i][$k] = 'un revisor considera que mas de una opcion puede defenderse como correcta: '
                    . 'cambia el distractor ambiguo para que solo la clave se sostenga';
            }
        }
        return $fallas;
    }

    /**
     * Ultimo paso sobre un bloque ya validado: fija la evidencia de cada
     * pregunta a la que el diseno le asigno (la IA no la elige de nuevo),
     * copia la banda de dificultad del plan y sanea tipo_errores contra la
     * taxonomia real.
     *
     * @param array $normalizado ['estimulo' => array|null, 'preguntas' => array con '_pos']
     * @param array $bloque Bloque disenado (plan).
     * @param int[] $evidenciaids Evidencias reales de la competencia.
     * @param string[] $distractorcodigos
     * @return array
     */
    private static function terminar_bloque(array $normalizado, array $bloque, array $evidenciaids,
            array $distractorcodigos): array {
        $planeadas = array_values($bloque['plan']['preguntas'] ?? []);
        $porefecto = $evidenciaids[0];

        $preguntas = [];
        foreach ($normalizado['preguntas'] as $pregunta) {
            $pos = (int) $pregunta['_pos'];
            unset($pregunta['_pos']);

            // La evidencia la decidio el diseno; si por algun motivo no es valida, se respeta la que trajo la IA
            // solo si existe, y si no la primera de la competencia.
            $delplan = (int) ($planeadas[$pos]['evidencia_id'] ?? 0);
            $delmodelo = (int) ($pregunta['evidencia_id'] ?? 0);
            unset($pregunta['evidencia_id']);
            if (in_array($delplan, $evidenciaids, true)) {
                $pregunta['evidenciaid'] = $delplan;
            } else if (in_array($delmodelo, $evidenciaids, true)) {
                $pregunta['evidenciaid'] = $delmodelo;
            } else {
                $pregunta['evidenciaid'] = $porefecto;
            }

            // Dificultad objetivo que el diseno le asigno a esta pregunta (1 basica, 2 media, 3 alta).
            $banda = (int) ($planeadas[$pos]['dificultad'] ?? 0);
            if ($banda >= niveles::BANDA_BASICA && $banda <= niveles::BANDA_ALTA) {
                $pregunta['dificultad'] = $banda;
            }

            foreach ($pregunta['tipo_errores'] as $letra => $codigo) {
                if ($codigo !== gemini_client::NO_ERROR_SENTINEL && !in_array($codigo, $distractorcodigos, true)) {
                    $pregunta['tipo_errores'][$letra] = gemini_client::NO_ERROR_SENTINEL;
                }
            }

            // Las letras se barajan DESPUES de generar (gemini_client::shuffle_option_positions), asi que una
            // retroalimentacion que cita "la opcion B" apunta a otra opcion. El prompt ya lo prohibe; esto es la red
            // de seguridad: se reemplaza la cita por una referencia sin letra y queda el aviso 'letras' en qa.
            [$retro, $limpiada] = bank_service::limpiar_letras((string) ($pregunta['retroalimentacion'] ?? ''));
            if ($limpiada) {
                $pregunta['retroalimentacion'] = $retro;
                $pregunta['qa'] = array_values(array_unique(array_merge((array) ($pregunta['qa'] ?? []), ['letras'])));
            }
            $preguntas[] = $pregunta;
        }

        return ['estimulo' => $normalizado['estimulo'], 'preguntas' => $preguntas];
    }

    // ------------------------------------------------------------------
    // Consultas publicas para mod_saberpro
    // ------------------------------------------------------------------

    /**
     * Etiquetas y familia de recursos, para que mod_saberpro rotule y pinte
     * los bloques sin conocer el catalogo.
     *
     * @param string[] $codigos
     * @return array codigo => ['label' => string, 'familia' => string, 'familialabel' => string, 'estimulo' => bool]
     */
    public static function get_recurso_info(array $codigos): array {
        $info = [];
        foreach (array_unique($codigos) as $codigo) {
            if (!recursos::exists((string) $codigo)) {
                continue;
            }
            $familia = recursos::familia_of($codigo);
            $info[$codigo] = [
                'label' => recursos::label($codigo),
                'familia' => $familia,
                'familialabel' => recursos::familia_label($familia),
                'estimulo' => recursos::is_stimulus($codigo),
            ];
        }
        return $info;
    }

    /**
     * Niveles de examen que ofrece el motor, para el selector de mod_saberpro.
     *
     * @return array codigo => etiqueta (Saber TyT, Saber Pro)
     */
    public static function get_nivel_options(): array {
        $out = [];
        foreach (niveles::codes() as $nivel) {
            $out[$nivel] = niveles::label($nivel);
        }
        return $out;
    }

    /**
     * Exigencias (presets de la mezcla de dificultad) que ofrece el motor.
     *
     * @return array codigo => etiqueta (Inicial, Estandar, Exigente)
     */
    public static function get_exigencia_options(): array {
        $out = [];
        foreach (niveles::presets() as $preset) {
            $out[$preset] = niveles::preset_label($preset);
        }
        return $out;
    }

    /**
     * @param string $nivel
     * @return string Etiqueta legible del nivel (un valor desconocido cae en Saber Pro).
     */
    public static function nivel_label(string $nivel): string {
        return niveles::label($nivel);
    }

    /**
     * @param string $preset
     * @return string Etiqueta legible de la exigencia.
     */
    public static function exigencia_label(string $preset): string {
        return niveles::preset_label($preset);
    }

    /**
     * @param int $banda 1 a 3
     * @return string Basica | Media | Alta
     */
    public static function dificultad_label(int $banda): string {
        return niveles::banda_label($banda);
    }

    /**
     * Si el agente de la competencia tiene habilitadas las formulas (LaTeX). mod_saberpro lo consulta al mostrar un
     * intento: solo entonces se reparan y se marcan las formulas para MathJax. En las demas competencias una barra
     * invertida o un "$$" son texto normal (una ruta, una expresion regular, un precio) y MathJax no debe tocarlos.
     *
     * Mira el agente de la competencia aunque este pausado: los intentos ya generados se siguen mostrando.
     *
     * @param string $competencytag
     * @return bool
     */
    public static function competency_uses_formulas(string $competencytag): bool {
        global $DB;
        static $cache = [];

        if (!array_key_exists($competencytag, $cache)) {
            $sql = "SELECT 1
                      FROM {local_saberpro_rag_agent} a
                      JOIN {local_saberpro_rag_agent_recurso} r ON r.agentid = a.id
                     WHERE a.competencytag = :tag AND r.recurso = :formulas";
            $cache[$competencytag] = $DB->record_exists_sql($sql, ['tag' => $competencytag, 'formulas' => recursos::FORMULAS]);
        }
        return $cache[$competencytag];
    }

    /**
     * @param string $competencytag
     * @return bool True si hay un agente activo con al menos un recurso habilitado.
     */
    public static function has_active_agent(string $competencytag): bool {
        return in_array($competencytag, self::get_available_competencies(), true);
    }

    /**
     * Lista las competencias que pueden generar un examen: agente activo con
     * al menos un recurso que se asigne a bloques - es lo que mod_saberpro
     * ofrece como opciones en mod_form.php, sin consultar la tabla de agentes
     * directamente (regla de no-SQL-cruzado entre plugins).
     *
     * @return string[]
     */
    public static function get_available_competencies(): array {
        global $DB;

        $sql = "SELECT DISTINCT a.competencytag
                  FROM {local_saberpro_rag_agent} a
                 WHERE a.isactive = 1
                   AND EXISTS (SELECT 1
                                 FROM {local_saberpro_rag_agent_recurso} r
                                WHERE r.agentid = a.id AND r.recurso <> :formulas)
              ORDER BY a.competencytag";

        return array_values($DB->get_fieldset_sql($sql, ['formulas' => recursos::FORMULAS]));
    }

    /**
     * Traduce ids de evidencia a texto legible (evidencia, afirmacion,
     * competencytag). Usado por mod_saberpro para mostrar el perfil de
     * habilidades sin tocar las tablas del motor directamente (regla de
     * no-SQL-cruzado entre plugins).
     *
     * @param int[] $evidenciaids
     * @return array [id => ['evidencia'=>string, 'afirmacion'=>string, 'competencytag'=>string]]
     */
    public static function get_evidencias_labels(array $evidenciaids): array {
        global $DB;

        if (empty($evidenciaids)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($evidenciaids);
        $sql = "SELECT ev.id, ev.evidencia, ev.afirmacionid, af.afirmacion, af.competencytag
                  FROM {local_saberpro_rag_marco_evidencia} ev
                  JOIN {local_saberpro_rag_marco_afirmacion} af ON af.id = ev.afirmacionid
                 WHERE ev.id $insql";

        $labels = [];
        foreach ($DB->get_records_sql($sql, $params) as $row) {
            $labels[(int) $row->id] = [
                'evidencia' => $row->evidencia,
                'afirmacion' => $row->afirmacion,
                'afirmacionid' => (int) $row->afirmacionid,
                'competencytag' => $row->competencytag,
            ];
        }

        return $labels;
    }

    /**
     * Marco de una competencia (afirmaciones con sus evidencias, en el orden del marco), para el detalle por
     * competencia y los reportes de mod_saberpro.
     *
     * @param string $competencytag
     * @return array afirmacionid => ['id', 'afirmacion', 'descripcion', 'peso', 'evidencias' => [id => ['id',
     *               'evidencia', 'descripcion']]]
     */
    public static function get_competency_marco(string $competencytag): array {
        global $DB;

        $out = [];
        $afirmaciones = $DB->get_records('local_saberpro_rag_marco_afirmacion', ['competencytag' => $competencytag],
            'orden, id', 'id, afirmacion, descripcion, peso');
        foreach ($afirmaciones as $a) {
            $out[(int) $a->id] = [
                'id' => (int) $a->id,
                'afirmacion' => (string) $a->afirmacion,
                'descripcion' => (string) $a->descripcion,
                'peso' => (int) $a->peso,
                'evidencias' => [],
            ];
        }
        if (!empty($out)) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($out));
            foreach ($DB->get_records_select('local_saberpro_rag_marco_evidencia', "afirmacionid $insql", $params, 'id',
                    'id, afirmacionid, evidencia, descripcion') as $e) {
                $out[(int) $e->afirmacionid]['evidencias'][(int) $e->id] = [
                    'id' => (int) $e->id,
                    'evidencia' => (string) $e->evidencia,
                    'descripcion' => (string) $e->descripcion,
                ];
            }
        }
        return $out;
    }

    /**
     * Nombre y descripcion de tipos de distractor (para explicarle al estudiante que tipo de error comete).
     *
     * @param string[] $codigos
     * @return array codigo => ['nombre' => string, 'descripcion' => string]
     */
    public static function get_distractor_tipo_info(array $codigos): array {
        global $DB;

        $codigos = array_values(array_unique(array_filter($codigos)));
        if (empty($codigos)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($codigos);
        $out = [];
        foreach ($DB->get_records_select('local_saberpro_rag_distractor_tipo', "codigo $insql", $params) as $r) {
            $out[$r->codigo] = ['nombre' => (string) $r->nombre, 'descripcion' => (string) $r->descripcion];
        }
        return $out;
    }

    /**
     * @param string $competencytag
     * @return string Nombre legible de la competencia ("Lectura critica").
     */
    public static function competency_label(string $competencytag): string {
        return overview::label($competencytag);
    }

    // ------------------------------------------------------------------
    // Banco de preguntas (plan v3)
    // ------------------------------------------------------------------

    /**
     * Inserta bloques en el banco sin validarlos (solo se descartan copias exactas y se limpian citas a letras de
     * opciones). Ver services\bank_service::add_blocks() para el formato.
     *
     * @param array $bloques
     * @param string $origen bank_service::ORIGEN_*
     * @return array Un resultado por bloque: ['blockid', 'itemids', 'duplicate'] o null.
     */
    public static function bank_add_blocks(array $bloques, string $origen): array {
        return bank_service::add_blocks($bloques, $origen);
    }

    /**
     * Contenido completo de bloques del banco (incluidos los retirados).
     *
     * @param int[] $ids
     * @return array Ver bank_service::blocks().
     */
    public static function bank_blocks(array $ids): array {
        return bank_service::blocks($ids);
    }

    /**
     * Preguntas del banco por id.
     *
     * @param int[] $ids
     * @return array Ver bank_service::items().
     */
    public static function bank_items(array $ids): array {
        return bank_service::items($ids);
    }

    /**
     * Preguntas aprobadas por competencia y nivel (para avisar en la configuracion si el banco alcanza).
     *
     * @return array tag => nivel => ['general' => int, 'final' => int]
     */
    public static function bank_capacity(): array {
        $out = [];
        foreach (bank_service::counts() as $tag => $niveles) {
            foreach ($niveles as $nivel => $c) {
                $out[$tag][$nivel] = [
                    'general' => (int) $c[bank_service::STATUS_APROBADO][bank_service::POOL_GENERAL],
                    'final' => (int) $c[bank_service::STATUS_APROBADO][bank_service::POOL_FINAL],
                ];
            }
        }
        return $out;
    }

    /**
     * Arma un examen (o una seccion de un examen) con bloques del banco, sin IA.
     *
     * @param string $competencytag
     * @param string $nivel niveles::TYT | niveles::PRO
     * @param int $total Preguntas pedidas.
     * @param array $opts [
     *     'mode' => bank_assembler::MODE_* (examen | final | practica),
     *     'preset' => exigencia (niveles::PRESET_*),
     *     'vistos' => [bankitemid => ['times' => int, 'last' => int, 'failed' => bool]] lo que el estudiante ya vio,
     *     'debiles' => [evidenciaid => factor] multiplicador de la cuota de cada evidencia (practica),
     *     'allowseen' => bool, 'seed' => int,
     * ]
     * @return array ['blocks' => [['id' => bankblockid, 'itemids' => int[]]], 'questions' => int, 'short' => bool]
     */
    public static function assemble_from_bank(string $competencytag, string $nivel, int $total, array $opts = []): array {
        global $DB;

        $nivel = niveles::normalize($nivel);
        $index = bank_service::index($competencytag, $nivel);
        if ($total <= 0 || empty($index)) {
            return ['blocks' => [], 'questions' => 0, 'short' => $total > 0];
        }

        // Lo visto se lleva de preguntas a bloques (un bloque cuenta como visto si se vio alguna de sus preguntas).
        $seen = [];
        $vistos = $opts['vistos'] ?? [];
        if (!empty($vistos)) {
            foreach ($index as $block) {
                foreach ($block['items'] as $item) {
                    if (!isset($vistos[$item['id']])) {
                        continue;
                    }
                    $v = $vistos[$item['id']];
                    $prev = $seen[$block['id']] ?? ['times' => 0, 'last' => 0, 'failed' => false];
                    $seen[$block['id']] = [
                        'times' => max($prev['times'], (int) ($v['times'] ?? 1)),
                        'last' => max($prev['last'], (int) ($v['last'] ?? 0)),
                        'failed' => $prev['failed'] || !empty($v['failed']),
                    ];
                }
            }
        }

        // Cuota de cada evidencia: peso de su afirmacion, multiplicado por lo que pida el llamador (debiles).
        $pesos = exam_blueprint::pesos_evidencias(self::get_evidencias_for_competency($competencytag));
        foreach ($opts['debiles'] ?? [] as $eid => $factor) {
            if (isset($pesos[(int) $eid])) {
                $pesos[(int) $eid] *= max(0.1, (float) $factor);
            }
        }

        // Mezcla de dificultad del perfil del agente (aunque este pausado) o la del nivel.
        $perfil = null;
        $agent = $DB->get_record('local_saberpro_rag_agent', ['competencytag' => $competencytag], 'id', IGNORE_MULTIPLE);
        if ($agent) {
            $perfil = self::get_perfil((int) $agent->id, $nivel);
        }
        $mix = niveles::mix(
            $nivel,
            $perfil ? [(int) $perfil['mix1'], (int) $perfil['mix2'], (int) $perfil['mix3']] : null,
            (string) ($opts['preset'] ?? niveles::PRESET_ESTANDAR)
        );

        return bank_assembler::select($index, $total, [
            'mode' => $opts['mode'] ?? bank_assembler::MODE_PRACTICA,
            'pesos' => $pesos,
            'mix' => $mix,
            'seen' => $seen,
            'allowseen' => !empty($opts['allowseen']),
            'seed' => (int) ($opts['seed'] ?? random_int(1, 1 << 30)),
            'now' => time(),
        ]);
    }

    /**
     * Traduce codigos de tipo de distractor a su nombre legible. Mismo
     * proposito que get_evidencias_labels() pero para la taxonomia de
     * distractores.
     *
     * @param string[] $codigos
     * @return array [codigo => nombre]
     */
    public static function get_distractor_tipo_labels(array $codigos): array {
        global $DB;

        $codigos = array_values(array_unique(array_filter($codigos)));
        if (empty($codigos)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($codigos);
        $records = $DB->get_records_select('local_saberpro_rag_distractor_tipo', "codigo $insql", $params);

        $labels = [];
        foreach ($records as $r) {
            $labels[$r->codigo] = $r->nombre;
        }

        return $labels;
    }

    // ------------------------------------------------------------------
    // Internos
    // ------------------------------------------------------------------

    /**
     * @param string $competencytag
     * @return \stdClass Agente activo de la competencia.
     * @throws \moodle_exception Si no hay.
     */
    private static function get_active_agent(string $competencytag): \stdClass {
        global $DB;

        $agent = $DB->get_record('local_saberpro_rag_agent', ['competencytag' => $competencytag, 'isactive' => 1]);
        if (!$agent) {
            throw new \moodle_exception('noactiveagent', 'local_saberpro_rag', '', $competencytag);
        }
        return $agent;
    }

    /**
     * Recursos habilitados de un agente para un nivel de examen.
     *
     * @param int $agentid
     * @param string|null $nivel niveles::TYT | niveles::PRO; null = todos los recursos sin filtrar por nivel.
     * @return array codigo => prioridad (1 baja, 2 media, 3 alta), solo codigos que existen en el catalogo y que
     *               aplican al nivel (columna niveles: ambos | tyt | pro).
     * @throws \moodle_exception Si el agente no tiene ningun recurso que se asigne a bloques (noresourcesforagent) o
     *         ninguno aplica al nivel pedido (noresourcesforlevel).
     */
    private static function get_agent_recursos(int $agentid, ?string $nivel = null): array {
        global $DB;

        $todos = [];
        foreach ($DB->get_records('local_saberpro_rag_agent_recurso', ['agentid' => $agentid], 'id') as $row) {
            if (recursos::exists($row->recurso)) {
                $todos[$row->recurso] = ['prioridad' => (int) $row->prioridad, 'niveles' => (string) ($row->niveles ?: 'ambos')];
            }
        }

        $asignables = array_filter(array_keys($todos), [recursos::class, 'is_assignable']);
        if (empty($asignables)) {
            throw new \moodle_exception('noresourcesforagent', 'local_saberpro_rag');
        }

        $recursos = [];
        foreach ($todos as $codigo => $info) {
            if ($nivel === null || $info['niveles'] === 'ambos' || $info['niveles'] === $nivel) {
                $recursos[$codigo] = $info['prioridad'];
            }
        }
        $asignables = array_filter(array_keys($recursos), [recursos::class, 'is_assignable']);
        if (empty($asignables)) {
            throw new \moodle_exception('noresourcesforlevel', 'local_saberpro_rag', '', niveles::nombre_prompt((string) $nivel));
        }
        return $recursos;
    }

    /**
     * Perfil de un agente para un nivel de examen (local_saberpro_rag_agent_nivel).
     *
     * @param int $agentid
     * @param string $nivel
     * @return array|null Campos del perfil, o null si el agente no tiene perfil para ese nivel (se genera con las
     *                    reglas generales).
     */
    private static function get_perfil(int $agentid, string $nivel): ?array {
        global $DB;

        $perfil = $DB->get_record('local_saberpro_rag_agent_nivel', ['agentid' => $agentid, 'nivel' => $nivel]);
        return $perfil ? (array) $perfil : null;
    }

    /**
     * @param string $competencytag
     * @return \stdClass[] Filas con id, evidencia y los datos de su afirmacion (afirmacionid, afirmacion, peso,
     *                     enfoquetyt, enfoquepro) para esa competencia, en el orden del marco.
     */
    public static function get_evidencias_for_competency(string $competencytag): array {
        global $DB;

        $sql = "SELECT ev.id, ev.evidencia, af.id AS afirmacionid, af.afirmacion, af.peso, af.enfoquetyt, af.enfoquepro
                  FROM {local_saberpro_rag_marco_evidencia} ev
                  JOIN {local_saberpro_rag_marco_afirmacion} af ON af.id = ev.afirmacionid
                 WHERE af.competencytag = :competencytag
              ORDER BY af.orden, ev.id";

        return array_values($DB->get_records_sql($sql, ['competencytag' => $competencytag]));
    }

    /**
     * Taxonomia de distractores activa PARA ESTA COMPETENCIA - ya no es una
     * sola bolsa compartida entre modulos (ver
     * local_saberpro_rag_distractor_competencia). Un tipo sin ninguna
     * relacion configurada queda invisible aqui para todas las competencias,
     * a proposito: es mas seguro que un admin note "no aparece" y lo
     * configure, a que herede un alcance global por defecto sin darse
     * cuenta.
     *
     * @param string $competencytag
     * @return array Lista de ['codigo'=>string, 'descripcion'=>string] de la taxonomia activa para esta competencia.
     */
    private static function get_active_distractor_tipos(string $competencytag): array {
        global $DB;

        $sql = "SELECT DISTINCT dt.id, dt.codigo, dt.descripcion
                  FROM {local_saberpro_rag_distractor_tipo} dt
                  JOIN {local_saberpro_rag_distractor_competencia} dc ON dc.distractortipoid = dt.id
                 WHERE dt.isactive = 1 AND dc.competencytag = :competencytag
              ORDER BY dt.codigo";

        $records = $DB->get_records_sql($sql, ['competencytag' => $competencytag]);

        return array_map(static fn(\stdClass $r): array => [
            'codigo' => $r->codigo,
            'descripcion' => $r->descripcion,
        ], array_values($records));
    }

    /**
     * Recupera material de la base de conocimiento para el TEMA de un bloque y lo arma como texto para su seccion
     * del prompt. Si Supabase no tiene material ingerido todavia, o si la busqueda falla por cualquier motivo,
     * degrada a generacion Zero-Shot (texto vacio) en vez de romper la generacion - el material de referencia
     * mejora la precision pero no es indispensable para que el pipeline funcione.
     *
     * El material se filtra por NIVEL en Moodle (no en Supabase): se piden RAG_MATCH_COUNT fragmentos, cada uno se
     * cruza con su documento (knowledge_chunk.externalvectorid -> knowledge_asset) y se descarta el de otro nivel,
     * las portadas y avisos legales de los cuadernillos y los fragmentos demasiado cortos. Lo que queda se separa
     * segun el tipo del documento: EJEMPLARES (cuadernillos con preguntas reales: calibran estilo, longitud y
     * dificultad del nivel) y MARCO (teoria o guia: base factual). Del mismo nivel primero, luego el general.
     *
     * Con varios bloques por llamada habria una consulta de embedding por bloque; si UNA falla (casi siempre por
     * red), $disponible pasa a false y los bloques restantes no lo intentan: encadenar timeouts de conexion
     * llevaria una sola ejecucion de la tarea mas alla de su limite de tiempo.
     *
     * @param gemini_client $gemini
     * @param string $competencytag
     * @param string $consulta Tema, descripcion y evidencias del bloque; vacio = consulta generica de la competencia.
     * @param bool $disponible Se pasa por referencia: false si el RAG ya fallo en esta llamada.
     * @param string $nivel Nivel del examen (niveles::TYT | niveles::PRO).
     * @return string
     */
    private static function build_context_block(gemini_client $gemini, string $competencytag, string $consulta,
            bool &$disponible, string $nivel): string {
        if (!$disponible) {
            return '';
        }

        try {
            $texto = $consulta !== '' ? $consulta : "Conceptos clave, ejemplos y contexto tipico de: {$competencytag}";
            $queryembedding = $gemini->embed_text($texto);

            $supabase = new supabase_client();
            $matches = $supabase->match_knowledge($competencytag, $queryembedding, self::RAG_MATCH_COUNT);

            if (empty($matches)) {
                return '';
            }

            return self::formatear_contexto(self::seleccionar_material($matches, $nivel), $nivel);

        } catch (\Throwable $e) {
            // Zero-shot: la ausencia de contexto RAG degrada la precision
            // tematica pero no debe tumbar la generacion completa.
            debugging('saberpro_rag: el RAG fallo, se genera sin material de referencia: ' . $e->getMessage(),
                DEBUG_DEVELOPER);
            $disponible = false;
            return '';
        }
    }

    /**
     * Elige el material de un resultado de busqueda segun el nivel del examen (ver build_context_block()).
     *
     * @param array $matches Filas de match_saberpro_knowledge ordenadas por similitud (id, content, similarity...).
     * @param string $nivel
     * @return array ['preguntas' => string[], 'marco' => string[]] ya recortados a su tope de palabras.
     */
    public static function seleccionar_material(array $matches, string $nivel): array {
        global $DB;

        $ids = [];
        foreach ($matches as $match) {
            if (isset($match['id'])) {
                $ids[] = (string) $match['id'];
            }
        }

        $locales = [];
        if (!empty($ids)) {
            [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
            $sql = "SELECT c.id, c.externalvectorid, c.chunktextpreview, a.leveltag, a.materialkind
                      FROM {local_saberpro_rag_knowledge_chunk} c
                      JOIN {local_saberpro_rag_knowledge_asset} a ON a.id = c.assetid
                     WHERE c.externalvectorid $insql";
            foreach ($DB->get_records_sql($sql, $params) as $fila) {
                $locales[(string) $fila->externalvectorid] = $fila;
            }
        }

        $candidatos = [];
        foreach (array_values($matches) as $pos => $match) {
            $local = $locales[(string) ($match['id'] ?? '')] ?? null;
            $contenido = trim((string) ($local->chunktextpreview ?? ($match['content'] ?? '')));
            if ($contenido === '') {
                continue;
            }
            $nivelmaterial = $local ? trim((string) $local->leveltag) : '';
            if ($nivelmaterial !== '' && $nivelmaterial !== $nivel) {
                continue; // Material del otro nivel: nunca se mezcla.
            }
            if (self::es_ruido($contenido)) {
                continue;
            }
            $candidatos[] = [
                'tipo' => ($local && $local->materialkind === 'preguntas') ? 'preguntas' : 'marco',
                'general' => $nivelmaterial === '' ? 1 : 0,
                'pos' => $pos,
                'texto' => $contenido,
            ];
        }
        usort($candidatos, static fn(array $a, array $b): int => [$a['general'], $a['pos']] <=> [$b['general'], $b['pos']]);

        $out = ['preguntas' => [], 'marco' => []];
        foreach ($candidatos as $c) {
            if ($c['tipo'] === 'preguntas' && count($out['preguntas']) < self::RAG_MAX_EJEMPLARES) {
                $out['preguntas'][] = self::recortar_palabras($c['texto'], self::RAG_PALABRAS_EJEMPLAR);
            } else if ($c['tipo'] === 'marco' && count($out['marco']) < self::RAG_MAX_MARCO) {
                $out['marco'][] = self::recortar_palabras($c['texto'], self::RAG_PALABRAS_MARCO);
            }
        }
        return $out;
    }

    /**
     * @param array $seleccion ['preguntas' => string[], 'marco' => string[]]
     * @param string $nivel
     * @return string Texto para la seccion del bloque ('' si no hay material).
     */
    private static function formatear_contexto(array $seleccion, string $nivel): string {
        $partes = [];
        if (!empty($seleccion['preguntas'])) {
            $partes[] = 'EJEMPLOS REALES DE PREGUNTAS (' . niveles::nombre_prompt($nivel) . ') - calibran el estilo, la '
                . 'longitud del material, el registro y la dificultad que se espera en este nivel. Imita su estructura '
                . "y su tipo de distractores; NO copies su tema, sus datos ni su redaccion:\n"
                . implode("\n", array_map(static fn(string $t): string => '  - ' . $t, $seleccion['preguntas']));
        }
        if (!empty($seleccion['marco'])) {
            $partes[] = 'Material de referencia conceptual (usalo como base factual, no lo copies literal en el '
                . "estimulo ni en las preguntas):\n"
                . implode("\n", array_map(static fn(string $t): string => '  - ' . $t, $seleccion['marco']));
        }
        return implode("\n", $partes);
    }

    /**
     * Fragmentos que no sirven como material: portadas, creditos y avisos legales de las publicaciones (dos o mas
     * marcas distintas), tablas de claves de respuesta y textos demasiado cortos.
     *
     * @param string $texto
     * @return bool
     */
    public static function es_ruido(string $texto): bool {
        if (count(preg_split('/\s+/u', $texto, -1, PREG_SPLIT_NO_EMPTY)) < 20) {
            return true;
        }

        $marcas = [
            '/\bisbn\b/i', '/todos los derechos/i', '/derechos de autor/i', '/propiedad (exclusiva|intelectual)/i',
            '/presidente de la rep/i', '/ministr[oa] de educaci/i', '/t[\x{e9}e]rminos y condiciones/iu', '/\x{a9}/u',
            '/www\.[a-z0-9.-]+\.(gov|edu|co)\b/i', '/queda prohibido el uso/i',
        ];
        $halladas = 0;
        foreach ($marcas as $marca) {
            if (preg_match($marca, $texto)) {
                $halladas++;
            }
        }
        if ($halladas >= 2) {
            return true;
        }

        // Tabla de claves: "11 Comprende que ... D 12 Conoce ... D".
        return preg_match_all('/\d{1,2} [A-Z\x{c1}\x{c9}\x{cd}\x{d3}\x{da}][^.]{15,160}\. [A-D](?= \d{1,2} |\s*$)/u', $texto) >= 4;
    }

    /**
     * @param string $texto
     * @param int $max
     * @return string El texto recortado a $max palabras (con puntos suspensivos si se recorto).
     */
    private static function recortar_palabras(string $texto, int $max): string {
        $palabras = preg_split('/\s+/u', trim($texto), -1, PREG_SPLIT_NO_EMPTY);
        if (count($palabras) <= $max) {
            return implode(' ', $palabras);
        }
        return implode(' ', array_slice($palabras, 0, $max)) . ' ...';
    }
}
