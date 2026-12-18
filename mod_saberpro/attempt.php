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
 * Pantalla del intento. Todo el ciclo lo maneja amd/src/simulator_ui.js hablando con los web services; esta pagina
 * solo prepara el contenedor.
 *
 *  - attempt.php?id=CM&mode=MODO[&comp=TAG]: pide (o retoma) un intento de ese modo de la ruta.
 *  - attempt.php?id=CM&attemptid=N: abre un intento existente (continuar o revisar).
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use mod_saberpro\local\simulacro;

$id = required_param('id', PARAM_INT);
$mode = optional_param('mode', '', PARAM_ALPHA);
$comp = optional_param('comp', '', PARAM_ALPHANUMEXT);
$attemptid = optional_param('attemptid', 0, PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'saberpro');
$saberpro = $DB->get_record('saberpro', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);

$context = context_module::instance($cm->id);
// Gobernanza: presentar es funcion de estudiante (un administrador no la tiene por serlo).
\local_saberpro_rag\local\governance::guard('simulador.examen', $context);

$hubparams = ['id' => $cm->id];
$hub = !empty($saberpro->portada) ? new moodle_url('/course/view.php', ['id' => $course->id])
    : new moodle_url('/mod/saberpro/view.php', $hubparams);

if ($attemptid) {
    $attempt = $DB->get_record('saberpro_attempt', ['id' => $attemptid, 'saberproid' => $saberpro->id, 'userid' => $USER->id],
        '*', MUST_EXIST);
    $mode = (string) $attempt->mode;
    $comp = (string) ($attempt->competencytag ?? '');
    // Un modulo que vencio con la pestana cerrada se cierra ya, sin esperar la tarea.
    \mod_saberpro\local\grader::close_overdue_for_attempt((int) $attempt->id);
} else if ($mode === '' && (int) $saberpro->ruta === 1) {
    // Sin modo no hay nada que pedir: la ruta se elige en el tablero.
    redirect($hub);
}
if ($mode !== '' && !in_array($mode, simulacro::modes(), true)) {
    throw new moodle_exception('invalidmode', 'mod_saberpro');
}

$PAGE->set_url('/mod/saberpro/attempt.php', array_filter(['id' => $cm->id, 'mode' => $mode, 'comp' => $comp,
    'attemptid' => $attemptid]));
$title = $mode !== '' ? simulacro::mode_label($mode) . ($comp !== '' ? ' · ' . simulacro::label($comp) : '')
    : format_string($saberpro->name);
$PAGE->set_title($title);
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);
$PAGE->activityheader->set_description('');

// Formulas: el filtro de MathJax queda cargado si alguna competencia del intento usa formulas (simulator_ui.js
// inserta los textos despues y avisa a los filtros).
$tags = $comp !== '' ? [$comp] : array_keys(simulacro::comps((int) $saberpro->id));
foreach ($tags as $tag) {
    if (\local_saberpro_rag\services\rag_orchestrator::competency_uses_formulas((string) $tag)) {
        \filter_manager::instance()->setup_page_for_filters($PAGE, $context);
        break;
    }
}

// Diseno INCConnection Plus: el intento va dentro del shell de la plataforma, con el menu lateral contraido para que
// el examen tenga todo el ancho. simulator_ui.js usa las plantillas plus_* (data-plus).
if (\local_saberpro_rag\local\plus::setup_page($PAGE)) {
    $active = [
        simulacro::MODE_DIAGNOSTICO => 'diag',
        simulacro::MODE_FINAL => 'final',
        simulacro::MODE_RETO => 'reto',
        simulacro::MODE_REAL => 'real',
        simulacro::MODE_CORTO => 'train',
        simulacro::MODE_GIMNASIO => 'train',
    ][$mode] ?? 'home';
    $content = html_writer::div('', 'spp-attempt', [
        'id' => 'saberpro-attempt-container',
        'data-plus' => '1',
        'data-viewurl' => $hub->out(false),
        'data-attempturl' => (new moodle_url('/mod/saberpro/attempt.php', array_filter(['id' => $cm->id, 'mode' => $mode,
            'comp' => $comp])))->out(false),
        'data-courseurl' => (new moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
        'data-total' => (int) ($saberpro->ruta ? $saberpro->iasize : $saberpro->questionsperattempt),
        'data-strvalue' => get_string('valuecolumn', 'mod_saberpro'),
        'data-stroffline' => get_string('net_offline', 'mod_saberpro'),
        'data-strunsaved' => get_string('net_unsaved', 'mod_saberpro'),
        'data-strpendingfinish' => get_string('net_pendingfinish', 'mod_saberpro'),
    'data-stroffline' => get_string('net_offline', 'mod_saberpro'),
    'data-strunsaved' => get_string('net_unsaved', 'mod_saberpro'),
    'data-strpendingfinish' => get_string('net_pendingfinish', 'mod_saberpro'),
        'data-modelabel' => $mode !== '' ? simulacro::mode_label($mode) : '',
    ]);
    $PAGE->requires->js_call_amd('mod_saberpro/simulator_ui', 'init', [(int) $cm->id, $mode, $comp, (int) $attemptid]);
    \local_saberpro_rag\local\plus::render_page($content,
        \mod_saberpro\local\plusnav::for_user($saberpro, $cm, $active, ['collapsed' => true, 'title' => $title, 'calm' => true]));
    exit;
}

echo $OUTPUT->header();

// La raiz cambia de clase en modo preview (interfaz minima); apagado sigue siendo 'saberpro-app'.
echo html_writer::div('', \local_saberpro_rag\local\preview::root_class('saberpro-app'), [
    'id' => 'saberpro-attempt-container',
    'data-viewurl' => $hub->out(false),
    // "Hacer otro" vuelve a pedir el mismo modo y competencia (la ruta decide si se puede).
    'data-attempturl' => (new moodle_url('/mod/saberpro/attempt.php', array_filter(['id' => $cm->id, 'mode' => $mode,
        'comp' => $comp])))->out(false),
    'data-courseurl' => (new moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
    'data-total' => (int) ($saberpro->ruta ? $saberpro->iasize : $saberpro->questionsperattempt),
    'data-strvalue' => get_string('valuecolumn', 'mod_saberpro'),
    'data-modelabel' => $mode !== '' ? simulacro::mode_label($mode) : '',
]);

$PAGE->requires->js_call_amd('mod_saberpro/simulator_ui', 'init', [(int) $cm->id, $mode, $comp, (int) $attemptid]);

echo $OUTPUT->footer();
