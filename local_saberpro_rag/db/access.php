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
 * Capability definitions.
 *
 * Deliberadamente sin archetypes (pedido explicito del usuario: no todos
 * los profesores deben poder alimentar el motor RAG): ningun rol la recibe
 * por defecto, solo los site admins llegan a manage_assets.php. Un
 * administrador que quiera delegarla a personal de contenido especifico
 * lo hace a mano desde Administracion del sitio > Usuarios > Permisos.
 * Mismo patron que local/labcatalog:manage en este mismo Moodle.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$capabilities = [
    'local/saberpro_rag:managecontent' => [
        'riskbitmask'  => RISK_DATALOSS,
        'captype'      => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
    ],
    'local/saberpro_rag:manageagents' => [
        'riskbitmask'  => RISK_CONFIG,
        'captype'      => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
    ],
    'local/saberpro_rag:managemarco' => [
        'riskbitmask'  => RISK_CONFIG,
        'captype'      => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
    ],
    // Ver y retirar preguntas del banco (v3). Mismo criterio: sin archetypes.
    'local/saberpro_rag:managebank' => [
        'riskbitmask'  => RISK_CONFIG,
        'captype'      => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
    ],
    // Gobernanza: ver quien puede hacer que, corregir riesgos y leer el registro de auditoria (classes/local/governance.php).
    // Cambiar permisos de roles desde esa pantalla pide ademas moodle/role:manage. Sin archetypes.
    'local/saberpro_rag:managegovernance' => [
        'riskbitmask'  => RISK_CONFIG | RISK_PERSONAL,
        'captype'      => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
    ],
];
