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
 * Tablero del simulacro (el mismo que se ve en la pagina del curso): ruta y competencias del estudiante, o resumen
 * del curso para el docente. Funciona en cualquier formato de curso.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'saberpro');
$saberpro = $DB->get_record('saberpro', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);

$context = context_module::instance($cm->id);
require_capability('mod/saberpro:view', $context);

// "Usar como portada": mueve la actividad a la seccion General, que es la que abre Snap al entrar al curso.
if ($action === 'portada') {
    require_sesskey();
    require_capability('moodle/course:manageactivities', $context);
    $section0 = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 0], '*', MUST_EXIST);
    moveto_module($cm, $section0);
    $DB->set_field('saberpro', 'portada', 1, ['id' => $saberpro->id]);
    rebuild_course_cache($course->id, true);
    redirect(new moodle_url('/course/view.php', ['id' => $course->id]), get_string('portadamoved', 'mod_saberpro'), null,
        \core\output\notification::NOTIFY_SUCCESS);
}

$PAGE->set_url('/mod/saberpro/view.php', ['id' => $cm->id]);
$PAGE->set_title(format_string($saberpro->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);
$PAGE->activityheader->set_description('');

$event = \mod_saberpro\event\course_module_viewed::create([
    'objectid' => $saberpro->id,
    'context' => $context,
]);
$event->add_record_snapshot('course', $course);
$event->add_record_snapshot('saberpro', $saberpro);
$event->trigger();

// Diseno INCConnection Plus: el inicio va dentro del shell de la plataforma (menu lateral, barra superior, fondo).
if (\local_saberpro_rag\local\plus::setup_page($PAGE)) {
    $comps = \mod_saberpro\local\simulacro::comps((int) $saberpro->id);
    // Gobernanza: estudiante (presentar) o seguimiento del curso; nadie mas pasa de aqui.
    if (\local_saberpro_rag\local\governance::can('simulador.inicio', $context)) {
        $hubctx = \mod_saberpro\output\hub::student($saberpro, $cm, $comps, (int) $USER->id);
        $content = $OUTPUT->render_from_template('mod_saberpro/plus_hub_student',
            \mod_saberpro\output\hub::plus_student($hubctx, $saberpro));
        $shell = \mod_saberpro\local\plusnav::student($saberpro, $cm, 'home', $hubctx);
    } else if (\local_saberpro_rag\local\governance::can('curso.tablero', $context)) {
        $content = $OUTPUT->render_from_template('mod_saberpro/plus_hub_teacher',
            \mod_saberpro\output\hub::plus_teacher(\mod_saberpro\output\hub::teacher($saberpro, $cm, $comps), $saberpro));
        $shell = \mod_saberpro\local\plusnav::teacher($saberpro, $cm, 'home');
    } else {
        \local_saberpro_rag\local\governance::log('simulador.inicio', $context, 'denied');
        $content = $OUTPUT->render_from_template('mod_saberpro/plus_message', ['icon' => 'lock',
            'title' => format_string($saberpro->name), 'text' => get_string('noattemptcapability', 'mod_saberpro')]);
        $shell = \local_saberpro_rag\local\plus::shell([]);
    }
    \local_saberpro_rag\local\plus::render_page($content, $shell);
    exit;
}

$html = \mod_saberpro\output\hub::render($saberpro, $cm);

echo $OUTPUT->header();
if ($html === '') {
    echo html_writer::div(html_writer::div(get_string('noattemptcapability', 'mod_saberpro'), 'sp-notice'),
        \local_saberpro_rag\local\preview::root_class('saberpro-app'));
} else {
    echo $html;
}
echo $OUTPUT->footer();
