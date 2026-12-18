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
 * Library of interface functions and constants.
 *
 * Sin nota formal (decision confirmada: es diagnostico y practica). Desde la v3 una actividad cubre todas las
 * competencias (saberpro_comp) y su tablero se pinta en la pagina del curso (saberpro_cm_info_view).
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * @param string $feature FEATURE_xx constant.
 * @return bool|null
 */
function saberpro_supports($feature) {
    switch ($feature) {
        case FEATURE_MOD_INTRO:
            return true;
        case FEATURE_SHOW_DESCRIPTION:
            return true;
        case FEATURE_GRADE_HAS_GRADE:
            return false; // Decision confirmada del proyecto: sin nota formal.
        case FEATURE_BACKUP_MOODLE2:
            return false; // Pendiente: respaldo de la configuracion.
        case FEATURE_COMPLETION_TRACKS_VIEWS:
            return false;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_ASSESSMENT;
        default:
            return null;
    }
}

/**
 * Iconos propios de la interfaz (mismo mecanismo que mod_book_get_fontawesome_icon_map) - se usan desde las
 * plantillas con {{#pix}}<nombre>, mod_saberpro{{/pix}}.
 *
 * @return array
 */
function mod_saberpro_get_fontawesome_icon_map() {
    return [
        'mod_saberpro:book' => 'fa-book-open',
        'mod_saberpro:lightbulb' => 'fa-lightbulb',
        'mod_saberpro:sparkles' => 'fa-wand-magic-sparkles',
        'mod_saberpro:bullseye' => 'fa-bullseye',
        'mod_saberpro:trophy' => 'fa-trophy',
        'mod_saberpro:chartline' => 'fa-chart-line',
        'mod_saberpro:listcheck' => 'fa-list-check',
        'mod_saberpro:rotate' => 'fa-rotate-right',
        'mod_saberpro:bell' => 'fa-bell',
        'mod_saberpro:arrowright' => 'fa-arrow-right',
        'mod_saberpro:arrowleft' => 'fa-arrow-left',
        'mod_saberpro:arrowup' => 'fa-arrow-up',
        'mod_saberpro:arrowdown' => 'fa-arrow-down',
        'mod_saberpro:arrowsleftright' => 'fa-arrows-left-right',
        'mod_saberpro:check' => 'fa-check',
        'mod_saberpro:xmark' => 'fa-xmark',
        'mod_saberpro:clock' => 'fa-regular fa-clock',
        'mod_saberpro:shield' => 'fa-shield-halved',
        'mod_saberpro:triangle' => 'fa-triangle-exclamation',
        'mod_saberpro:play' => 'fa-play',
        'mod_saberpro:layers' => 'fa-layer-group',
        'mod_saberpro:table' => 'fa-table',
        'mod_saberpro:chartcolumn' => 'fa-chart-column',
        'mod_saberpro:users' => 'fa-users',
        'mod_saberpro:search' => 'fa-magnifying-glass',
        'mod_saberpro:gauge' => 'fa-gauge-high',
        'mod_saberpro:flag' => 'fa-flag',
        'mod_saberpro:download' => 'fa-download',
        'mod_saberpro:stop' => 'fa-flag-checkered',
        'mod_saberpro:lock' => 'fa-lock',
    ];
}

/**
 * Banda de desempeño de un porcentaje (rojo < 50, ambar < 75, verde el resto).
 *
 * @param int $pct
 * @return string support | progress | mastery
 */
function mod_saberpro_report_band(int $pct): string {
    if ($pct < 50) {
        return 'support';
    }
    return $pct < 75 ? 'progress' : 'mastery';
}

/**
 * @param stdClass $saberpro
 * @return int id de la instancia creada
 */
function saberpro_add_instance($saberpro) {
    global $DB;

    $saberpro->timecreated = time();
    $saberpro->timemodified = time();
    $saberpro->competencytag = $saberpro->competencytag ?? '';
    $saberpro->id = $DB->insert_record('saberpro', $saberpro);
    saberpro_save_comps($saberpro);

    return $saberpro->id;
}

/**
 * @param stdClass $saberpro
 * @return bool
 */
function saberpro_update_instance($saberpro) {
    global $DB;

    $saberpro->id = $saberpro->instance;
    $saberpro->timemodified = time();
    $DB->update_record('saberpro', $saberpro);
    saberpro_save_comps($saberpro);
    \cache::make('mod_saberpro', 'teacherhub')->delete((string) $saberpro->id);

    return true;
}

/**
 * Guarda la configuracion por competencia que viene del formulario (campos comp_*[i]).
 *
 * @param stdClass $data
 * @return void
 */
function saberpro_save_comps(stdClass $data): void {
    global $DB;

    if (empty($data->comp_tag) || !is_array($data->comp_tag)) {
        return;
    }
    $existing = [];
    foreach ($DB->get_records('saberpro_comp', ['saberproid' => $data->id]) as $row) {
        $existing[$row->competencytag] = $row;
    }
    foreach ($data->comp_tag as $i => $tag) {
        $record = (object) [
            'saberproid' => $data->id,
            'competencytag' => $tag,
            'sortorder' => (int) ($data->comp_order[$i] ?? $i),
            'enabled' => empty($data->comp_enabled[$i]) ? 0 : 1,
            'questionsfull' => max(1, (int) ($data->comp_full[$i] ?? 35)),
            'minutes' => max(0, (int) ($data->comp_minutes[$i] ?? 0)),
            'questionsshort' => max(1, (int) ($data->comp_short[$i] ?? 10)),
        ];
        if (isset($existing[$tag])) {
            $record->id = $existing[$tag]->id;
            $DB->update_record('saberpro_comp', $record);
        } else if ($record->enabled) {
            $DB->insert_record('saberpro_comp', $record);
        }
    }
}

/**
 * @param int $id
 * @return bool
 */
function saberpro_delete_instance($id) {
    global $DB;

    if (!$DB->record_exists('saberpro', ['id' => $id])) {
        return false;
    }

    $attemptids = $DB->get_fieldset_select('saberpro_attempt', 'id', 'saberproid = ?', [$id]);
    if (!empty($attemptids)) {
        [$insql, $params] = $DB->get_in_or_equal($attemptids);
        $DB->delete_records_select('saberpro_attempt_item', "attemptid $insql", $params);
        $DB->delete_records_select('saberpro_attempt_block', "attemptid $insql", $params);
        $DB->delete_records_select('saberpro_attempt_section', "attemptid $insql", $params);
    }
    $DB->delete_records('saberpro_attempt', ['saberproid' => $id]);
    $DB->delete_records('saberpro_user_comp', ['saberproid' => $id]);
    $DB->delete_records('saberpro_agg', ['saberproid' => $id]);
    $DB->delete_records('saberpro_comp', ['saberproid' => $id]);
    $DB->delete_records('saberpro', ['id' => $id]);

    return true;
}

/**
 * Pinta el tablero del simulacro como contenido de la actividad en la pagina del curso (la "portada"): con el formato
 * Secciones personalizadas y el tema Snap, styles.css lo lleva a todo el ancho y oculta la tarjeta de la actividad.
 * En modo edicion se ve la tarjeta normal (lo resuelve el CSS: Snap cambia $USER->editing mientras pinta, asi que
 * aqui no se pregunta por la edicion).
 *
 * @param cm_info $cm
 * @return void
 */
function saberpro_cm_info_view(cm_info $cm) {
    global $DB, $PAGE;

    if (!$cm->uservisible || CLI_SCRIPT) {
        return;
    }
    $saberpro = $DB->get_record('saberpro', ['id' => $cm->instance]);
    if (!$saberpro || empty($saberpro->portada)) {
        return;
    }
    try {
        $html = \mod_saberpro\output\hub::render($saberpro, $cm, true);
    } catch (\Throwable $e) {
        debugging('mod_saberpro: no se pudo pintar el tablero: ' . $e->getMessage(), DEBUG_DEVELOPER);
        return;
    }
    if ($html === '') {
        return;
    }
    $note = html_writer::div(get_string('portadaeditnote', 'mod_saberpro'), 'sp-hub-editnote');
    $cm->set_content(html_writer::div($note . $html, 'saberpro-portada'), true);
    $cm->set_extra_classes('saberpro-dashboard');
    if (isset($PAGE) && $PAGE->state < moodle_page::STATE_IN_BODY) {
        $PAGE->add_body_class('saberpro-has-portada');
    }
}

/**
 * Agrega el panel de resultados a la navegacion de la actividad (docentes).
 *
 * @param settings_navigation $settings
 * @param navigation_node $node
 * @return void
 */
function saberpro_extend_settings_navigation(settings_navigation $settings, navigation_node $node) {
    $cm = $settings->get_page()->cm;
    if (!$cm || !\local_saberpro_rag\local\governance::can('curso.reporte', $cm->context)) {
        return;
    }
    $node->add(get_string('openresults', 'mod_saberpro'), new moodle_url('/mod/saberpro/report.php', ['id' => $cm->id]),
        navigation_node::TYPE_SETTING, null, 'saberproresults', new pix_icon('i/report', ''));
}
