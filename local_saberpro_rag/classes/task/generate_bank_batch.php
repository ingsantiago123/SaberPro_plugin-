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

defined('MOODLE_INTERNAL') || die();

use local_saberpro_rag\services\bank_generator;

/**
 * Tarea programada (cada 5 minutos): genera un lote de preguntas para el banco hasta que cada seccion (competencia x
 * nivel) llegue a su objetivo. Toda la logica vive en services\bank_generator; la tarea solo la dispara.
 *
 * La generacion se activa, pausa y configura en la pestana Banco del panel del motor; aqui no hay nada que editar.
 * Moodle no solapa dos ejecuciones de la misma tarea y el generador tiene ademas su propio candado.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class generate_bank_batch extends \core\task\scheduled_task {

    /**
     * @return string
     */
    public function get_name() {
        return get_string('task_generatebankbatch', 'local_saberpro_rag');
    }

    /**
     * @return void
     */
    public function execute() {
        \core_php_time_limit::raise(0);
        bank_generator::run_tick();
    }
}
