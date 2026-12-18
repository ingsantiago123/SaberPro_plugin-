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

/**
 * Web service / AJAX function registration, consumidas por
 * amd/src/simulator_ui.js. Patron identico al de
 * local_labcatalog_get_by_category (external_api + ajax => true), no el
 * patron ajax_*.php crudo de local_visorincca.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'mod_saberpro_request_attempt' => [
        'classname'    => 'mod_saberpro\external\request_attempt',
        'description'  => 'Crea o retoma un intento (diagnostico, real, final, corto, gimnasio o reto) para el usuario actual.',
        'type'         => 'write',
        'capabilities' => 'mod/saberpro:attempt',
        'ajax'         => true,
    ],
    'mod_saberpro_get_attempt_status' => [
        'classname'    => 'mod_saberpro\external\get_attempt_status',
        'description'  => 'Consulta el estado de un intento: modulos, bloques visibles y resultados ya revelados.',
        'type'         => 'read',
        'capabilities' => 'mod/saberpro:attempt',
        'ajax'         => true,
    ],
    'mod_saberpro_submit_answer' => [
        'classname'    => 'mod_saberpro\external\submit_answer',
        'description'  => 'Registra la respuesta de un estudiante a una pregunta del intento.',
        'type'         => 'write',
        'capabilities' => 'mod/saberpro:attempt',
        'ajax'         => true,
    ],
    'mod_saberpro_skip_item' => [
        'classname'    => 'mod_saberpro\external\skip_item',
        'description'  => 'Plan B de los estimulos visuales: marca un item como omitido cuando el navegador no logro renderizar su tabla/grafico, para no bloquear el intento.',
        'type'         => 'write',
        'capabilities' => 'mod/saberpro:attempt',
        'ajax'         => true,
    ],
    'mod_saberpro_start_section' => [
        'classname'    => 'mod_saberpro\external\start_section',
        'description'  => 'Abre el siguiente modulo de un examen por modulos (desde ahi corre su reloj).',
        'type'         => 'write',
        'capabilities' => 'mod/saberpro:attempt',
        'ajax'         => true,
    ],
    'mod_saberpro_finish_section' => [
        'classname'    => 'mod_saberpro\external\finish_section',
        'description'  => 'Cierra y califica el modulo abierto de un examen por modulos.',
        'type'         => 'write',
        'capabilities' => 'mod/saberpro:attempt',
        'ajax'         => true,
    ],
];
