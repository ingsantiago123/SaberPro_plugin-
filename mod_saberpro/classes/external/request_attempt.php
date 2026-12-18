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

namespace mod_saberpro\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use context_module;
use mod_saberpro\local\assembler;
use mod_saberpro\local\route;
use mod_saberpro\local\simulacro;

/**
 * Pide (o retoma) un intento de un modo de la ruta: diagnostico, real, final (todas las competencias, por modulos),
 * corto, gimnasio o reto (una competencia). Un intento en curso del mismo modo y competencia se retoma; uno nuevo
 * solo se crea si la ruta lo permite (route::require_allowed, nunca se confia en la interfaz).
 *
 *  - Banco (todo menos el reto): se arma al instante y nace 'ready'.
 *  - Reto IA: se encola la generacion (generate_questions), como siempre.
 * Un candado por usuario y actividad evita que un doble clic cree dos intentos.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class request_attempt extends external_api {

    /**
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'course module id de la actividad saberpro'),
            'mode' => new external_value(PARAM_ALPHA, 'diagnostico | real | final | corto | gimnasio | reto; vacio = reto de la actividad clasica', VALUE_DEFAULT, ''),
            'competencytag' => new external_value(PARAM_ALPHANUMEXT, 'competencia (corto, gimnasio, reto)', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * @param int $cmid
     * @param string $mode
     * @param string $competencytag
     * @return array{attemptid:int}
     */
    public static function execute(int $cmid, string $mode = '', string $competencytag = ''): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(),
            ['cmid' => $cmid, 'mode' => $mode, 'competencytag' => $competencytag]);

        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid'], 'saberpro');
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        \local_saberpro_rag\local\governance::guard('simulador.servicios', $context);

        $saberpro = $DB->get_record('saberpro', ['id' => $cm->instance], '*', MUST_EXIST);
        $comps = simulacro::comps((int) $saberpro->id);
        $mode = $params['mode'];
        $tag = $params['competencytag'] !== '' ? $params['competencytag'] : null;

        // Actividad clasica sin modo: reto IA de su unica competencia.
        if ($mode === '') {
            $mode = simulacro::MODE_RETO;
            if ($tag === null) {
                $tag = (string) $saberpro->competencytag !== '' ? (string) $saberpro->competencytag : (array_key_first($comps) ?? null);
            }
        }
        if (simulacro::is_exam($mode)) {
            $tag = null;
        }

        $lock = \core\lock\lock_config::get_lock_factory('mod_saberpro_request')
            ->get_lock('attempt_' . $saberpro->id . '_' . $USER->id, 10);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            // Retomar el intento en curso del mismo modo y competencia.
            $select = 'saberproid = ? AND userid = ? AND mode = ? AND status IN (?, ?)';
            $sqlparams = [$saberpro->id, $USER->id, $mode, 'pending', 'ready'];
            if ($tag !== null) {
                $select .= ' AND competencytag = ?';
                $sqlparams[] = $tag;
            }
            $existing = $DB->get_records_select('saberpro_attempt', $select, $sqlparams, 'id DESC', 'id', 0, 1);
            if ($existing) {
                return ['attemptid' => (int) reset($existing)->id];
            }

            route::require_allowed($saberpro, $comps, (int) $USER->id, $mode, $tag);

            if ($mode !== simulacro::MODE_RETO) {
                $attemptid = assembler::create_bank_attempt($saberpro, $comps, (int) $USER->id, $mode, $tag);
                return ['attemptid' => $attemptid];
            }

            $total = (int) $saberpro->ruta === 1 ? (int) $saberpro->iasize : (int) $saberpro->questionsperattempt;
            $attemptid = $DB->insert_record('saberpro_attempt', (object) [
                'saberproid' => $saberpro->id,
                'userid' => $USER->id,
                'mode' => simulacro::MODE_RETO,
                'source' => simulacro::SOURCE_IA,
                'competencytag' => $tag,
                'status' => 'pending',
                'errormessage' => null,
                'questionsgenerated' => 0,
                'questionstotal' => max(1, $total),
                // Copia del nivel y la exigencia: cambiarlos despues no altera un intento en curso.
                'examlevel' => $saberpro->examlevel ?: 'pro',
                'dificultad' => $saberpro->dificultad ?: 'estandar',
                'timestarted' => time(),
                'timefinished' => null,
            ]);

            $task = new \mod_saberpro\task\generate_questions();
            $task->set_custom_data(['attemptid' => $attemptid]);
            \core\task\manager::queue_adhoc_task($task);

            return ['attemptid' => (int) $attemptid];
        } finally {
            $lock->release();
        }
    }

    /**
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'attemptid' => new external_value(PARAM_INT, 'id del intento (nuevo o retomado)'),
        ]);
    }
}
