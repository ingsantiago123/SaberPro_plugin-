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
 * Panel de la ingesta de documentos: lista cada documento con su etapa y avance reales (en cola, leyendo paginas, leyendo con IA,
 * troceando, vectorizando, procesado, en espera, pausado o con error) y permite pausar, reanudar, reintentar, reprocesar desde cero y
 * eliminar. Arriba, la tarjeta del motor: interruptor general, uso del dia y ajustes de ritmo y topes. La subida de documentos
 * vive aparte, en upload_asset.php, para no mezclar "estoy viendo el estado" con "estoy cargando algo nuevo".
 *
 * Solo accesible con la capacidad local/saberpro_rag:managecontent (sin
 * archetypes por defecto -> solo site admins, hasta que se delegue).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use core\output\notification;
use local_saberpro_rag\form\asset_class_form;
use local_saberpro_rag\local\governance;
use local_saberpro_rag\local\ingest_config;
use local_saberpro_rag\local\niveles;
use local_saberpro_rag\local\overview;
use local_saberpro_rag\output\ui;
use local_saberpro_rag\services\ingest_engine;
use local_saberpro_rag\services\ingestion_service;

// Gobernanza: permiso del area y registro (local\governance) antes de armar la pagina de administracion.
require_login();
$context = context_system::instance();
governance::guard('motor.documentos', $context);
admin_externalpage_setup('local_saberpro_rag_manageassets');

$pageurl = new moodle_url('/local/saberpro_rag/manage_assets.php');
ui::setup_page($pageurl, get_string('nav_documents', 'local_saberpro_rag'));

// Acciones sobre un documento (pausar, reanudar, reintentar, reprocesar, eliminar). Todas pasan por el servicio: aqui solo se
// valida y se avisa del resultado.
$action = optional_param('action', '', PARAM_ALPHA);
if ($action !== '') {
    require_sesskey();
    $id = required_param('id', PARAM_INT);
    $DB->get_record('local_saberpro_rag_knowledge_asset', ['id' => $id], 'id', MUST_EXIST);

    $message = '';
    $type = notification::NOTIFY_SUCCESS;
    switch ($action) {
        case 'pause':
            $ok = ingestion_service::pause($id);
            $message = get_string($ok ? 'docpaused' : 'docnotpausable', 'local_saberpro_rag');
            $type = $ok ? notification::NOTIFY_SUCCESS : notification::NOTIFY_WARNING;
            break;
        case 'resume':
            $ok = ingestion_service::resume($id);
            $message = get_string($ok ? 'docresumed' : 'docnotresumable', 'local_saberpro_rag');
            $type = $ok ? notification::NOTIFY_SUCCESS : notification::NOTIFY_WARNING;
            break;
        case 'reprocess':
            try {
                $ok = ingestion_service::reprocess($id);
                $message = get_string($ok ? 'reprocessqueued' : 'docbusy', 'local_saberpro_rag');
                $type = $ok ? notification::NOTIFY_SUCCESS : notification::NOTIFY_WARNING;
            } catch (\Throwable $e) {
                $message = $e->getMessage();
                $type = notification::NOTIFY_ERROR;
            }
            break;
        case 'delete':
            $done = ingestion_service::delete($id);
            $message = get_string($done ? 'docdeleted' : 'docdeleting', 'local_saberpro_rag');
            $type = $done ? notification::NOTIFY_SUCCESS : notification::NOTIFY_INFO;
            break;
        default:
            throw new moodle_exception('invalidparameter', 'debug');
    }
    redirect($pageurl, $message, null, $type);
}

// Tarjeta del motor: interruptor general y ajustes.
if (optional_param('saveingest', 0, PARAM_BOOL)) {
    require_sesskey();
    ingest_config::save([
        'ingest_embedpm' => optional_param('ingest_embedpm', ingest_config::DEFAULTS['ingest_embedpm'], PARAM_INT),
        'ingest_embedcap' => optional_param('ingest_embedcap', ingest_config::DEFAULTS['ingest_embedcap'], PARAM_INT),
        'ingest_aicap' => optional_param('ingest_aicap', ingest_config::DEFAULTS['ingest_aicap'], PARAM_INT),
        'ingest_chunkwords' => optional_param('ingest_chunkwords', ingest_config::DEFAULTS['ingest_chunkwords'], PARAM_INT),
        'ingest_chunkwords_q' => optional_param('ingest_chunkwords_q', ingest_config::DEFAULTS['ingest_chunkwords_q'], PARAM_INT),
    ]);
    ingestion_service::set_enabled((bool) optional_param('ingest_enabled', 0, PARAM_BOOL));
    redirect($pageurl, get_string('ingest_saved', 'local_saberpro_rag'), null, notification::NOTIFY_SUCCESS);
}

// Clasificar un documento (nivel, tipo de material y modo de lectura) sin volver a subirlo ni reingestarlo: el RAG filtra por nivel
// y tipo en Moodle, asi que el cambio vale de inmediato para las generaciones que sigan; el modo de lectura se aplica la proxima
// vez que se lea el documento (Reprocesar desde cero).
if ($classifyid = optional_param('classify', 0, PARAM_INT)) {
    $classifyasset = $DB->get_record('local_saberpro_rag_knowledge_asset', ['id' => $classifyid], '*', MUST_EXIST);
    $classifyurl = new moodle_url($pageurl, ['classify' => $classifyid]);
    $classifyform = new asset_class_form($classifyurl);
    $classifyform->set_data((object) ['classify' => $classifyid, 'leveltag' => (string) $classifyasset->leveltag,
        'materialkind' => $classifyasset->materialkind ?: 'marco', 'extractmode' => $classifyasset->extractmode ?: 'auto']);

    if ($classifyform->is_cancelled()) {
        redirect($pageurl);
    } else if ($cdata = $classifyform->get_data()) {
        $DB->update_record('local_saberpro_rag_knowledge_asset', (object) [
            'id' => $classifyid,
            'leveltag' => in_array($cdata->leveltag, niveles::codes(), true) ? $cdata->leveltag : null,
            'materialkind' => $cdata->materialkind === 'preguntas' ? 'preguntas' : 'marco',
            'extractmode' => in_array($cdata->extractmode, ['auto', 'php', 'ia'], true) ? $cdata->extractmode : 'auto',
            'usermodified' => $USER->id,
            'timemodified' => time(),
        ]);
        redirect($pageurl, get_string('assetclassified', 'local_saberpro_rag'), null, notification::NOTIFY_SUCCESS);
    }

    ui::form_page(
        'documents',
        get_string('classifyasset', 'local_saberpro_rag', format_string($classifyasset->name)),
        get_string('classifyintro', 'local_saberpro_rag'),
        $pageurl,
        $classifyform->render(),
        []
    );
    exit;
}

$initialstatus = optional_param('status', '', PARAM_ALPHA);
$assets = $DB->get_records('local_saberpro_rag_knowledge_asset', null, 'timecreated DESC');
$progress = ingestion_service::progress($assets);
$now = time();

$uploaderids = array_unique(array_filter(array_map(static fn($a) => (int) $a->usermodified, $assets)));
$uploaders = $uploaderids ? $DB->get_records_list('user', 'id', $uploaderids, '',
    'id, ' . implode(', ', \core_user\fields::get_name_fields())) : [];

// Grupos del filtro por estado: lo que se ve en el panel agrupa los estados internos.
$groupof = static function (string $status): string {
    return ['processed' => 'processed', 'paused' => 'paused', 'error' => 'error'][$status] ?? 'pending';
};
$counts = ['processed' => 0, 'pending' => 0, 'paused' => 0, 'error' => 0];
$competencyfilters = [];
$working = false;
$rows = [];
$actionurl = static fn(string $name, int $id): string => (new moodle_url($pageurl,
    ['action' => $name, 'id' => $id, 'sesskey' => sesskey()]))->out(false);

foreach ($assets as $asset) {
    $group = $groupof($asset->status);
    $counts[$group]++;
    $competencyfilters[$asset->competencytag] = overview::label($asset->competencytag);

    $state = 'ok';
    $stateicon = 'ok';
    $statelabel = get_string('status_' . $asset->status, 'local_saberpro_rag');
    $details = [];

    switch ($asset->status) {
        case 'error':
            $state = 'bad';
            $stateicon = 'missing';
            break;
        case 'paused':
            $state = 'muted';
            $stateicon = 'pause';
            break;
        case 'deleting':
            $working = true;
            $state = 'warn';
            $stateicon = 'delete';
            break;
        case 'pending':
            $working = true;
            $state = 'info';
            $stateicon = 'pending';
            break;
        case 'processing':
            $working = true;
            if ((int) $asset->pauseduntil > $now) {
                $state = 'warn';
                $stateicon = 'clock';
                $statelabel = get_string('status_waiting', 'local_saberpro_rag');
            } else {
                $state = 'info';
                $stateicon = 'pending';
            }
            break;
    }
    if (!empty($asset->statusdetail)) {
        $details[] = $asset->statusdetail;
    }
    $p = $progress[$asset->id];
    $uploader = $uploaders[$asset->usermodified] ?? null;
    $rows[] = [
        'id' => $asset->id,
        'name' => $asset->name,
        'typeicon' => $asset->type === 'pdf' ? 'filepdf' : 'documents',
        'typelabel' => get_string('type_' . ($asset->type === 'pdf' ? 'pdf' : ($asset->type === 'docx' ? 'docx' : 'texto')),
            'local_saberpro_rag'),
        'competency' => overview::label($asset->competencytag),
        'competencytag' => $asset->competencytag,
        'level' => (in_array((string) $asset->leveltag, niveles::codes(), true)
                ? niveles::label($asset->leveltag) : get_string('assetlevel_general', 'local_saberpro_rag'))
            . ' · ' . get_string('assetkind_short_' . ($asset->materialkind === 'preguntas' ? 'preguntas' : 'marco'), 'local_saberpro_rag'),
        'classifyurl' => (new moodle_url($pageurl, ['classify' => $asset->id]))->out(false),
        'chunks' => $p['total'] > 0 && $asset->phase === 'embed' ? $p['done'] . '/' . $p['total']
            : (string) (int) $asset->chunkcount,
        'status' => $group,
        'state' => $state,
        'stateicon' => $stateicon,
        'statelabel' => $statelabel,
        'detail' => implode(' · ', $details),
        'hasdetail' => !empty($details),
        'showstage' => $asset->status !== 'processed',
        'stage' => $p['stage'],
        'hasbar' => $p['hasbar'],
        'percent' => $p['percent'],
        'eta' => $p['eta'],
        'canpause' => in_array($asset->status, ['pending', 'processing'], true),
        'canresume' => $asset->status === 'paused',
        'canretry' => $asset->status === 'error',
        'canreprocess' => in_array($asset->status, ['processed', 'paused', 'error'], true),
        'pauseurl' => $actionurl('pause', (int) $asset->id),
        'resumeurl' => $actionurl('resume', (int) $asset->id),
        'reprocessurl' => $actionurl('reprocess', (int) $asset->id),
        'deleteurl' => $actionurl('delete', (int) $asset->id),
        'deleteconfirm' => get_string('confirmdeletedoc', 'local_saberpro_rag'),
        'reprocessconfirm' => get_string('confirmreprocessdoc', 'local_saberpro_rag'),
        'date' => ui::date((int) $asset->timecreated),
        'uploader' => $uploader ? fullname($uploader) : '',
        'searchtext' => core_text::strtolower($asset->name . ' ' . overview::label($asset->competencytag) . ' '
            . ($asset->leveltag ?? '')),
    ];
}
asort($competencyfilters);
if (!array_key_exists($initialstatus, $counts)) {
    $initialstatus = '';
}

$statusfilters = [];
foreach (['' => count($assets)] + $counts as $value => $count) {
    $statusfilters[] = [
        'value' => $value,
        'label' => get_string($value === '' ? 'filter_all' : 'filter_' . $value, 'local_saberpro_rag'),
        'count' => $count,
        'active' => $value === $initialstatus,
    ];
}

// Tarjeta del motor de ingesta.
$ov = ingest_engine::overview();
$datefmt = get_string('strftimedatetimeshort', 'langconfig');
if (!$ov['enabled']) {
    [$statelabelkey, $tone] = ['ingest_state_off', 'muted'];
} else if ($ov['pauseuntil'] > $now) {
    [$statelabelkey, $tone] = ['ingest_state_wait', 'warn'];
} else if ($ov['pending'] === 0) {
    [$statelabelkey, $tone] = ['ingest_state_idle', 'muted'];
} else {
    [$statelabelkey, $tone] = ['ingest_state_on', 'ok'];
}
$keys = $ov['slots'];
$capsuffix = static function (int $cap, array $perkey) use ($keys): string {
    if (count($keys) > 1) {
        return get_string('ingest_today_keys', 'local_saberpro_rag', (object) ['k1' => $perkey[1] ?? 0, 'k2' => $perkey[2] ?? 0,
            'cap' => $cap ?: '-']);
    }
    return $cap > 0 ? get_string('ingest_today_cap', 'local_saberpro_rag', $cap) : '';
};
$cronwarning = '';
if ($ov['cronstopped']) {
    $cronwarning = $ov['cronlast'] > 0
        ? get_string('ingest_cron_stopped', 'local_saberpro_rag', userdate($ov['cronlast'], $datefmt))
        : get_string('ingest_cron_never', 'local_saberpro_rag');
}
$ingest = [
    'formaction' => $pageurl->out(false),
    'sesskey' => sesskey(),
    'statelabel' => $ov['pauseuntil'] > $now && $ov['enabled']
        ? get_string('ingest_state_wait', 'local_saberpro_rag', userdate($ov['pauseuntil'], $datefmt))
        : get_string($statelabelkey, 'local_saberpro_rag'),
    'statetone' => $tone,
    'intro' => get_string('ingest_intro', 'local_saberpro_rag'),
    'hascronwarning' => $cronwarning !== '',
    'cronwarning' => $cronwarning,
    'today' => get_string('ingest_today', 'local_saberpro_rag', (object) [
        'embed' => array_sum($ov['embed']), 'embedcap' => $capsuffix($ov['embedcap'], $ov['embed']),
        'ai' => array_sum($ov['ai']), 'aicap' => $capsuffix($ov['aicap'], $ov['ai']),
    ]),
    'hasqueue' => $ov['pending'] > 0,
    'queue' => get_string('ingest_queue', 'local_saberpro_rag', (object) [
        'docs' => $ov['pending'], 'chunks' => $ov['chunksleft'],
        'eta' => $ov['eta'] > 0 ? get_string('ingest_queue_eta', 'local_saberpro_rag', max(1, (int) round($ov['eta'] / MINSECS))) : '',
    ]),
    'enabled' => $ov['enabled'],
    'embedpm' => ingest_config::get('ingest_embedpm'),
    'embedcap' => ingest_config::get('ingest_embedcap'),
    'aicap' => ingest_config::get('ingest_aicap'),
    'chunkwords' => ingest_config::get('ingest_chunkwords'),
    'chunkwordsq' => ingest_config::get('ingest_chunkwords_q'),
];

$totalchunks = array_sum(array_map(static fn($a) => $a->status === 'processed' ? (int) $a->chunkcount : 0, $assets));
$uploadurl = new moodle_url('/local/saberpro_rag/upload_asset.php');

ui::render('assets', [
    'header' => ui::header(
        'documents',
        get_string('nav_documents', 'local_saberpro_rag'),
        get_string('documentsintro', 'local_saberpro_rag', (object) ['total' => count($assets), 'chunks' => $totalchunks]),
        [ui::action($uploadurl, get_string('uploadasset', 'local_saberpro_rag'), 'upload')]
    ),
    'ingest' => $ingest,
    'hasassets' => !empty($rows),
    'assets' => $rows,
    'initialstatus' => $initialstatus,
    'statusfilters' => $statusfilters,
    'competencyfilters' => array_map(static fn($v, $l) => ['value' => $v, 'label' => $l],
        array_keys($competencyfilters), $competencyfilters),
    'haspending' => $working,
    'refreshurl' => $pageurl->out(false),
    'uploadurl' => $uploadurl->out(false),
]);
