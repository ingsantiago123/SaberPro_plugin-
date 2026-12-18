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
 * Pantalla de subida de documentos, separada de manage_assets.php (que solo
 * muestra el estado) a pedido del usuario: cargar un documento y ver el
 * estado de los ya cargados son dos tareas distintas.
 *
 * Al enviar el formulario, esto SOLO deja el documento en cola - no lo procesa
 * en el momento. La notificacion de redireccion es deliberadamente explicita en
 * que el documento queda "en cola", no "cargado"/"finalizado", porque el
 * procesamiento real (lectura, troceo, embeddings, Supabase) corre despues de
 * forma asincrona, por etapas (services\ingest_engine).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_saberpro_rag\form\asset_form;
use local_saberpro_rag\local\extractor\page_source;
use local_saberpro_rag\local\governance;
use local_saberpro_rag\local\overview;
use local_saberpro_rag\output\ui;
use local_saberpro_rag\services\ingest_engine;

// Gobernanza: permiso del area y registro (local\governance) antes de armar la pagina de administracion.
require_login();
$context = context_system::instance();
governance::guard('motor.documentos', $context);
admin_externalpage_setup('local_saberpro_rag_manageassets');

$pageurl = new moodle_url('/local/saberpro_rag/upload_asset.php');
$listurl = new moodle_url('/local/saberpro_rag/manage_assets.php');
ui::setup_page($pageurl, get_string('uploadasset', 'local_saberpro_rag'));

// Competencias validas = las que ya existen en el marco (ver comentario en asset_form.php).
$form = new asset_form($pageurl, ['competencias' => overview::marco_competency_options()]);

if ($form->is_cancelled()) {
    redirect($listurl);

} else if ($data = $form->get_data()) {
    $fs = get_file_storage();
    $usercontext = context_user::instance($USER->id);

    // Inspeccionar el archivo en el area de borrador para conocer su mimetype
    // real antes de crear el registro (asi type queda correcto desde el insert).
    $draftfiles = $fs->get_area_files($usercontext->id, 'user', 'draft', $data->assetfile, 'filename', false);
    $draftfile = reset($draftfiles);

    $kind = $draftfile ? page_source::kind_for($draftfile->get_filename(), (string) $draftfile->get_mimetype()) : '';
    if ($kind === '') {
        redirect($pageurl, get_string('ingestunsupportedtype', 'local_saberpro_rag'), null,
            \core\output\notification::NOTIFY_ERROR);
    }
    $type = $kind; // pdf | docx | texto: los tres valores de page_source coinciden con los del campo type.

    // Un mismo archivo subido dos veces gasta cuota dos veces: se avisa (no se impide, puede ser a proposito).
    $duplicate = $DB->get_record_select('local_saberpro_rag_knowledge_asset', 'filecontenthash = ?',
        [$draftfile->get_contenthash()], 'id, name', IGNORE_MULTIPLE);

    $record = new stdClass();
    $record->name = $data->name;
    $record->type = $type;
    $record->sourceurl = null;
    $record->filecontenthash = null;
    // Minuscula siempre: la comparacion en Supabase (match_saberpro_knowledge)
    // es sensible a mayusculas y un typo de casing aisla contenido real sin
    // avisar - confirmado con datos reales durante la Fase de calidad.
    $record->competencytag = strtolower(trim($data->competencytag));
    $record->leveltag = in_array($data->leveltag, \local_saberpro_rag\local\niveles::codes(), true) ? $data->leveltag : null;
    $record->materialkind = $data->materialkind === 'preguntas' ? 'preguntas' : 'marco';
    $record->extractmode = in_array($data->extractmode, ['auto', 'php', 'ia'], true) ? $data->extractmode : 'auto';
    $record->status = 'pending';
    $record->statusdetail = null;
    $record->chunkcount = 0;
    $record->usermodified = $USER->id;
    $record->timecreated = time();
    $record->timemodified = time();

    $assetid = $DB->insert_record('local_saberpro_rag_knowledge_asset', $record);

    file_save_draft_area_files(
        $data->assetfile,
        $context->id,
        'local_saberpro_rag',
        'asset',
        $assetid,
        ['subdirs' => 0, 'maxfiles' => 1]
    );

    $permfiles = $fs->get_area_files($context->id, 'local_saberpro_rag', 'asset', $assetid, 'filename', false);
    $permfile = reset($permfiles);
    if ($permfile) {
        $DB->set_field(
            'local_saberpro_rag_knowledge_asset',
            'filecontenthash',
            $permfile->get_contenthash(),
            ['id' => $assetid]
        );
    }

    // Ya no se encola una tarea por documento: queda en cola en la base de datos y el motor (cadena de tareas) lo toma.
    ingest_engine::kick();
    if ($duplicate) {
        \core\notification::add(get_string('duplicatefile', 'local_saberpro_rag', format_string($duplicate->name)),
            \core\output\notification::NOTIFY_WARNING);
    }

    redirect(
        $listurl,
        get_string('assetqueuedforingestion', 'local_saberpro_rag'),
        null,
        \core\output\notification::NOTIFY_INFO
    );
}

ui::form_page(
    'documents',
    get_string('uploadasset', 'local_saberpro_rag'),
    get_string('uploadintro', 'local_saberpro_rag'),
    $listurl,
    $form->render(),
    [
        ui::help('help_upload_after', [
            ['upload', 'help_upload_step1'],
            ['layers', 'help_upload_step2'],
            ['database', 'help_upload_step3'],
            ['agent', 'help_upload_step4'],
        ], true),
        ui::help('help_upload_tips', [
            ['documents', 'help_upload_format'],
            ['marco', 'help_upload_competency'],
            ['pending', 'help_upload_wait'],
        ]),
    ]
);
