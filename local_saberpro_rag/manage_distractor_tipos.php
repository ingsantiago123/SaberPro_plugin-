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
 * Panel de administracion de la taxonomia de tipos de distractor - separado
 * de manage_marco.php (afirmaciones/evidencias) a pedido del usuario: son
 * dos catalogos con proposito distinto y mezclados en una sola pantalla no
 * se entendian.
 *
 * El marco de referencia (manage_marco.php) ancla el TEMA de cada pregunta
 * (a que evidencia apunta). Esta taxonomia tipifica el ERROR que representa
 * cada opcion incorrecta (por que esta mal, no solo que esta mal) - es lo
 * que permite que saberpro_skill_profile.lastdiagnostico diga algo como
 * "sobregeneralizacion" en vez de nada.
 *
 * Se muestra como matriz tipo x competencia (la relacion es muchos-a-muchos,
 * ver local_saberpro_rag_distractor_competencia) y el formulario vive en
 * una vista enfocada aparte (?new=1 o ?edit=id).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_saberpro_rag\form\distractor_tipo_form;
use local_saberpro_rag\local\governance;
use local_saberpro_rag\local\overview;
use local_saberpro_rag\output\ui;

// Gobernanza: permiso del area y registro (local\governance) antes de armar la pagina de administracion.
require_login();
$context = context_system::instance();
governance::guard('motor.distractores', $context);
admin_externalpage_setup('local_saberpro_rag_managedistractors');

$listurl = new moodle_url('/local/saberpro_rag/manage_distractor_tipos.php');
ui::setup_page($listurl, get_string('nav_distractors', 'local_saberpro_rag'));

// --- Acciones ---

if ($toggleid = optional_param('toggledistractor', 0, PARAM_INT)) {
    require_sesskey();
    $tipo = $DB->get_record('local_saberpro_rag_distractor_tipo', ['id' => $toggleid], '*', MUST_EXIST);
    $DB->set_field('local_saberpro_rag_distractor_tipo', 'isactive', $tipo->isactive ? 0 : 1, ['id' => $toggleid]);
    redirect(
        $listurl,
        get_string($tipo->isactive ? 'distractordeactivated' : 'distractoractivated', 'local_saberpro_rag', $tipo->nombre),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($deleteid = optional_param('deletedistractor', 0, PARAM_INT)) {
    require_sesskey();
    $DB->delete_records('local_saberpro_rag_distractor_tipo', ['id' => $deleteid]);
    $DB->delete_records('local_saberpro_rag_distractor_competencia', ['distractortipoid' => $deleteid]);
    redirect(
        $listurl,
        get_string('distractordeleted', 'local_saberpro_rag'),
        null,
        \core\output\notification::NOTIFY_INFO
    );
}

// --- Formulario crear/editar (vista enfocada) ---

// Misma fuente que agent_form.php (competencytag distinto en el marco, no
// solo las que tienen agente activo) - una competencia sin agente todavia
// puede igual necesitar su taxonomia de distractores configurada de una vez.
$competenciasoptions = overview::marco_competency_options();

$editid = optional_param('edit', 0, PARAM_INT);
$isnew = optional_param('new', 0, PARAM_BOOL);
$editrecord = null;
if ($editid) {
    $editrecord = $DB->get_record('local_saberpro_rag_distractor_tipo', ['id' => $editid], '*', MUST_EXIST);
    $editrecord->competencias = $DB->get_fieldset_select(
        'local_saberpro_rag_distractor_competencia',
        'competencytag',
        'distractortipoid = ?',
        [$editid]
    );
}

if ($editrecord || $isnew) {
    $form = new distractor_tipo_form(
        new moodle_url($listurl, $editrecord ? ['edit' => $editrecord->id] : ['new' => 1]),
        [
            'editing' => !empty($editrecord),
            'codigo' => $editrecord->codigo ?? '',
            'competencias' => $competenciasoptions,
        ]
    );
    if ($editrecord) {
        $form->set_data($editrecord);
    }

    if ($form->is_cancelled()) {
        redirect($listurl);

    } else if ($data = $form->get_data()) {
        $record = new stdClass();
        $record->nombre = $data->nombre;
        $record->descripcion = $data->descripcion;
        $record->isactive = !empty($data->isactive) ? 1 : 0;

        if ($editrecord) {
            // Al editar el codigo solo se muestra (ver distractor_tipo_form):
            // se conserva el guardado.
            $record->id = $editrecord->id;
            $record->codigo = $editrecord->codigo;
            $DB->update_record('local_saberpro_rag_distractor_tipo', $record);
            $distractortipoid = $editrecord->id;
        } else {
            $record->codigo = strtolower(trim($data->codigo));
            $distractortipoid = $DB->insert_record('local_saberpro_rag_distractor_tipo', $record);
        }

        // Reemplaza las relaciones existentes por las seleccionadas - mas simple
        // y menos propenso a errores que calcular un diff de altas/bajas para
        // una lista que como mucho tiene un puñado de competencias.
        $DB->delete_records('local_saberpro_rag_distractor_competencia', ['distractortipoid' => $distractortipoid]);
        foreach ((array) ($data->competencias ?? []) as $competencytag) {
            $DB->insert_record('local_saberpro_rag_distractor_competencia', (object) [
                'distractortipoid' => $distractortipoid,
                'competencytag' => $competencytag,
            ]);
        }

        redirect(
            $listurl,
            get_string('distractortiposaved', 'local_saberpro_rag'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    ui::form_page(
        'distractors',
        $editrecord
            ? get_string('editdistractortipofor', 'local_saberpro_rag', $editrecord->nombre)
            : get_string('newdistractortipo', 'local_saberpro_rag'),
        get_string('distractorformintro', 'local_saberpro_rag'),
        $listurl,
        $form->render(),
        [
            ui::help('help_distractor_title', [
                ['key', 'help_distractor_codigo'],
                ['target', 'help_distractor_competencias'],
                ['pause', 'help_distractor_desactivar'],
            ]),
        ]
    );
    exit;
}

// --- Matriz tipo x competencia ---

$tipos = $DB->get_records('local_saberpro_rag_distractor_tipo', null, 'nombre');
$relations = [];
foreach ($DB->get_records('local_saberpro_rag_distractor_competencia') as $rel) {
    $relations[$rel->distractortipoid][$rel->competencytag] = true;
}

// Columnas = competencias del marco, mas cualquier competencia que aparezca
// en una relacion aunque ya no este en el marco (para no esconderla).
$columns = $competenciasoptions;
foreach ($relations as $tags) {
    foreach (array_keys($tags) as $tag) {
        $columns[$tag] = $columns[$tag] ?? overview::label($tag);
    }
}
asort($columns);

$activecounts = array_fill_keys(array_keys($columns), 0);
$rows = [];
$nactive = 0;
foreach ($tipos as $tipo) {
    $cells = [];
    foreach ($columns as $tag => $label) {
        $applies = !empty($relations[$tipo->id][$tag]);
        if ($applies && $tipo->isactive) {
            $activecounts[$tag]++;
        }
        $cells[] = [
            'applies' => $applies,
            'label' => get_string($applies ? 'appliesin' : 'notappliesin', 'local_saberpro_rag', $label),
        ];
    }
    $nactive += (int) $tipo->isactive;

    $rows[] = [
        'id' => $tipo->id,
        'nombre' => $tipo->nombre,
        'codigo' => $tipo->codigo,
        'descripcion' => $tipo->descripcion,
        'active' => (bool) $tipo->isactive,
        'status' => $tipo->isactive ? 'active' : 'inactive',
        'searchtext' => core_text::strtolower($tipo->nombre . ' ' . $tipo->codigo . ' ' . $tipo->descripcion),
        'cells' => $cells,
        'nocompetencies' => empty($relations[$tipo->id]),
        'editurl' => (new moodle_url($listurl, ['edit' => $tipo->id]))->out(false),
        'toggleurl' => (new moodle_url($listurl, ['toggledistractor' => $tipo->id, 'sesskey' => sesskey()]))->out(false),
        'togglelabel' => get_string($tipo->isactive ? 'deactivate' : 'activate', 'local_saberpro_rag'),
        'deleteurl' => (new moodle_url($listurl, ['deletedistractor' => $tipo->id, 'sesskey' => sesskey()]))->out(false),
        'deleteconfirm' => get_string('confirmdeletedistractor', 'local_saberpro_rag'),
    ];
}

$columnrows = [];
foreach ($columns as $tag => $label) {
    $columnrows[] = [
        'tag' => $tag,
        'label' => $label,
        'count' => $activecounts[$tag],
        'zero' => $activecounts[$tag] === 0,
    ];
}

$statusfilters = [
    ['value' => '', 'label' => get_string('filter_all', 'local_saberpro_rag'), 'count' => count($tipos), 'active' => true],
    ['value' => 'active', 'label' => get_string('filter_active', 'local_saberpro_rag'), 'count' => $nactive, 'active' => false],
    ['value' => 'inactive', 'label' => get_string('filter_inactive', 'local_saberpro_rag'),
        'count' => count($tipos) - $nactive, 'active' => false],
];

$newurl = new moodle_url($listurl, ['new' => 1]);
$seealso = get_string('distractorseealso', 'local_saberpro_rag', (object) [
    'url' => (new moodle_url('/local/saberpro_rag/manage_marco.php'))->out(false),
]);

ui::render('distractors', [
    'header' => ui::header(
        'distractors',
        get_string('nav_distractors', 'local_saberpro_rag'),
        get_string('distractorsintro', 'local_saberpro_rag'),
        [ui::action($newurl, get_string('newdistractortipo', 'local_saberpro_rag'), 'add')]
    ),
    'helppanel' => ui::help_panel('distractor', empty($tipos), $seealso),
    'hastipos' => !empty($rows),
    'newurl' => $newurl->out(false),
    'statusfilters' => $statusfilters,
    'columns' => $columnrows,
    'rows' => $rows,
]);
