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
 * Punto unico de lectura de credenciales externas (Gemini, Supabase) para
 * todo el codigo que no es el formulario de administracion. Descifra lo que
 * local_saberpro_rag\admin\admin_setting_encryptedpassword cifro al guardar.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class secrets {

    /**
     * @return string Llave API de Gemini, o cadena vacia si no esta configurada.
     */
    public static function get_gemini_api_key(): string {
        return self::decrypt_config('geminiapikey');
    }

    /**
     * Llave secundaria opcional (proyecto de Google Cloud distinto), usada
     * SOLO como respaldo automatico cuando la primaria agota su cuota
     * diaria (HTTP 429) - ver gemini_client::call_generate_content_with_fallback().
     * Cada proyecto de Google AI Studio tiene su propia cuota RPM/TPM/RPD
     * independiente, asi que tener dos duplica el margen real antes de
     * tener que esperar al reinicio diario.
     *
     * @return string Llave secundaria, o cadena vacia si no esta configurada.
     */
    public static function get_gemini_api_key_secondary(): string {
        return self::decrypt_config('geminiapikeysecondary');
    }

    /**
     * @return string URL base del proyecto Supabase, sin barra final.
     */
    public static function get_supabase_url(): string {
        return rtrim((string) get_config('local_saberpro_rag', 'supabaseurl'), '/');
    }

    /**
     * @return string Llave service_role de Supabase, o cadena vacia si no esta configurada.
     */
    public static function get_supabase_service_key(): string {
        return self::decrypt_config('supabaseservicekey');
    }

    /**
     * @param string $name Nombre del setting en config_plugins (local_saberpro_rag).
     * @return string
     */
    private static function decrypt_config(string $name): string {
        $raw = get_config('local_saberpro_rag', $name);
        if ($raw === false || $raw === '') {
            return '';
        }
        try {
            return \core\encryption::decrypt($raw);
        } catch (\Throwable $e) {
            // Valor guardado antes de activar el cifrado, o corrupto: se
            // devuelve tal cual para no romper el pipeline en caliente; un
            // valor invalido igual fallara al autenticar contra la API real.
            return $raw;
        }
    }
}
