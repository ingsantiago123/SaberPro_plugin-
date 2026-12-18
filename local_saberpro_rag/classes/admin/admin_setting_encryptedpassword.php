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

namespace local_saberpro_rag\admin;

defined('MOODLE_INTERNAL') || die();

/**
 * Campo de configuracion tipo password que cifra el valor guardado en
 * config_plugins usando core\encryption, en vez de guardarlo en texto plano
 * como hace admin_setting_configpasswordunmask por defecto.
 *
 * Pensado para credenciales de alto riesgo (la service_role key de Supabase
 * da acceso total saltandose RLS si se filtra; la llave de Gemini da acceso
 * de facturacion sobre la cuenta de IA). Cada cifrado usa un IV aleatorio,
 * asi que guardar el mismo valor dos veces produce texto cifrado distinto
 * cada vez - por eso el "es un cambio real" de la clase padre siempre lo
 * detecta como cambio, lo cual solo implica una escritura de mas, sin
 * efecto funcional.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class admin_setting_encryptedpassword extends \admin_setting_configpasswordunmask {

    /**
     * Cifra el valor antes de guardarlo en config_plugins.
     *
     * @param string $name
     * @param mixed $value
     * @return string Vacio si el guardado fue exitoso, mensaje de error si no.
     */
    public function config_write($name, $value) {
        if ($value !== '' && $value !== null) {
            $value = \core\encryption::encrypt((string) $value);
        }
        return parent::config_write($name, $value);
    }

    /**
     * Descifra el valor guardado para mostrarlo en el formulario de administracion.
     *
     * @param string $name
     * @return mixed
     */
    public function config_read($name) {
        $stored = parent::config_read($name);
        if ($stored === null || $stored === '') {
            return $stored;
        }
        try {
            return \core\encryption::decrypt($stored);
        } catch (\Throwable $e) {
            // Valor legado guardado antes de activar este cifrado, o corrupto:
            // se muestra tal cual para no bloquear al administrador.
            return $stored;
        }
    }
}
