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
 * Panel de administracion del marco de referencia MBE: afirmaciones y
 * evidencias, agrupadas por competencia. La taxonomia de distractores vive
 * aparte, en manage_distractor_tipos.php - son dos catalogos con proposito
 * distinto (uno ancla el TEMA de la pregunta, el otro tipifica el ERROR de
 * cada distractor), separados a pedido del usuario porque mezclados en una
 * sola pantalla no se entendian.
 *
 * Tres vistas en la misma URL: el catalogo, el formulario de afirmacion
 * (?newafirmacion=1[&competency=x] o ?editafirmacion=id) y el de evidencia
 * (?newevidencia=1[&afirmacionid=x] o ?editevidencia=id). Cada "agregar"
 * del catalogo abre el formulario con el padre ya preseleccionado.
 *
 * La siembra inicial de contenido se hace con cli/seed_marco.php (curada
 * desde saber_contexto.md) - esta pantalla es para revisarla/ajustarla y
 * para expandir a mas competencias despues.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_saberpro_rag\form\afirmacion_form;
use local_saberpro_rag\form\evidencia_form;
use local_saberpro_rag\local\governance;
use local_saberpro_rag\local\overview;
use local_saberpro_rag\output\ui;

// Gobernanza: permiso del area y registro (local\governance) antes de armar la pagina de administracion.
require_login();
$context = context_system::instance();
governance::guard('motor.marco', $context);
admin_externalpage_setup('local_saberpro_rag_managemarco');

$listurl = new moodle_url('/local/saberpro_rag/manage_marco.php');
ui::setup_page($listurl, get_string('nav_marco', 'local_saberpro_rag'));

/**
 * URL del catalogo con el ancla de una competencia, para volver justo a
 * donde se estaba trabajando despues de guardar o borrar.
 *
 * @param string $competencytag
 * @return moodle_url
 */
function local_saberpro_rag_marco_anchor(string $competencytag): moodle_url {
    return new moodle_url('/local/saberpro_rag/manage_marco.php', [], 'comp-' . $competencytag);
}

// --- Acciones de borrado (antes de renderizar nada) ---

if ($deleteafirmacionid = optional_param('deleteafirmacion', 0, PARAM_INT)) {
    require_sesskey();
    $afirmacion = $DB->get_record('local_saberpro_rag_marco_afirmacion', ['id' => $deleteafirmacionid], '*', MUST_EXIST);
    $DB->delete_records('local_saberpro_rag_marco_evidencia', ['afirmacionid' => $afirmacion->id]);
    $DB->delete_records('local_saberpro_rag_marco_afirmacion', ['id' => $afirmacion->id]);
    redirect(local_saberpro_rag_marco_anchor($afirmacion->competencytag),
        get_string('afirmaciondeleted', 'local_saberpro_rag'), null, \core\output\notification::NOTIFY_INFO);
}

if ($deleteevidenciaid = optional_param('deleteevidencia', 0, PARAM_INT)) {
    require_sesskey();
    $competencytag = $DB->get_field_sql(
        "SELECT af.competencytag
           FROM {local_saberpro_rag_marco_evidencia} ev
           JOIN {local_saberpro_rag_marco_afirmacion} af ON af.id = ev.afirmacionid
          WHERE ev.id = ?",
        [$deleteevidenciaid]
    );
    $DB->delete_records('local_saberpro_rag_marco_evidencia', ['id' => $deleteevidenciaid]);
    redirect($competencytag ? local_saberpro_rag_marco_anchor($competencytag) : $listurl,
        get_string('evidenciadeleted', 'local_saberpro_rag'), null, \core\output\notification::NOTIFY_INFO);
}

$competencyoptions = overview::marco_competency_options();

// --- Formulario de afirmacion (crear/editar) ---

$editafirmacionid = optional_param('editafirmacion', 0, PARAM_INT);
$newafirmacion = optional_param('newafirmacion', 0, PARAM_BOOL);
$afirmacionrecord = $editafirmacionid
    ? $DB->get_record('local_saberpro_rag_marco_afirmacion', ['id' => $editafirmacionid], '*', MUST_EXIST)
    : null;

if ($afirmacionrecord || $newafirmacion) {
    $formurl = new moodle_url($listurl, $afirmacionrecord ? ['editafirmacion' => $afirmacionrecord->id] : ['newafirmacion' => 1]);
    $afirmacionform = new afirmacion_form($formurl, ['competencias' => $competencyoptions]);

    if ($afirmacionrecord) {
        $afirmacionform->set_data($afirmacionrecord);
    } else {
        $prefill = optional_param('competency', '', PARAM_ALPHANUMEXT);
        // Orden sugerido: la siguiente posicion dentro de esa competencia.
        $nextorden = $prefill !== ''
            ? (int) $DB->get_field('local_saberpro_rag_marco_afirmacion', 'COALESCE(MAX(orden), 0) + 1', ['competencytag' => $prefill])
            : 1;
        $afirmacionform->set_data(['competencytag' => $prefill, 'orden' => $nextorden]);
    }

    if ($afirmacionform->is_cancelled()) {
        redirect($afirmacionrecord ? local_saberpro_rag_marco_anchor($afirmacionrecord->competencytag) : $listurl);

    } else if ($data = $afirmacionform->get_data()) {
        $record = new stdClass();
        // Minuscula, sin tildes ni espacios siempre - ver overview::normalize_tag().
        $record->competencytag = overview::normalize_tag($data->competencytag);
        $record->afirmacion = $data->afirmacion;
        $record->descripcion = $data->descripcion;
        $record->orden = (int) $data->orden;
        $record->peso = max(0, min(100, (int) $data->peso));
        $record->enfoquetyt = trim((string) $data->enfoquetyt);
        $record->enfoquepro = trim((string) $data->enfoquepro);
        $record->usermodified = $USER->id;
        $record->timemodified = time();

        if (!empty($data->id)) {
            $record->id = $data->id;
            $DB->update_record('local_saberpro_rag_marco_afirmacion', $record);
        } else {
            $record->timecreated = time();
            $DB->insert_record('local_saberpro_rag_marco_afirmacion', $record);
        }

        redirect(local_saberpro_rag_marco_anchor($record->competencytag),
            get_string('afirmacionsaved', 'local_saberpro_rag'), null, \core\output\notification::NOTIFY_SUCCESS);
    }

    ui::form_page(
        'marco',
        $afirmacionrecord ? get_string('editafirmacion', 'local_saberpro_rag') : get_string('newafirmacion', 'local_saberpro_rag'),
        get_string('afirmacionformhelp', 'local_saberpro_rag'),
        $listurl,
        $afirmacionform->render(),
        [
            ui::help('help_afirmacion_title', [
                ['marco', 'help_afirmacion_what'],
                ['target', 'help_afirmacion_competency'],
                ['layers', 'help_afirmacion_orden'],
            ]),
        ]
    );
    exit;
}

// --- Formulario de evidencia (crear/editar) ---

$editevidenciaid = optional_param('editevidencia', 0, PARAM_INT);
$newevidencia = optional_param('newevidencia', 0, PARAM_BOOL);
$evidenciarecord = $editevidenciaid
    ? $DB->get_record('local_saberpro_rag_marco_evidencia', ['id' => $editevidenciaid], '*', MUST_EXIST)
    : null;

$afirmaciones = $DB->get_records('local_saberpro_rag_marco_afirmacion', null, 'competencytag, orden, id');

if ($evidenciarecord || $newevidencia) {
    $afirmaciongroups = [];
    $afirmaciontags = [];
    foreach ($afirmaciones as $a) {
        $afirmaciongroups[overview::label($a->competencytag)][$a->id] = $a->orden . '. ' . $a->afirmacion;
        $afirmaciontags[$a->id] = $a->competencytag;
    }

    $formurl = new moodle_url($listurl, $evidenciarecord ? ['editevidencia' => $evidenciarecord->id] : ['newevidencia' => 1]);
    $evidenciaform = new evidencia_form($formurl, ['afirmaciones' => $afirmaciongroups]);

    if ($evidenciarecord) {
        $evidenciaform->set_data($evidenciarecord);
    } else if ($prefill = optional_param('afirmacionid', 0, PARAM_INT)) {
        $evidenciaform->set_data(['afirmacionid' => $prefill]);
    }

    if ($evidenciaform->is_cancelled()) {
        $tag = $evidenciarecord ? ($afirmaciontags[$evidenciarecord->afirmacionid] ?? '') : '';
        redirect($tag !== '' ? local_saberpro_rag_marco_anchor($tag) : $listurl);

    } else if ($data = $evidenciaform->get_data()) {
        $record = new stdClass();
        $record->afirmacionid = (int) $data->afirmacionid;
        $record->evidencia = $data->evidencia;
        $record->descripcion = $data->descripcion !== '' ? $data->descripcion : null;
        $record->usermodified = $USER->id;
        $record->timemodified = time();

        if (!empty($data->id)) {
            $record->id = $data->id;
            $DB->update_record('local_saberpro_rag_marco_evidencia', $record);
        } else {
            $record->timecreated = time();
            $DB->insert_record('local_saberpro_rag_marco_evidencia', $record);
        }

        $tag = $afirmaciontags[$record->afirmacionid] ?? '';
        redirect($tag !== '' ? local_saberpro_rag_marco_anchor($tag) : $listurl,
            get_string('evidenciasaved', 'local_saberpro_rag'), null, \core\output\notification::NOTIFY_SUCCESS);
    }

    ui::form_page(
        'marco',
        $evidenciarecord ? get_string('editevidencia', 'local_saberpro_rag') : get_string('newevidencia', 'local_saberpro_rag'),
        get_string('evidenciaformhelp', 'local_saberpro_rag'),
        $listurl,
        empty($afirmaciones) ? '' : $evidenciaform->render(),
        [
            ui::help('help_evidencia_title', [
                ['target', 'help_evidencia_what'],
                ['lightbulb', 'help_evidencia_example'],
                ['agent', 'help_evidencia_use'],
            ]),
        ],
        empty($afirmaciones) ? get_string('needafirmacionfirst', 'local_saberpro_rag') : ''
    );
    exit;
}

// --- Catalogo, agrupado por COMPETENCIA ---

$evidenciasbyafirmacion = [];
foreach ($DB->get_records('local_saberpro_rag_marco_evidencia', null, 'id') as $ev) {
    $evidenciasbyafirmacion[$ev->afirmacionid][] = $ev;
}

$sections = [];
foreach ($afirmaciones as $afirmacion) {
    $tag = $afirmacion->competencytag;
    if (!isset($sections[$tag])) {
        $sections[$tag] = [
            'tag' => $tag,
            'label' => overview::label($tag),
            'addafirmacionurl' => (new moodle_url($listurl, ['newafirmacion' => 1, 'competency' => $tag]))->out(false),
            'afirmaciones' => [],
            'nafirmaciones' => 0,
            'nevidencias' => 0,
        ];
    }

    $evidencias = [];
    foreach ($evidenciasbyafirmacion[$afirmacion->id] ?? [] as $i => $ev) {
        $evidencias[] = [
            'id' => $ev->id,
            'num' => $i + 1,
            'text' => $ev->evidencia,
            'descripcion' => (string) $ev->descripcion,
            'editurl' => (new moodle_url($listurl, ['editevidencia' => $ev->id]))->out(false),
            'deleteurl' => (new moodle_url($listurl, ['deleteevidencia' => $ev->id, 'sesskey' => sesskey()]))->out(false),
            'deleteconfirm' => get_string('confirmdeleteevidencia', 'local_saberpro_rag'),
        ];
    }

    $sections[$tag]['afirmaciones'][] = [
        'id' => $afirmacion->id,
        'orden' => $afirmacion->orden,
        'title' => $afirmacion->afirmacion,
        'descripcion' => $afirmacion->descripcion,
        'peso' => (int) $afirmacion->peso,
        'haspeso' => (int) $afirmacion->peso > 0,
        'pesolabel' => get_string('afirmacionpesolabel', 'local_saberpro_rag', (int) $afirmacion->peso),
        'editurl' => (new moodle_url($listurl, ['editafirmacion' => $afirmacion->id]))->out(false),
        'deleteurl' => (new moodle_url($listurl, ['deleteafirmacion' => $afirmacion->id, 'sesskey' => sesskey()]))->out(false),
        'deleteconfirm' => get_string('confirmdeleteafirmacion', 'local_saberpro_rag'),
        'addevidenciaurl' => (new moodle_url($listurl, ['newevidencia' => 1, 'afirmacionid' => $afirmacion->id]))->out(false),
        'evidencias' => $evidencias,
        'hasevidencias' => !empty($evidencias),
        'evidenciascount' => get_string('nevidencias', 'local_saberpro_rag', count($evidencias)),
    ];
    $sections[$tag]['nafirmaciones']++;
    $sections[$tag]['nevidencias'] += count($evidencias);
}
ksort($sections);

$filters = [[
    'value' => '',
    'label' => get_string('allcompetencies', 'local_saberpro_rag'),
    'count' => count($afirmaciones),
    'active' => true,
]];
foreach ($sections as &$section) {
    $section['summary'] = get_string('afirmacionesevidencias', 'local_saberpro_rag', (object) [
        'afirmaciones' => $section['nafirmaciones'], 'evidencias' => $section['nevidencias'],
    ]);
    $filters[] = [
        'value' => $section['tag'],
        'label' => $section['label'],
        'count' => $section['nafirmaciones'],
        'active' => false,
    ];
}
unset($section);

$newafirmacionurl = new moodle_url($listurl, ['newafirmacion' => 1]);
$actions = [ui::action($newafirmacionurl, get_string('newafirmacion', 'local_saberpro_rag'), 'add')];
if (!empty($afirmaciones)) {
    $actions[] = ui::action(new moodle_url($listurl, ['newevidencia' => 1]),
        get_string('newevidencia', 'local_saberpro_rag'), 'target', false);
}

$seealso = get_string('marcoseealso', 'local_saberpro_rag', (object) [
    'url' => (new moodle_url('/local/saberpro_rag/manage_distractor_tipos.php'))->out(false),
]);

ui::render('marco', [
    'header' => ui::header(
        'marco',
        get_string('nav_marco', 'local_saberpro_rag'),
        get_string('marcointro', 'local_saberpro_rag'),
        $actions
    ),
    'helppanel' => ui::help_panel('marco', empty($afirmaciones), $seealso),
    'hasafirmaciones' => !empty($afirmaciones),
    'newurl' => $newafirmacionurl->out(false),
    'filters' => $filters,
    'sections' => array_values($sections),
]);
