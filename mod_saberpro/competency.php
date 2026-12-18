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
 * Detalle de una competencia para el estudiante: su dominio por afirmacion y evidencia, los errores que mas comete
 * (con la explicacion del tipo de error), su historial en la competencia y las acciones de practica.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_saberpro_rag\services\rag_orchestrator;
use mod_saberpro\local\route;
use mod_saberpro\local\simulacro;

$id = required_param('id', PARAM_INT);
$tag = required_param('comp', PARAM_ALPHANUMEXT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'saberpro');
$saberpro = $DB->get_record('saberpro', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, true, $cm);
$context = context_module::instance($cm->id);

// Gobernanza: el estudiante practica la competencia; quien hace seguimiento va al reporte de esa competencia.
if (!\local_saberpro_rag\local\governance::can('simulador.competencia', $context)) {
    \local_saberpro_rag\local\governance::guard('curso.competencia', $context);
    redirect(new moodle_url('/mod/saberpro/report.php', ['id' => $cm->id, 'tab' => 'competencias', 'comp' => $tag]));
}

$comps = simulacro::comps((int) $saberpro->id);
if (!isset($comps[$tag])) {
    throw new moodle_exception('invalidcompetency', 'mod_saberpro');
}

$PAGE->set_url('/mod/saberpro/competency.php', ['id' => $cm->id, 'comp' => $tag]);
$PAGE->set_title(simulacro::label($tag));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);
$PAGE->activityheader->set_description('');

$state = route::state($saberpro, $comps, (int) $USER->id);
$c = $state['comps'][$tag];
$s = $c['summary'];
$attempturl = static fn(array $params): string => (new moodle_url('/mod/saberpro/attempt.php', ['id' => $cm->id] + $params))->out(false);

// Dominio por afirmacion y evidencia.
$profiles = [];
foreach ($DB->get_records('saberpro_skill_profile', ['userid' => $USER->id, 'competencytag' => $tag]) as $p) {
    $profiles[(int) $p->evidenciaid] = $p;
}
$afirmaciones = [];
foreach (rag_orchestrator::get_competency_marco($tag) as $af) {
    $evidencias = [];
    $sum = 0;
    $n = 0;
    foreach ($af['evidencias'] as $ev) {
        $p = $profiles[$ev['id']] ?? null;
        $pct = $p ? (int) round(100 * (float) $p->masterylevel) : null;
        if ($pct !== null) {
            $sum += $pct;
            $n++;
        }
        $evidencias[] = [
            'label' => $ev['evidencia'],
            'haspct' => $pct !== null,
            'pct' => (int) $pct,
            'band' => \mod_saberpro\output\hub::band($pct),
            'attempts' => $p ? (int) $p->timesattempted : 0,
            'correct' => $p ? (int) $p->timescorrect : 0,
        ];
    }
    $avg = $n > 0 ? (int) round($sum / $n) : null;
    $afirmaciones[] = [
        'label' => $af['afirmacion'],
        'descripcion' => $af['descripcion'],
        'haspct' => $avg !== null,
        'pct' => (int) $avg,
        'band' => \mod_saberpro\output\hub::band($avg),
        'evidencias' => $evidencias,
    ];
}

// Errores que mas comete en esta competencia (todos, no solo el ultimo).
$errorrows = $DB->get_records_sql("SELECT i.tipoerrorseleccionado AS codigo, COUNT(1) AS n
                                     FROM {saberpro_attempt_item} i
                                     JOIN {saberpro_attempt} a ON a.id = i.attemptid
                                    WHERE a.userid = ? AND i.competencytag = ? AND i.tipoerrorseleccionado IS NOT NULL
                                 GROUP BY i.tipoerrorseleccionado
                                 ORDER BY COUNT(1) DESC", [$USER->id, $tag], 0, 5);
$errorinfo = rag_orchestrator::get_distractor_tipo_info(array_keys($errorrows));
$maxerrors = empty($errorrows) ? 1 : max(array_map(static fn($r): int => (int) $r->n, $errorrows));
$errors = [];
foreach ($errorrows as $codigo => $row) {
    $errors[] = [
        'label' => $errorinfo[$codigo]['nombre'] ?? $codigo,
        'description' => $errorinfo[$codigo]['descripcion'] ?? '',
        'count' => (int) $row->n,
        'width' => (int) round(100 * (int) $row->n / $maxerrors),
    ];
}

// Historial en la competencia (practicas de la competencia y modulos de examen).
$history = [];
$rows = $DB->get_records_sql("SELECT a.id, a.mode, a.status, a.timestarted, COUNT(i.id) AS total,
                                     SUM(CASE WHEN i.iscorrect = 1 THEN 1 ELSE 0 END) AS correct,
                                     SUM(CASE WHEN i.iscorrect IS NOT NULL THEN 1 ELSE 0 END) AS graded
                                FROM {saberpro_attempt} a
                                JOIN {saberpro_attempt_item} i ON i.attemptid = a.id AND i.skipped = 0 AND i.competencytag = ?
                               WHERE a.saberproid = ? AND a.userid = ? AND a.status <> ?
                            GROUP BY a.id, a.mode, a.status, a.timestarted
                            ORDER BY a.timestarted DESC", [$tag, $saberpro->id, $USER->id, 'error'], 0, 10);
foreach ($rows as $r) {
    $graded = (int) $r->graded === (int) $r->total && (int) $r->total > 0;
    $history[] = [
        'mode' => simulacro::mode_label((string) $r->mode),
        'date' => userdate((int) $r->timestarted, get_string('strftimedatetimeshort', 'langconfig')),
        'done' => $graded,
        'pct' => $graded ? simulacro::pct((int) $r->correct, (int) $r->total) : null,
        'fraction' => (int) $r->correct . '/' . (int) $r->total,
        'url' => $attempturl(['attemptid' => $r->id]),
    ];
}

$reto = $c['reto'];
$templatecontext = [
    'label' => simulacro::label($tag),
    'backurl' => (!empty($saberpro->portada) ? new moodle_url('/course/view.php', ['id' => $course->id])
        : new moodle_url('/mod/saberpro/view.php', ['id' => $cm->id]))->out(false),
    'hasmastery' => $c['mastery'] !== null,
    'mastery' => (int) $c['mastery'],
    'masteryband' => \mod_saberpro\output\hub::band($c['mastery']),
    'hasdiag' => $s && $s->diagpct !== null,
    'diagpct' => $s ? (int) $s->diagpct : 0,
    'hasfinal' => $s && $s->finalpct !== null,
    'finalpct' => $s ? (int) $s->finalpct : 0,
    'practice' => $c['practice'],
    'practicepct' => $s && (int) $s->practiceanswered > 0 ? simulacro::pct((int) $s->practicecorrect, (int) $s->practiceanswered) : null,
    'practiceopen' => $c['practiceopen'],
    'cortourl' => $c['corto'] ? $attempturl(['attemptid' => $c['corto']]) : $attempturl(['mode' => 'corto', 'comp' => $tag]),
    'gymurl' => $c['gimnasio'] ? $attempturl(['attemptid' => $c['gimnasio']]) : $attempturl(['mode' => 'gimnasio', 'comp' => $tag]),
    'retoavailable' => $reto['available'] || $reto['active'],
    'retourl' => $reto['active'] ? $attempturl(['attemptid' => $reto['active']]) : $attempturl(['mode' => 'reto', 'comp' => $tag]),
    'retoreason' => $reto['reason'],
    'afirmaciones' => $afirmaciones,
    'hasafirmaciones' => !empty($afirmaciones),
    'errors' => $errors,
    'haserrors' => !empty($errors),
    'history' => $history,
    'hashistory' => !empty($history),
];

// Diseno INCConnection Plus: la competencia dentro del shell de la plataforma.
if (\local_saberpro_rag\local\plus::setup_page($PAGE)) {
    $index = (int) array_search($tag, array_keys($comps), true);
    $templatecontext['accent'] = \mod_saberpro\local\plusnav::comp_accent($index);
    $templatecontext['icon'] = \mod_saberpro\local\plusnav::comp_icon($tag);
    foreach ($templatecontext['history'] as $i => $h) {
        $pct = $h['pct'];
        $templatecontext['history'][$i]['scoreclass'] = $pct === null || $pct >= 75 ? '' : ($pct >= 50
            ? 'inc-result__score--mid' : 'inc-result__score--low');
    }
    \local_saberpro_rag\local\plus::render_page(
        $OUTPUT->render_from_template('mod_saberpro/plus_competency_page', $templatecontext),
        \mod_saberpro\local\plusnav::student($saberpro, $cm, 'comp:' . $tag, null, ['title' => simulacro::label($tag)]));
    exit;
}

echo $OUTPUT->header();
echo \local_saberpro_rag\local\preview::apply(
    $OUTPUT->render_from_template('mod_saberpro/competency_page', $templatecontext));
echo $OUTPUT->footer();
