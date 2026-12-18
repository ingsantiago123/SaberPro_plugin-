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
 * Puerta de calidad de la lectura de una pagina: decide si el texto que dio el lector de PDF sirve, esta casi vacio (portada,
 * pagina de figura) o es ilegible (PDF escaneado con capa de texto basura, fuentes sin mapa de caracteres). Sin base de datos.
 *
 * El criterio de "ilegible" mira la proporcion de palabras funcionales (de, la, el, que... y las del ingles, porque hay
 * material del modulo de ingles) y de letras: un texto roto conserva letras pero casi no tiene palabras reales.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class page_quality {

    /** @var string La pagina se puede usar tal cual. */
    const OK = 'ok';

    /** @var string Casi sin texto (portada, hoja en blanco, pagina de una figura). */
    const VACIA = 'vacia';

    /** @var string Hay texto pero esta roto. */
    const ILEGIBLE = 'ilegible';

    /** @var int Menos palabras que estas = pagina vacia. */
    const MIN_PALABRAS = 15;

    /** @var int Desde estas palabras se mide la proporcion de palabras funcionales. */
    const PALABRAS_PARA_MEDIR = 40;

    /** @var float Proporcion minima de palabras funcionales en un texto corrido (el espanol real ronda 0,30). */
    const MIN_FUNCIONALES = 0.04;

    /** @var float Proporcion minima de letras sobre los caracteres que no son espacio (las tablas de numeros bajan, el texto roto mas). */
    const MIN_LETRAS = 0.5;

    /** @var float Fraccion de paginas vacias o ilegibles desde la que el documento se considera "sin texto" y se lee con IA. */
    const FRACCION_SIN_TEXTO = 0.3;

    /** @var string[] Palabras funcionales del espanol y del ingles. */
    const FUNCIONALES = [
        'de', 'la', 'el', 'que', 'en', 'y', 'los', 'las', 'del', 'se', 'un', 'una', 'por', 'con', 'para', 'es', 'su', 'al',
        'lo', 'como', 'mas', 'o', 'a', 'sus', 'este', 'esta', 'son', 'no', 'si',
        'the', 'of', 'and', 'to', 'in', 'is', 'that', 'for', 'it', 'as', 'with', 'was', 'on', 'are', 'be', 'by', 'this',
        'an', 'or', 'from', 'at', 'which',
    ];

    /**
     * @param string $text Texto de la pagina ya limpio (text_util::clean).
     * @return string self::OK | self::VACIA | self::ILEGIBLE
     */
    public static function assess(string $text): string {
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $n = count($words);
        if ($n < self::MIN_PALABRAS) {
            return self::VACIA;
        }
        $nonspace = max(1, (int) preg_match_all('/\S/u', $text));
        $letters = (int) preg_match_all('/\p{L}/u', $text);
        $replacement = substr_count($text, "\u{FFFD}");
        $private = (int) preg_match_all('/[\x{E000}-\x{F8FF}]/u', $text);

        if ($replacement >= 3 || $private / $nonspace > 0.01 || $letters / $nonspace < self::MIN_LETRAS) {
            return self::ILEGIBLE;
        }
        if ($n >= self::PALABRAS_PARA_MEDIR) {
            $function = array_flip(self::FUNCIONALES);
            $hits = 0;
            foreach ($words as $w) {
                if (isset($function[mb_strtolower(trim($w, ".,;:()[]{}\"'«»“”¿?¡!"))])) {
                    $hits++;
                }
            }
            if ($hits / $n < self::MIN_FUNCIONALES) {
                return self::ILEGIBLE;
            }
        }
        return self::OK;
    }

    /**
     * Decide si un documento leido con PHP necesita la lectura con IA: cuando una fraccion grande de sus paginas salio vacia
     * o ilegible. Unas pocas paginas sueltas sin texto (portada, figuras) no cuentan: son normales.
     *
     * @param string[] $qualities Calidad de cada pagina (pagina => calidad).
     * @return bool
     */
    public static function needs_ai(array $qualities): bool {
        $total = count($qualities);
        if ($total === 0) {
            return false;
        }
        $bad = count(array_filter($qualities, static fn(string $q): bool => $q !== self::OK));
        return $bad > 0 && $bad / $total >= self::FRACCION_SIN_TEXTO;
    }
}
