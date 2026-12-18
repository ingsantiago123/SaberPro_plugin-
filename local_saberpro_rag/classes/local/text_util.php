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
 * Utilidades puras de texto para la ingesta: dejar en UTF-8 valido lo que devuelve un lector de PDF y limpiar una pagina
 * antes de trocearla. Sin base de datos ni red.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class text_util {

    /**
     * Deja un texto en UTF-8 valido. Hallazgo real con los cuadernillos del ICFES: el lector de PDF devuelve algunas letras
     * con tilde como un byte suelto de Windows-1252 dentro de un texto que por lo demas es UTF-8 ("M\xF3dulo"), y eso
     * hace fallar cualquier preg con /u. Lo que ya es UTF-8 valido no se toca; cada byte suelto se convierte desde
     * Windows-1252.
     *
     * @param string $s
     * @return string
     */
    public static function repair_utf8(string $s): string {
        if ($s === '' || mb_check_encoding($s, 'UTF-8')) {
            return $s;
        }
        $valid = '[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
            . '|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';
        $fixed = preg_replace_callback('/(' . $valid . ')|([\x80-\xFF])/s', static function (array $m): string {
            return $m[1] !== '' ? $m[1] : mb_convert_encoding($m[2], 'UTF-8', 'Windows-1252');
        }, $s);
        return $fixed ?? '';
    }

    /**
     * @param string $s
     * @return int Palabras (secuencias separadas por espacios), igual que rag_orchestrator::recortar_palabras.
     */
    public static function words(string $s): int {
        return (int) preg_match_all('/\S+/u', $s);
    }

    /**
     * Limpia el texto de una pagina: UTF-8 valido, sin caracteres de control ni de formato (guion suave, espacios de
     * ancho cero), espacios raros y tabulaciones como un espacio, ligaduras tipograficas deshechas, guiones de fin de
     * linea unidos y como mucho una linea en blanco seguida. Conserva los saltos de linea: el troceador los usa para
     * reconocer parrafos y encabezados.
     *
     * @param string $text
     * @return string
     */
    public static function clean(string $text): string {
        $text = self::repair_utf8($text);
        $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $text);
        // Controles y caracteres de formato (incluye el guion suave y los de ancho cero), salvo el salto de linea. No se
        // tocan los de uso privado ni el de reemplazo: page_quality::assess los cuenta para detectar texto roto.
        $text = preg_replace('/(?!\n)[\p{Cc}\p{Cf}]+/u', '', $text) ?? $text;
        $text = strtr($text, [
            "\u{FB00}" => 'ff', "\u{FB01}" => 'fi', "\u{FB02}" => 'fl', "\u{FB03}" => 'ffi', "\u{FB04}" => 'ffl',
            "\u{FB05}" => 'st', "\u{FB06}" => 'st',
        ]);
        $text = preg_replace('/\p{Zs}+/u', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */u', "\n", $text) ?? $text;
        // Palabra cortada al final de la linea: "informa-\ncion" -> "informacion".
        $text = preg_replace('/(\p{L})-\n(\p{Ll})/u', '$1$2', $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
        return trim($text);
    }
}
