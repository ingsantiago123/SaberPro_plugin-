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
 * Panel central del motor RAG SaberPro: un solo punto de entrada desde la
 * barra lateral que muestra que requiere atencion, el estado de cada
 * competencia (que le falta para poder generar preguntas y donde se
 * arregla), las conexiones externas y el flujo de configuracion.
 *
 * Cada seccion se muestra solo si el usuario tiene la capacidad
 * correspondiente (managecontent / manageagents / managemarco pueden estar
 * delegadas a personas distintas) - esta pagina no reemplaza esos controles
 * de acceso, solo los organiza en un solo lugar.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_saberpro_rag\local\governance;
use local_saberpro_rag\local\overview;
use local_saberpro_rag\output\ui;

// Gobernanza: permiso del area y registro (local\governance) antes de armar la pagina de administracion.
require_login();
$context = context_system::instance();
governance::guard('motor.panel', $context);
admin_externalpage_setup('local_saberpro_rag_dashboard');
$cancontent = governance::can('motor.documentos', $context);
$canagents = governance::can('motor.agentes', $context);
$canmarco = governance::can('motor.marco', $context);
$cansettings = governance::can('motor.ajustes', $context);

ui::setup_page(new moodle_url('/local/saberpro_rag/index.php'), get_string('pluginname', 'local_saberpro_rag'));

// Instalacion nueva con el paquete incluido en el plugin: ofrece cargarlo (agentes, marco, ingesta).
if ($cansettings && \local_saberpro_rag\local\paquete::available() && !\local_saberpro_rag\local\paquete::installed()) {
    \core\notification::info(get_string('pkg_offer', 'local_saberpro_rag',
        (new moodle_url('/local/saberpro_rag/instalar_paquete.php'))->out(false)));
}

$marcourl = new moodle_url('/local/saberpro_rag/manage_marco.php');
$distractorsurl = new moodle_url('/local/saberpro_rag/manage_distractor_tipos.php');
$agentsurl = new moodle_url('/local/saberpro_rag/manage_agents.php');
$documentsurl = new moodle_url('/local/saberpro_rag/manage_assets.php');
$uploadurl = new moodle_url('/local/saberpro_rag/upload_asset.php');
$settingsurl = new moodle_url('/admin/settings.php', ['section' => 'local_saberpro_rag']);

$competencies = overview::competencies();
$connections = overview::connections();

// --- Tarjeta por competencia: cada requisito con su estado y, si falta, a
// donde ir a arreglarlo (solo si la persona tiene la capacidad para eso) ---
$competencycards = [];
$readycount = 0;
foreach ($competencies as $c) {
    $label = overview::label($c->tag);
    $checks = [];

    // Marco de referencia.
    $marcodetail = get_string('afirmacionesevidencias', 'local_saberpro_rag', (object) [
        'afirmaciones' => $c->afirmaciones, 'evidencias' => $c->evidencias,
    ]);
    $checks[] = [
        'state' => $c->evidencias > 0 ? 'ok' : 'bad',
        'icon' => $c->evidencias > 0 ? 'ok' : 'missing',
        'title' => get_string('marco', 'local_saberpro_rag'),
        'detail' => $c->evidencias > 0 ? $marcodetail
            : ($c->afirmaciones > 0 ? get_string('check_marco_noevidencias', 'local_saberpro_rag') : get_string('nomarco', 'local_saberpro_rag')),
        'hasaction' => $canmarco && $c->evidencias === 0,
        'url' => (new moodle_url($marcourl, ['newafirmacion' => 1, 'competency' => $c->tag]))->out(false),
        'linklabel' => get_string('configure', 'local_saberpro_rag'),
    ];

    // Distractores.
    $checks[] = [
        'state' => $c->distractores > 0 ? 'ok' : 'bad',
        'icon' => $c->distractores > 0 ? 'ok' : 'missing',
        'title' => get_string('nav_distractors', 'local_saberpro_rag'),
        'detail' => $c->distractores > 0
            ? get_string('check_distractores_ok', 'local_saberpro_rag', $c->distractores)
            : get_string('check_distractores_none', 'local_saberpro_rag'),
        'hasaction' => $canmarco && $c->distractores === 0,
        'url' => $distractorsurl->out(false),
        'linklabel' => get_string('configure', 'local_saberpro_rag'),
    ];

    // Agente.
    if ($c->agent) {
        $summary = overview::structure_summary($c->agent);
        if ($c->agentactive && $c->recursos === 0) {
            // Activo pero sin recursos: no puede armar ni un bloque, asi que no cuenta como listo.
            $checks[] = [
                'state' => 'bad',
                'icon' => 'missing',
                'title' => get_string('agent', 'local_saberpro_rag'),
                'detail' => get_string('check_agent_norecursos', 'local_saberpro_rag'),
                'hasaction' => $canagents,
                'url' => (new moodle_url($agentsurl, ['edit' => $c->agent->id]))->out(false),
                'linklabel' => get_string('configure', 'local_saberpro_rag'),
            ];
        } else {
            $checks[] = [
                'state' => $c->agentactive ? 'ok' : 'warn',
                'icon' => $c->agentactive ? 'ok' : 'pause',
                'title' => get_string('agent', 'local_saberpro_rag'),
                'detail' => get_string($c->agentactive ? 'check_agent_active' : 'check_agent_paused', 'local_saberpro_rag',
                    $summary . ' · ' . get_string('recursoscount', 'local_saberpro_rag', $c->recursos)),
                'hasaction' => $canagents && !$c->agentactive,
                'url' => (new moodle_url($agentsurl, ['edit' => $c->agent->id]))->out(false),
                'linklabel' => get_string('review', 'local_saberpro_rag'),
            ];
        }
    } else {
        $checks[] = [
            'state' => 'bad',
            'icon' => 'missing',
            'title' => get_string('agent', 'local_saberpro_rag'),
            'detail' => get_string('noagent', 'local_saberpro_rag'),
            'hasaction' => $canagents && $c->afirmaciones > 0,
            'url' => (new moodle_url($agentsurl, ['new' => 1, 'competency' => $c->tag]))->out(false),
            'linklabel' => get_string('create', 'local_saberpro_rag'),
        ];
    }

    // Documentos (opcional: sin ellos se genera en Zero-Shot).
    $docdetail = $c->docsprocessed > 0
        ? get_string('check_docs_ok', 'local_saberpro_rag', (object) ['docs' => $c->docsprocessed, 'chunks' => $c->chunks])
        : get_string('check_docs_none', 'local_saberpro_rag');
    if ($c->docspending > 0) {
        $docdetail .= ' · ' . get_string('check_docs_pending', 'local_saberpro_rag', $c->docspending);
    }
    if ($c->docserror > 0) {
        $docdetail .= ' · ' . get_string('check_docs_error', 'local_saberpro_rag', $c->docserror);
    }
    $checks[] = [
        'state' => $c->docserror > 0 ? 'warn' : ($c->docsprocessed > 0 ? 'ok' : 'optional'),
        'icon' => $c->docserror > 0 ? 'warning' : ($c->docsprocessed > 0 ? 'ok' : 'info'),
        'title' => get_string('documents', 'local_saberpro_rag'),
        'detail' => $docdetail,
        'hasaction' => $cancontent && ($c->docsprocessed === 0 || $c->docserror > 0) && $c->afirmaciones > 0,
        'url' => ($c->docserror > 0 ? $documentsurl : $uploadurl)->out(false),
        'linklabel' => get_string($c->docserror > 0 ? 'review' : 'upload', 'local_saberpro_rag'),
    ];

    if ($c->ready) {
        $readycount++;
    }
    $competencycards[] = [
        'tag' => $c->tag,
        'label' => $label,
        'ready' => $c->ready,
        'pilllabel' => get_string($c->ready ? 'readytogenerate' : 'notready', 'local_saberpro_rag'),
        'progress' => (int) round($c->requiredok / 3 * 100),
        'progresslabel' => get_string('requirementsprogress', 'local_saberpro_rag', $c->requiredok),
        'checks' => $checks,
    ];
}

// --- Lo que requiere atencion, ordenado de mas a menos grave ---
$attention = [];
if (!$connections->gemini) {
    $attention[] = [
        'level' => 'bad', 'icon' => 'key',
        'text' => get_string('attention_nogemini', 'local_saberpro_rag'),
        'url' => $cansettings ? $settingsurl->out(false) : '',
        'linklabel' => get_string('configure', 'local_saberpro_rag'),
    ];
}
if (!$connections->supabase) {
    $attention[] = [
        'level' => 'warn', 'icon' => 'database',
        'text' => get_string('attention_nosupabase', 'local_saberpro_rag'),
        'url' => $cansettings ? $settingsurl->out(false) : '',
        'linklabel' => get_string('configure', 'local_saberpro_rag'),
    ];
}
foreach ($competencies as $c) {
    if ($c->ready || ($c->afirmaciones === 0 && !$c->agent)) {
        continue;
    }
    $missing = [];
    if ($c->evidencias === 0) {
        $missing[] = get_string('missing_evidencias', 'local_saberpro_rag');
    }
    if ($c->distractores === 0) {
        $missing[] = get_string('missing_distractores', 'local_saberpro_rag');
    }
    if (!$c->agentactive) {
        $missing[] = get_string($c->agent ? 'missing_agentpaused' : 'missing_agent', 'local_saberpro_rag');
    } else if ($c->recursos === 0) {
        $missing[] = get_string('missing_recursos', 'local_saberpro_rag');
    }
    // A donde ir primero: el primer requisito que falta en el orden del flujo.
    if ($c->evidencias === 0) {
        [$url, $can] = [new moodle_url($marcourl, ['newafirmacion' => 1, 'competency' => $c->tag]), $canmarco];
    } else if ($c->distractores === 0) {
        [$url, $can] = [$distractorsurl, $canmarco];
    } else if ($c->agent) {
        [$url, $can] = [new moodle_url($agentsurl, ['edit' => $c->agent->id]), $canagents];
    } else {
        [$url, $can] = [new moodle_url($agentsurl, ['new' => 1, 'competency' => $c->tag]), $canagents];
    }
    $attention[] = [
        'level' => 'bad', 'icon' => 'missing',
        'text' => get_string('attention_notready', 'local_saberpro_rag', (object) [
            'competency' => s(overview::label($c->tag)),
            'missing' => s(implode(', ', $missing)),
        ]),
        'url' => $can ? $url->out(false) : '',
        'linklabel' => get_string('fix', 'local_saberpro_rag'),
    ];
}
$levelattention = [];
// Nivel TyT / Pro: una competencia lista que aun no tiene el perfil de sus dos niveles, o que no tiene ejemplares
// de preguntas reales para alguno, genera igual pero con las reglas generales (informativo, no bloquea).
foreach ($competencies as $c) {
    if (!$c->ready || !$c->agent) {
        continue;
    }
    if ($c->perfiles < count(\local_saberpro_rag\local\niveles::codes())) {
        $levelattention[] = [
            'level' => 'info', 'icon' => 'info',
            'text' => get_string('attention_noperfil', 'local_saberpro_rag', s(overview::label($c->tag))),
            'url' => $canagents ? (new moodle_url($agentsurl, ['edit' => $c->agent->id]))->out(false) : '',
            'linklabel' => get_string('review', 'local_saberpro_rag'),
        ];
    }
    $sinejemplares = [];
    foreach (\local_saberpro_rag\local\niveles::codes() as $nivel) {
        if (($nivel === \local_saberpro_rag\local\niveles::TYT ? $c->ejemplarestyt : $c->ejemplarespro) === 0) {
            $sinejemplares[] = \local_saberpro_rag\local\niveles::label($nivel);
        }
    }
    if ($sinejemplares) {
        $levelattention[] = [
            'level' => 'info', 'icon' => 'info',
            'text' => get_string('attention_noejemplares', 'local_saberpro_rag', (object) [
                'competency' => s(overview::label($c->tag)),
                'levels' => s(implode(', ', $sinejemplares)),
            ]),
            'url' => $cancontent ? $documentsurl->out(false) : '',
            'linklabel' => get_string('review', 'local_saberpro_rag'),
        ];
    }
}
$docerrors = array_sum(array_map(static fn($c) => $c->docserror, $competencies));
if ($docerrors > 0) {
    $attention[] = [
        'level' => 'warn', 'icon' => 'warning',
        'text' => get_string('attention_docerrors', 'local_saberpro_rag', $docerrors),
        'url' => $cancontent ? (new moodle_url($documentsurl, ['status' => 'error']))->out(false) : '',
        'linklabel' => get_string('review', 'local_saberpro_rag'),
    ];
}
$orphans = overview::orphan_distractor_count();
if ($orphans > 0) {
    $attention[] = [
        'level' => 'warn', 'icon' => 'distractor',
        'text' => get_string('attention_orphandistractors', 'local_saberpro_rag', $orphans),
        'url' => $canmarco ? $distractorsurl->out(false) : '',
        'linklabel' => get_string('review', 'local_saberpro_rag'),
    ];
}
$emptyafirmaciones = overview::empty_afirmacion_count();
if ($emptyafirmaciones > 0) {
    $attention[] = [
        'level' => 'info', 'icon' => 'info',
        'text' => get_string('attention_emptyafirmaciones', 'local_saberpro_rag', $emptyafirmaciones),
        'url' => $canmarco ? $marcourl->out(false) : '',
        'linklabel' => get_string('review', 'local_saberpro_rag'),
    ];
}
foreach ($levelattention as $item) {
    $attention[] = $item;
}

// --- Cifras generales (solo de las secciones que la persona puede abrir) ---
$kpis = [];
$totalcompetencies = count(array_filter($competencies, static fn($c) => $c->afirmaciones > 0 || $c->agent));
$kpis[] = [
    'icon' => 'target',
    'label' => get_string('kpi_ready', 'local_saberpro_rag'),
    'value' => get_string('xofy', 'local_saberpro_rag', (object) ['x' => $readycount, 'y' => $totalcompetencies]),
    'sub' => get_string('kpi_ready_sub', 'local_saberpro_rag'),
    'url' => '#spr-comp-grid',
    'tone' => ($totalcompetencies > 0 && $readycount === $totalcompetencies) ? 'good' : 'bad',
];
if ($canmarco) {
    $kpis[] = [
        'icon' => 'marco',
        'label' => get_string('nav_marco', 'local_saberpro_rag'),
        'value' => $DB->count_records('local_saberpro_rag_marco_afirmacion'),
        'sub' => get_string('kpi_marco_sub', 'local_saberpro_rag', $DB->count_records('local_saberpro_rag_marco_evidencia')),
        'url' => $marcourl->out(false),
        'tone' => '',
    ];
    $kpis[] = [
        'icon' => 'distractor',
        'label' => get_string('nav_distractors', 'local_saberpro_rag'),
        'value' => $DB->count_records('local_saberpro_rag_distractor_tipo', ['isactive' => 1]),
        'sub' => get_string('kpi_distractors_sub', 'local_saberpro_rag', $DB->count_records('local_saberpro_rag_distractor_tipo')),
        'url' => $distractorsurl->out(false),
        'tone' => '',
    ];
}
if ($canagents) {
    $kpis[] = [
        'icon' => 'agent',
        'label' => get_string('nav_agents', 'local_saberpro_rag'),
        'value' => $DB->count_records('local_saberpro_rag_agent', ['isactive' => 1]),
        'sub' => get_string('kpi_agents_sub', 'local_saberpro_rag', $DB->count_records('local_saberpro_rag_agent')),
        'url' => $agentsurl->out(false),
        'tone' => '',
    ];
}
if ($cancontent) {
    $kpis[] = [
        'icon' => 'documents',
        'label' => get_string('nav_documents', 'local_saberpro_rag'),
        'value' => array_sum(array_map(static fn($c) => $c->docsprocessed, $competencies)),
        'sub' => get_string('kpi_documents_sub', 'local_saberpro_rag', (object) [
            'total' => array_sum(array_map(static fn($c) => $c->docstotal, $competencies)),
            'chunks' => array_sum(array_map(static fn($c) => $c->chunks, $competencies)),
        ]),
        'url' => $documentsurl->out(false),
        'tone' => '',
    ];
}

// --- Columna lateral ---
$connectionrows = [
    [
        'label' => get_string('connection_gemini', 'local_saberpro_rag'),
        'detail' => get_string('connection_gemini_sub', 'local_saberpro_rag'),
        'state' => $connections->gemini ? 'ok' : 'bad',
        'icon' => $connections->gemini ? 'ok' : 'missing',
        'statelabel' => get_string($connections->gemini ? 'configured' : 'notconfigured', 'local_saberpro_rag'),
    ],
    [
        'label' => get_string('connection_geminisecondary', 'local_saberpro_rag'),
        'detail' => get_string('connection_geminisecondary_sub', 'local_saberpro_rag'),
        'state' => $connections->geminisecondary ? 'ok' : 'muted',
        'icon' => $connections->geminisecondary ? 'ok' : 'info',
        'statelabel' => get_string($connections->geminisecondary ? 'configured' : 'optional', 'local_saberpro_rag'),
    ],
    [
        'label' => get_string('connection_supabase', 'local_saberpro_rag'),
        'detail' => get_string('connection_supabase_sub', 'local_saberpro_rag'),
        'state' => $connections->supabase ? 'ok' : 'bad',
        'icon' => $connections->supabase ? 'ok' : 'missing',
        'statelabel' => get_string($connections->supabase ? 'configured' : 'notconfigured', 'local_saberpro_rag'),
    ],
];

$flow = [];
$flowsteps = [
    ['marco', $marcourl, $canmarco],
    ['distractors', $distractorsurl, $canmarco],
    ['agents', $agentsurl, $canagents],
    ['documents', $documentsurl, $cancontent],
];
foreach ($flowsteps as $i => [$key, $url, $can]) {
    $flow[] = [
        'num' => $i + 1,
        'title' => get_string('flow_' . $key . '_title', 'local_saberpro_rag'),
        'text' => get_string('flow_' . $key . '_text', 'local_saberpro_rag'),
        'url' => $can ? $url->out(false) : '',
    ];
}

$recentdocs = [];
if ($cancontent) {
    foreach ($DB->get_records('local_saberpro_rag_knowledge_asset', null, 'timecreated DESC', '*', 0, 5) as $asset) {
        $state = ['processed' => 'ok', 'pending' => 'info', 'processing' => 'info', 'deleting' => 'info', 'error' => 'bad'][$asset->status]
            ?? 'muted';
        $recentdocs[] = [
            'name' => $asset->name,
            'typeicon' => $asset->type === 'pdf' ? 'filepdf' : 'documents',
            'competency' => overview::label($asset->competencytag),
            'date' => ui::date((int) $asset->timecreated),
            'state' => $state,
            'icon' => ['ok' => 'ok', 'info' => 'pending', 'bad' => 'missing'][$state] ?? 'info',
            'statelabel' => get_string('status_' . $asset->status, 'local_saberpro_rag'),
        ];
    }
}

$actions = [];
if ($cancontent) {
    $actions[] = ui::action($uploadurl, get_string('uploadasset', 'local_saberpro_rag'), 'upload');
}

$context = [
    'header' => ui::header(
        'dashboard',
        get_string('dashboardtitle', 'local_saberpro_rag'),
        get_string('dashboardintro', 'local_saberpro_rag'),
        $actions
    ),
    'attention' => $attention,
    'hasattention' => !empty($attention),
    'allgood' => empty($attention) && $totalcompetencies > 0,
    'allgoodtext' => get_string('allgoodtext', 'local_saberpro_rag', $readycount),
    'kpis' => $kpis,
    'competencies' => $competencycards,
    'hascompetencies' => !empty($competencycards),
    'canmarco' => $canmarco,
    'emptyurl' => (new moodle_url($marcourl, ['newafirmacion' => 1]))->out(false),
    'connections' => $connectionrows,
    'settingsurl' => $cansettings ? $settingsurl->out(false) : '',
    'flow' => $flow,
    'recentdocs' => $recentdocs,
    'hasrecentdocs' => !empty($recentdocs),
    'documentsurl' => $documentsurl->out(false),
];

ui::render('dashboard', $context);
