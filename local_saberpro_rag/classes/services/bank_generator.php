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

use local_saberpro_rag\api\bank_cap_exception;
use local_saberpro_rag\api\gemini_client;
use local_saberpro_rag\api\quota_exceeded_exception;
use local_saberpro_rag\api\service_unavailable_exception;
use local_saberpro_rag\local\exam_blueprint;
use local_saberpro_rag\local\niveles;
use local_saberpro_rag\local\overview;
use local_saberpro_rag\local\prompt_builder;
use local_saberpro_rag\local\similarity;
use local_saberpro_rag\local\usage;

/**
 * Generacion automatica del banco de preguntas en segundo plano.
 *
 * La tarea programada generate_bank_batch llama a run_tick() cada 5 minutos: elige UNA seccion (competencia x nivel)
 * que todavia no llego a su objetivo y genera un lote de preguntas para ella. Asi todas las secciones suben parejas
 * y la IA recibe un solo lote cada vez (la cuota diaria de Gemini es compartida con los retos de los estudiantes).
 *
 * MISMA CALIDAD Y ESTRUCTURA QUE EL INTENTO CON IA. No hay un generador aparte: un lote usa exactamente los dos pasos
 * de mod_saberpro\task\generate_questions:
 *  1. rag_orchestrator::design_attempt(): esqueleto del examen (grupos con estimulo compartido e individuales, recurso
 *     de cada bloque segun el agente, banda de dificultad de cada pregunta segun el nivel, reparto de evidencias por
 *     el peso de su afirmacion) y diseno de temas con IA.
 *  2. rag_orchestrator::generate_blocks(): paquetes de a lo sumo 5 preguntas sin partir un bloque, con el material del
 *     RAG, validacion del recurso, auditoria de las preguntas y reintentos.
 * Lo que cambia es lo que se le pide al banco, no como se genera:
 *  - La verificacion de la clave con IA es OBLIGATORIA en los dos niveles (una pregunta del banco la ven miles de
 *    estudiantes) y si la verificacion falla el paquete no entra.
 *  - Las evidencias prioritarias del diseno son las que mas le faltan a la seccion (frente al peso de su afirmacion),
 *    no las que mas falla un estudiante: asi el banco queda parejo.
 *  - A la IA se le pasan los enunciados y temas mas recientes de la seccion para no repetirlos.
 *  - Despues de generar, un filtro propio del banco descarta lo que se parece demasiado a algo que ya esta (similitud
 *    de trigramas, ver local\similarity) y las preguntas con avisos de calidad (clave mas larga que las demas,
 *    opciones casi iguales). Nunca se baja la vara: si un lote rinde poco, simplemente faltan mas lotes.
 *  - Lo que se guarda queda aprobado, con el origen "lote" y la reserva del simulacro final repartida a lo largo del
 *    tiempo (bank_config.reservepct).
 *
 * Prudencia con la cuota: tope diario de llamadas del banco (usage), pausa hasta el reinicio de cuota ante un 429,
 * pausa corta ante una caida del servicio y pausa de la seccion tras 3 lotes seguidos sin ninguna pregunta aprobada.
 * Un candado impide que dos lotes corran a la vez.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class bank_generator {

    /** @var int Preguntas por llamada a la IA: un bloque nunca se parte (igual que mod_saberpro). */
    const MAX_PREGUNTAS_POR_LLAMADA = 5;

    /** @var int Segundos tras los que un lote ya no empieza paquetes nuevos (lo que falte lo cubre el siguiente). */
    const LOTE_MAX_SEGUNDOS = 420;

    /** @var int Lotes seguidos sin ninguna pregunta aprobada tras los que la seccion se pausa. */
    const FALLOS_PARA_PAUSAR = 3;

    /** @var int Segundos de pausa de una seccion tras FALLOS_PARA_PAUSAR lotes vacios. */
    const PAUSA_FALLOS = 2 * HOURSECS;

    /** @var int Segundos de pausa de una seccion mal configurada (sin agente, recursos, evidencias o distractores). */
    const PAUSA_CONFIG = 30 * MINSECS;

    /** @var int Segundos de pausa de todo el generador ante una caida de Gemini o de la red. */
    const PAUSA_SERVICIO = 10 * MINSECS;

    /** @var int Llamadas que como minimo necesita empezar un lote (diseno y un paquete: generar y verificar). */
    const LLAMADAS_MIN_LOTE = 4;

    /** @var int Llamadas que como minimo necesita un paquete mas del mismo lote (generar y verificar). */
    const LLAMADAS_MIN_PAQUETE = 2;

    /** @var string[] Avisos del auditor por los que una pregunta NO entra al banco (en un intento solo se anotan). */
    const AVISOS_DESCARTAN = ['pista_longitud', 'opciones_casi_iguales'];

    /** @var int Enunciados recientes de la seccion que se le pasan a la IA para que no los repita. */
    const EXCLUIR_ENUNCIADOS = 25;

    /** @var int Temas de estimulo recientes que se le pasan a la IA. */
    const EXCLUIR_TEMAS = 40;

    /** @var int Dias que se conserva el registro de lotes. */
    const DIAS_REGISTRO = 30;

    /** @var int Segundos sin que arranque el cron de Moodle a partir de los que el panel avisa que no esta corriendo. */
    const CRON_DETENIDO = 15 * MINSECS;

    /**
     * @var callable[] Sustitutos de la IA para las pruebas, sin gastar cuota: 'design' (como rag_orchestrator::design_attempt)
     * y 'generate' (como rag_orchestrator::generate_blocks). Vacio en produccion.
     */
    public static array $pruebas = [];

    /** @var string[] Codigos de error que significan "la seccion no esta bien configurada" (no se arreglan solos). */
    const ERRORES_CONFIG = ['noactiveagent', 'noevidenciasforcompetency', 'nodistractorsforcompetency',
        'noresourcesforagent', 'noresourcesforlevel'];

    // ------------------------------------------------------------------
    // Tarea programada
    // ------------------------------------------------------------------

    /**
     * Una ejecucion de la tarea programada: genera, como mucho, un lote.
     *
     * @return string Que paso: pausada | espera | tope | completo | ocupado | ok | parcial | vacio | cuota | error |
     *                config | tope
     */
    public static function run_tick(): string {
        global $DB;

        $DB->delete_records_select('local_saberpro_rag_bank_batch', 'timecreated < ?', [time() - self::DIAS_REGISTRO * DAYSECS]);

        if (!bank_service::gen_setting('bankgen_enabled')) {
            mtrace('saberpro_rag banco: la generacion automatica esta en pausa.');
            return 'pausada';
        }
        $now = time();
        $hasta = (int) get_config('local_saberpro_rag', 'bankgen_pauseuntil');
        if ($hasta > $now) {
            mtrace('saberpro_rag banco: en espera hasta ' . userdate($hasta) . '.');
            return 'espera';
        }
        $tope = bank_service::gen_setting('bankgen_dailycap');
        if ($tope > 0 && self::room($tope) < self::LLAMADAS_MIN_LOTE) {
            mtrace('saberpro_rag banco: tope diario de ' . $tope . ' llamadas por llave alcanzado en todas las llaves; '
                . 'sigue tras el reinicio de cuota.');
            return 'tope';
        }

        $seccion = self::choose_section(bank_service::sections(), $now);
        if ($seccion === null) {
            mtrace('saberpro_rag banco: ninguna seccion necesita preguntas.');
            return 'completo';
        }
        $cantidad = max(1, min(bank_service::gen_setting('bankgen_batchsize'), $seccion['target'] - $seccion['approved']));
        $lote = self::run_batch($seccion, $cantidad);
        return $lote === null ? 'ocupado' : $lote->status;
    }

    /**
     * Llamadas que el banco todavia puede hacer hoy. El tope es POR LLAVE (cada llave de Gemini es un proyecto de Google con su
     * propia cuota): al llenar la principal el banco sigue con la secundaria, y solo se detiene cuando todas llegaron.
     *
     * @param int $tope Tope diario por llave (0 = sin tope).
     * @return int Llamadas libres entre todas las llaves (PHP_INT_MAX si no hay tope).
     */
    public static function room(int $tope): int {
        if ($tope <= 0) {
            return PHP_INT_MAX;
        }
        $libres = 0;
        foreach (gemini_client::key_slots() as $llave) {
            $libres += max(0, $tope - usage::today(usage::BANCO, $llave));
        }
        return $libres;
    }

    /**
     * Elige la seccion a la que le toca el proximo lote: la de menor avance respecto de su objetivo (asi todas suben
     * parejas); a igual avance, la que lleva mas tiempo sin lote. Ignora las pausadas, inactivas, sin agente o completas.
     *
     * @param array $secciones Lista de bank_service::sections().
     * @param int $now
     * @return array|null
     */
    public static function choose_section(array $secciones, int $now): ?array {
        $mejor = null;
        $mejoravance = INF;
        foreach ($secciones as $s) {
            if (!$s['enabled'] || !$s['available'] || $s['target'] <= 0 || $s['approved'] >= $s['target']
                    || $s['pauseduntil'] > $now) {
                continue;
            }
            $avance = $s['approved'] / $s['target'];
            if ($mejor === null || $avance < $mejoravance - 1e-9
                    || (abs($avance - $mejoravance) < 1e-9 && $s['lastbatch'] < $mejor['lastbatch'])) {
                $mejor = $s;
                $mejoravance = $avance;
            }
        }
        return $mejor;
    }

    // ------------------------------------------------------------------
    // Un lote
    // ------------------------------------------------------------------

    /**
     * Genera un lote para una seccion y lo guarda.
     *
     * @param array $seccion Una fila de bank_service::sections().
     * @param int $cantidad Preguntas que se piden.
     * @param bool $ignorartope Si es true no mira el tope diario (corridas manuales por CLI).
     * @return \stdClass|null La fila de bank_batch del lote, o null si otro lote ya estaba corriendo.
     */
    public static function run_batch(array $seccion, int $cantidad, bool $ignorartope = false): ?\stdClass {
        $lock = \core\lock\lock_config::get_lock_factory('local_saberpro_rag_bank')->get_lock('generador', 0);
        if (!$lock) {
            mtrace('saberpro_rag banco: ya hay un lote en curso, se omite este.');
            return null;
        }
        try {
            return self::run_locked($seccion, $cantidad, $ignorartope);
        } finally {
            $lock->release();
        }
    }

    /**
     * Cuerpo de run_batch() con el candado ya tomado.
     *
     * @param array $seccion
     * @param int $cantidad
     * @param bool $ignorartope
     * @return \stdClass
     */
    private static function run_locked(array $seccion, int $cantidad, bool $ignorartope): \stdClass {
        global $DB;

        // La IA se llama a traves de estas dos funciones: son las de rag_orchestrator salvo en las pruebas.
        $disenar = self::$pruebas['design'] ?? [rag_orchestrator::class, 'design_attempt'];
        $generar = self::$pruebas['generate'] ?? [rag_orchestrator::class, 'generate_blocks'];

        $tag = $seccion['tag'];
        $nivel = $seccion['nivel'];
        $inicio = time();
        $lote = (object) [
            'competencytag' => $tag, 'nivel' => $nivel, 'requested' => $cantidad, 'generatedcount' => 0, 'approved' => 0,
            'similar' => 0, 'flagged' => 0, 'blocks' => 0, 'calls' => 0, 'status' => 'error', 'detail' => null,
            'timecreated' => $inicio, 'timefinished' => null,
        ];
        $lote->id = $DB->insert_record('local_saberpro_rag_bank_batch', $lote);

        $proposito = gemini_client::set_purpose(usage::BANCO);
        $llamadasantes = gemini_client::requests_made();
        $nombre = overview::label($tag) . ' ' . niveles::label($nivel);
        mtrace("saberpro_rag banco: lote {$lote->id} - {$cantidad} pregunta(s) de {$nombre} "
            . "({$seccion['approved']}/{$seccion['target']}).");

        $estado = 'ok';
        $notas = [];
        $pausaseccion = 0;
        $errorseccion = null;
        $sumafallo = false;
        $tope = $ignorartope ? 0 : bank_service::gen_setting('bankgen_dailycap');
        // Con tope, gemini_client deja de ofrecer una llave que ya lo alcanzo y pasa a la siguiente.
        $topeanterior = gemini_client::set_key_cap($tope);

        try {
            $memoria = self::load_state($tag, $nivel);

            $pesos = exam_blueprint::pesos_evidencias(rag_orchestrator::get_evidencias_for_competency($tag));
            $prioritarias = self::deficit_evidences($pesos, $memoria['evidencias'], $seccion['target'],
                max(1, (int) ceil($cantidad / 2)));

            $diseno = $disenar($tag, $cantidad, $prioritarias, false, true, null, $nivel, niveles::PRESET_ESTANDAR);
            $paquetes = self::pack_blocks($diseno);
            $exclusiones = self::exclusions($memoria, $prioritarias);

            foreach ($paquetes as $n => $paquete) {
                if ($n > 0 && time() - $inicio > self::LOTE_MAX_SEGUNDOS) {
                    $notas[] = 'tiempo: el resto del lote queda para el siguiente';
                    $estado = 'parcial';
                    break;
                }
                if ($tope > 0 && self::room($tope) < self::LLAMADAS_MIN_PAQUETE) {
                    $notas[] = 'tope diario de llamadas alcanzado';
                    $estado = 'tope';
                    break;
                }

                $especificaciones = [];
                foreach ($paquete as $bloque) {
                    $especificaciones[] = [
                        'recurso' => $bloque['recurso'],
                        'tipo' => $bloque['tipo'],
                        'cantidad' => (int) $bloque['cantidad'],
                        'plan' => $bloque['plan'] ?? [],
                    ];
                }
                $resultados = $generar($tag, $especificaciones, $exclusiones, $nivel, ['verificacion_obligatoria' => true]);

                $guardado = self::store_package($seccion, $paquete, $resultados, $memoria, (int) $lote->id);
                foreach (['generated', 'approved', 'similar', 'flagged', 'blocks'] as $campo) {
                    $lote->{$campo === 'generated' ? 'generatedcount' : $campo} += $guardado[$campo];
                }
                foreach ($guardado['enunciados'] as $e) {
                    $exclusiones['enunciados'][] = $e;
                }
                foreach ($guardado['temas'] as $t) {
                    $exclusiones['temas'][] = $t;
                }
            }
        } catch (bank_cap_exception $e) {
            $estado = 'tope';
            $notas[] = 'tope diario de llamadas alcanzado en todas las llaves';
        } catch (quota_exceeded_exception $e) {
            $estado = 'cuota';
            $hasta = usage::next_reset();
            set_config('bankgen_pauseuntil', $hasta, 'local_saberpro_rag');
            $notas[] = 'cuota de Gemini agotada: el generador se reanuda ' . userdate($hasta);
        } catch (service_unavailable_exception $e) {
            $estado = 'error';
            set_config('bankgen_pauseuntil', time() + self::PAUSA_SERVICIO, 'local_saberpro_rag');
            $notas[] = 'Gemini no esta disponible: ' . self::short($e->getMessage());
        } catch (\moodle_exception $e) {
            if (in_array($e->errorcode, self::ERRORES_CONFIG, true)) {
                $estado = 'config';
                $pausaseccion = time() + self::PAUSA_CONFIG;
                $errorseccion = self::short($e->getMessage());
                $notas[] = 'seccion sin configurar: ' . $errorseccion;
            } else if ($e->errorcode === 'geminimissingkey') {
                $estado = 'error';
                set_config('bankgen_pauseuntil', time() + self::PAUSA_SERVICIO * 3, 'local_saberpro_rag');
                $notas[] = self::short($e->getMessage());
            } else {
                $estado = 'error';
                $sumafallo = true;
                if ($e->errorcode === 'geminiapierror') {
                    set_config('bankgen_pauseuntil', time() + self::PAUSA_SERVICIO, 'local_saberpro_rag');
                }
                $errorseccion = self::short($e->getMessage());
                $notas[] = $errorseccion;
            }
        } catch (\Throwable $e) {
            $estado = 'error';
            $sumafallo = true;
            $errorseccion = self::short($e->getMessage());
            $notas[] = get_class($e) . ': ' . $errorseccion;
        } finally {
            gemini_client::set_purpose($proposito);
            gemini_client::set_key_cap($topeanterior);
        }

        $lote->calls = gemini_client::requests_made() - $llamadasantes;
        if ($estado === 'ok' && $lote->approved === 0) {
            $estado = 'vacio';
            $sumafallo = true;
        } else if ($estado === 'ok' && $lote->approved < $lote->requested) {
            $estado = 'parcial';
        }
        $lote->status = $estado;
        $lote->timefinished = time();
        $resumen = "{$lote->requested} pedidas, {$lote->generatedcount} generadas, {$lote->approved} guardadas";
        if ($lote->similar) {
            $resumen .= ", {$lote->similar} parecidas a otra del banco";
        }
        if ($lote->flagged) {
            $resumen .= ", {$lote->flagged} con aviso de calidad";
        }
        $lote->detail = $resumen . ($notas ? '. ' . implode('. ', $notas) : '') . ". Llamadas a la IA: {$lote->calls}.";
        $DB->update_record('local_saberpro_rag_bank_batch', $lote);

        // Estado de la seccion.
        $config = $DB->get_record('local_saberpro_rag_bank_config', ['competencytag' => $tag, 'nivel' => $nivel]);
        if ($config) {
            $config->lastbatch = $lote->timefinished;
            if ($lote->approved > 0) {
                $config->failures = 0;
                $config->lasterror = null;
            } else if ($sumafallo) {
                $config->failures = (int) $config->failures + 1;
                $config->lasterror = $errorseccion ?? 'el lote no produjo ninguna pregunta aprobada';
                if ($config->failures >= self::FALLOS_PARA_PAUSAR) {
                    $pausaseccion = time() + self::PAUSA_FALLOS;
                    $config->lasterror = $config->failures . ' lotes seguidos sin preguntas aprobadas. '
                        . $config->lasterror;
                }
            }
            if ($pausaseccion > 0) {
                $config->pauseduntil = $pausaseccion;
                if ($errorseccion !== null && $estado === 'config') {
                    $config->lasterror = $errorseccion;
                }
            }
            $config->timemodified = time();
            $DB->update_record('local_saberpro_rag_bank_config', $config);
        }

        mtrace('saberpro_rag banco: lote ' . $lote->id . ' ' . $estado . ' - ' . $lote->detail);
        return $lote;
    }

    // ------------------------------------------------------------------
    // Guardar un paquete con los filtros del banco
    // ------------------------------------------------------------------

    /**
     * Pasa por los filtros del banco lo que devolvio la generacion de un paquete y guarda lo que sirve.
     *
     * @param array $seccion
     * @param array $paquete Bloques disenados del paquete (con su plan).
     * @param array $resultados Un resultado por bloque, en el mismo orden (rag_orchestrator::generate_blocks).
     * @param array $memoria Estado de la seccion (load_state), que se actualiza con lo que se guarda.
     * @param int $loteid
     * @return array generated, approved, similar, flagged, blocks, enunciados, temas
     */
    private static function store_package(array $seccion, array $paquete, array $resultados, array &$memoria,
            int $loteid): array {
        $cuenta = ['generated' => 0, 'approved' => 0, 'similar' => 0, 'flagged' => 0, 'blocks' => 0,
            'enunciados' => [], 'temas' => []];
        $paquete = array_values($paquete);
        $bloques = [];
        $huellas = [];
        // Totales de la seccion que crecen con cada bloque del paquete: los de $memoria se actualizan al guardar, y sin
        // esto todos los bloques del paquete decidirian su pool con los mismos numeros.
        $totalseccion = $memoria['total'];
        $finalseccion = $memoria['final'];

        foreach ($paquete as $k => $diseno) {
            $resultado = $resultados[$k] ?? null;
            if (empty($resultado['preguntas'])) {
                continue;
            }
            $cuenta['generated'] += count($resultado['preguntas']);

            // El mismo texto (o el mismo grafico con los mismos datos) que ya esta en el banco: bloque repetido.
            $textoestimulo = prompt_builder::estimulo_texto($resultado['estimulo'] ?? null);
            $huellaestimulo = similarity::huella_estimulo($textoestimulo);
            if (!empty($huellaestimulo)
                    && similarity::maxima($huellaestimulo, $memoria['estimulos']) >= similarity::UMBRAL_ESTIMULO) {
                $cuenta['similar'] += count($resultado['preguntas']);
                continue;
            }

            $mantener = [];
            $avisos = [];
            foreach ($resultado['preguntas'] as $pregunta) {
                $qa = array_values(array_filter((array) ($pregunta['qa'] ?? [])));
                if (array_intersect($qa, self::AVISOS_DESCARTAN)) {
                    $cuenta['flagged']++;
                    continue;
                }
                $huella = similarity::huella(similarity::texto_pregunta($pregunta));
                if (similarity::maxima($huella, $memoria['preguntas']) >= similarity::UMBRAL_PREGUNTA) {
                    $cuenta['similar']++;
                    continue;
                }
                $mantener[] = ['pregunta' => $pregunta, 'huella' => $huella];
                $avisos = array_merge($avisos, $qa);
            }
            if (empty($mantener)) {
                continue;
            }

            $tamano = count($mantener);
            $pool = self::pool_for_next($finalseccion, $totalseccion, $tamano, (int) $seccion['reservepct']);
            $totalseccion += $tamano;
            $finalseccion += $pool === bank_service::POOL_FINAL ? $tamano : 0;
            $tema =trim((string) ($diseno['plan']['tema'] ?? ''));
            $bloques[$k] = [
                'competencytag' => $seccion['tag'],
                'nivel' => $seccion['nivel'],
                'tipo' => $tamano > 1 ? 'grupo' : 'individual',
                'recurso' => $diseno['recurso'],
                'tema' => $tema,
                'estimulo' => $resultado['estimulo'] ?? null,
                'pool' => $pool,
                'status' => bank_service::STATUS_APROBADO,
                'sourceref' => 'lote:' . $loteid . ':' . $k,
                'flags' => array_values(array_unique($avisos)),
                'items' => array_map(static fn(array $m): array => [
                    'evidenciaid' => (int) ($m['pregunta']['evidenciaid'] ?? 0),
                    'dificultad' => isset($m['pregunta']['dificultad']) ? (int) $m['pregunta']['dificultad'] : null,
                    'payload' => $m['pregunta'],
                ], $mantener),
            ];
            $huellas[$k] = ['estimulo' => $huellaestimulo, 'preguntas' => array_column($mantener, 'huella'),
                'tamano' => $tamano, 'pool' => $pool, 'tema' => $tema, 'texto' => $textoestimulo];

            // Lo ya aceptado de este mismo lote cuenta contra el resto del lote.
            if (!empty($huellaestimulo)) {
                $memoria['estimulos'][] = $huellaestimulo;
            }
            foreach ($huellas[$k]['preguntas'] as $h) {
                $memoria['preguntas'][] = $h;
            }
        }

        if (empty($bloques)) {
            return $cuenta;
        }

        $guardados = bank_service::add_blocks($bloques, bank_service::ORIGEN_LOTE, $loteid);
        foreach ($guardados as $k => $guardado) {
            if ($guardado === null) {
                continue;
            }
            $info = $huellas[$k];
            if (!empty($guardado['duplicate'])) {
                // Copia exacta de un bloque que ya estaba: no se anadio nada.
                $cuenta['similar'] += $info['tamano'];
                continue;
            }
            $cuenta['approved'] += $info['tamano'];
            $cuenta['blocks']++;
            $memoria['total'] += $info['tamano'];
            if ($info['pool'] === bank_service::POOL_FINAL) {
                $memoria['final'] += $info['tamano'];
            }
            foreach ($bloques[$k]['items'] as $item) {
                $eid = (int) $item['evidenciaid'];
                $memoria['evidencias'][$eid] = ($memoria['evidencias'][$eid] ?? 0) + 1;
                $cuenta['enunciados'][] = self::short((string) ($item['payload']['enunciado'] ?? ''), 200);
            }
            $cuenta['temas'][] = $info['tema'] !== '' ? $info['tema'] : self::short($info['texto'], 90);
        }
        return $cuenta;
    }

    // ------------------------------------------------------------------
    // Estado de una seccion
    // ------------------------------------------------------------------

    /**
     * Lo que hay que saber del banco de una seccion para generar sin repetir: huellas de las preguntas y de los
     * estimulos aprobados, cuantas preguntas hay por evidencia y en la reserva final, y lo mas reciente para que la IA
     * no lo repita.
     *
     * @param string $tag
     * @param string $nivel
     * @return array
     */
    private static function load_state(string $tag, string $nivel): array {
        global $DB;

        $memoria = ['preguntas' => [], 'estimulos' => [], 'evidencias' => [], 'total' => 0, 'final' => 0,
            'recientes' => [], 'recientes_por_evidencia' => [], 'temas' => []];

        $sql = "SELECT i.id, i.blockid, i.evidenciaid, i.payload, b.pool, b.estimulo, b.tema
                  FROM {local_saberpro_rag_bank_item} i
                  JOIN {local_saberpro_rag_bank_block} b ON b.id = i.blockid
                 WHERE b.competencytag = :tag AND b.nivel = :nivel AND b.status = :status
              ORDER BY i.id DESC";
        $bloquesvistos = [];
        $rs = $DB->get_recordset_sql($sql, ['tag' => $tag, 'nivel' => $nivel, 'status' => bank_service::STATUS_APROBADO]);
        foreach ($rs as $fila) {
            $payload = json_decode((string) $fila->payload, true);
            if (!is_array($payload)) {
                continue;
            }
            $memoria['total']++;
            if ($fila->pool === bank_service::POOL_FINAL) {
                $memoria['final']++;
            }
            $eid = (int) $fila->evidenciaid;
            $memoria['evidencias'][$eid] = ($memoria['evidencias'][$eid] ?? 0) + 1;
            $memoria['preguntas'][] = similarity::huella(similarity::texto_pregunta($payload));

            $enunciado = self::short((string) ($payload['enunciado'] ?? ''), 200);
            if (count($memoria['recientes']) < self::EXCLUIR_ENUNCIADOS) {
                $memoria['recientes'][] = $enunciado;
            }
            if (count($memoria['recientes_por_evidencia'][$eid] ?? []) < 3) {
                $memoria['recientes_por_evidencia'][$eid][] = $enunciado;
            }

            // El estimulo y el tema se miran una vez por bloque.
            if (!isset($bloquesvistos[$fila->blockid])) {
                $bloquesvistos[$fila->blockid] = true;
                $estimulo = $fila->estimulo === null ? null : json_decode((string) $fila->estimulo, true);
                $texto = prompt_builder::estimulo_texto(is_array($estimulo) ? $estimulo : null);
                $huella = similarity::huella_estimulo($texto);
                if (!empty($huella)) {
                    $memoria['estimulos'][] = $huella;
                }
                if (count($memoria['temas']) < self::EXCLUIR_TEMAS) {
                    $tema = trim((string) $fila->tema);
                    $tema = $tema !== '' ? $tema : self::short($texto, 90);
                    if ($tema !== '') {
                        $memoria['temas'][] = $tema;
                    }
                }
            }
        }
        $rs->close();
        return $memoria;
    }

    /**
     * @param array $memoria Estado de la seccion.
     * @param int[] $prioritarias Evidencias que mas le faltan al banco.
     * @return array ['enunciados' => string[], 'temas' => string[]] para el prompt de generacion.
     */
    private static function exclusions(array $memoria, array $prioritarias): array {
        $enunciados = $memoria['recientes'];
        foreach ($prioritarias as $eid) {
            foreach ($memoria['recientes_por_evidencia'][$eid] ?? [] as $e) {
                $enunciados[] = $e;
            }
        }
        return [
            'enunciados' => array_values(array_unique(array_filter($enunciados))),
            'temas' => array_values(array_unique(array_filter($memoria['temas']))),
        ];
    }

    // ------------------------------------------------------------------
    // Estado para el panel
    // ------------------------------------------------------------------

    /**
     * Estado de la generacion para la pestana Banco: si esta activa o por que espera, cuanto falta, cuanto tiempo y
     * cuantas llamadas de IA se estima que cuesta terminar, y lo gastado hoy. La estimacion usa lo que rindieron los
     * ultimos lotes (preguntas guardadas y llamadas por lote); sin lotes todavia, 9 de cada 10 y 9 llamadas.
     *
     * @return array state (off|wait|cap|done|on), pauseuntil, enabled, batchsize, dailycap, today_banco, today_otros,
     *               interval (minutos entre lotes), nextrun (timestamp o 0), missing, batches, calls, hours,
     *               today_banco_keys (llamadas del banco hoy por llave: 1 principal, 2 secundaria), keys (llaves configuradas),
     *               days_cap (dias que tardaria con el tope diario por llave, 0 si no hay tope), cronlast (ultimo arranque del cron
     *               de Moodle, 0 si nunca), cronstale (el cron lleva mas de CRON_DETENIDO sin arrancar: no hay lotes),
     *               sections (bank_service::sections())
     */
    public static function overview(): array {
        global $DB;

        $now = time();
        $secciones = bank_service::sections();
        $tope = bank_service::gen_setting('bankgen_dailycap');
        $lote = max(1, bank_service::gen_setting('bankgen_batchsize'));
        $hoy = usage::today(usage::BANCO);
        $llaves = gemini_client::key_slots();
        $porllave = [];
        foreach ($llaves as $llave) {
            $porllave[$llave] = usage::today(usage::BANCO, $llave);
        }
        $pausa = (int) get_config('local_saberpro_rag', 'bankgen_pauseuntil');
        $activa = bank_service::gen_setting('bankgen_enabled') === 1;

        $faltan = 0;
        foreach ($secciones as $s) {
            if ($s['enabled'] && $s['available']) {
                $faltan += max(0, $s['target'] - $s['approved']);
            }
        }

        $recientes = $DB->get_records_select('local_saberpro_rag_bank_batch', 'calls > 0 AND status IN (?, ?, ?)',
            ['ok', 'parcial', 'vacio'], 'id DESC', 'id, calls, approved', 0, 20);
        if (count($recientes) >= 3) {
            $llamadas = array_sum(array_column($recientes, 'calls')) / count($recientes);
            $guardadas = max(1, array_sum(array_column($recientes, 'approved')) / count($recientes));
        } else {
            $llamadas = 9;
            $guardadas = max(1, 0.9 * $lote);
        }
        $lotes = (int) ceil($faltan / $guardadas);

        $intervalo = 5;
        $siguiente = 0;
        try {
            $tarea = \core\task\manager::get_scheduled_task(\local_saberpro_rag\task\generate_bank_batch::class);
            if ($tarea) {
                if (preg_match('#^\*/(\d+)$#', (string) $tarea->get_minute(), $m)) {
                    $intervalo = max(1, (int) $m[1]);
                } else if ($tarea->get_minute() === '*') {
                    $intervalo = 1;
                }
                $siguiente = (int) $tarea->get_next_run_time();
            }
        } catch (\Throwable $e) {
            debugging('saberpro_rag: no se pudo leer la tarea programada del banco: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        // La tarea la dispara el cron de Moodle: si lleva rato sin arrancar (equipo apagado, suspendido o con bateria,
        // tarea del sistema detenida), el generador no avanza aunque este activo.
        $ultimocron = (int) get_config('tool_task', 'lastcronstart');

        if (!$activa) {
            $estado = 'off';
        } else if ($pausa > $now) {
            $estado = 'wait';
        } else if ($tope > 0 && self::room($tope) < self::LLAMADAS_MIN_LOTE) {
            $estado = 'cap';
        } else if ($faltan === 0) {
            $estado = 'done';
        } else {
            $estado = 'on';
        }

        return [
            'state' => $estado,
            'pauseuntil' => $pausa,
            'enabled' => $activa,
            'batchsize' => $lote,
            'dailycap' => $tope,
            'today_banco' => $hoy,
            'today_banco_keys' => $porllave,
            'keys' => count($llaves),
            // Retos de los estudiantes y lectura de documentos con IA (los embeddings se cuentan aparte: son otra cuota).
            'today_otros' => usage::today(usage::OTROS) + usage::today(usage::IA),
            'interval' => $intervalo,
            'nextrun' => $siguiente,
            'missing' => $faltan,
            'batches' => $lotes,
            'calls' => (int) ceil($lotes * $llamadas),
            'hours' => $lotes * $intervalo / 60,
            'days_cap' => $tope > 0 ? (int) ceil($lotes / max(1, (int) floor($tope * count($llaves) / max(1, $llamadas)))) : 0,
            'cronlast' => $ultimocron,
            'cronstale' => $ultimocron === 0 || $now - $ultimocron > self::CRON_DETENIDO,
            'sections' => $secciones,
        ];
    }

    // ------------------------------------------------------------------
    // Piezas puras (se prueban sin base de datos ni IA)
    // ------------------------------------------------------------------

    /**
     * Evidencias a las que mas les falta para llegar a su parte del objetivo: la parte de una evidencia es el peso de
     * su afirmacion (reparto de exam_blueprint::pesos_evidencias) sobre el total.
     *
     * @param array $pesos evidenciaid => peso
     * @param array $conteos evidenciaid => preguntas aprobadas
     * @param int $objetivo Preguntas que debe tener la seccion.
     * @param int $limite
     * @return int[] Ids, de la que mas falta a la que menos.
     */
    public static function deficit_evidences(array $pesos, array $conteos, int $objetivo, int $limite): array {
        $suma = array_sum($pesos);
        if ($suma <= 0 || $limite <= 0) {
            return [];
        }
        $faltas = [];
        foreach ($pesos as $id => $peso) {
            $falta = $objetivo * $peso / $suma - (int) ($conteos[$id] ?? 0);
            if ($falta > 0) {
                $faltas[(int) $id] = $falta;
            }
        }
        arsort($faltas);
        return array_slice(array_keys($faltas), 0, $limite);
    }

    /**
     * Agrupa los bloques disenados en paquetes de a lo sumo MAX_PREGUNTAS_POR_LLAMADA preguntas sin partir nunca un
     * bloque (un grupo de 5 va solo; 2 + 3 pueden ir juntos; individuales de a 5). Igual que en mod_saberpro.
     *
     * @param array $bloques Bloques de design_attempt (cada uno con 'cantidad').
     * @return array[] Lista de paquetes; cada paquete es una lista de bloques.
     */
    public static function pack_blocks(array $bloques): array {
        $paquetes = [];
        $actual = [];
        $preguntas = 0;
        foreach (array_values($bloques) as $bloque) {
            $cantidad = (int) $bloque['cantidad'];
            if (!empty($actual) && $preguntas + $cantidad > self::MAX_PREGUNTAS_POR_LLAMADA) {
                $paquetes[] = $actual;
                $actual = [];
                $preguntas = 0;
            }
            $actual[] = $bloque;
            $preguntas += $cantidad;
        }
        if (!empty($actual)) {
            $paquetes[] = $actual;
        }
        return $paquetes;
    }

    /**
     * A que pool va el proximo bloque para que la reserva del simulacro final se mantenga cerca de su porcentaje a
     * lo largo de toda la generacion (en vez de llenarse de golpe al principio).
     *
     * @param int $final Preguntas ya en la reserva final.
     * @param int $total Preguntas aprobadas de la seccion (todos los pools).
     * @param int $tamano Preguntas del bloque que entra.
     * @param int $porcentaje Reserva final, 0 a 90.
     * @return string bank_service::POOL_*
     */
    public static function pool_for_next(int $final, int $total, int $tamano, int $porcentaje): string {
        if ($porcentaje <= 0) {
            return bank_service::POOL_GENERAL;
        }
        return $final < ($porcentaje / 100) * ($total + $tamano) ? bank_service::POOL_FINAL : bank_service::POOL_GENERAL;
    }

    /**
     * @param string $texto
     * @param int $largo
     * @return string Texto en una linea, sin etiquetas, recortado a $largo sin partir palabras.
     */
    private static function short(string $texto, int $largo = 240): string {
        $texto = trim(preg_replace('/\s+/u', ' ', strip_tags($texto)));
        return $texto === '' ? '' : shorten_text($texto, $largo, false, '...');
    }
}
