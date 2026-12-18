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
 * Carga el paquete inicial que viaja dentro del plugin (carpeta paquete/): agentes, marco, distractores, metas del banco,
 * documentos de la ingesta (texto y fragmentos) y sus vectores en Supabase. Sin preguntas ni llaves. Solo administradores
 * del sitio; sobre un motor vacio (con datos, pide confirmar el reemplazo).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use core\output\notification;
use local_saberpro_rag\local\governance;
use local_saberpro_rag\local\paquete;

require_login();
$context = context_system::instance();
governance::guard('motor.paquete', $context);
admin_externalpage_setup('local_saberpro_rag_paquete');

$url = new moodle_url('/local/saberpro_rag/instalar_paquete.php');
$PAGE->set_url($url);
$PAGE->set_title(get_string('pkg_title', 'local_saberpro_rag'));
$PAGE->set_heading(get_string('pkg_title', 'local_saberpro_rag'));

$hasgemini = \local_saberpro_rag\api\secrets::get_gemini_api_key() !== '';
$hassupabase = \local_saberpro_rag\api\secrets::get_supabase_url() !== ''
    && \local_saberpro_rag\api\secrets::get_supabase_service_key() !== '';
$available = paquete::available();
$busy = paquete::installed();

if ($available && optional_param('cargar', 0, PARAM_BOOL)) {
    require_sesskey();
    $withvectors = optional_param('vectores', 0, PARAM_BOOL);
    $force = optional_param('reemplazar', 0, PARAM_BOOL);
    if ($withvectors && !$hassupabase) {
        redirect($url, get_string('pkg_err_supabase', 'local_saberpro_rag'), null, notification::NOTIFY_ERROR);
    }
    core_php_time_limit::raise(600);
    raise_memory_limit(MEMORY_EXTRA);
    try {
        $counts = paquete::import(paquete::bundled_dir(), ['force' => $force, 'novectors' => !$withvectors],
            static function(string $line): void {
                // Sin salida: el resultado se muestra al terminar.
                unset($line);
            });
        purge_all_caches();
        redirect($url, get_string('pkg_done', 'local_saberpro_rag', json_encode($counts)), null, notification::NOTIFY_SUCCESS);
    } catch (moodle_exception $e) {
        redirect($url, get_string('pkg_err', 'local_saberpro_rag', $e->getMessage() . ($e->debuginfo ? ' ' . $e->debuginfo : '')),
            null, notification::NOTIFY_ERROR);
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pkg_title', 'local_saberpro_rag'));
if (!$available) {
    echo $OUTPUT->notification(get_string('pkg_none', 'local_saberpro_rag'), notification::NOTIFY_WARNING);
    echo $OUTPUT->footer();
    exit;
}

echo html_writer::tag('p', get_string('pkg_intro', 'local_saberpro_rag'));
$status = static fn(bool $ok, string $text): string => html_writer::tag('li', ($ok ? '✔ ' : '✘ ') . $text);
echo html_writer::tag('ul', $status($hasgemini, get_string('pkg_chk_gemini', 'local_saberpro_rag'))
    . $status($hassupabase, get_string('pkg_chk_supabase', 'local_saberpro_rag'))
    . $status(!$busy, get_string('pkg_chk_empty', 'local_saberpro_rag')));
echo html_writer::tag('p', get_string('pkg_sql', 'local_saberpro_rag'));

echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false)]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'cargar', 'value' => 1]);
echo html_writer::div(html_writer::checkbox('vectores', 1, $hassupabase, get_string('pkg_opt_vectors', 'local_saberpro_rag'),
    $hassupabase ? [] : ['disabled' => 'disabled']), 'mb-2');
if ($busy) {
    echo html_writer::div(html_writer::checkbox('reemplazar', 1, false, get_string('pkg_opt_replace', 'local_saberpro_rag')), 'mb-2');
}
echo html_writer::tag('button', get_string('pkg_load', 'local_saberpro_rag'), ['type' => 'submit', 'class' => 'btn btn-primary']);
echo html_writer::end_tag('form');
echo $OUTPUT->footer();
