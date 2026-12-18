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

namespace mod_saberpro\local;

defined('MOODLE_INTERNAL') || die();

use local_saberpro_rag\local\recursos;

/**
 * Preguntas de intentos anteriores a los bloques: cada una traia su propio estimulo dentro del payload. Esta clase lo
 * convierte al formato actual (un recurso del catalogo + el estimulo normalizado). La usan get_attempt_status (para
 * mostrar esos intentos) y la tarea import_bank (para llevarlos al banco como bloques individuales).
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class legacy_stimulus {

    /**
     * Recurso equivalente de una pregunta anterior a los bloques.
     *
     * @param array $payload
     * @return string Codigo de recurso.
     */
    public static function recurso(array $payload): string {
        $estimulo = $payload['estimulo'] ?? null;
        if (!is_array($estimulo) || empty($estimulo['contenido'])) {
            return recursos::AUTOCONTENIDO;
        }
        return recursos::from_legacy_type((string) ($estimulo['tipo_texto'] ?? '')) ?: 'expositivo';
    }

    /**
     * Estimulo de una pregunta anterior a los bloques, en el formato actual: tabladatos pasa a tabla y graficodatos
     * a grafico.
     *
     * @param array $payload
     * @param string $recurso Resultado de recurso().
     * @return array|null Null si la pregunta era autocontenida.
     */
    public static function estimulo(array $payload, string $recurso): ?array {
        $estimulo = $payload['estimulo'] ?? null;
        if (!is_array($estimulo) || $recurso === recursos::AUTOCONTENIDO) {
            return null;
        }

        $out = ['recurso' => $recurso, 'titulo' => '', 'contenido' => (string) ($estimulo['contenido'] ?? '')];
        if (is_array($estimulo['tabladatos'] ?? null)) {
            $out['tabla'] = [
                'columnas' => self::list($estimulo['tabladatos']['columnas'] ?? null),
                'filas' => self::list($estimulo['tabladatos']['filas'] ?? null),
            ];
        }
        if (is_array($estimulo['graficodatos'] ?? null)) {
            $out['grafico'] = [
                'etiquetas' => self::list($estimulo['graficodatos']['etiquetas'] ?? null),
                'series' => self::list($estimulo['graficodatos']['series'] ?? null),
            ];
        }
        return $out;
    }

    /**
     * @param mixed $value
     * @return array
     */
    private static function list($value): array {
        return is_array($value) ? array_values($value) : [];
    }
}
