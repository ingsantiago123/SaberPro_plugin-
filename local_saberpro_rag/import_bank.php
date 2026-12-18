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
 * Banco de preguntas por CSV: cargar preguntas (validar primero, luego guardar) y descargar el banco o la plantilla en el
 * mismo formato (local\bank_csv).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use core\output\notification;
use local_saberpro_rag\form\bank_csv_form;
use local_saberpro_rag\local\bank_csv;
use local_saberpro_rag\local\governance;
use local_saberpro_rag\output\ui;

require_login();
$context = context_system::instance();
governance::guard('motor.banco', $context);
admin_externalpage_setup('local_saberpro_rag_managebank');

$pageurl = new moodle_url('/local/saberpro_rag/import_bank.php');
$bankurl = new moodle_url('/local/saberpro_rag/manage_bank.php');
ui::setup_page($pageurl, get_string('csv_title', 'local_saberpro_rag'));

// Descargas: el banco aprobado (filtrado) o la plantilla vacia.
$download = optional_param('download', '', PARAM_ALPHA);
if ($download !== '') {
    require_sesskey();
    $tmp = make_request_directory() . '/banco.csv';
    if ($download === 'plantilla') {
        $out = fopen($tmp, 'wb');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, bank_csv::COLUMNS, ';');
        fputcsv($out, ['B1', 'lectura-critica', 'pro', 'expositivo', 'general', 'Tema del texto', 'Titulo del texto',
            'Texto que comparten las preguntas del bloque B1...', '', '', '', '2', 'Pregunta 1 sobre el texto?', 'Opcion A',
            'Opcion B', 'Opcion C', 'Opcion D', 'B', 'Por que la B es correcta.', 'error_conceptual', '', '', ''], ';');
        fputcsv($out, ['B1', '', '', '', '', '', '', '', '', '', '', '3', 'Pregunta 2 sobre el mismo texto?', 'Opcion A',
            'Opcion B', 'Opcion C', 'Opcion D', 'D', 'Explicacion.', '', '', '', ''], ';');
        fputcsv($out, ['B2', 'razonamiento-cuantitativo', 'pro', 'enunciado_autocontenido', 'general', 'Porcentajes', '', '',
            '', '', '', '1', 'Pregunta individual sin texto previo?', '10%', '20%', '25%', '30%', 'C', 'Explicacion.',
            '', '', '', ''], ';');
        fclose($out);
        $name = 'plantilla_banco_saberpro.csv';
    } else {
        $tags = array_filter(array_map(static fn($t) => clean_param(trim($t), PARAM_ALPHANUMEXT),
            explode(',', optional_param('tags', '', PARAM_RAW))));
        $nivel = optional_param('nivel', '', PARAM_ALPHA);
        bank_csv::export($tmp, ['tags' => $tags, 'nivel' => in_array($nivel, ['pro', 'tyt'], true) ? $nivel : '']);
        $name = 'banco_saberpro_' . ($nivel ?: 'todos') . '_' . date('Ymd') . '.csv';
    }
    send_file($tmp, $name, 0, 0, false, true, 'text/csv');
}

$form = new bank_csv_form($pageurl);
$notice = '';
if ($form->is_cancelled()) {
    redirect($bankurl);
} else if ($data = $form->get_data()) {
    core_php_time_limit::raise(600);
    raise_memory_limit(MEMORY_EXTRA);
    $tmp = make_request_directory() . '/carga.csv';
    $form->save_file('csvfile', $tmp, true);
    $save = $data->mode === 'import';
    $report = bank_csv::import($tmp, $save, $data->status === 'borrador' ? 'borrador' : 'aprobado');

    $lines = [];
    $lines[] = html_writer::tag('strong', get_string($save ? 'csv_result_import' : 'csv_result_validate',
        'local_saberpro_rag', (object) ['blocks' => $report['blocks'], 'questions' => $report['questions']]));
    if ($save) {
        $lines[] = get_string('csv_result_added', 'local_saberpro_rag',
            (object) ['added' => $report['added'], 'duplicates' => $report['duplicates']]);
    }
    foreach ($report['bysection'] as $section => $n) {
        $lines[] = s($section) . ': ' . $n;
    }
    $list = static fn(array $items, string $title): string => $items ? html_writer::tag('p', html_writer::tag('strong',
        $title . ' (' . count($items) . ')')) . html_writer::alist(array_map('s', array_slice($items, 0, 40)))
        . (count($items) > 40 ? html_writer::tag('p', '+' . (count($items) - 40)) : '') : '';
    $notice = implode('<br>', $lines)
        . $list($report['errors'], get_string('csv_errors', 'local_saberpro_rag'))
        . $list($report['warnings'], get_string('csv_warnings', 'local_saberpro_rag'));
    if (!$save && $report['blocks'] > 0 && !$report['errors']) {
        $notice .= html_writer::tag('p', get_string('csv_ready', 'local_saberpro_rag'));
    }
}

$sesskey = sesskey();
$link = static fn(array $params, string $label): string => html_writer::link(new moodle_url($pageurl,
    $params + ['sesskey' => $sesskey]), $label, ['class' => 'inc-btn inc-btn--glass inc-btn--sm btn btn-secondary btn-sm mb-2']);
$aside = html_writer::tag('h3', get_string('csv_downloads', 'local_saberpro_rag'), ['class' => 'spp-panel__title'])
    . html_writer::tag('p', get_string('csv_downloads_help', 'local_saberpro_rag'))
    . html_writer::div(
        $link(['download' => 'plantilla'], get_string('csv_dl_template', 'local_saberpro_rag')) . ' '
        . $link(['download' => 'banco', 'nivel' => 'pro'], get_string('csv_dl_pro', 'local_saberpro_rag')) . ' '
        . $link(['download' => 'banco', 'nivel' => 'tyt'], get_string('csv_dl_tyt', 'local_saberpro_rag')) . ' '
        . $link(['download' => 'banco'], get_string('csv_dl_all', 'local_saberpro_rag')),
        'd-flex flex-wrap', ['style' => 'gap:8px']);

ui::form_page(
    'bank',
    get_string('csv_title', 'local_saberpro_rag'),
    get_string('csv_subtitle', 'local_saberpro_rag'),
    $bankurl,
    $form->render(),
    [ui::help('csv_help_title', [['check', 'csv_help1'], ['check', 'csv_help2'], ['check', 'csv_help3']], true)],
    $notice,
    $aside
);
