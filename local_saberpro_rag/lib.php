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
 * Callbacks del plugin.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Iconos del panel de administracion (mismo mecanismo que
 * mod_saberpro_get_fontawesome_icon_map) - se usan desde las plantillas con
 * {{#pix}}<nombre>, local_saberpro_rag{{/pix}}. El mapa queda en cache: tras
 * agregar uno nuevo hay que purgar caches.
 *
 * @return array
 */
function local_saberpro_rag_get_fontawesome_icon_map() {
    return [
        'local_saberpro_rag:dashboard' => 'fa-gauge-high',
        'local_saberpro_rag:documents' => 'fa-file-lines',
        'local_saberpro_rag:filepdf' => 'fa-file-pdf',
        'local_saberpro_rag:upload' => 'fa-cloud-arrow-up',
        'local_saberpro_rag:agent' => 'fa-robot',
        'local_saberpro_rag:marco' => 'fa-sitemap',
        'local_saberpro_rag:distractor' => 'fa-tags',
        'local_saberpro_rag:settings' => 'fa-gear',
        'local_saberpro_rag:plug' => 'fa-plug',
        'local_saberpro_rag:key' => 'fa-key',
        'local_saberpro_rag:database' => 'fa-database',
        'local_saberpro_rag:layers' => 'fa-layer-group',
        'local_saberpro_rag:pending' => 'fa-hourglass-half',
        'local_saberpro_rag:ok' => 'fa-circle-check',
        'local_saberpro_rag:missing' => 'fa-circle-xmark',
        'local_saberpro_rag:info' => 'fa-circle-info',
        'local_saberpro_rag:warning' => 'fa-triangle-exclamation',
        'local_saberpro_rag:edit' => 'fa-pen',
        'local_saberpro_rag:delete' => 'fa-trash-can',
        'local_saberpro_rag:reprocess' => 'fa-rotate-right',
        'local_saberpro_rag:pause' => 'fa-pause',
        'local_saberpro_rag:play' => 'fa-play',
        'local_saberpro_rag:add' => 'fa-plus',
        'local_saberpro_rag:search' => 'fa-magnifying-glass',
        'local_saberpro_rag:arrowright' => 'fa-arrow-right',
        'local_saberpro_rag:arrowleft' => 'fa-arrow-left',
        'local_saberpro_rag:sparkles' => 'fa-wand-magic-sparkles',
        'local_saberpro_rag:lightbulb' => 'fa-lightbulb',
        'local_saberpro_rag:stimulus' => 'fa-book-open-reader',
        'local_saberpro_rag:selfcontained' => 'fa-puzzle-piece',
        'local_saberpro_rag:target' => 'fa-bullseye',
        'local_saberpro_rag:check' => 'fa-check',
        'local_saberpro_rag:clock' => 'fa-regular fa-clock',
        'local_saberpro_rag:bank' => 'fa-box-archive',
        'local_saberpro_rag:results' => 'fa-chart-column',
        'local_saberpro_rag:eye' => 'fa-eye',
        'local_saberpro_rag:restore' => 'fa-rotate-left',
        'local_saberpro_rag:governance' => 'fa-shield-halved',
    ];
}
