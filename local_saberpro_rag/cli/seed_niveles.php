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
 * Carga (o completa) los valores iniciales de la separacion Saber TyT / Saber
 * Pro: perfil de cada agente por nivel, enfoque de cada afirmacion por nivel,
 * pesos de las afirmaciones y los tipos de distractor que faltaban.
 *
 * Salen de las tablas de parametrizacion de
 * DESARROLLO/PLugin _saberpro_ia/dificultad-saberpro-tyt.md (ver
 * classes/local/niveles_seed.php). Es seguro correrlo varias veces: solo crea
 * lo que falta (un perfil sin fila, un enfoque vacio, un tipo inexistente) y
 * nunca pisa lo que ya se edito desde el panel. La actualizacion del plugin a
 * 0.6.0 ya lo corrio; sirve para completar un agente o una afirmacion creados
 * despues.
 *
 * Uso: php local/saberpro_rag/cli/seed_niveles.php
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');

$hecho = \local_saberpro_rag\local\niveles_seed::apply();

mtrace('Perfiles por nivel creados: ' . $hecho['perfiles']);
mtrace('Afirmaciones con enfoque completado: ' . $hecho['enfoques']);
mtrace('Pesos de afirmacion asignados: ' . $hecho['pesos']);
mtrace('Tipos de distractor creados: ' . $hecho['tipos']);
