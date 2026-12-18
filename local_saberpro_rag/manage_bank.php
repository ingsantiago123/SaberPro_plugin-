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
 * Banco de preguntas (plan v3): cuanto hay por competencia y nivel, y el listado de bloques con vista previa y la
 * accion de retirar (lo importado entro sin validar: aqui se saca lo malo). La generacion de lotes no vive aqui.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_saberpro_rag\local\governance;
use local_saberpro_rag\local\niveles;
use local_saberpro_rag\local\overview;
use local_saberpro_rag\local\recursos;
use local_saberpro_rag\output\ui;
use local_saberpro_rag\services\bank_generator;
use local_saberpro_rag\services\bank_service;

// Gobernanza: permiso del area y registro (local\governance) antes de armar la pagina de administracion.
require_login();
$context = context_system::instance();
governance::guard('motor.banco', $context);
admin_externalpage_setup('local_saberpro_rag_managebank');

$filters = [
    'tag' => optional_param('tag', '', PARAM_ALPHANUMEXT),
    'nivel' => optional_param('nivel', '', PARAM_ALPHA),
    'status' => optional_param('status', bank_service::STATUS_APROBADO, PARAM_ALPHA),
    'origen' => optional_param('origen', '', PARAM_ALPHANUMEXT),
    'flag' => optional_param('flag', '', PARAM_ALPHANUMEXT),
];
$page = optional_param('page', 0, PARAM_INT);
$perpage = 25;

$pageurl = new moodle_url('/local/saberpro_rag/manage_bank.php', array_filter($filters) + ['page' => $page]);
ui::setup_page($pageurl, get_string('nav_bank', 'local_saberpro_rag'));

bank_service::ensure_config();

$action = optional_param('action', '', PARAM_ALPHA);

// Guardar la configuracion de la generacion automatica (global y por seccion).
if ($action === 'saveconfig') {
    require_sesskey();
    $plugin = 'local_saberpro_rag';
    set_config('bankgen_enabled', optional_param('gen_enabled', 0, PARAM_BOOL) ? 1 : 0, $plugin);
    set_config('bankgen_batchsize', max(1, min(25, optional_param('gen_batchsize', 10, PARAM_INT))), $plugin);
    set_config('bankgen_dailycap', max(0, min(5000, optional_param('gen_dailycap', 0, PARAM_INT))), $plugin);
    if (optional_param('gen_enabled', 0, PARAM_BOOL)) {
        // Reactivar la generacion tambien la saca de una espera por cuota o por una caida del servicio.
        set_config('bankgen_pauseuntil', 0, $plugin);
    }
    $targets = optional_param_array('target', [], PARAM_INT);
    $reserves = optional_param_array('reserve', [], PARAM_INT);
    $actives = optional_param_array('secon', [], PARAM_INT);
    foreach (bank_service::sections() as $section) {
        $id = $section['id'];
        bank_service::save_section($id, $targets[$id] ?? $section['target'], $reserves[$id] ?? $section['reservepct'],
            !empty($actives[$id]));
    }
    redirect($pageurl, get_string('bankgen_saved', 'local_saberpro_rag'), null,
        \core\output\notification::NOTIFY_SUCCESS);
}

// Retirar / restaurar un bloque.
if ($action !== '') {
    require_sesskey();
    $id = required_param('id', PARAM_INT);
    $status = $action === 'retire' ? bank_service::STATUS_RETIRADO : bank_service::STATUS_APROBADO;
    bank_service::set_status([$id], $status);
    redirect($pageurl, get_string($action === 'retire' ? 'bankretired' : 'bankrestored', 'local_saberpro_rag'),
        null, \core\output\notification::NOTIFY_SUCCESS);
}

// Resumen por competencia y nivel.
$counts = bank_service::counts();
$summary = [];
foreach ($counts as $tag => $niveles) {
    foreach ($niveles as $nivel => $c) {
        $summary[] = [
            'competency' => overview::label($tag),
            'nivel' => niveles::label($nivel),
            'general' => $c[bank_service::STATUS_APROBADO][bank_service::POOL_GENERAL],
            'final' => $c[bank_service::STATUS_APROBADO][bank_service::POOL_FINAL],
            'blocks' => $c[bank_service::STATUS_APROBADO]['bloques'],
            'borrador' => $c[bank_service::STATUS_BORRADOR],
            'retirado' => $c[bank_service::STATUS_RETIRADO],
            'url' => (new moodle_url('/local/saberpro_rag/manage_bank.php', ['tag' => $tag, 'nivel' => $nivel]))->out(false),
        ];
    }
}
usort($summary, static fn(array $a, array $b): int => [$a['competency'], $a['nivel']] <=> [$b['competency'], $b['nivel']]);
$totalapproved = array_sum(array_column($summary, 'general')) + array_sum(array_column($summary, 'final'));

// Listado.
[$rows, $total] = bank_service::search($filters, $page, $perpage);
$haspreview = file_exists($CFG->dirroot . '/mod/saberpro/bank_preview.php');
$blocks = [];
foreach ($rows as $row) {
    $isretired = $row->status === bank_service::STATUS_RETIRADO;
    $flags = array_filter(explode(',', (string) $row->auditflags));
    $blocks[] = [
        'id' => (int) $row->id,
        'competency' => overview::label($row->competencytag),
        'nivel' => niveles::label($row->nivel),
        'recurso' => recursos::exists($row->recurso) ? recursos::label($row->recurso) : $row->recurso,
        'tipo' => get_string('banktipo_' . ($row->tipo === 'grupo' ? 'grupo' : 'individual'), 'local_saberpro_rag',
            (int) $row->questioncount),
        'tema' => $row->tema ? format_string($row->tema) : '',
        'stem' => ui::excerpt(strip_tags((string) $row->firststem), 160),
        'origen' => get_string('bankorigen_' . $row->origen, 'local_saberpro_rag'),
        'status' => $row->status,
        'statuslabel' => get_string('bankstatus_' . $row->status, 'local_saberpro_rag'),
        'statetone' => $isretired ? 'muted' : ($row->status === bank_service::STATUS_BORRADOR ? 'warn' : 'ok'),
        'flags' => array_map(static fn(string $f): array => ['label' => get_string('bankflag_' . $f, 'local_saberpro_rag')],
            array_values($flags)),
        'date' => ui::date((int) $row->timecreated),
        'previewurl' => $haspreview ? (new moodle_url('/mod/saberpro/bank_preview.php', ['id' => $row->id]))->out(false) : '',
        'isretired' => $isretired,
        'actionurl' => (new moodle_url($pageurl, ['action' => $isretired ? 'restore' : 'retire', 'id' => $row->id,
            'sesskey' => sesskey()]))->out(false),
    ];
}

// Opciones de los filtros.
$option = static fn(string $value, string $label, string $current): array =>
    ['value' => $value, 'label' => $label, 'selected' => $value === $current];
$tagoptions = [$option('', get_string('allcompetencies', 'local_saberpro_rag'), $filters['tag'])];
foreach (array_keys($counts) as $tag) {
    $tagoptions[] = $option($tag, overview::label($tag), $filters['tag']);
}
$niveloptions = [$option('', get_string('banknivel_all', 'local_saberpro_rag'), $filters['nivel'])];
foreach (niveles::codes() as $nivel) {
    $niveloptions[] = $option($nivel, niveles::label($nivel), $filters['nivel']);
}
$statusoptions = [$option('', get_string('bankstatus_all', 'local_saberpro_rag'), $filters['status'])];
foreach ([bank_service::STATUS_APROBADO, bank_service::STATUS_BORRADOR, bank_service::STATUS_RETIRADO] as $status) {
    $statusoptions[] = $option($status, get_string('bankstatus_' . $status, 'local_saberpro_rag'), $filters['status']);
}
$origenoptions = [$option('', get_string('bankorigen_all', 'local_saberpro_rag'), $filters['origen'])];
foreach ([bank_service::ORIGEN_IMPORTADO, bank_service::ORIGEN_RETO, bank_service::ORIGEN_LOTE] as $origen) {
    $origenoptions[] = $option($origen, get_string('bankorigen_' . $origen, 'local_saberpro_rag'), $filters['origen']);
}
$flagoptions = [
    $option('', get_string('bankflag_all', 'local_saberpro_rag'), $filters['flag']),
    $option(bank_service::FLAG_LETRAS, get_string('bankflag_letras', 'local_saberpro_rag'), $filters['flag']),
    $option('tipos_repetidos', get_string('bankflag_tipos_repetidos', 'local_saberpro_rag'), $filters['flag']),
    $option('tipo_visual_sin_dato', get_string('bankflag_tipo_visual_sin_dato', 'local_saberpro_rag'), $filters['flag']),
    $option('clave_tipificada', get_string('bankflag_clave_tipificada', 'local_saberpro_rag'), $filters['flag']),
];

$baseurl = new moodle_url('/local/saberpro_rag/manage_bank.php', array_filter($filters));
$header = ui::header('bank', get_string('nav_bank', 'local_saberpro_rag'), get_string('bank_subtitle', 'local_saberpro_rag'), [
    ui::action(new moodle_url('/local/saberpro_rag/import_bank.php'), get_string('csv_title', 'local_saberpro_rag'), 'upload'),
]);

// --- Generacion automatica ---
$gen = bank_generator::overview();
$now = time();
$datefmt = get_string('strftimedatetimeshort', 'langconfig');
$statelabels = [
    'on' => ['bankgen_state_on', 'ok', null],
    'off' => ['bankgen_state_off', 'muted', null],
    'wait' => ['bankgen_state_wait', 'warn', $gen['pauseuntil'] > 0 ? userdate($gen['pauseuntil'], $datefmt) : ''],
    'cap' => ['bankgen_state_cap', 'warn', null],
    'done' => ['bankgen_state_done', 'ok', null],
];
[$statekey, $statetone, $stateparam] = $statelabels[$gen['state']];

$sectionrows = [];
foreach ($gen['sections'] as $s) {
    if (!$s['available']) {
        [$seckey, $sectone] = ['bankgen_sec_noagent', 'muted'];
    } else if (!$s['enabled']) {
        [$seckey, $sectone] = ['bankgen_sec_off', 'muted'];
    } else if ($s['approved'] >= $s['target']) {
        [$seckey, $sectone] = ['bankgen_sec_complete', 'ok'];
    } else if ($s['pauseduntil'] > $now) {
        [$seckey, $sectone] = ['bankgen_sec_wait', 'warn'];
    } else {
        [$seckey, $sectone] = ['bankgen_sec_running', 'info'];
    }
    $waiting = $s['pauseduntil'] > $now;
    $sectionrows[] = [
        'id' => $s['id'],
        'label' => overview::label($s['tag']),
        'nivel' => niveles::label($s['nivel']),
        'progress' => get_string('bankgen_progress', 'local_saberpro_rag',
            (object) ['approved' => $s['approved'], 'target' => $s['target']]),
        'detail' => get_string('bankgen_progress_detail', 'local_saberpro_rag',
            (object) ['general' => $s['general'], 'final' => $s['final']]),
        'pct' => $s['target'] > 0 ? min(100, (int) round(100 * $s['approved'] / $s['target'])) : 100,
        'target' => $s['target'],
        'reserve' => $s['reservepct'],
        'enabled' => $s['enabled'],
        'statelabel' => get_string($seckey, 'local_saberpro_rag'),
        'statetone' => $sectone,
        'note' => $waiting ? ($s['lasterror'] !== '' ? $s['lasterror'] : userdate($s['pauseduntil'], $datefmt)) : '',
        'lastbatch' => $s['lastbatch']
            ? get_string('bankgen_lastbatch', 'local_saberpro_rag', userdate($s['lastbatch'], $datefmt)) : '',
    ];
}

$batchrows = [];
$batchtones = ['ok' => 'ok', 'parcial' => 'info', 'vacio' => 'warn', 'tope' => 'warn', 'cuota' => 'warn', 'config' => 'bad',
    'error' => 'bad'];
foreach ($DB->get_records('local_saberpro_rag_bank_batch', null, 'id DESC', '*', 0, 12) as $b) {
    $batchrows[] = [
        'when' => userdate((int) $b->timecreated, $datefmt),
        'section' => overview::label($b->competencytag) . ' · ' . niveles::label($b->nivel),
        'asked' => (int) $b->requested,
        'generated' => (int) $b->generatedcount,
        'saved' => (int) $b->approved,
        'discarded' => (int) $b->similar + (int) $b->flagged,
        'discardedtitle' => get_string('bankgen_discarded_title', 'local_saberpro_rag',
            (object) ['similar' => (int) $b->similar, 'flagged' => (int) $b->flagged]),
        'calls' => (int) $b->calls,
        'statuslabel' => get_string('batchstatus_' . $b->status, 'local_saberpro_rag'),
        'statustone' => $batchtones[$b->status] ?? 'muted',
        'detail' => (string) $b->detail,
    ];
}

$cap = (int) $gen['dailycap'];
$etatime = $gen['days_cap'] > 1 && $gen['days_cap'] * 24 > $gen['hours']
    ? get_string('bankgen_eta_days', 'local_saberpro_rag', $gen['days_cap'])
    : get_string('bankgen_eta_hours', 'local_saberpro_rag', number_format(max(0.1, $gen['hours']), 1));

$capstring = '';
if ($cap > 0) {
    $capstring = $gen['keys'] > 1
        ? get_string('bankgen_today_keys', 'local_saberpro_rag', (object) ['cap' => $cap,
            'k1' => $gen['today_banco_keys'][1] ?? 0, 'k2' => $gen['today_banco_keys'][2] ?? 0])
        : get_string('bankgen_today_cap', 'local_saberpro_rag', $cap);
}

$gencontext = [
    'intro' => get_string('bankgen_intro', 'local_saberpro_rag',
        (object) ['minutes' => $gen['interval'], 'batch' => $gen['batchsize']]),
    'formaction' => (new moodle_url('/local/saberpro_rag/manage_bank.php'))->out(false),
    'sesskey' => sesskey(),
    'enabled' => $gen['enabled'],
    'batchsize' => $gen['batchsize'],
    'dailycap' => $cap,
    'statelabel' => get_string($statekey, 'local_saberpro_rag', $stateparam),
    'statetone' => $statetone,
    'today' => get_string('bankgen_today', 'local_saberpro_rag', (object) [
        'banco' => $gen['today_banco'],
        'cap' => $capstring,
        'otros' => $gen['today_otros'],
    ]),
    'capct' => $cap > 0 ? min(100, (int) round(100 * $gen['today_banco'] / ($cap * max(1, $gen['keys'])))) : 0,
    'hascap' => $cap > 0,
    'hascronwarning' => $gen['enabled'] && $gen['cronstale'],
    'cronwarning' => $gen['cronlast'] > 0
        ? get_string('bankgen_cron_stopped', 'local_saberpro_rag', userdate($gen['cronlast'], $datefmt))
        : get_string('bankgen_cron_never', 'local_saberpro_rag'),
    'hasnextrun' => $gen['nextrun'] > 0 && !$gen['cronstale'],
    'nextrun' => $gen['nextrun'] > 0
        ? get_string('bankgen_nextrun', 'local_saberpro_rag', userdate($gen['nextrun'], $datefmt)) : '',
    'haseta' => $gen['missing'] > 0,
    'eta' => get_string('bankgen_eta', 'local_saberpro_rag', (object) ['missing' => $gen['missing'],
        'batches' => $gen['batches'], 'calls' => $gen['calls'], 'time' => $etatime]),
    'sections' => $sectionrows,
    'hassections' => !empty($sectionrows),
    'batchrows' => $batchrows,
    'hasbatches' => !empty($batchrows),
];

ui::render('bank', [
    'gen' => $gencontext,
    'header' => $header,
    'summary' => $summary,
    'hassummary' => !empty($summary),
    'totalapproved' => $totalapproved,
    'formurl' => (new moodle_url('/local/saberpro_rag/manage_bank.php'))->out(false),
    'tagoptions' => $tagoptions,
    'niveloptions' => $niveloptions,
    'statusoptions' => $statusoptions,
    'origenoptions' => $origenoptions,
    'flagoptions' => $flagoptions,
    'blocks' => $blocks,
    'hasblocks' => !empty($blocks),
    'total' => $total,
    'paging' => $OUTPUT->paging_bar($total, $page, $perpage, $baseurl),
]);
