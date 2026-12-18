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
 * Detalle de un estudiante para el docente (v3): todas sus competencias en una pantalla. Por competencia: diagnostico,
 * final, dominio y practica; su dominio por evidencia (perfil), los errores que mas comete y sus intentos.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_saberpro_rag\services\rag_orchestrator;
use mod_saberpro\local\route;
use mod_saberpro\local\simulacro;
use mod_saberpro\output\hub;

$id = required_param('id', PARAM_INT);
$studentid = required_param('studentid', PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'saberpro');
$saberpro = $DB->get_record('saberpro', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, true, $cm);
$context = context_module::instance($cm->id);
// Gobernanza: ver el detalle de un estudiante queda en el registro (quien miro a quien).
\local_saberpro_rag\local\governance::guard('curso.estudiante', $context, ['estudiante' => $studentid]);

$student = core_user::get_user($studentid, '*', MUST_EXIST);
if (!is_enrolled(context_course::instance($course->id), $student)
        && !$DB->record_exists('saberpro_attempt', ['saberproid' => $saberpro->id, 'userid' => $studentid])) {
    throw new moodle_exception('nodataforstudent', 'mod_saberpro');
}
// Grupos separados: solo estudiantes de los grupos del docente.
if (groups_get_activity_groupmode($cm) == SEPARATEGROUPS && !has_capability('moodle/site:accessallgroups', $context)) {
    $shared = array_intersect(array_keys(groups_get_all_groups($course->id, $USER->id)),
        array_keys(groups_get_all_groups($course->id, $studentid)));
    if (empty($shared)) {
        throw new moodle_exception('noaccess', 'mod_saberpro');
    }
}

$PAGE->set_url('/mod/saberpro/report_student.php', ['id' => $cm->id, 'studentid' => $studentid]);
$PAGE->set_title(fullname($student) . ': ' . format_string($saberpro->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);
$PAGE->activityheader->set_description('');

$comps = simulacro::comps((int) $saberpro->id);
$state = route::state($saberpro, $comps, $studentid);

$profiles = [];
foreach ($DB->get_records('saberpro_skill_profile', ['userid' => $studentid]) as $p) {
    $profiles[$p->competencytag][(int) $p->evidenciaid] = $p;
}
$errorrows = $DB->get_recordset_sql("SELECT i.competencytag, i.tipoerrorseleccionado AS codigo, COUNT(1) AS n
                                       FROM {saberpro_attempt_item} i
                                       JOIN {saberpro_attempt} a ON a.id = i.attemptid
                                      WHERE a.userid = ? AND a.saberproid = ? AND i.tipoerrorseleccionado IS NOT NULL
                                   GROUP BY i.competencytag, i.tipoerrorseleccionado", [$studentid, $saberpro->id]);
$errors = [];
$codes = [];
foreach ($errorrows as $r) {
    $errors[$r->competencytag][$r->codigo] = (int) $r->n;
    $codes[] = $r->codigo;
}
$errorrows->close();
$errorinfo = rag_orchestrator::get_distractor_tipo_info($codes);

$cards = [];
$index = 0;
foreach ($state['comps'] as $tag => $c) {
    $s = $c['summary'];
    $evidencias = [];
    foreach (rag_orchestrator::get_competency_marco($tag) as $af) {
        foreach ($af['evidencias'] as $ev) {
            $p = $profiles[$tag][$ev['id']] ?? null;
            if (!$p) {
                continue;
            }
            $pct = (int) round(100 * (float) $p->masterylevel);
            $evidencias[] = [
                'label' => $ev['evidencia'],
                'pct' => $pct,
                'band' => hub::band($pct),
                'fraction' => (int) $p->timescorrect . '/' . (int) $p->timesattempted,
            ];
        }
    }
    usort($evidencias, static fn(array $a, array $b): int => $a['pct'] <=> $b['pct']);
    $comperrors = $errors[$tag] ?? [];
    arsort($comperrors);
    $cards[] = [
        'label' => $c['label'],
        'color' => simulacro::color($index++),
        'hasmastery' => $c['mastery'] !== null,
        'mastery' => (int) $c['mastery'],
        'masteryband' => hub::band($c['mastery']),
        'diag' => $s && $s->diagpct !== null ? $s->diagpct . '%' : '—',
        'final' => $s && $s->finalpct !== null ? $s->finalpct . '%' : '—',
        'practice' => $c['practice'],
        'retos' => $c['reto']['used'],
        'evidencias' => $evidencias,
        'hasevidencias' => !empty($evidencias),
        'errors' => array_map(static fn(string $codigo, int $n): array => [
            'label' => $errorinfo[$codigo]['nombre'] ?? $codigo, 'count' => $n,
        ], array_keys(array_slice($comperrors, 0, 3, true)), array_slice($comperrors, 0, 3, true)),
        'haserrors' => !empty($comperrors),
    ];
}

// Intentos del estudiante en esta actividad.
$attempts = [];
$rows = $DB->get_records_sql("SELECT a.id, a.mode, a.competencytag, a.status, a.timestarted, COUNT(i.id) AS total,
                                     SUM(CASE WHEN i.iscorrect = 1 THEN 1 ELSE 0 END) AS correct
                                FROM {saberpro_attempt} a
                           LEFT JOIN {saberpro_attempt_item} i ON i.attemptid = a.id AND i.skipped = 0
                               WHERE a.saberproid = ? AND a.userid = ?
                            GROUP BY a.id, a.mode, a.competencytag, a.status, a.timestarted
                            ORDER BY a.timestarted DESC", [$saberpro->id, $studentid], 0, 30);
foreach ($rows as $r) {
    $attempts[] = [
        'mode' => simulacro::mode_label((string) $r->mode),
        'comp' => $r->competencytag ? simulacro::label((string) $r->competencytag) : get_string('allcompetencies', 'mod_saberpro'),
        'date' => userdate((int) $r->timestarted, get_string('strftimedatetimeshort', 'langconfig')),
        'status' => get_string('attemptstatus_' . $r->status, 'mod_saberpro'),
        'done' => $r->status === 'completed',
        'pct' => $r->status === 'completed' ? simulacro::pct((int) $r->correct, (int) $r->total) : null,
        'fraction' => (int) $r->correct . '/' . (int) $r->total,
    ];
}

$templatecontext = [
    'name' => fullname($student),
    'initials' => core_text::strtoupper(core_text::substr($student->firstname, 0, 1) . core_text::substr($student->lastname, 0, 1)),
    'activity' => format_string($saberpro->name),
    'backurl' => (new moodle_url('/mod/saberpro/report.php', ['id' => $cm->id, 'tab' => 'estudiantes']))->out(false),
    'diagdone' => $state['diagnostic']['done'],
    'finaldone' => $state['final']['done'],
    'cards' => $cards,
    'attempts' => $attempts,
    'hasattempts' => !empty($attempts),
];

// Diseno INCConnection Plus: la ficha del estudiante dentro del shell de la plataforma.
if (\local_saberpro_rag\local\plus::setup_page($PAGE)) {
    $tags = array_keys($state['comps']);
    foreach ($templatecontext['cards'] as $i => $card) {
        $templatecontext['cards'][$i]['accent'] = \mod_saberpro\local\plusnav::comp_accent($i);
        $templatecontext['cards'][$i]['icon'] = \mod_saberpro\local\plusnav::comp_icon((string) ($tags[$i] ?? ''));
    }
    \local_saberpro_rag\local\plus::render_page(
        $OUTPUT->render_from_template('mod_saberpro/plus_report_student_page', $templatecontext),
        \mod_saberpro\local\plusnav::teacher($saberpro, $cm, 'students', ['title' => fullname($student)]));
    exit;
}

echo $OUTPUT->header();
echo \local_saberpro_rag\local\preview::apply(
    $OUTPUT->render_from_template('mod_saberpro/report_student_page', $templatecontext));
echo $OUTPUT->footer();
