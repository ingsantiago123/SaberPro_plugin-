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
 * Trabajador de la ingesta (tarea adhoc sin datos): hace UNA unidad de trabajo (ingest_engine::run_unit) y, segun lo que esta
 * devuelva, encola la siguiente - ya, a una hora (ritmo por minuto, cuota, pausa) o ninguna. Una adhoc encolada por la
 * anterior arranca en la misma corrida del cron (Moodle vuelve a preguntar por la siguiente tarea en cada vuelta), asi que no
 * hay tiempo muerto entre lotes; una con hora futura duerme en la tabla sin ocupar al cron.
 *
 * Nunca lanza: los errores los maneja el motor con su propio contador (no los 12 reintentos de Moodle con espera de hasta 24 h)
 * y retry_until_success() es falso. Si la cadena muere (memoria, tiempo, reinicio del cron), task\ingest_watchdog la revive.
 * Solo hay una fila viva de esta clase a la vez (ver ingest_engine::queue_worker).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ingest_run extends \core\task\adhoc_task {

    /**
     * @return bool
     */
    public function retry_until_success(): bool {
        return false;
    }

    /**
     * @return void
     */
    public function execute() {
        \core_php_time_limit::raise(300);
        try {
            $next = ingest_engine::run_unit();
        } catch (\Throwable $e) {
            mtrace('local_saberpro_rag: ingest_run fallo: ' . get_class($e) . ': ' . $e->getMessage());
            $next = time() + MINSECS;
        }
        if ($next !== null) {
            ingest_engine::queue_worker((int) $next, $this->get_id());
        }
    }
}
