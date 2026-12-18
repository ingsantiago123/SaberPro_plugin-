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
 * Excepcion especifica para un HTTP 5xx real de la API de Gemini (Google
 * respondio - "sobrecargado"/"alta demanda"/no disponible - a diferencia de
 * un timeout de CONEXION donde Google nunca llego a responder nada).
 *
 * La distincion importa para gemini_client::call_generate_content_with_fallback()
 * (pedido explicito del usuario, 2026-09-24): un 5xx es una respuesta RAPIDA
 * del servidor (Google no se queda callado, contesta casi de inmediato que
 * esta sobrecargado) - asi que, igual que quota_exceeded_exception, es
 * barato probar el siguiente candidato (otra llave/modelo). Un timeout de
 * conexion real es distinto: ahi Google nunca respondio nada dentro del
 * plazo, cambiar de llave/modelo no arregla un problema de red, y esperar
 * el timeout completo (hasta ~100s) en VARIOS candidatos seguidos si es
 * caro - por eso ese caso sigue sin cascadear (ver post_json()).
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class service_unavailable_exception extends \moodle_exception {

    /**
     * @param string $detail Mensaje de error devuelto por la API de Gemini.
     */
    public function __construct(string $detail) {
        parent::__construct('geminiserviceunavailable', 'local_saberpro_rag', '', $detail);
    }
}
