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
 * Reporte global de sitio (v3): todos los cursos de simulacro en una tabla, con el resultado por competencia del
 * diagnostico y del final, la ganancia y los estudiantes en riesgo; y el mismo resumen agrupado por nivel (TyT, Pro).
 * Lee saberpro_user_comp (cache de 10 minutos). Desde cada fila se entra al panel del curso.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_saberpro_rag\services\rag_orchestrator;
use mod_saberpro\local\simulacro;

// Sin admin_externalpage_setup: el arbol de administracion solo se arma para quien configura el sitio, y la capacidad
// tambien se puede dar a un gestor que no lo es.
require_login();
$context = context_system::instance();
\local_saberpro_rag\local\governance::guard('sitio.reporte', $context);

$nivel = optional_param('nivel', '', PARAM_ALPHA);
$PAGE->set_context($context);
$PAGE->set_pagelayout('report');
$PAGE->set_url('/mod/saberpro/global_report.php', array_filter(['nivel' => $nivel]));
$PAGE->set_title(get_string('globalreport', 'mod_saberpro'));
$PAGE->set_heading(get_string('globalreport', 'mod_saberpro'));

$cache = cache::make('mod_saberpro', 'globalreport');
$data = $cache->get('all');
if ($data === false) {
    $instances = $DB->get_records_sql("SELECT s.id, s.name, s.course, s.examlevel, s.ruta, c.fullname, c.shortname, c.category
                                         FROM {saberpro} s
                                         JOIN {course} c ON c.id = s.course
                                     ORDER BY c.fullname");
    $rows = $DB->get_records_sql("SELECT " . $DB->sql_concat('saberproid', "'|'", 'competencytag') . " AS k,
                                         saberproid, competencytag, COUNT(1) AS students,
                                         AVG(diagpct) AS diag, AVG(finalpct) AS final,
                                         AVG(CASE WHEN finalpct IS NOT NULL AND diagpct IS NOT NULL THEN finalpct - diagpct END) AS gain,
                                         AVG(mastery) AS mastery,
                                         SUM(CASE WHEN mastery IS NOT NULL AND mastery < 50 THEN 1 ELSE 0 END) AS risk
                                    FROM {saberpro_user_comp}
                                GROUP BY saberproid, competencytag");
    $students = $DB->get_records_sql_menu("SELECT saberproid, COUNT(DISTINCT userid) FROM {saberpro_user_comp} GROUP BY saberproid");
    $data = [
        'instances' => array_map(static fn($r): array => (array) $r, $instances),
        'rows' => array_map(static fn($r): array => (array) $r, $rows),
        'students' => $students,
        'time' => time(),
    ];
    $cache->set('all', $data);
}

// Competencias que aparecen en algun simulacro (columnas).
$tags = [];
foreach ($data['rows'] as $r) {
    $tags[$r['competencytag']] = true;
}
$tags = array_keys($tags);
sort($tags);

$fmt = static fn($v): string => $v === null ? '—' : (int) round((float) $v) . '%';
$courses = [];
$bylevel = [];
foreach ($data['instances'] as $s) {
    if ($nivel !== '' && $s['examlevel'] !== $nivel) {
        continue;
    }
    // Las actividades clasicas (anteriores a la v3) sin resultados solo harian ruido.
    if ((int) $s['ruta'] === 0 && empty($data['students'][$s['id']])) {
        continue;
    }
    $cells = [];
    $risk = 0;
    foreach ($tags as $tag) {
        $r = $data['rows'][$s['id'] . '|' . $tag] ?? null;
        $risk += $r ? (int) $r['risk'] : 0;
        $gain = $r && $r['gain'] !== null ? (int) round((float) $r['gain']) : null;
        $cells[] = [
            'diag' => $r ? $fmt($r['diag']) : '—',
            'final' => $r ? $fmt($r['final']) : '—',
            'hasgain' => $gain !== null,
            'gain' => $gain === null ? '' : ($gain >= 0 ? '+' : '') . $gain,
            'gainpositive' => $gain !== null && $gain >= 0,
        ];
        if ($r) {
            $level = $s['examlevel'];
            $acc = $bylevel[$level][$tag] ?? ['students' => 0, 'diag' => 0, 'diagw' => 0, 'final' => 0, 'finalw' => 0];
            $acc['students'] += (int) $r['students'];
            if ($r['diag'] !== null) {
                $acc['diag'] += (float) $r['diag'] * (int) $r['students'];
                $acc['diagw'] += (int) $r['students'];
            }
            if ($r['final'] !== null) {
                $acc['final'] += (float) $r['final'] * (int) $r['students'];
                $acc['finalw'] += (int) $r['students'];
            }
            $bylevel[$level][$tag] = $acc;
        }
    }
    $cm = get_coursemodule_from_instance('saberpro', $s['id'], $s['course'], false, IGNORE_MISSING);
    $courses[] = [
        'course' => format_string($s['fullname']),
        'activity' => format_string($s['name']),
        'nivel' => rag_orchestrator::nivel_label((string) $s['examlevel']),
        'students' => (int) ($data['students'][$s['id']] ?? 0),
        'cells' => $cells,
        'risk' => $risk,
        'url' => $cm ? (new moodle_url('/mod/saberpro/report.php', ['id' => $cm->id]))->out(false) : '',
        'classic' => (int) $s['ruta'] === 0,
    ];
}

$levels = [];
foreach ($bylevel as $level => $comps) {
    $cells = [];
    foreach ($tags as $tag) {
        $acc = $comps[$tag] ?? null;
        $cells[] = [
            'diag' => $acc && $acc['diagw'] ? (int) round($acc['diag'] / $acc['diagw']) . '%' : '—',
            'final' => $acc && $acc['finalw'] ? (int) round($acc['final'] / $acc['finalw']) . '%' : '—',
            'students' => $acc ? $acc['students'] : 0,
        ];
    }
    $levels[] = ['nivel' => rag_orchestrator::nivel_label((string) $level), 'cells' => $cells];
}

$niveloptions = [[
    'url' => (new moodle_url('/mod/saberpro/global_report.php'))->out(false),
    'label' => get_string('alllevels', 'mod_saberpro'),
    'active' => $nivel === '',
]];
foreach (rag_orchestrator::get_nivel_options() as $code => $label) {
    $niveloptions[] = [
        'url' => (new moodle_url('/mod/saberpro/global_report.php', ['nivel' => $code]))->out(false),
        'label' => $label,
        'active' => $nivel === $code,
    ];
}

$bank = [];
foreach (rag_orchestrator::bank_capacity() as $tag => $levelsc) {
    foreach ($levelsc as $lv => $c) {
        $bank[] = ['label' => simulacro::label($tag), 'nivel' => rag_orchestrator::nivel_label((string) $lv),
            'count' => $c['general'] + $c['final']];
    }
}

// Diseno INCConnection Plus: el reporte global es una seccion del panel del motor (mismo menu lateral).
if (\local_saberpro_rag\local\plus::setup_page($PAGE)) {
    \local_saberpro_rag\local\plus::render_page($OUTPUT->render_from_template('mod_saberpro/plus_global_report', [
        'headers' => array_map(static fn(string $t): array => ['label' => simulacro::label($t)], $tags),
        'courses' => $courses,
        'hascourses' => !empty($courses),
        'levels' => $levels,
        'haslevels' => !empty($levels),
        'niveloptions' => $niveloptions,
        'computed' => userdate((int) $data['time'], get_string('strftimedatetimeshort', 'langconfig')),
        'bank' => $bank,
        'hasbank' => !empty($bank),
        'bankurl' => \local_saberpro_rag\local\governance::can('motor.banco_vista', $context)
            ? (new moodle_url('/local/saberpro_rag/manage_bank.php'))->out(false) : '',
    ]), \local_saberpro_rag\output\ui::plus_shell('results', get_string('globalreport', 'mod_saberpro')));
    exit;
}

echo $OUTPUT->header();
echo \local_saberpro_rag\local\preview::apply($OUTPUT->render_from_template('mod_saberpro/global_report', [
    'headers' => array_map(static fn(string $t): array => ['label' => simulacro::label($t)], $tags),
    'courses' => $courses,
    'hascourses' => !empty($courses),
    'levels' => $levels,
    'haslevels' => !empty($levels),
    'niveloptions' => $niveloptions,
    'computed' => userdate((int) $data['time'], get_string('strftimedatetimeshort', 'langconfig')),
    'bank' => $bank,
    'hasbank' => !empty($bank),
    'bankurl' => \local_saberpro_rag\local\governance::can('motor.banco_vista', $context)
        ? (new moodle_url('/local/saberpro_rag/manage_bank.php'))->out(false) : '',
]));
echo $OUTPUT->footer();
