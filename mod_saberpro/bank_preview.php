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
 * Vista previa de un bloque del banco para quien lo administra (enlace desde el panel Banco del motor y desde las
 * preguntas mas falladas del reporte): estimulo, preguntas con la clave marcada, tipo de error de cada distractor,
 * retroalimentacion, evidencia y banda. Los graficos se muestran como su tabla de datos.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_saberpro_rag\services\rag_orchestrator;
use mod_saberpro\local\simulacro;
use mod_saberpro\local\text_formatter;

$id = required_param('id', PARAM_INT);

require_login();
$context = context_system::instance();
\local_saberpro_rag\local\governance::guard('motor.banco_vista', $context);

$blocks = rag_orchestrator::bank_blocks([$id]);
if (empty($blocks[$id])) {
    throw new moodle_exception('invalidrecord', 'error');
}
$block = $blocks[$id];

$PAGE->set_context($context);
$PAGE->set_pagelayout('report');
$PAGE->set_url('/mod/saberpro/bank_preview.php', ['id' => $id]);
$PAGE->set_title(get_string('bankpreview', 'mod_saberpro', $id));
$PAGE->set_heading(get_string('bankpreview', 'mod_saberpro', $id));

$formulas = rag_orchestrator::competency_uses_formulas($block['competencytag']);
if ($formulas) {
    \filter_manager::instance()->setup_page_for_filters($PAGE, $context);
}
$fmt = new text_formatter($context, $formulas);

$e = $block['estimulo'] ?? [];
$rows = [];
foreach ((array) ($e['tabla']['filas'] ?? []) as $fila) {
    $rows[] = ['cells' => array_map(static fn($c): array => ['value' => $fmt->inline((string) $c)], (array) $fila)];
}
$series = [];
foreach ((array) ($e['grafico']['series'] ?? []) as $serie) {
    $series[] = [
        'name' => text_formatter::plain((string) ($serie['nombre'] ?? '')),
        'values' => implode(' · ', array_map(static fn($v): string => (string) $v, (array) ($serie['datos'] ?? []))),
    ];
}

$labels = rag_orchestrator::get_evidencias_labels(array_column($block['items'], 'evidenciaid'));
$codes = [];
foreach ($block['items'] as $item) {
    foreach ((array) ($item['payload']['tipo_errores'] ?? []) as $codigo) {
        $codes[] = (string) $codigo;
    }
}
$errorinfo = rag_orchestrator::get_distractor_tipo_info($codes);

$questions = [];
foreach (array_values($block['items']) as $n => $item) {
    $p = $item['payload'];
    $options = [];
    foreach (['A', 'B', 'C', 'D'] as $letter) {
        $codigo = (string) ($p['tipo_errores'][$letter] ?? '');
        $iscorrect = strtoupper((string) ($p['respuesta_correcta'] ?? '')) === $letter;
        $options[] = [
            'letter' => $letter,
            'text' => $fmt->inline((string) ($p['opciones'][$letter] ?? '')),
            'iscorrect' => $iscorrect,
            'error' => $iscorrect ? '' : ($errorinfo[$codigo]['nombre'] ?? $codigo),
        ];
    }
    $questions[] = [
        'num' => $n + 1,
        'stem' => $fmt->inline((string) ($p['enunciado'] ?? '')),
        'options' => $options,
        'feedback' => $fmt->block((string) ($p['retroalimentacion'] ?? '')),
        'evidencia' => $labels[$item['evidenciaid']]['evidencia'] ?? '',
        'banda' => $item['dificultad'] ? rag_orchestrator::dificultad_label((int) $item['dificultad']) : '',
    ];
}

$tplcontext = [
    'id' => $id,
    'competency' => simulacro::label($block['competencytag']),
    'nivel' => rag_orchestrator::nivel_label($block['nivel']),
    'recurso' => rag_orchestrator::get_recurso_info([$block['recurso']])[$block['recurso']]['label'] ?? $block['recurso'],
    'status' => $block['status'],
    'origen' => $block['origen'],
    'flags' => $block['auditflags'],
    'tema' => format_string($block['tema']),
    'titulo' => $fmt->inline((string) ($e['titulo'] ?? '')),
    'contenido' => $fmt->block((string) ($e['contenido'] ?? '')),
    'columns' => array_map(static fn($c): array => ['value' => $fmt->inline((string) $c)], (array) ($e['tabla']['columnas'] ?? [])),
    'rows' => $rows,
    'hastable' => !empty($rows),
    'chartlabels' => implode(' · ', array_map(static fn($v): string => text_formatter::plain((string) $v),
        (array) ($e['grafico']['etiquetas'] ?? []))),
    'series' => $series,
    'haschart' => !empty($series),
    'code' => (string) ($e['codigo']['codigo'] ?? ''),
    'questions' => $questions,
    'bankurl' => (new moodle_url('/local/saberpro_rag/manage_bank.php'))->out(false),
];

// Diseno INCConnection Plus: la vista previa dentro del shell del panel del motor (seccion Banco).
if (\local_saberpro_rag\local\plus::setup_page($PAGE)) {
    \local_saberpro_rag\local\plus::render_page($OUTPUT->render_from_template('mod_saberpro/plus_bank_preview', $tplcontext),
        \local_saberpro_rag\output\ui::plus_shell('bank', get_string('bankpreview', 'mod_saberpro', $id)));
    exit;
}

echo $OUTPUT->header();
echo \local_saberpro_rag\local\preview::apply($OUTPUT->render_from_template('mod_saberpro/bank_preview', $tplcontext));
echo $OUTPUT->footer();
