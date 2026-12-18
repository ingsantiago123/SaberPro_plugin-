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
 * Administracion de la actividad: el reporte global de sitio (todos los cursos de simulacro). La actividad no tiene
 * ajustes propios: el motor se configura en local_saberpro_rag.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$ADMIN->add('modsettings', new admin_category('modsaberprofolder', new lang_string('pluginname', 'mod_saberpro'),
    $module->is_enabled() === false));
$ADMIN->add('modsaberprofolder', new admin_externalpage(
    'mod_saberpro_globalreport',
    new lang_string('globalreport', 'mod_saberpro'),
    new moodle_url('/mod/saberpro/global_report.php'),
    'mod/saberpro:viewglobalreport'
));
$devpage = new admin_settingpage('mod_saberpro_dev', new lang_string('devmode', 'mod_saberpro'));
$devpage->add(new admin_setting_configcheckbox('mod_saberpro/devmode', new lang_string('devmode', 'mod_saberpro'),
    new lang_string('devmode_desc', 'mod_saberpro'), 0));
$ADMIN->add('modsaberprofolder', $devpage);
// Sin pagina de ajustes propia.
$settings = null;
