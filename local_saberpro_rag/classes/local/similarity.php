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
 * Parecido entre textos para que el banco no acumule preguntas casi repetidas. Clase PURA (sin base de datos).
 *
 * El contenthash del banco solo atrapa copias exactas; un modelo que genera cientos de preguntas del mismo tema
 * tiende a repetir enunciados con cambios minimos (otra palabra, otra puntuacion). Se mide con la similitud de
 * Jaccard entre los trigramas de palabras de cada texto: robusta al orden de las opciones y a las tildes, y barata
 * (un banco de varios cientos de preguntas se compara en milisegundos).
 *
 * Que se compara:
 *  - Una pregunta: enunciado + las cuatro opciones (ordenadas, porque cada pregunta mezcla las letras). Con las
 *    opciones dentro, un enunciado generico ("cual es la idea principal del texto") sobre otro texto no se toma por
 *    repetido; una pregunta calcada si.
 *  - Un estimulo: su texto completo (titulo, contenido y datos de tabla o grafico, ver prompt_builder::estimulo_texto):
 *    el mismo texto con otras preguntas es un bloque repetido.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class similarity {

    /**
     * @var float Desde esta similitud, dos preguntas se consideran la misma. Calibrado con las 780 preguntas del banco
     * inicial: las de lectura, ciudadanas y diseno no pasan de 0.35 entre ellas; en razonamiento cuantitativo aparece
     * la misma plantilla repetida con otro sustantivo ("en que mes se registro el mayor incremento absoluto en las
     * ventas de vehiculos / exportaciones de cafe / abono") con 0.41 a 0.64. Con 0.40 se filtra esa repeticion de
     * plantillas sin tocar preguntas distintas (la siguiente en parecido, dos preguntas de reparto entre socios con
     * distinto socio, da 0.37).
     */
    const UMBRAL_PREGUNTA = 0.40;

    /** @var float Desde esta similitud, dos estimulos se consideran el mismo. */
    const UMBRAL_ESTIMULO = 0.5;

    /** @var int Palabras minimas de un estimulo para compararlo (uno mas corto no distingue nada). */
    const MIN_PALABRAS_ESTIMULO = 12;

    /**
     * Huella de un texto: el conjunto de trigramas de palabras (crc32) como claves de un array.
     *
     * @param string $texto
     * @return array<int, true>
     */
    public static function huella(string $texto): array {
        $palabras = self::palabras($texto);
        $n = count($palabras);
        if ($n === 0) {
            return [];
        }
        if ($n < 3) {
            return [crc32(implode(' ', $palabras)) => true];
        }
        $huella = [];
        for ($i = 0; $i <= $n - 3; $i++) {
            $huella[crc32($palabras[$i] . ' ' . $palabras[$i + 1] . ' ' . $palabras[$i + 2])] = true;
        }
        return $huella;
    }

    /**
     * @param array $a Huella.
     * @param array $b Huella.
     * @return float Similitud de Jaccard, 0 a 1 (0 si alguna esta vacia).
     */
    public static function jaccard(array $a, array $b): float {
        if (empty($a) || empty($b)) {
            return 0.0;
        }
        $comunes = count(array_intersect_key($a, $b));
        $union = count($a) + count($b) - $comunes;
        return $union > 0 ? $comunes / $union : 0.0;
    }

    /**
     * Texto que representa a una pregunta para compararla: enunciado y opciones en orden alfabetico.
     *
     * @param array $pregunta enunciado, opciones (A-D).
     * @return string
     */
    public static function texto_pregunta(array $pregunta): string {
        $opciones = [];
        foreach ((array) ($pregunta['opciones'] ?? []) as $opcion) {
            $opciones[] = self::normalizar((string) $opcion);
        }
        sort($opciones);
        return trim((string) ($pregunta['enunciado'] ?? '')) . ' ' . implode(' ', $opciones);
    }

    /**
     * La mayor similitud de una huella contra un conjunto de huellas.
     *
     * @param array $huella
     * @param array[] $indice Lista de huellas.
     * @return float
     */
    public static function maxima(array $huella, array $indice): float {
        $max = 0.0;
        foreach ($indice as $otra) {
            $s = self::jaccard($huella, $otra);
            if ($s > $max) {
                $max = $s;
                if ($max >= 1.0) {
                    break;
                }
            }
        }
        return $max;
    }

    /**
     * @param string $texto Estimulo en texto (prompt_builder::estimulo_texto).
     * @return array Huella, o vacia si el estimulo es demasiado corto para compararlo.
     */
    public static function huella_estimulo(string $texto): array {
        if (count(self::palabras($texto)) < self::MIN_PALABRAS_ESTIMULO) {
            return [];
        }
        return self::huella($texto);
    }

    /**
     * @param string $texto
     * @return string Minusculas, sin etiquetas ni tildes, solo letras y numeros separados por espacios.
     */
    public static function normalizar(string $texto): string {
        $texto = \core_text::strtolower(html_entity_decode(strip_tags($texto), ENT_QUOTES, 'UTF-8'));
        $texto = \core_text::specialtoascii($texto);
        $texto = preg_replace('/[^a-z0-9]+/u', ' ', $texto);
        return trim((string) $texto);
    }

    /**
     * @param string $texto
     * @return string[]
     */
    private static function palabras(string $texto): array {
        $normal = self::normalizar($texto);
        return $normal === '' ? [] : explode(' ', $normal);
    }
}
