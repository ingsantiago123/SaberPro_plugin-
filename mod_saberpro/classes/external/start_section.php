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
use mod_saberpro\local\grader;

/**
 * Abre un modulo de un examen por modulos: desde aqui corre su reloj. Si ya hay otro abierto, ese sigue (solo corre un
 * reloj a la vez). Los modulos se presentan en orden: solo se puede abrir el primero que siga pendiente.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class start_section extends external_api {

    /**
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'id del intento'),
        ]);
    }

    /**
     * @param int $attemptid
     * @return array
     */
    public static function execute(int $attemptid): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), ['attemptid' => $attemptid]);
        $attempt = $DB->get_record('saberpro_attempt', ['id' => $params['attemptid']], '*', MUST_EXIST);
        $saberpro = $DB->get_record('saberpro', ['id' => $attempt->saberproid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('saberpro', $saberpro->id, $saberpro->course, false, MUST_EXIST);

        $context = context_module::instance($cm->id);
        self::validate_context($context);
        \local_saberpro_rag\local\governance::guard('simulador.servicios', $context);
        if ((int) $attempt->userid !== (int) $USER->id) {
            throw new \moodle_exception('noaccess', 'mod_saberpro');
        }
        if ($attempt->status !== 'ready') {
            throw new \moodle_exception('attemptnotopen', 'mod_saberpro');
        }

        grader::close_overdue_for_attempt((int) $attempt->id);
        $next = $DB->get_records_select('saberpro_attempt_section', 'attemptid = ? AND status <> ?',
            [$attempt->id, grader::SECTION_CERRADA], 'sortorder', '*', 0, 1);
        if (empty($next)) {
            return ['sectionid' => 0];
        }
        $section = grader::start_section($attempt, reset($next));
        return ['sectionid' => (int) $section->id];
    }

    /**
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'sectionid' => new external_value(PARAM_INT, 'modulo abierto (0 si ya no quedan)'),
        ]);
    }
}
