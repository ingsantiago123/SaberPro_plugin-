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
 * Panel de administracion de agentes (system prompt + plantilla por
 * competencia). Solo accesible con local/saberpro_rag:manageagents (sin
 * archetypes por defecto -> solo site admins, hasta que se delegue) - puede
 * ser un grupo de personas distinto al que gestiona documentos
 * (managecontent), tal como pidio el usuario desde el inicio.
 *
 * Dos vistas en la misma URL: el listado (tarjetas) y el formulario
 * enfocado (?new=1[&competency=x] o ?edit=id), en vez de tener el
 * formulario siempre pegado debajo del listado.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_saberpro_rag\form\agent_form;
use local_saberpro_rag\local\governance;
use local_saberpro_rag\local\niveles;
use local_saberpro_rag\local\overview;
use local_saberpro_rag\local\recursos;
use local_saberpro_rag\output\ui;

// Gobernanza: permiso del area y registro (local\governance) antes de armar la pagina de administracion.
require_login();
$context = context_system::instance();
governance::guard('motor.agentes', $context);
admin_externalpage_setup('local_saberpro_rag_manageagents');

$editid = optional_param('edit', 0, PARAM_INT);
$isnew = optional_param('new', 0, PARAM_BOOL);
$prefill = optional_param('competency', '', PARAM_ALPHANUMEXT);

$listurl = new moodle_url('/local/saberpro_rag/manage_agents.php');
ui::setup_page($listurl, get_string('nav_agents', 'local_saberpro_rag'));

// --- Acciones ---

if ($deleteid = optional_param('delete', 0, PARAM_INT)) {
    require_sesskey();
    $DB->delete_records('local_saberpro_rag_agent_recurso', ['agentid' => $deleteid]);
    $DB->delete_records('local_saberpro_rag_agent_nivel', ['agentid' => $deleteid]);
    $DB->delete_records('local_saberpro_rag_agent', ['id' => $deleteid]);
    redirect($listurl, get_string('agentdeleted', 'local_saberpro_rag'), null, \core\output\notification::NOTIFY_INFO);
}

if ($toggleid = optional_param('toggle', 0, PARAM_INT)) {
    require_sesskey();
    $agent = $DB->get_record('local_saberpro_rag_agent', ['id' => $toggleid], '*', MUST_EXIST);
    $DB->update_record('local_saberpro_rag_agent', (object) [
        'id' => $agent->id,
        'isactive' => $agent->isactive ? 0 : 1,
        'usermodified' => $USER->id,
        'timemodified' => time(),
    ]);
    redirect(
        $listurl,
        get_string($agent->isactive ? 'agentpausedmsg' : 'agentactivatedmsg', 'local_saberpro_rag',
            overview::label($agent->competencytag)),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// --- Formulario (vista enfocada) ---

$editrecord = $editid ? $DB->get_record('local_saberpro_rag_agent', ['id' => $editid], '*', MUST_EXIST) : null;

// Competencias validas = las que ya tienen al menos una afirmacion en el
// marco (si no, rag_orchestrator rechazaria cualquier generacion de todas
// formas), y que todavia no tienen agente (hay un indice unico por
// competencia). Al editar, la del propio agente siempre se incluye aunque
// ya no este en el marco - si no, el select mostraria otra y guardar le
// cambiaria la competencia sin avisar.
$taken = $DB->get_records_menu('local_saberpro_rag_agent', null, '', 'competencytag, id');
$competenciasoptions = [];
foreach (overview::marco_competency_options() as $tag => $label) {
    if (!isset($taken[$tag]) || ($editrecord && $editrecord->competencytag === $tag)) {
        $competenciasoptions[$tag] = $label;
    }
}
if ($editrecord && !isset($competenciasoptions[$editrecord->competencytag])) {
    $competenciasoptions[$editrecord->competencytag] = overview::label($editrecord->competencytag);
}

$savedrecursos = $editrecord
    ? $DB->get_records_menu('local_saberpro_rag_agent_recurso', ['agentid' => $editrecord->id], 'id', 'recurso, prioridad')
    : [];
$savedrecursos = array_map('intval', array_filter($savedrecursos, [recursos::class, 'exists'], ARRAY_FILTER_USE_KEY));

$savednivelesrecurso = $editrecord
    ? $DB->get_records_menu('local_saberpro_rag_agent_recurso', ['agentid' => $editrecord->id], 'id', 'recurso, niveles')
    : [];

// Perfil guardado por nivel: nivel => fila (o null).
$savedperfiles = [];
foreach (niveles::codes() as $nivel) {
    $savedperfiles[$nivel] = $editrecord
        ? $DB->get_record('local_saberpro_rag_agent_nivel', ['agentid' => $editrecord->id, 'nivel' => $nivel])
        : null;
}

$formurl = new moodle_url($listurl, $editrecord ? ['edit' => $editrecord->id] : ['new' => 1]);
$form = new agent_form($formurl, [
    'competencias' => $competenciasoptions,
    'recursos' => $savedrecursos,
    'niveles' => $savednivelesrecurso,
]);
if ($editrecord) {
    $formdata = (array) $editrecord;
    foreach ($savedperfiles as $nivel => $perfil) {
        foreach (array_merge(agent_form::PERFIL_TEXTOS, agent_form::PERFIL_NUMEROS) as $campo) {
            $formdata[$nivel . '_' . $campo] = $perfil ? $perfil->$campo : (in_array($campo, agent_form::PERFIL_NUMEROS) ? 0 : '');
        }
    }
    $form->set_data($formdata);
} else if ($prefill !== '' && isset($competenciasoptions[$prefill])) {
    $form->set_data(['competencytag' => $prefill]);
}

if ($form->is_cancelled()) {
    redirect($listurl);

} else if ($data = $form->get_data()) {
    $record = new stdClass();
    $record->competencytag = $data->competencytag;
    $record->pctgrupos = max(0, min(100, (int) $data->pctgrupos));
    // Con 0 % los campos de tamano de grupo van ocultos y no significan nada: se guardan valores validos.
    $record->mingrupo = $record->pctgrupos > 0 ? (int) $data->mingrupo : 2;
    $record->maxgrupo = $record->pctgrupos > 0 ? (int) $data->maxgrupo : max(2, (int) $record->mingrupo);
    $record->systemprompt = $data->systemprompt;
    $record->userprompttemplate = $data->userprompttemplate;
    $record->isactive = !empty($data->isactive) ? 1 : 0;
    $record->usermodified = $USER->id;
    $record->timemodified = time();

    // Agente y recursos se guardan juntos: o quedan los dos o ninguno.
    $transaction = $DB->start_delegated_transaction();
    if (!empty($data->id)) {
        $record->id = $data->id;
        $DB->update_record('local_saberpro_rag_agent', $record);
        $agentid = (int) $record->id;
    } else {
        $record->timecreated = time();
        $agentid = (int) $DB->insert_record('local_saberpro_rag_agent', $record);
    }

    $DB->delete_records('local_saberpro_rag_agent_recurso', ['agentid' => $agentid]);
    $nivelesrecurso = agent_form::selected_niveles();
    foreach (agent_form::selected_recursos() as $codigo => $prioridad) {
        $DB->insert_record('local_saberpro_rag_agent_recurso', (object) [
            'agentid' => $agentid,
            'recurso' => $codigo,
            'prioridad' => recursos::is_capability($codigo) ? recursos::PRIORIDAD_MEDIA : $prioridad,
            'niveles' => $nivelesrecurso[$codigo] ?? 'ambos',
        ]);
    }

    // Perfil por nivel: sin ningun dato se borra la fila (el agente vuelve a las reglas generales).
    foreach (niveles::codes() as $nivel) {
        $perfil = ['agentid' => $agentid, 'nivel' => $nivel];
        $hayalgo = false;
        foreach (agent_form::PERFIL_TEXTOS as $campo) {
            $perfil[$campo] = trim((string) ($data->{$nivel . '_' . $campo} ?? ''));
            $hayalgo = $hayalgo || $perfil[$campo] !== '';
        }
        foreach (agent_form::PERFIL_NUMEROS as $campo) {
            $perfil[$campo] = max(0, (int) ($data->{$nivel . '_' . $campo} ?? 0));
            $hayalgo = $hayalgo || $perfil[$campo] > 0;
        }
        $existe = $DB->get_record('local_saberpro_rag_agent_nivel', ['agentid' => $agentid, 'nivel' => $nivel]);
        if (!$hayalgo) {
            if ($existe) {
                $DB->delete_records('local_saberpro_rag_agent_nivel', ['id' => $existe->id]);
            }
            continue;
        }
        $perfil['usermodified'] = $USER->id;
        $perfil['timemodified'] = time();
        if ($existe) {
            $perfil['id'] = $existe->id;
            $DB->update_record('local_saberpro_rag_agent_nivel', (object) $perfil);
        } else {
            $DB->insert_record('local_saberpro_rag_agent_nivel', (object) $perfil);
        }
    }
    $transaction->allow_commit();

    redirect($listurl, get_string('agentsaved', 'local_saberpro_rag'), null, \core\output\notification::NOTIFY_SUCCESS);
}

if ($editrecord || $isnew) {
    // Vista previa del esqueleto (solo al editar: usa la configuracion guardada). La semilla se puede fijar
    // con ?seed= para volver a ver el mismo ejemplo; por defecto cada carga muestra uno distinto.
    $aside = '';
    if ($editrecord && !empty($savedrecursos) && $editrecord->pctgrupos !== null) {
        $seed = optional_param('seed', 0, PARAM_INT) ?: random_int(1, 2147483647);
        foreach (niveles::codes() as $nivel) {
            try {
                $perfil = $savedperfiles[$nivel];
                $aside .= $OUTPUT->render_from_template(\local_saberpro_rag\local\plus::template('local_saberpro_rag',
                        'blueprint_preview'),
                    overview::blueprint_preview($editrecord, overview::agent_resources_for_level((int) $editrecord->id, $nivel),
                        30, $seed, $nivel, $perfil ? (array) $perfil : null)
                    + ['anotherurl' => $nivel === niveles::PRO
                        ? (new moodle_url($formurl, ['seed' => random_int(1, 2147483647)]))->out(false) : '']);
            } catch (moodle_exception $e) {
                // Sin recursos asignables (para este nivel) no hay esqueleto que mostrar: el formulario ya avisa.
                continue;
            }
        }
    }

    ui::form_page(
        'agents',
        $editrecord
            ? get_string('editagentfor', 'local_saberpro_rag', overview::label($editrecord->competencytag))
            : get_string('newagent', 'local_saberpro_rag'),
        get_string('agentformintro', 'local_saberpro_rag'),
        $listurl,
        $form->render(),
        [
            ui::help('help_agent_title', [
                ['agent', 'help_agent_system'],
                ['edit', 'help_agent_template'],
                ['database', 'help_agent_context'],
                ['layers', 'help_agent_structure'],
                ['stimulus', 'help_agent_resources'],
            ]),
        ],
        '',
        $aside
    );
    exit;
}

// --- Listado ---

$competencies = overview::competencies();
$agents = $DB->get_records('local_saberpro_rag_agent', null, 'competencytag');
$allrecursos = overview::agent_resources();

$cards = [];
foreach ($agents as $agent) {
    $c = $competencies[$agent->competencytag] ?? null;

    // Recursos habilitados, de mayor a menor prioridad (y en el orden del catalogo dentro de cada una).
    $catalogorder = array_flip(recursos::codes());
    $mine = $allrecursos[(int) $agent->id] ?? [];
    uksort($mine, static function (string $a, string $b) use ($mine, $catalogorder): int {
        return [$mine[$b], $catalogorder[$a]] <=> [$mine[$a], $catalogorder[$b]];
    });
    $chips = [];
    foreach ($mine as $codigo => $prioridad) {
        $iscapability = recursos::is_capability($codigo);
        $chips[] = [
            'label' => recursos::label($codigo),
            'level' => $iscapability ? 'cap' : [1 => 'low', 2 => 'mid', 3 => 'high'][$prioridad],
            'ishigh' => !$iscapability && $prioridad === recursos::PRIORIDAD_ALTA,
            'ismid' => !$iscapability && $prioridad === recursos::PRIORIDAD_MEDIA,
            'islow' => !$iscapability && $prioridad === recursos::PRIORIDAD_BAJA,
            'title' => $iscapability ? recursos::familia_label(recursos::FAMILIA_CAPACIDAD)
                : get_string('prioridadx', 'local_saberpro_rag', recursos::prioridad_label($prioridad)),
        ];
    }
    $visiblechips = array_slice($chips, 0, 6);
    $hiddenchips = array_slice($chips, 6);

    // Lo que le falta a la competencia para que este agente pueda generar
    // (mismas reglas que rag_orchestrator::design_attempt()).
    $warnings = [];
    if (!$c || $c->evidencias === 0) {
        $warnings[] = get_string('agentwarn_noevidencias', 'local_saberpro_rag');
    }
    if (!$c || $c->distractores === 0) {
        $warnings[] = get_string('agentwarn_nodistractores', 'local_saberpro_rag');
    }
    if (!$c || $c->recursos === 0) {
        $warnings[] = get_string('agentwarn_norecursos', 'local_saberpro_rag');
    }
    if ($c && $c->perfiles < count(niveles::codes())) {
        $warnings[] = get_string('agentwarn_noperfil', 'local_saberpro_rag');
    }

    $cards[] = [
        'id' => $agent->id,
        'label' => overview::label($agent->competencytag),
        'tag' => $agent->competencytag,
        'active' => (bool) $agent->isactive,
        'structure' => overview::structure_summary($agent),
        'structureicon' => (int) $agent->pctgrupos > 0 ? 'layers' : 'selfcontained',
        'recursocount' => count($chips),
        'recursoslabel' => get_string('recursoscount', 'local_saberpro_rag', count($chips)),
        'chips' => $visiblechips,
        'hidechips' => !empty($hiddenchips),
        'morechips' => $hiddenchips,
        'morechipslabel' => get_string('recursosmore', 'local_saberpro_rag', count($hiddenchips)),
        'promptpreview' => ui::excerpt($agent->systemprompt, 200),
        'templatepreview' => ui::excerpt($agent->userprompttemplate, 140),
        'updated' => get_string('updatedon', 'local_saberpro_rag',
            ui::date((int) ($agent->timemodified ?: $agent->timecreated))),
        'editurl' => (new moodle_url($listurl, ['edit' => $agent->id]))->out(false),
        'toggleurl' => (new moodle_url($listurl, ['toggle' => $agent->id, 'sesskey' => sesskey()]))->out(false),
        'togglelabel' => get_string($agent->isactive ? 'pause' : 'activate', 'local_saberpro_rag'),
        'toggleicon' => $agent->isactive ? 'pause' : 'play',
        'deleteurl' => (new moodle_url($listurl, ['delete' => $agent->id, 'sesskey' => sesskey()]))->out(false),
        'deleteconfirm' => get_string('confirmdeleteagent', 'local_saberpro_rag'),
        'warnings' => $warnings,
        'haswarnings' => !empty($warnings),
    ];
}

$missing = [];
$marcooptions = overview::marco_competency_options();
foreach ($marcooptions as $tag => $label) {
    if (!isset($taken[$tag])) {
        $missing[] = [
            'label' => $label,
            'tag' => $tag,
            'createurl' => (new moodle_url($listurl, ['new' => 1, 'competency' => $tag]))->out(false),
        ];
    }
}

$actions = [];
if (!empty($missing)) {
    $actions[] = ui::action(new moodle_url($listurl, ['new' => 1]), get_string('newagent', 'local_saberpro_rag'), 'add');
}

ui::render('agents', [
    'header' => ui::header(
        'agents',
        get_string('nav_agents', 'local_saberpro_rag'),
        get_string('agentsintro', 'local_saberpro_rag'),
        $actions
    ),
    'agents' => $cards,
    'hasagents' => !empty($cards),
    'missing' => $missing,
    'hasmissing' => !empty($missing),
    'nomarco' => empty($marcooptions) && empty($cards),
    'marcourl' => governance::can('motor.marco', $context)
        ? (new moodle_url('/local/saberpro_rag/manage_marco.php', ['newafirmacion' => 1]))->out(false) : '',
]);
