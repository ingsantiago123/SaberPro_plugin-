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
 * Gobernanza del simulador: quien puede hacer que (mapa de areas y permisos), los riesgos (estudiantes con permisos
 * de gestion, roles que mezclan, pantallas sin proteger) y el registro de auditoria. Dar o quitar un area a un rol
 * pide ademas moodle/role:manage; un area de gestion nunca se puede dar a un rol de estudiante.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use core\output\notification;
use local_saberpro_rag\local\governance;
use local_saberpro_rag\local\governance_check;
use local_saberpro_rag\output\ui;

require_login();
$context = context_system::instance();
governance::guard('motor.gobernanza', $context);
admin_externalpage_setup('local_saberpro_rag_governance');

$tab = optional_param('tab', 'map', PARAM_ALPHA);
$tab = in_array($tab, ['map', 'risks', 'log'], true) ? $tab : 'map';
$pageurl = new moodle_url('/local/saberpro_rag/governance.php', ['tab' => $tab]);
ui::setup_page($pageurl, get_string('nav_governance', 'local_saberpro_rag'));

// Acciones: dar o quitar un area a un rol (la guardia de arriba ya las dejo en el registro).
$action = optional_param('action', '', PARAM_ALPHA);
if ($action === 'grant' || $action === 'revoke') {
    require_sesskey();
    if (!governance_check::can_change()) {
        throw new required_capability_exception($context, 'moodle/role:manage', 'nopermissions', '');
    }
    $areakey = required_param('area', PARAM_ALPHA);
    $roleid = required_param('roleid', PARAM_INT);
    try {
        if ($action === 'grant') {
            governance_check::grant($areakey, $roleid);
        } else {
            governance_check::revoke($areakey, $roleid, optional_param('contextid', 0, PARAM_INT) ?: null);
        }
        redirect($pageurl, get_string($action === 'grant' ? 'gov_granted' : 'gov_revoked', 'local_saberpro_rag'), null,
            notification::NOTIFY_SUCCESS);
    } catch (moodle_exception $e) {
        redirect($pageurl, $e->getMessage(), null, notification::NOTIFY_ERROR);
    }
}

$canchange = governance_check::can_change();
$roles = governance_check::roles();
$risks = governance_check::risks();
$coverage = governance_check::coverage();
$covered = count(array_filter($coverage, static fn(array $r): bool => $r['ok']));
$weekdenied = $DB->count_records_select('local_saberpro_rag_audit', 'outcome = ? AND timecreated >= ?',
    ['denied', time() - 7 * DAYSECS]);
$serious = count(array_filter($risks, static fn(array $r): bool => $r['severity'] !== 'info'));
$high = count(array_filter($risks, static fn(array $r): bool => $r['severity'] === 'high'));

$areaname = static fn(string $key): string => get_string('gov_area_' . $key, 'local_saberpro_rag');
$fnname = static fn(string $fn): string => get_string('gov_fn_' . str_replace('.', '_', $fn), 'local_saberpro_rag');
$tabhref = static fn(string $key, array $extra = []): string =>
    (new moodle_url('/local/saberpro_rag/governance.php', ['tab' => $key] + $extra))->out(false);

$templatecontext = [
    'header' => ui::header('governance', get_string('nav_governance', 'local_saberpro_rag'),
        get_string('gov_subtitle', 'local_saberpro_rag')),
    'kpis' => [
        ['label' => get_string('gov_kpi_areas', 'local_saberpro_rag'), 'value' => count(governance_check::matrix()),
            'sub' => get_string('gov_kpi_areas_sub', 'local_saberpro_rag', count(governance::FUNCTIONS)),
            'glyph' => 'layers', 'tone' => '', 'url' => $tabhref('map')],
        ['label' => get_string('gov_kpi_coverage', 'local_saberpro_rag'), 'value' => $covered . '/' . count($coverage),
            'sub' => get_string('gov_kpi_coverage_sub', 'local_saberpro_rag'), 'glyph' => 'shield-check',
            'tone' => $covered === count($coverage) ? 'good' : 'bad', 'url' => $tabhref('risks')],
        ['label' => get_string('gov_kpi_risks', 'local_saberpro_rag'), 'value' => $serious,
            'sub' => get_string('gov_kpi_risks_sub', 'local_saberpro_rag', $high), 'glyph' => 'triangle-alert',
            'tone' => $high ? 'bad' : ($serious ? 'warn' : 'good'), 'url' => $tabhref('risks')],
        ['label' => get_string('gov_kpi_denied', 'local_saberpro_rag'), 'value' => $weekdenied,
            'sub' => get_string('gov_kpi_denied_sub', 'local_saberpro_rag'), 'glyph' => 'ban',
            'tone' => $weekdenied ? 'warn' : 'good', 'url' => $tabhref('log', ['outcome' => 'denied'])],
    ],
    'tabs' => [
        ['label' => get_string('gov_tab_map', 'local_saberpro_rag'), 'url' => $tabhref('map'), 'active' => $tab === 'map',
            'glyph' => 'layers'],
        ['label' => get_string('gov_tab_risks', 'local_saberpro_rag'), 'url' => $tabhref('risks'), 'active' => $tab === 'risks',
            'glyph' => 'triangle-alert', 'count' => $serious, 'hascount' => $serious > 0],
        ['label' => get_string('gov_tab_log', 'local_saberpro_rag'), 'url' => $tabhref('log'), 'active' => $tab === 'log',
            'glyph' => 'scroll-text'],
    ],
    'ismap' => $tab === 'map',
    'isrisks' => $tab === 'risks',
    'islog' => $tab === 'log',
    'canchange' => $canchange,
    'actionurl' => $pageurl->out(false),
    'sesskey' => sesskey(),
];

if ($tab === 'map') {
    $groups = [];
    foreach (governance_check::matrix() as $area) {
        $staff = $area['audience'] !== governance::STUDENTS;
        $held = array_map(static fn($r) => (int) $r->id, $area['roles']);
        $grantable = [];
        foreach ($roles as $role) {
            if (!in_array((int) $role->id, $held, true) && !($staff && $role->isstudent)) {
                $grantable[] = ['id' => $role->id, 'name' => $role->localname];
            }
        }
        $people = $area['people'];
        $names = $people === null ? [] : array_map(static fn($u) => fullname($u), array_slice($people, 0, 6));
        $editable = $canchange && !$area['core'];
        $groups[$area['audience']][] = [
            'key' => $area['key'],
            'name' => $areaname($area['key']),
            'desc' => get_string('gov_area_' . $area['key'] . '_desc', 'local_saberpro_rag'),
            'cap' => $area['cap'],
            'glyph' => $area['icon'],
            'functions' => array_map(static fn($fn) => ['label' => $fnname($fn)], $area['functions']),
            'roles' => array_map(static fn($r) => ['roleid' => $r->id, 'name' => $r->localname,
                'isstudent' => $staff && $r->isstudent, 'editable' => $editable, 'area' => $area['key']], $area['roles']),
            'hasroles' => !empty($area['roles']),
            'editable' => $editable,
            'grantroles' => $grantable,
            'hasgrantroles' => $editable && !empty($grantable),
            'haspeople' => $people !== null,
            'peoplecount' => $people === null ? 0 : count($people),
            'peoplenames' => implode(', ', $names),
            'peoplemore' => $people !== null && count($people) > 6 ? count($people) - 6 : 0,
            'note' => get_string_manager()->string_exists('gov_area_' . $area['key'] . '_note', 'local_saberpro_rag')
                ? get_string('gov_area_' . $area['key'] . '_note', 'local_saberpro_rag') : '',
            'core' => $area['core'],
        ];
    }
    $templatecontext['groups'] = [];
    foreach ([governance::STUDENTS, governance::TEACHERS, governance::ENGINE] as $audience) {
        if (!empty($groups[$audience])) {
            $templatecontext['groups'][] = [
                'label' => get_string('gov_audience_' . $audience, 'local_saberpro_rag'),
                'desc' => get_string('gov_audience_' . $audience . '_desc', 'local_saberpro_rag'),
                'tone' => ['students' => 'cyan', 'teachers' => 'magenta', 'engine' => 'orange'][$audience],
                'areas' => $groups[$audience],
            ];
        }
    }
}

if ($tab === 'risks') {
    $templatecontext['risks'] = array_map(static function(array $r) use ($areaname, $canchange): array {
        $a = (object) [
            'role' => $r['rolename'] ?? '',
            'area' => isset($r['area']) ? $areaname($r['area']) : '',
            'context' => $r['contextname'] ?? '',
            'others' => implode(', ', array_map($areaname, $r['others'] ?? [])),
            'file' => $r['file'] ?? '',
        ];
        return [
            'severity' => $r['severity'],
            'ishigh' => $r['severity'] === 'high',
            'severitylabel' => get_string('gov_sev_' . $r['severity'], 'local_saberpro_rag'),
            'title' => get_string('gov_risk_' . $r['kind'], 'local_saberpro_rag', $a),
            'help' => get_string('gov_risk_' . $r['kind'] . '_help', 'local_saberpro_rag', $a),
            'canfix' => $canchange && !empty($r['fixable']),
            'area' => $r['area'] ?? '',
            'roleid' => $r['roleid'] ?? 0,
            'contextid' => $r['contextid'] ?? 0,
        ];
    }, $risks);
    $templatecontext['hasrisks'] = !empty($risks);
    $templatecontext['coverage'] = array_map(static fn(array $row) => [
        'file' => $row['file'],
        'functions' => implode(', ', array_map($fnname, $row['functions'])),
        'ok' => $row['ok'],
        'status' => get_string($row['ok'] ? 'gov_cov_ok' : ($row['registered'] ? 'gov_cov_unguarded' : 'gov_cov_unregistered'),
            'local_saberpro_rag'),
    ], $coverage);
}

if ($tab === 'log') {
    $outcome = optional_param('outcome', '', PARAM_ALPHA);
    $outcome = in_array($outcome, ['allowed', 'denied'], true) ? $outcome : '';
    $farea = optional_param('area', '', PARAM_ALPHA);
    $farea = isset(governance::AREAS[$farea]) ? $farea : '';
    $days = optional_param('days', 30, PARAM_INT);
    $page = optional_param('page', 0, PARAM_INT);
    $perpage = 50;
    [$rows, $total] = governance::entries(['outcome' => $outcome, 'area' => $farea,
        'since' => $days > 0 ? time() - $days * DAYSECS : 0], $page, $perpage);
    $filterurl = new moodle_url('/local/saberpro_rag/governance.php', ['tab' => 'log', 'outcome' => $outcome,
        'area' => $farea, 'days' => $days]);

    $templatecontext['log'] = [
        'rows' => array_map(static function($row) use ($fnname, $areaname) {
            $detail = json_decode((string) $row->detail, true) ?: [];
            $params = [];
            foreach ($detail['params'] ?? [] as $k => $v) {
                $params[] = $k . '=' . $v;
            }
            unset($detail['params']);
            foreach ($detail as $k => $v) {
                $params[] = $k . '=' . (is_scalar($v) ? $v : json_encode($v));
            }
            return [
                'time' => userdate($row->timecreated, get_string('strftimedatetimeshort', 'core_langconfig')),
                'user' => $row->userid ? fullname($row) : get_string('guest'),
                'userurl' => $row->userid ? (new moodle_url('/user/profile.php', ['id' => $row->userid]))->out(false) : '',
                'function' => isset(governance::FUNCTIONS[$row->func]) ? $fnname($row->func) : $row->func,
                'area' => implode(', ', array_map(static fn($k) => isset(governance::AREAS[$k]) ? $areaname($k) : $k,
                    array_filter(explode(',', (string) $row->area)))),
                'denied' => $row->outcome === 'denied',
                'outcomelabel' => get_string('gov_outcome_' . $row->outcome, 'local_saberpro_rag'),
                'script' => basename((string) $row->script),
                'detail' => implode(' · ', $params),
                'ip' => $row->ip,
                'loginas' => (int) $row->realuserid > 0,
            ];
        }, $rows),
        'hasrows' => !empty($rows),
        'total' => $total,
        'outcomes' => array_map(static fn($o) => ['value' => $o, 'label' => get_string('gov_filter_' . ($o ?: 'all'),
            'local_saberpro_rag'), 'selected' => $o === $outcome], ['', 'denied', 'allowed']),
        'areas' => array_merge([['value' => '', 'label' => get_string('gov_filter_allareas', 'local_saberpro_rag'),
            'selected' => $farea === '']], array_map(static fn($k) => ['value' => $k, 'label' => $areaname($k),
            'selected' => $k === $farea], array_keys(governance::AREAS))),
        'days' => array_map(static fn($d) => ['value' => $d, 'label' => get_string('gov_filter_days_' . $d, 'local_saberpro_rag'),
            'selected' => $d === $days], [7, 30, 365, 0]),
        'paging' => $OUTPUT->paging_bar($total, $page, $perpage, $filterurl),
        'formurl' => (new moodle_url('/local/saberpro_rag/governance.php'))->out(false),
        'retention' => (int) get_config('local_saberpro_rag', 'auditretention'),
    ];
}

ui::render('governance', $templatecontext);
