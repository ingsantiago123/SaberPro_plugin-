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

use local_saberpro_rag\services\ingest_engine;

defined('MOODLE_INTERNAL') || die();

/**
 * Vigilante de la ingesta (tarea programada, cada minuto, muy barata): si hay documentos con trabajo y no hay un trabajador vivo
 * (task\ingest_run), encola uno. Asi una cadena que murio por memoria, por tiempo o por un reinicio del cron revive sola en un
 * minuto, y un documento subido o reanudado desde el panel arranca aunque nadie haya llamado al motor. Tambien borra las filas
 * agotadas de las tareas de la ingesta, que Moodle conserva 4 semanas.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ingest_watchdog extends \core\task\scheduled_task {

    /**
     * @return string
     */
    public function get_name() {
        return get_string('task_ingestwatchdog', 'local_saberpro_rag');
    }

    /**
     * @return void
     */
    public function execute() {
        global $DB;

        $DB->delete_records_select('task_adhoc',
            "component = :component AND attemptsavailable = 0 AND (classname LIKE :run OR classname LIKE :doc)",
            ['component' => 'local_saberpro_rag', 'run' => '%ingest_run', 'doc' => '%ingest_document']);
        // Solo se asegura de que haya un trabajador: uno dormido por el ritmo o por la cuota ya sabe a que hora despertar.
        ingest_engine::kick(false);
    }
}
