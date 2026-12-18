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

use local_saberpro_rag\services\rag_orchestrator;

/**
 * Resuelve el contenido de las preguntas y estimulos de un intento, vengan de la IA (JSON guardado en el intento) o
 * del banco (se leen del motor en un solo lote). Tambien traduce letras: en la base todo se guarda con la letra
 * CANONICA de la pregunta; el estudiante ve las opciones en el orden de optionmap ("CADB" = la A mostrada es la C
 * canonica). Solo los web services traducen; reportes y estadisticas trabajan con letras canonicas.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class item_view {

    /** @var string[] Letras de las opciones. */
    const LETTERS = ['A', 'B', 'C', 'D'];

    /** @var array bankitemid => payload canonico */
    private $bankitems = [];

    /** @var array bankblockid => estimulo (array|null) */
    private $bankstimuli = [];

    /**
     * Carga de una vez el contenido del banco que necesitan estos items y bloques.
     *
     * @param \stdClass[] $items Filas de saberpro_attempt_item.
     * @param \stdClass[] $blocks Filas de saberpro_attempt_block.
     */
    public function __construct(array $items, array $blocks = []) {
        $blockids = [];
        foreach ($blocks as $block) {
            if (!empty($block->bankblockid) && $block->estimulo === null) {
                $blockids[] = (int) $block->bankblockid;
            }
        }
        $itemids = [];
        foreach ($items as $item) {
            if (!empty($item->bankitemid) && ($item->questionpayload === null || $item->questionpayload === '')) {
                $itemids[] = (int) $item->bankitemid;
            }
        }
        if (!empty($blockids)) {
            foreach (rag_orchestrator::bank_blocks($blockids) as $id => $block) {
                $this->bankstimuli[$id] = $block['estimulo'];
                foreach ($block['items'] as $itemid => $bankitem) {
                    $this->bankitems[$itemid] = $bankitem['payload'];
                }
            }
        }
        $missing = array_diff($itemids, array_keys($this->bankitems));
        if (!empty($missing)) {
            foreach (rag_orchestrator::bank_items($missing) as $itemid => $bankitem) {
                $this->bankitems[$itemid] = $bankitem['payload'];
            }
        }
    }

    /**
     * Pregunta con letras canonicas.
     *
     * @param \stdClass $item
     * @return array enunciado, opciones, respuesta_correcta, retroalimentacion, tipo_errores...
     */
    public function payload(\stdClass $item): array {
        if ($item->questionpayload !== null && $item->questionpayload !== '') {
            $payload = json_decode($item->questionpayload, true);
            return is_array($payload) ? $payload : [];
        }
        return $this->bankitems[(int) $item->bankitemid] ?? [];
    }

    /**
     * Estimulo del bloque (normalizado), o null si no lleva.
     *
     * @param \stdClass $block
     * @return array|null
     */
    public function estimulo(\stdClass $block): ?array {
        if ($block->estimulo !== null && $block->estimulo !== '') {
            $estimulo = json_decode((string) $block->estimulo, true);
            return is_array($estimulo) ? $estimulo : null;
        }
        if (!empty($block->bankblockid)) {
            return $this->bankstimuli[(int) $block->bankblockid] ?? null;
        }
        return null;
    }

    /**
     * Opciones en el orden que ve el estudiante.
     *
     * @param \stdClass $item
     * @param array $payload Resultado de payload().
     * @return array letra mostrada => texto
     */
    public static function display_options(\stdClass $item, array $payload): array {
        $opciones = $payload['opciones'] ?? [];
        $out = [];
        foreach (self::LETTERS as $display) {
            $out[$display] = (string) ($opciones[self::to_canonical($item->optionmap ?? null, $display)] ?? '');
        }
        return $out;
    }

    /**
     * @param string|null $map
     * @param string $display Letra que vio el estudiante.
     * @return string Letra canonica ('' si no es una letra valida).
     */
    public static function to_canonical(?string $map, string $display): string {
        $pos = array_search(strtoupper($display), self::LETTERS, true);
        if ($pos === false) {
            return '';
        }
        return self::valid_map($map) ? $map[$pos] : self::LETTERS[$pos];
    }

    /**
     * @param string|null $map
     * @param string $canonical
     * @return string Letra con la que el estudiante ve esa opcion ('' si no es valida).
     */
    public static function to_display(?string $map, string $canonical): string {
        $canonical = strtoupper($canonical);
        if (!in_array($canonical, self::LETTERS, true)) {
            return '';
        }
        if (!self::valid_map($map)) {
            return $canonical;
        }
        return self::LETTERS[strpos($map, $canonical)];
    }

    /**
     * @return string Permutacion aleatoria de ABCD.
     */
    public static function random_map(): string {
        $letters = self::LETTERS;
        shuffle($letters);
        return implode('', $letters);
    }

    /**
     * @param string|null $map
     * @return bool
     */
    private static function valid_map(?string $map): bool {
        if ($map === null || strlen($map) !== 4) {
            return false;
        }
        $chars = str_split($map);
        sort($chars);
        return $chars === self::LETTERS;
    }
}
