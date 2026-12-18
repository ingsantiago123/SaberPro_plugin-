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
 * Panel de resultados del simulacro (v3): todo el curso en un solo lugar, en tres pestanas.
 *
 *  - Resumen: cifras del curso, una fila por competencia (diagnostico, final, ganancia, dominio, en riesgo) y el mapa
 *    competencia x afirmacion.
 *  - Competencias: lo que mas fallan en una competencia (afirmaciones, evidencias, tipos de error, dificultad y las
 *    preguntas del banco con menos acierto).
 *  - Estudiantes: tabla paginada (una columna por competencia) con descarga.
 *
 * Escala: las cifras salen de saberpro_user_comp (una fila por estudiante y competencia) y de saberpro_agg
 * (agregados que recalcula la tarea refresh_aggregates). Con un grupo elegido (pocos estudiantes) los agregados se
 * calculan en vivo. Ninguna vista recorre todos los items del curso en una visita.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/tablelib.php');

use local_saberpro_rag\services\rag_orchestrator;
use mod_saberpro\local\aggregates;
use mod_saberpro\local\simulacro;
use mod_saberpro\output\hub;

$id = required_param('id', PARAM_INT);
$tab = optional_param('tab', 'resumen', PARAM_ALPHA);
$comp = optional_param('comp', '', PARAM_ALPHANUMEXT);
$scope = optional_param('scope', 'todos', PARAM_ALPHA);
$download = optional_param('download', '', PARAM_ALPHA);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'saberpro');
$saberpro = $DB->get_record('saberpro', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, true, $cm);
$context = context_module::instance($cm->id);
\local_saberpro_rag\local\governance::guard('curso.reporte', $context);

if (!in_array($tab, ['resumen', 'competencias', 'estudiantes'], true)) {
    $tab = 'resumen';
}
if (!in_array($scope, aggregates::SCOPES, true)) {
    $scope = 'todos';
}
$comps = simulacro::comps((int) $saberpro->id);
if ($comp === '' || !isset($comps[$comp])) {
    $comp = (string) array_key_first($comps);
}

$baseparams = ['id' => $cm->id, 'tab' => $tab];
$PAGE->set_url('/mod/saberpro/report.php', $baseparams + array_filter(['comp' => $comp, 'scope' => $scope]));
$PAGE->set_title(get_string('reporttitle', 'mod_saberpro') . ': ' . format_string($saberpro->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);
$PAGE->activityheader->set_description('');

// Recalcular ahora (sin esperar la tarea).
if (optional_param('refresh', 0, PARAM_BOOL)) {
    require_sesskey();
    aggregates::refresh((int) $saberpro->id);
    redirect($PAGE->url, get_string('aggrefreshed', 'mod_saberpro'), null, \core\output\notification::NOTIFY_SUCCESS);
}

// Grupos (separados o visibles): con un grupo elegido todo se limita a sus miembros.
$groupmode = groups_get_activity_groupmode($cm);
$groupid = $groupmode ? (int) groups_get_activity_group($cm, true) : 0;
$userids = null;
if ($groupid) {
    $userids = array_map('intval', array_keys(groups_get_members($groupid, 'u.id')));
}

// Estudiantes: tabla paginada, con descarga.
if ($tab === 'estudiantes') {
    $table = new \mod_saberpro\table\students_table('saberpro-students-' . $cm->id, $saberpro, $cm, $comps, $groupid);
    $table->define_baseurl(new moodle_url('/mod/saberpro/report.php', $baseparams));
    $table->is_downloading($download, clean_filename(format_string($saberpro->name) . '-estudiantes'),
        get_string('tab_estudiantes', 'mod_saberpro'));
    if ($table->is_downloading()) {
        $table->out(50, false);
        exit;
    }
}

// --- Cifras por competencia (resumen de estudiantes) ---
$where = 'saberproid = :saberproid';
$params = ['saberproid' => $saberpro->id];
if ($userids !== null) {
    if (empty($userids)) {
        $userids = [0];
    }
    [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
    $where .= " AND userid $insql";
    $params += $inparams;
}
$bycomp = $DB->get_records_sql("SELECT competencytag, COUNT(1) AS students,
                                       AVG(diagpct) AS diag, SUM(CASE WHEN diagpct IS NOT NULL THEN 1 ELSE 0 END) AS diagn,
                                       AVG(finalpct) AS final, SUM(CASE WHEN finalpct IS NOT NULL THEN 1 ELSE 0 END) AS finaln,
                                       AVG(CASE WHEN finalpct IS NOT NULL AND diagpct IS NOT NULL THEN finalpct - diagpct END) AS gain,
                                       AVG(mastery) AS mastery,
                                       SUM(CASE WHEN mastery IS NOT NULL AND mastery < 50 THEN 1 ELSE 0 END) AS risk,
                                       SUM(practiceanswered) AS practice
                                  FROM {saberpro_user_comp}
                                 WHERE $where
                              GROUP BY competencytag", $params);
$totals = $DB->get_record_sql("SELECT COUNT(DISTINCT userid) AS students,
                                      COUNT(DISTINCT CASE WHEN diagpct IS NOT NULL THEN userid END) AS diag,
                                      COUNT(DISTINCT CASE WHEN finalpct IS NOT NULL THEN userid END) AS final
                                 FROM {saberpro_user_comp} WHERE $where", $params);
$perstudent = $DB->get_records_sql_menu("SELECT userid, AVG(mastery) FROM {saberpro_user_comp}
                                          WHERE $where AND mastery IS NOT NULL GROUP BY userid", $params);
$bands = ['support' => 0, 'progress' => 0, 'mastery' => 0];
foreach ($perstudent as $avg) {
    $bands[hub::band((int) round((float) $avg))]++;
}

$round = static fn($v): ?int => $v === null ? null : (int) round((float) $v);

// --- Agregados (guardados o en vivo para un grupo) ---
$agg = $userids !== null ? (aggregates::compute((int) $saberpro->id, $userids)[$scope] ?? [])
    : aggregates::read((int) $saberpro->id, $scope);
$computed = $userids !== null ? time() : aggregates::last_computed((int) $saberpro->id);

$tabs = [];
foreach (['resumen', 'competencias', 'estudiantes'] as $t) {
    $tabs[] = [
        'label' => get_string('tab_' . $t, 'mod_saberpro'),
        'url' => (new moodle_url('/mod/saberpro/report.php', ['id' => $cm->id, 'tab' => $t, 'comp' => $comp,
            'scope' => $scope]))->out(false),
        'active' => $t === $tab,
    ];
}
$scopes = [];
foreach (aggregates::SCOPES as $s) {
    $scopes[] = [
        'label' => get_string('scope_' . $s, 'mod_saberpro'),
        'url' => (new moodle_url('/mod/saberpro/report.php', ['id' => $cm->id, 'tab' => $tab, 'comp' => $comp,
            'scope' => $s]))->out(false),
        'active' => $s === $scope,
    ];
}

$templatecontext = [
    'name' => format_string($saberpro->name),
    'levelbadge' => get_string('examlevelbadge', 'mod_saberpro', (object) [
        'level' => rag_orchestrator::nivel_label((string) $saberpro->examlevel),
        'preset' => rag_orchestrator::exigencia_label((string) $saberpro->dificultad),
    ]),
    'tabs' => $tabs,
    'scopes' => $scopes,
    'showscopes' => $tab !== 'estudiantes',
    'groupselector' => groups_print_activity_menu($cm, $PAGE->url, true),
    'computed' => $computed ? userdate($computed, get_string('strftimedatetimeshort', 'langconfig')) : '',
    'hascomputed' => $computed > 0,
    'refreshurl' => (new moodle_url($PAGE->url, ['refresh' => 1, 'sesskey' => sesskey()]))->out(false),
    'showrefresh' => $userids === null && $tab !== 'estudiantes',
    'isresumen' => $tab === 'resumen',
    'iscompetencias' => $tab === 'competencias',
    'isestudiantes' => $tab === 'estudiantes',
    'students' => (int) ($totals->students ?? 0),
    'diagdone' => (int) ($totals->diag ?? 0),
    'finaldone' => (int) ($totals->final ?? 0),
    'risk' => $bands['support'],
];

if ($tab === 'resumen') {
    $rows = [];
    $heat = [];
    $index = 0;
    foreach ($comps as $tag => $c) {
        $r = $bycomp[$tag] ?? null;
        $gain = $r ? $round($r->gain) : null;
        $rows[] = [
            'label' => simulacro::label($tag),
            'color' => simulacro::color($index++),
            'students' => $r ? (int) $r->students : 0,
            'diag' => $r && $r->diagn ? $round($r->diag) . '%' : '—',
            'final' => $r && $r->finaln ? $round($r->final) . '%' : '—',
            'hasgain' => $gain !== null,
            'gain' => $gain === null ? '' : ($gain >= 0 ? '+' : '') . $gain,
            'gainpositive' => $gain !== null && $gain >= 0,
            'hasmastery' => $r && $r->mastery !== null,
            'mastery' => $r ? (int) $round($r->mastery) : 0,
            'band' => hub::band($r ? $round($r->mastery) : null),
            'risk' => $r ? (int) $r->risk : 0,
            'practice' => $r ? (int) $r->practice : 0,
            'url' => (new moodle_url('/mod/saberpro/report.php', ['id' => $cm->id, 'tab' => 'competencias', 'comp' => $tag,
                'scope' => $scope]))->out(false),
        ];

        // Mapa de calor: acierto por afirmacion.
        $cells = [];
        foreach (rag_orchestrator::get_competency_marco($tag) as $afid => $af) {
            $a = $agg[$tag]['afirmacion'][(string) $afid] ?? null;
            $pct = $a ? simulacro::pct($a['correct'], $a['answered']) : null;
            $cells[] = [
                'label' => $af['afirmacion'],
                'haspct' => $pct !== null,
                'pct' => (int) $pct,
                'band' => hub::band($pct),
                'answered' => $a['answered'] ?? 0,
            ];
        }
        $heat[] = ['label' => simulacro::label($tag), 'cells' => $cells, 'hascells' => !empty($cells)];
    }
    $total = array_sum($bands);
    $distribution = [];
    foreach (['support', 'progress', 'mastery'] as $band) {
        $distribution[] = [
            'band' => $band,
            'count' => $bands[$band],
            'width' => $total > 0 ? round(100 * $bands[$band] / $total, 2) : 0,
            'label' => get_string('band' . $band, 'mod_saberpro'),
            'range' => get_string('band' . $band . 'range', 'mod_saberpro'),
            'hascount' => $bands[$band] > 0,
        ];
    }
    $templatecontext += [
        'comprows' => $rows,
        'heat' => $heat,
        'distribution' => $distribution,
        'hasdistribution' => $total > 0,
    ];
}

if ($tab === 'competencias') {
    $data = $agg[$comp] ?? [];
    $r = $bycomp[$comp] ?? null;
    $comptabs = [];
    foreach ($comps as $tag => $c) {
        $comptabs[] = [
            'label' => simulacro::label($tag),
            'url' => (new moodle_url('/mod/saberpro/report.php', ['id' => $cm->id, 'tab' => 'competencias', 'comp' => $tag,
                'scope' => $scope]))->out(false),
            'active' => $tag === $comp,
        ];
    }

    // Afirmaciones y evidencias de la mas fallada a la mas dominada.
    $marco = rag_orchestrator::get_competency_marco($comp);
    $afirmaciones = [];
    $evidencias = [];
    foreach ($marco as $afid => $af) {
        $a = $data['afirmacion'][(string) $afid] ?? null;
        $pct = $a ? simulacro::pct($a['correct'], $a['answered']) : null;
        $afirmaciones[] = ['label' => $af['afirmacion'], 'haspct' => $pct !== null, 'pct' => (int) $pct,
            'band' => hub::band($pct), 'fraction' => $a ? "{$a['correct']}/{$a['answered']}" : ''];
        foreach ($af['evidencias'] as $evid => $ev) {
            $e = $data['evidencia'][(string) $evid] ?? null;
            if (!$e) {
                continue;
            }
            $pct = simulacro::pct($e['correct'], $e['answered']);
            $evidencias[] = [
                'label' => $ev['evidencia'],
                'afirmacion' => $af['afirmacion'],
                'percentage' => (int) $pct,
                'fraction' => "{$e['correct']}/{$e['answered']}",
                'students' => $e['students'],
                'band' => hub::band($pct),
            ];
        }
    }
    usort($evidencias, static fn(array $x, array $y): int => $x['percentage'] <=> $y['percentage']);

    // Tipos de error elegidos (conteo real de respuestas).
    $errordata = $data['distractor'] ?? [];
    uasort($errordata, static fn(array $x, array $y): int => $y['answered'] <=> $x['answered']);
    $errorinfo = rag_orchestrator::get_distractor_tipo_info(array_keys($errordata));
    $errortotal = array_sum(array_column($errordata, 'answered'));
    $errormax = empty($errordata) ? 1 : max(array_column($errordata, 'answered'));
    $errors = [];
    $rank = 0;
    foreach (array_slice($errordata, 0, 8, true) as $codigo => $e) {
        $errors[] = [
            'rank' => ++$rank,
            'label' => $errorinfo[$codigo]['nombre'] ?? $codigo,
            'description' => $errorinfo[$codigo]['descripcion'] ?? '',
            'count' => $e['answered'],
            'students' => $e['students'],
            'share' => $errortotal > 0 ? (int) round(100 * $e['answered'] / $errortotal) : 0,
            'width' => (int) round(100 * $e['answered'] / $errormax),
        ];
    }

    // Acierto por dificultad objetivo.
    $difficulty = [];
    foreach ([1, 2, 3] as $banda) {
        $d = $data['banda'][(string) $banda] ?? null;
        $pct = $d ? simulacro::pct($d['correct'], $d['answered']) : null;
        $difficulty[] = ['label' => rag_orchestrator::dificultad_label($banda), 'haspct' => $pct !== null,
            'pct' => (int) $pct, 'fraction' => $d ? "{$d['correct']}/{$d['answered']}" : ''];
    }

    // Preguntas del banco con menos acierto (al menos 3 respuestas).
    $itemrows = array_filter($data['item'] ?? [], static fn(array $i): bool => $i['answered'] >= 3);
    uasort($itemrows, static fn(array $x, array $y): int =>
        ($x['correct'] / $x['answered']) <=> ($y['correct'] / $y['answered']));
    $itemrows = array_slice($itemrows, 0, 8, true);
    $bankitems = rag_orchestrator::bank_items(array_keys($itemrows));
    $canpreview = \local_saberpro_rag\local\governance::can('motor.banco_vista', $context);
    $hardest = [];
    foreach ($itemrows as $itemid => $i) {
        $payload = $bankitems[$itemid]['payload'] ?? [];
        $hardest[] = [
            'stem' => shorten_text(strip_tags((string) ($payload['enunciado'] ?? '')), 180),
            'pct' => (int) simulacro::pct($i['correct'], $i['answered']),
            'fraction' => "{$i['correct']}/{$i['answered']}",
            'previewurl' => $canpreview && isset($bankitems[$itemid])
                ? (new moodle_url('/mod/saberpro/bank_preview.php', ['id' => $bankitems[$itemid]['blockid']]))->out(false) : '',
        ];
    }

    $templatecontext += [
        'complabel' => simulacro::label($comp),
        'comptabs' => $comptabs,
        'compstudents' => $r ? (int) $r->students : 0,
        'compdiag' => $r && $r->diagn ? $round($r->diag) . '%' : '—',
        'compfinal' => $r && $r->finaln ? $round($r->final) . '%' : '—',
        'compmastery' => $r && $r->mastery !== null ? $round($r->mastery) . '%' : '—',
        'comprisk' => $r ? (int) $r->risk : 0,
        'afirmaciones' => $afirmaciones,
        'hasafirmaciones' => !empty($afirmaciones),
        'evidencias' => $evidencias,
        'hasevidencias' => !empty($evidencias),
        'evidencejson' => json_encode(array_map(static fn(array $e): array => ['label' => $e['label'],
            'percentage' => $e['percentage'], 'fraction' => $e['fraction']], $evidencias)),
        'evidencechartheight' => max(140, count($evidencias) * 46 + 40),
        'errors' => $errors,
        'haserrors' => !empty($errors),
        'difficulty' => $difficulty,
        'hardest' => $hardest,
        'hashardest' => !empty($hardest),
    ];
}

if ($tab === 'estudiantes') {
    ob_start();
    $table->out(30, true);
    $templatecontext['studentstable'] = ob_get_clean();
}

// Diseno INCConnection Plus: los resultados dentro del shell de la plataforma.
if (\local_saberpro_rag\local\plus::setup_page($PAGE)) {
    $PAGE->requires->js_call_amd('mod_saberpro/report', 'init', ['.spp-report']);
    $active = $tab === 'competencias' ? 'comp:' . $comp : ($tab === 'estudiantes' ? 'students' : 'report');
    \local_saberpro_rag\local\plus::render_page(
        $OUTPUT->render_from_template('mod_saberpro/plus_report_hub', $templatecontext),
        \mod_saberpro\local\plusnav::teacher($saberpro, $cm, $active, ['title' => get_string('reporttitle', 'mod_saberpro')]));
    exit;
}

// En modo preview la raiz del reporte cambia de nombre (ver local_saberpro_rag\local\preview).
$PAGE->requires->js_call_amd('mod_saberpro/report', 'init',
    ['.' . \local_saberpro_rag\local\preview::root_class('saberpro-app')]);

echo $OUTPUT->header();
echo \local_saberpro_rag\local\preview::apply($OUTPUT->render_from_template('mod_saberpro/report_hub', $templatecontext));
echo $OUTPUT->footer();
