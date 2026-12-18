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

namespace local_saberpro_rag\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Modo preview: las mismas pantallas, con la misma estructura, pero con una interfaz minima.
 *
 * Sirve para presentar el funcionamiento del sistema sin que la atencion se vaya al diseno. Es un ajuste del sitio
 * (local_saberpro_rag/previewmode, en Administracion del sitio > Plugins > Plugins locales > Motor RAG SaberPro) y lo
 * leen los dos plugins: este y mod_saberpro.
 *
 * COMO FUNCIONA. Todo el CSS completo de cada plugin esta acotado a una clase raiz (.sprag-app en el panel,
 * .saberpro-app en la actividad) y Moodle junta el styles.css de todos los plugins en el CSS del tema, asi que no se puede
 * cargar uno u otro segun un ajuste. En su lugar, con el modo preview encendido las pantallas salen con otra clase raiz
 * (.sprag-lite, .saberpro-lite): el CSS completo deja de aplicarse sin tocarlo y entra en su lugar un CSS minimo
 * (styles_boost.css de cada plugin, acotado a esas clases). Apagado, este codigo devuelve el HTML tal cual: nada cambia.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class preview {

    /** @var string[] Clase raiz de cada plugin => la que lleva en modo preview. */
    const ROOTS = [
        'sprag-app' => 'sprag-lite',
        'saberpro-app' => 'saberpro-lite',
    ];

    /**
     * @return bool Si el modo preview esta encendido.
     */
    public static function enabled(): bool {
        return !empty(get_config('local_saberpro_rag', 'previewmode'));
    }

    /**
     * Clase raiz para el HTML que se arma en PHP (sin plantilla).
     *
     * @param string $normal La clase raiz de siempre (sprag-app o saberpro-app).
     * @return string La misma clase, o su equivalente en modo preview.
     */
    public static function root_class(string $normal): string {
        return self::enabled() ? (self::ROOTS[$normal] ?? $normal) : $normal;
    }

    /**
     * HTML ya renderizado de una pantalla: en modo preview cambia la clase raiz por la del CSS minimo.
     *
     * Apagado devuelve el HTML sin tocarlo. Solo cambia clases enteras dentro de atributos class="..." (nunca texto ni
     * otros atributos).
     *
     * @param string $html
     * @return string
     */
    public static function apply(string $html): string {
        if ($html === '' || !self::enabled()) {
            return $html;
        }
        if (strpos($html, 'sprag-app') === false && strpos($html, 'saberpro-app') === false) {
            return $html;
        }
        return preg_replace_callback('/(?<=\s)class="([^"]*)"/', static function (array $match): string {
            $parts = preg_split('/(\s+)/', $match[1], -1, PREG_SPLIT_DELIM_CAPTURE);
            $changed = false;
            foreach ($parts as $i => $part) {
                if (isset(self::ROOTS[$part])) {
                    $parts[$i] = self::ROOTS[$part];
                    $changed = true;
                }
            }
            return $changed ? 'class="' . implode('', $parts) . '"' : $match[0];
        }, $html);
    }
}
