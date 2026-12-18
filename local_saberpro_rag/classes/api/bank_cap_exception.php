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

namespace local_saberpro_rag\api;

defined('MOODLE_INTERNAL') || die();

/**
 * Todas las llaves de Gemini llegaron hoy al tope diario de llamadas del banco (ajuste bankgen_dailycap, por llave).
 *
 * No es un error de Google (no hay 429): es el tope propio del banco, que deja el resto de la cuota para los retos de los
 * estudiantes. bank_generator lo trata como tope alcanzado (el lote termina sin contar como fallo).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class bank_cap_exception extends \moodle_exception {

    /**
     * Constructor.
     */
    public function __construct() {
        parent::__construct('geminibankcap', 'local_saberpro_rag');
    }
}
