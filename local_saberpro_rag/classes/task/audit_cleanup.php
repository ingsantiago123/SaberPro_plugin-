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

namespace local_saberpro_rag\task;

/**
 * Borra del registro de gobernanza lo que paso el tiempo de retencion (ajuste auditretention). Una vez al dia.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class audit_cleanup extends \core\task\scheduled_task {

    /**
     * @return string
     */
    public function get_name(): string {
        return get_string('task_auditcleanup', 'local_saberpro_rag');
    }

    /**
     * Borra las filas viejas.
     */
    public function execute(): void {
        $deleted = \local_saberpro_rag\local\governance::purge_old();
        mtrace('Registro de gobernanza: ' . $deleted . ' filas borradas.');
    }
}
