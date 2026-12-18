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

namespace mod_saberpro\task;

defined('MOODLE_INTERNAL') || die();

use local_saberpro_rag\api\quota_exceeded_exception;
use local_saberpro_rag\services\rag_orchestrator;

/**
 * Tarea adhoc: construye el examen de un intento llamando al motor RAG de
 * local_saberpro_rag (solo via rag_orchestrator - nunca SQL cruzado). Vive
 * en mod_saberpro (no en local_saberpro_rag) porque es quien escribe en sus
 * propias tablas - es una simplificacion deliberada respecto al arbol de
 * archivos original del plan, documentada en avance_saberpro_rag.md.
 *
 * EXAMEN POR BLOQUES (v0.5.0). Un examen ya no es una lista de preguntas
 * sueltas: es una secuencia de BLOQUES - un grupo de preguntas que comparten un
 * mismo estimulo ("responde las preguntas 3 a 6 de acuerdo con el siguiente
 * texto") o una pregunta individual - como en los cuadernillos reales del
 * ICFES. La tarea trabaja en dos pasos, siempre una ejecucion por paso:
 *
 *  A. DISENO (intento sin bloques): rag_orchestrator::design_attempt() arma la
 *     estructura completa - que bloques hay, de que tamano, con que recurso,
 *     sobre que tema y evidencia - y se insertan TODOS los bloques en una
 *     transaccion con su orden y su firstsortorder reservados: el orden final
 *     del examen queda fijo desde el diseno aunque los bloques se generen
 *     despues, de a paquetes. Un diseno con IA que falla NUNCA frena el
 *     intento (lo garantiza design_attempt()).
 *
 *  B. GENERACION (intento con bloques pendientes): toma los siguientes bloques
 *     pendientes y los empaqueta hasta MAX_PREGUNTAS_POR_LLAMADA preguntas SIN
 *     PARTIR NUNCA UN BLOQUE (un grupo de 5 va solo; 2+3 pueden ir juntos;
 *     individuales de a 5), los genera en UNA llamada a la IA y guarda el
 *     estimulo de cada bloque (una sola vez) mas sus preguntas dentro de una
 *     transaccion: o se guarda el paquete completo o nada. Si el paquete
 *     falla, no queda un grupo a medias y el reintento retoma el mismo paquete.
 *
 * Deficit: si un bloque devuelve menos preguntas que las planeadas (o alguna
 * repite un enunciado ya generado) se acepta lo recibido, los bloques que
 * siguen corren su firstsortorder para no dejar huecos y se agregan al final
 * bloques individuales de relleno hasta completar el total. Si devuelve de mas
 * se recorta. El intento pasa a 'ready' solo cuando ya no queda ningun bloque
 * pendiente y hay questionsperattempt preguntas.
 *
 * Intentos anteriores a los bloques (con preguntas y sin bloques): el diseno
 * cubre solo lo que falta y sus bloques reservan el orden a continuacion de
 * las preguntas existentes.
 *
 * UN SOLO PAQUETE POR EJECUCION (bug real corregido, ver avance_saberpro_rag.md
 * 2026-09-24): con gemini_client::post_json() pudiendo tardar hasta ~92s por
 * llamada, dos llamadas lentas seguidas superan el limite de ejecucion (se
 * confirmo "Fatal error: Maximum execution time of 120 seconds exceeded" a
 * mitad de un lote). Un fatal por timeout NO es un \Throwable capturable, asi
 * que nuestro manejo de diferimiento nunca corre y core reencola la tarea con
 * su backoff generico, sin mensaje visible ni notificacion. Por eso cada
 * ejecucion hace exactamente un paso (un diseno, o un paquete) y se reencola
 * a si misma para el siguiente (queue_next_batch()).
 *
 * Resiliencia tipo "cola" (igual que local_saberpro_rag\task\ingest_document,
 * a pedido explicito del usuario): un fallo transitorio (cuota agotada, o
 * cualquier otro error tras agotar los reintentos cortos de
 * gemini_client::post_json()) NO deja el intento en error de inmediato - se
 * difiere una tarea nueva (unos minutos despues para errores genericos, hasta
 * el reinicio de cuota si es 429) y el intento sigue en 'pending'. El
 * estudiante puede cerrar la pestana: cuando el intento llegue a 'ready' (o se
 * agoten MAX_DEFER_ATTEMPTS reintentos y quede en 'error') se le manda una
 * notificacion de Moodle (ver db/messages.php). Los errores de configuracion
 * (sin agente, sin recursos, sin evidencias) no se arreglan solos: esos si
 * dejan el intento en error de inmediato, con un mensaje legible.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class generate_questions extends \core\task\adhoc_task {

    /** @var int Preguntas por llamada a la IA. Un bloque nunca se parte: un grupo de 5 va solo. */
    const MAX_PREGUNTAS_POR_LLAMADA = 5;

    /**
     * @var int Cuantas veces se difiere un paso ante un error NO relacionado con cuota, antes de rendirse.
     * Subido de 5 a 30 tras confirmar en un caso real que la sobrecarga de Gemini ("high demand" / timeouts
     * de conexion) puede sostenerse mas de una hora - con 5 intentos x 120s (10 minutos) el sistema se rendia
     * mucho antes de que la sobrecarga bajara, dejando el intento en error sin haber podido nunca terminar,
     * aunque el problema fuera puramente externo y temporal. 30 intentos x GENERIC_RETRY_DELAY_SECS da varias
     * horas de paciencia real antes de rendirse - suficiente margen sobre lo observado.
     */
    const MAX_DEFER_ATTEMPTS = 30;

    /** @var int Segundos de espera antes de reintentar un paso tras un error generico (no cuota). */
    const GENERIC_RETRY_DELAY_SECS = 180;

    /** @var float Dominio por debajo del cual una evidencia cuenta como debil del estudiante. */
    const WEAK_MASTERY = 0.6;

    /**
     * @var string[] Errores de configuracion del motor: no se arreglan esperando, asi que no se difieren.
     */
    const CONFIG_ERRORS = ['noactiveagent', 'noevidenciasforcompetency', 'nodistractorsforcompetency', 'noresourcesforagent',
        'noresourcesforlevel'];

    /**
     * @return void
     */
    public function execute() {
        // Red de seguridad adicional (ver docblock de la clase): en CLI real
        // esto es un no-op (core_php_time_limit::raise() no hace nada si
        // CLI_SCRIPT esta definido, que ya trae limite infinito por
        // defecto), pero cubre cualquier entorno donde este proceso NO
        // corra realmente bajo el SAPI de CLI (ej. algun wrapper que invoque
        // php-cgi) y por eso si respete max_execution_time del php.ini. Un
        // solo paso ya deberia bastar de sobra, esto es solo margen extra.
        \core_php_time_limit::raise(300);

        $data = $this->get_custom_data();
        $attemptid = (int) ($data->attemptid ?? 0);
        $deferattempt = (int) ($data->deferattempt ?? 0);

        if ($attemptid <= 0) {
            mtrace('mod_saberpro: generate_questions sin attemptid valido, se omite.');
            return;
        }

        // Evita que dos ejecuciones procesen el MISMO intento a la vez (ej.
        // una tarea diferida que cron dispara justo cuando alguien tambien
        // la forzo a mano) - sin esto, ambas leen "van N generadas" al mismo
        // tiempo y chocan al insertar el mismo sortorder, dejando un error
        // crudo de SQL en vez de diferir con un mensaje legible (confirmado
        // con un caso real). timeout=0: si otra ejecucion ya tiene el
        // candado, no vale la pena esperarla - esa otra terminara el trabajo
        // o difiere un intento nuevo por su cuenta.
        $lockfactory = \core\lock\lock_config::get_lock_factory('mod_saberpro_generate_questions');
        $lock = $lockfactory->get_lock('attempt_' . $attemptid, 0);
        if (!$lock) {
            mtrace("mod_saberpro: intento {$attemptid} ya se esta procesando en otra ejecucion, se omite esta.");
            return;
        }

        try {
            $this->execute_locked($attemptid, $deferattempt);
        } finally {
            $lock->release();
        }
    }

    /**
     * Cuerpo real de execute(), ya con el candado del intento adquirido.
     *
     * @param int $attemptid
     * @param int $deferattempt
     * @return void
     */
    private function execute_locked(int $attemptid, int $deferattempt): void {
        global $DB;

        $attempt = $DB->get_record('saberpro_attempt', ['id' => $attemptid]);
        if (!$attempt) {
            mtrace("mod_saberpro: attempt id {$attemptid} ya no existe, se omite.");
            return;
        }
        if ($attempt->status !== 'pending') {
            // Una tarea rezagada de un intento que ya termino (o quedo en error): no hay nada que construir.
            mtrace("mod_saberpro: intento {$attemptid} esta en '{$attempt->status}', se omite.");
            return;
        }

        $saberpro = $DB->get_record('saberpro', ['id' => $attempt->saberproid], '*', MUST_EXIST);
        // V3: la competencia y el total son del intento (un reto es de una competencia de la actividad). Se pisan en
        // la copia en memoria de la actividad para que el resto de la tarea no cambie.
        if (!empty($attempt->competencytag)) {
            $saberpro->competencytag = $attempt->competencytag;
        }
        $total = (int) ($attempt->questionstotal ?: $saberpro->questionsperattempt);

        try {
            $blocks = $DB->get_records('saberpro_attempt_block', ['attemptid' => $attemptid], 'blockorder ASC');
            if (empty($blocks)) {
                $this->step_design($attempt, $saberpro, $total);
            } else {
                $this->step_generate($attempt, $saberpro, $total, $blocks);
            }

        } catch (quota_exceeded_exception $e) {
            // Igual que ingest_document: no es un fallo real del pipeline,
            // se agoto la cuota diaria. Se difiere sin limite de intentos
            // (la cuota SI se va a liberar manana) hasta el reinicio.
            $retrytime = self::next_quota_reset_time();
            mtrace("mod_saberpro: cuota de Gemini agotada, intento {$attemptid} se retoma "
                . userdate($retrytime) . '.');
            $this->defer_remaining($attempt, $deferattempt, $retrytime,
                get_string('quotadeferredattempt', 'mod_saberpro', userdate($retrytime)));

        } catch (\Throwable $e) {
            if ($e instanceof \moodle_exception && in_array($e->errorcode, self::CONFIG_ERRORS, true)) {
                mtrace("mod_saberpro: intento {$attemptid} - error de configuracion del motor: {$e->getMessage()}");
                $this->mark_error_and_notify($attempt, $saberpro, $e->getMessage());

            } else if ($deferattempt < self::MAX_DEFER_ATTEMPTS) {
                $retrytime = time() + self::GENERIC_RETRY_DELAY_SECS;
                mtrace("mod_saberpro: intento {$attemptid} - el paso fallo ({$e->getMessage()}), "
                    . 'se reintenta en ' . self::GENERIC_RETRY_DELAY_SECS . 's (intento diferido '
                    . ($deferattempt + 1) . '/' . self::MAX_DEFER_ATTEMPTS . ').');
                $this->defer_remaining($attempt, $deferattempt + 1, $retrytime, $e->getMessage());

            } else {
                mtrace("mod_saberpro: intento {$attemptid} - se agotaron los " . self::MAX_DEFER_ATTEMPTS
                    . ' reintentos diferidos, queda en error: ' . $e->getMessage());
                $this->mark_error_and_notify($attempt, $saberpro, $e->getMessage());
            }
        }
    }

    // ------------------------------------------------------------------
    // Paso A: diseno
    // ------------------------------------------------------------------

    /**
     * Disena el examen y reserva todos sus bloques. No genera preguntas.
     *
     * @param \stdClass $attempt
     * @param \stdClass $saberpro
     * @param int $total Preguntas configuradas en la actividad.
     * @return void
     */
    private function step_design(\stdClass $attempt, \stdClass $saberpro, int $total): void {
        global $DB;

        // Intento anterior a los bloques con preguntas ya generadas: el diseno cubre solo lo que falta y sus
        // bloques reservan el orden a continuacion de esas preguntas.
        $existing = $DB->count_records('saberpro_attempt_item', ['attemptid' => $attempt->id]);
        if ($existing >= $total) {
            $this->sync_progress($attempt, $existing);
            $this->mark_ready_and_notify($attempt, $saberpro);
            return;
        }
        $missing = $total - $existing;

        mtrace("mod_saberpro: intento {$attempt->id} - disenando el examen ({$missing} pregunta(s) de "
            . "'{$saberpro->competencytag}')...");

        $design = rag_orchestrator::design_attempt(
            $saberpro->competencytag,
            $missing,
            $this->weak_evidence_ids((int) $attempt->userid, $saberpro->competencytag, $total),
            false,
            true,
            null,
            (string) $attempt->examlevel,
            (string) $attempt->dificultad
        );

        $transaction = $DB->start_delegated_transaction();
        try {
            $sortorder = $existing;
            $now = time();
            foreach ($design as $i => $bloque) {
                $DB->insert_record('saberpro_attempt_block', (object) [
                    'attemptid' => $attempt->id,
                    'competencytag' => $saberpro->competencytag,
                    'blockorder' => $i + 1,
                    'tipo' => $bloque['tipo'],
                    'recurso' => $bloque['recurso'],
                    'questioncount' => (int) $bloque['cantidad'],
                    'firstsortorder' => $sortorder,
                    'plan' => self::json($bloque['plan']),
                    'estimulo' => null,
                    'status' => 'pending',
                    'timecreated' => $now,
                ]);
                $sortorder += (int) $bloque['cantidad'];
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }

        mtrace('mod_saberpro: diseno guardado (' . count($design) . ' bloque(s) reservados).');
        $this->queue_next_batch((int) $attempt->id);
    }

    // ------------------------------------------------------------------
    // Paso B: generacion de un paquete de bloques
    // ------------------------------------------------------------------

    /**
     * Genera y guarda el siguiente paquete de bloques pendientes.
     *
     * @param \stdClass $attempt
     * @param \stdClass $saberpro
     * @param int $total
     * @param \stdClass[] $blocks Todos los bloques del intento, por blockorder.
     * @return void
     */
    private function step_generate(\stdClass $attempt, \stdClass $saberpro, int $total, array $blocks): void {
        global $DB;

        $items = $DB->get_records('saberpro_attempt_item', ['attemptid' => $attempt->id], 'sortorder', 'id, questionpayload');
        $pending = array_values(array_filter($blocks, static fn(\stdClass $b): bool => $b->status === 'pending'));

        if (empty($pending)) {
            // Todos los bloques ya estan resueltos. Si el total esta completo, el intento esta listo; si no
            // (por ejemplo una tarea que murio justo despues de un deficit), se completa con relleno.
            if (count($items) >= $total) {
                $this->sync_progress($attempt, count($items));
                $this->mark_ready_and_notify($attempt, $saberpro);
                return;
            }
            $this->add_filler($attempt, $saberpro, $blocks, $total - count($items), $total);
            $this->queue_next_batch((int) $attempt->id);
            return;
        }

        $package = self::pack_blocks($pending);
        $packagequestions = array_sum(array_map(static fn(\stdClass $b): int => (int) $b->questioncount, $package));
        mtrace("mod_saberpro: intento {$attempt->id} - generando " . count($package) . ' bloque(s) ('
            . "{$packagequestions} pregunta(s)); llevan " . count($items) . "/{$total} guardadas.");

        // Exclusiones entre paquetes: los enunciados y los temas de estimulo ya generados.
        $seen = [];
        $enunciados = [];
        foreach ($items as $item) {
            $payload = json_decode($item->questionpayload, true) ?? [];
            $enunciado = trim((string) ($payload['enunciado'] ?? ''));
            if ($enunciado !== '') {
                $enunciados[] = $enunciado;
                $seen[self::normalize_enunciado($enunciado)] = true;
            }
        }
        $temas = [];
        foreach ($blocks as $b) {
            if ($b->status === 'generated') {
                $plan = json_decode((string) $b->plan, true) ?? [];
                if (!empty($plan['tema'])) {
                    $temas[] = $plan['tema'];
                }
            }
        }

        $specs = [];
        foreach ($package as $block) {
            $specs[] = [
                'recurso' => $block->recurso,
                'tipo' => $block->tipo,
                'cantidad' => (int) $block->questioncount,
                'plan' => json_decode((string) $block->plan, true) ?? [],
            ];
        }

        $results = rag_orchestrator::generate_blocks(
            $saberpro->competencytag,
            $specs,
            ['enunciados' => $enunciados, 'temas' => $temas],
            (string) $attempt->examlevel
        );

        $this->persist_package($attempt, $saberpro, $total, $blocks, $pending, $package, $results, $seen);
    }

    /**
     * Guarda el resultado de un paquete: o se guarda COMPLETO o no se guarda nada. Aplica el recorte de
     * preguntas de mas, descarta enunciados repetidos, resuelve el deficit (corre el orden reservado de los bloques
     * que siguen y agrega bloques de relleno al final) y deja el intento en 'ready' o encola el siguiente paquete.
     *
     * Es un metodo aparte de step_generate() para poder probarlo con resultados fabricados (un bloque que devuelve
     * menos preguntas, un enunciado repetido) sin llamar a la IA.
     *
     * @param \stdClass $attempt
     * @param \stdClass $saberpro
     * @param int $total
     * @param \stdClass[] $blocks Todos los bloques del intento.
     * @param \stdClass[] $pending Los pendientes, en orden.
     * @param \stdClass[] $package Los bloques de este paquete (los primeros pendientes).
     * @param array $results Un resultado por bloque del paquete, en el mismo orden: estimulo + preguntas.
     * @param array $seen Enunciados normalizados que ya existen en el intento (clave = enunciado normalizado).
     * @return void
     */
    private function persist_package(\stdClass $attempt, \stdClass $saberpro, int $total, array $blocks, array $pending,
            array $package, array $results, array $seen): void {
        global $DB;

        // --- Preparar lo que se va a guardar (sin tocar la base todavia) ---
        $accepted = [];
        $deficit = 0;
        foreach ($package as $i => $block) {
            $planned = (int) $block->questioncount;
            $kept = [];
            foreach ($results[$i]['preguntas'] as $question) {
                if (count($kept) >= $planned) {
                    break; // Devolvio de mas: se recorta.
                }
                $norm = self::normalize_enunciado((string) $question['enunciado']);
                if ($norm !== '' && isset($seen[$norm])) {
                    mtrace('mod_saberpro: pregunta duplicada detectada y omitida (ya se habia generado '
                        . 'una igual en este intento).');
                    continue;
                }
                $seen[$norm] = true;
                $kept[] = $question;
            }
            $accepted[$i] = $kept;
            $deficit += $planned - count($kept);
        }

        $lastpackageorder = (int) end($package)->blockorder;
        $laterpending = array_values(array_filter($pending, static fn(\stdClass $b): bool => (int) $b->blockorder > $lastpackageorder));
        $totalblocks = count($blocks);

        // Deficit: se aceptan las preguntas recibidas y se agregan bloques individuales de relleno al final
        // (sin llamar a la IA para disenarlos: evidencias en ronda). Con un tope de bloques por si el modelo
        // devolviera de menos una y otra vez.
        $filler = [];
        if ($deficit > 0 && $totalblocks < 2 * $total + 5) {
            $filler = rag_orchestrator::design_attempt(
                $saberpro->competencytag,
                $deficit,
                $this->weak_evidence_ids((int) $attempt->userid, $saberpro->competencytag, $total),
                true,
                false,
                null,
                (string) $attempt->examlevel,
                (string) $attempt->dificultad
            );
        }

        // --- Guardar el paquete completo o nada ---
        $transaction = $DB->start_delegated_transaction();
        try {
            $nextsort = (int) reset($package)->firstsortorder;
            $saved = 0;
            foreach ($package as $i => $block) {
                $kept = $accepted[$i];
                $estimulo = $results[$i]['estimulo'];

                $DB->update_record('saberpro_attempt_block', (object) [
                    'id' => $block->id,
                    'firstsortorder' => $nextsort,
                    'questioncount' => count($kept),
                    'estimulo' => $estimulo === null ? null : self::json($estimulo),
                    'status' => empty($kept) ? 'skipped' : 'generated',
                ]);

                foreach ($kept as $question) {
                    $DB->insert_record('saberpro_attempt_item', (object) [
                        'attemptid' => $attempt->id,
                        'blockid' => $block->id,
                        'competencytag' => $saberpro->competencytag,
                        'sortorder' => $nextsort++,
                        'questionpayload' => self::json($question),
                        'evidenciaid' => (int) ($question['evidenciaid'] ?? 0),
                        'dificultad' => isset($question['dificultad']) ? (int) $question['dificultad'] : null,
                        'chosenoption' => null,
                        'iscorrect' => null,
                        'tipoerrorseleccionado' => null,
                        'skipped' => 0,
                        'timeanswered' => null,
                    ]);
                    $saved++;
                }
            }

            // Los bloques que siguen corren su orden reservado tanto como falto en este paquete (sin huecos).
            $cursor = $nextsort;
            foreach ($laterpending as $later) {
                $DB->set_field('saberpro_attempt_block', 'firstsortorder', $cursor, ['id' => $later->id]);
                $cursor += (int) $later->questioncount;
            }

            $blockorder = (int) max(array_map(static fn(\stdClass $b): int => (int) $b->blockorder, $blocks));
            foreach ($filler as $bloque) {
                $DB->insert_record('saberpro_attempt_block', (object) [
                    'attemptid' => $attempt->id,
                    'competencytag' => $saberpro->competencytag,
                    'blockorder' => ++$blockorder,
                    'tipo' => $bloque['tipo'],
                    'recurso' => $bloque['recurso'],
                    'questioncount' => (int) $bloque['cantidad'],
                    'firstsortorder' => $cursor,
                    'plan' => self::json($bloque['plan']),
                    'estimulo' => null,
                    'status' => 'pending',
                    'timecreated' => time(),
                ]);
                $cursor += (int) $bloque['cantidad'];
            }

            $generated = $DB->count_records('saberpro_attempt_item', ['attemptid' => $attempt->id]);
            $DB->set_field('saberpro_attempt', 'questionsgenerated', $generated, ['id' => $attempt->id]);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }

        mtrace("mod_saberpro: paquete guardado ({$saved} pregunta(s), {$generated}/{$total} en total"
            . ($deficit > 0 ? ", deficit {$deficit}" : '') . ').');

        $stillpending = !empty($laterpending) || !empty($filler);
        if ($stillpending) {
            $this->queue_next_batch((int) $attempt->id);
        } else {
            $attempt->questionsgenerated = $generated;
            $this->mark_ready_and_notify($attempt, $saberpro);
        }
    }

    /**
     * Agrega bloques individuales de relleno al final del examen (sin IA de diseno).
     *
     * @param \stdClass $attempt
     * @param \stdClass $saberpro
     * @param \stdClass[] $blocks Bloques existentes.
     * @param int $missing Preguntas que faltan.
     * @param int $total
     * @return void
     */
    private function add_filler(\stdClass $attempt, \stdClass $saberpro, array $blocks, int $missing, int $total): void {
        global $DB;

        if (count($blocks) >= 2 * $total + 5) {
            // Tope de bloques: el modelo devolvio de menos una y otra vez. El intento termina con lo que hay.
            mtrace("mod_saberpro: intento {$attempt->id} - tope de bloques alcanzado, se cierra con lo generado.");
            $count = $DB->count_records('saberpro_attempt_item', ['attemptid' => $attempt->id]);
            $this->sync_progress($attempt, $count);
            $this->mark_ready_and_notify($attempt, $saberpro);
            return;
        }

        $design = rag_orchestrator::design_attempt(
            $saberpro->competencytag,
            $missing,
            $this->weak_evidence_ids((int) $attempt->userid, $saberpro->competencytag, $total),
            true,
            false,
            null,
            (string) $attempt->examlevel,
            (string) $attempt->dificultad
        );

        $blockorder = (int) max(array_map(static fn(\stdClass $b): int => (int) $b->blockorder, $blocks));
        $sortorder = $DB->count_records('saberpro_attempt_item', ['attemptid' => $attempt->id]);
        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($design as $bloque) {
                $DB->insert_record('saberpro_attempt_block', (object) [
                    'attemptid' => $attempt->id,
                    'competencytag' => $saberpro->competencytag,
                    'blockorder' => ++$blockorder,
                    'tipo' => $bloque['tipo'],
                    'recurso' => $bloque['recurso'],
                    'questioncount' => (int) $bloque['cantidad'],
                    'firstsortorder' => $sortorder,
                    'plan' => self::json($bloque['plan']),
                    'estimulo' => null,
                    'status' => 'pending',
                    'timecreated' => time(),
                ]);
                $sortorder += (int) $bloque['cantidad'];
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
        mtrace("mod_saberpro: intento {$attempt->id} - {$missing} pregunta(s) de relleno reservadas.");
    }

    /**
     * Elige los bloques pendientes que van juntos en una llamada: en orden,
     * mientras quepan MAX_PREGUNTAS_POR_LLAMADA preguntas, sin partir nunca un
     * bloque (un grupo de 5 va solo; 2+3 pueden ir juntos; individuales de a 5).
     * Siempre devuelve al menos un bloque, aunque por si solo excediera el tope.
     *
     * @param \stdClass[] $pending Bloques pendientes, en orden.
     * @return \stdClass[]
     */
    private static function pack_blocks(array $pending): array {
        $package = [];
        $questions = 0;
        foreach ($pending as $block) {
            $count = (int) $block->questioncount;
            if (!empty($package) && $questions + $count > self::MAX_PREGUNTAS_POR_LLAMADA) {
                break;
            }
            $package[] = $block;
            $questions += $count;
        }
        return $package;
    }

    // ------------------------------------------------------------------
    // Cola, diferimiento y notificaciones
    // ------------------------------------------------------------------

    /**
     * Este paso se guardo bien pero todavia falta trabajo - reencola una tarea
     * nueva para el SIGUIENTE paso, para correr cuanto antes (nextruntime =
     * ahora mismo, no es un reintento por fallo, es solo continuar el
     * trabajo). deferattempt se deja en 0 a proposito: ese contador es
     * unicamente para reintentos tras un fallo real, no tiene sentido
     * consumirlo por avanzar con exito.
     *
     * @param int $attemptid
     */
    private function queue_next_batch(int $attemptid): void {
        $task = new self();
        $task->set_custom_data(['attemptid' => $attemptid]);
        $task->set_next_run_time(time());
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Deja el intento en 'pending' (con lo ya guardado, si algun paquete
     * alcanzo a quedar) y encola una tarea nueva para retomarlo mas tarde. El
     * estudiante puede cerrar la pestana sin perder nada: al retomar,
     * execute() vuelve a leer los bloques reales desde la BD y continua
     * justo donde quedo.
     *
     * @param \stdClass $attempt
     * @param int $deferattempt Contador de reintentos diferidos ya usados (se pasa +1 para errores genericos).
     * @param int $nextruntime Timestamp unix de cuando reintentar.
     * @param string $detailmessage Detalle tecnico legible del motivo del ultimo diferimiento (informativo).
     */
    private function defer_remaining(\stdClass $attempt, int $deferattempt, int $nextruntime, string $detailmessage): void {
        global $DB;

        $attempt->errormessage = $detailmessage;
        $DB->update_record('saberpro_attempt', $attempt);

        $task = new self();
        $task->set_custom_data(['attemptid' => (int) $attempt->id, 'deferattempt' => $deferattempt]);
        $task->set_next_run_time($nextruntime);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * @param \stdClass $attempt
     * @param int $generated Preguntas guardadas hasta ahora.
     */
    private function sync_progress(\stdClass $attempt, int $generated): void {
        global $DB;
        $attempt->questionsgenerated = $generated;
        $DB->set_field('saberpro_attempt', 'questionsgenerated', $generated, ['id' => $attempt->id]);
    }

    /**
     * Evidencias donde el estudiante tiene el dominio mas bajo (de la mas
     * debil a la mas fuerte), leidas de SU tabla saberpro_skill_profile - el
     * motor externo no puede leerla (regla de no-SQL-cruzado), asi que se las
     * pasa el llamador. Solo cuentan las de dominio bajo (< WEAK_MASTERY): una
     * evidencia dominada no debe marcarse prioritaria.
     *
     * @param int $userid
     * @param string $competencytag
     * @param int $limit
     * @return int[]
     */
    private function weak_evidence_ids(int $userid, string $competencytag, int $limit): array {
        global $DB;

        $profiles = $DB->get_records_select(
            'saberpro_skill_profile',
            'userid = ? AND competencytag = ? AND masterylevel < ?',
            [$userid, $competencytag, self::WEAK_MASTERY],
            'masterylevel ASC',
            'id, evidenciaid',
            0,
            max(1, $limit)
        );
        return array_map(static fn(\stdClass $p): int => (int) $p->evidenciaid, array_values($profiles));
    }

    /**
     * @param \stdClass $attempt
     * @param \stdClass $saberpro
     */
    private function mark_ready_and_notify(\stdClass $attempt, \stdClass $saberpro): void {
        global $DB;

        $attempt->status = 'ready';
        $attempt->errormessage = null;
        $DB->update_record('saberpro_attempt', $attempt);
        mtrace("mod_saberpro: intento {$attempt->id} listo.");

        $this->recycle_into_bank($attempt, $saberpro);

        try {
            $cm = get_coursemodule_from_instance('saberpro', $saberpro->id, $saberpro->course, false, IGNORE_MISSING);
            if (!$cm) {
                return;
            }
            $user = $DB->get_record('user', ['id' => $attempt->userid]);
            if (!$user) {
                return;
            }

            $url = new \moodle_url('/mod/saberpro/attempt.php', ['id' => $cm->id, 'attemptid' => $attempt->id]);
            $name = format_string($saberpro->name);

            $message = new \core\message\message();
            $message->component = 'mod_saberpro';
            $message->name = 'attemptready';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->subject = get_string('notifready_subject', 'mod_saberpro', $name);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessage = get_string('notifready_body', 'mod_saberpro', $name);
            $message->fullmessagehtml = \html_writer::tag('p', get_string('notifready_body', 'mod_saberpro', $name));
            $message->smallmessage = get_string('notifready_subject', 'mod_saberpro', $name);
            $message->notification = 1;
            $message->contexturl = $url->out(false);
            $message->contexturlname = get_string('startattempt', 'mod_saberpro');
            message_send($message);

        } catch (\Throwable $e) {
            // Una notificacion fallida (ej. correo mal configurado) nunca
            // debe hacer parecer que la generacion misma fallo - el intento
            // ya quedo 'ready' arriba, eso es lo que importa.
            mtrace("mod_saberpro: no se pudo enviar la notificacion de intento listo: {$e->getMessage()}");
        }
    }

    /**
     * Lleva al banco lo que genero este reto (plan v3): lo que la IA produce para un estudiante queda disponible para
     * todos y abarata la ruta. Sin validar (decision del usuario); el banco descarta copias exactas y limpia las citas
     * a letras. Las filas del intento quedan apuntando al banco (asi ese estudiante ya los cuenta como vistos). Nunca
     * hace fallar el intento: si algo sale mal, solo se registra.
     *
     * @param \stdClass $attempt
     * @param \stdClass $saberpro
     * @return void
     */
    private function recycle_into_bank(\stdClass $attempt, \stdClass $saberpro): void {
        global $DB;

        try {
            $blocks = $DB->get_records('saberpro_attempt_block', ['attemptid' => $attempt->id, 'status' => 'generated'],
                'blockorder');
            if (empty($blocks)) {
                return;
            }
            $items = $DB->get_records('saberpro_attempt_item', ['attemptid' => $attempt->id], 'sortorder');
            $byblock = [];
            foreach ($items as $item) {
                $byblock[(int) $item->blockid][] = $item;
            }
            $bloques = [];
            foreach ($blocks as $block) {
                if (empty($byblock[(int) $block->id])) {
                    continue;
                }
                $plan = json_decode((string) $block->plan, true) ?? [];
                $bloques[(int) $block->id] = [
                    'competencytag' => $saberpro->competencytag,
                    'nivel' => (string) $attempt->examlevel,
                    'tipo' => (string) $block->tipo,
                    'recurso' => (string) $block->recurso,
                    'tema' => (string) ($plan['tema'] ?? ''),
                    'estimulo' => json_decode((string) $block->estimulo, true),
                    'sourceref' => 'attemptblock:' . $block->id,
                    'items' => array_map(static fn(\stdClass $i): array => [
                        'evidenciaid' => (int) $i->evidenciaid,
                        'dificultad' => $i->dificultad,
                        'payload' => json_decode((string) $i->questionpayload, true) ?? [],
                    ], $byblock[(int) $block->id]),
                ];
            }
            $results = rag_orchestrator::bank_add_blocks($bloques, 'reto_ia');
            foreach ($results as $blockid => $result) {
                if ($result === null) {
                    continue;
                }
                $DB->set_field('saberpro_attempt_block', 'bankblockid', $result['blockid'], ['id' => $blockid]);
                foreach (array_values($byblock[$blockid]) as $k => $item) {
                    if (isset($result['itemids'][$k])) {
                        $DB->set_field('saberpro_attempt_item', 'bankitemid', $result['itemids'][$k], ['id' => $item->id]);
                    }
                }
            }
            mtrace("mod_saberpro: intento {$attempt->id} - " . count($results) . ' bloque(s) llevados al banco.');
        } catch (\Throwable $e) {
            mtrace("mod_saberpro: no se pudo llevar el intento {$attempt->id} al banco: {$e->getMessage()}");
        }
    }

    /**
     * @param \stdClass $attempt
     * @param \stdClass $saberpro
     * @param string $errormessage
     */
    private function mark_error_and_notify(\stdClass $attempt, \stdClass $saberpro, string $errormessage): void {
        global $DB;

        $attempt->status = 'error';
        $attempt->errormessage = $errormessage;
        $DB->update_record('saberpro_attempt', $attempt);

        try {
            $cm = get_coursemodule_from_instance('saberpro', $saberpro->id, $saberpro->course, false, IGNORE_MISSING);
            if (!$cm) {
                return;
            }
            $user = $DB->get_record('user', ['id' => $attempt->userid]);
            if (!$user) {
                return;
            }

            $url = new \moodle_url('/mod/saberpro/attempt.php', ['id' => $cm->id]);
            $name = format_string($saberpro->name);

            $message = new \core\message\message();
            $message->component = 'mod_saberpro';
            $message->name = 'attemptfailed';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->subject = get_string('notiffailed_subject', 'mod_saberpro', $name);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessage = get_string('notiffailed_body', 'mod_saberpro', $name);
            $message->fullmessagehtml = \html_writer::tag('p', get_string('notiffailed_body', 'mod_saberpro', $name));
            $message->smallmessage = get_string('notiffailed_subject', 'mod_saberpro', $name);
            $message->notification = 1;
            $message->contexturl = $url->out(false);
            $message->contexturlname = get_string('retryattempt', 'mod_saberpro');
            message_send($message);

        } catch (\Throwable $e) {
            mtrace("mod_saberpro: no se pudo enviar la notificacion de intento fallido: {$e->getMessage()}");
        }
    }

    /**
     * JSON para guardar en un campo de texto: sin escapar unicode (queda legible en la base) y sustituyendo bytes
     * invalidos en vez de fallar - un caracter raro de la IA no debe tumbar un paquete ya pagado.
     *
     * @param mixed $data
     * @return string
     */
    private static function json($data): string {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Normaliza un enunciado para comparar duplicados: minusculas, espacios
     * colapsados. No es deteccion de similitud semantica (eso necesitaria
     * embeddings, un costo que no se justifica para esto) - solo atrapa
     * repeticiones exactas o casi-exactas (misma pregunta con un espacio o
     * mayuscula distinta), que es el caso real que puede pasar entre paquetes.
     *
     * @param string $enunciado
     * @return string
     */
    private static function normalize_enunciado(string $enunciado): string {
        return trim(preg_replace('/\s+/', ' ', mb_strtolower($enunciado)));
    }

    /**
     * Calcula el proximo reinicio de cuota diaria de Google AI Studio
     * (medianoche hora del Pacifico, con 5 minutos de margen) - mismo
     * calculo que local_saberpro_rag\services\ingestion_service, duplicado
     * aqui deliberadamente (es una funcion pura de 3 lineas, no vale la pena
     * exponerla como metodo publico cruzando el limite entre plugins solo
     * por esto).
     *
     * @return int timestamp unix
     */
    private static function next_quota_reset_time(): int {
        try {
            $tz = new \DateTimeZone('America/Los_Angeles');
            $reset = new \DateTime('tomorrow midnight', $tz);
            $reset->modify('+5 minutes');
            return $reset->getTimestamp();
        } catch (\Throwable $e) {
            return time() + (6 * HOURSECS);
        }
    }
}
