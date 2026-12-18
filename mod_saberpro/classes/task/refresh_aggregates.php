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

use mod_saberpro\local\aggregates;

/**
 * Recalcula los agregados del panel docente (saberpro_agg) de las actividades con movimiento desde el ultimo calculo.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class refresh_aggregates extends \core\task\scheduled_task {

    /**
     * @return string
     */
    public function get_name() {
        return get_string('task_refreshaggregates', 'mod_saberpro');
    }

    /**
     * @return void
     */
    public function execute() {
        \core_php_time_limit::raise(0);
        $ids = aggregates::stale_instances();
        foreach ($ids as $id) {
            aggregates::refresh($id);
        }
        mtrace('mod_saberpro: agregados recalculados en ' . count($ids) . ' actividad(es).');
    }
}
