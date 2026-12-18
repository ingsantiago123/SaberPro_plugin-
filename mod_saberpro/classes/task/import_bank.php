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

namespace mod_saberpro\task;

defined('MOODLE_INTERNAL') || die();

use local_saberpro_rag\services\rag_orchestrator;
use mod_saberpro\local\legacy_stimulus;

/**
 * Carga inicial del banco de preguntas (plan v3): lleva al banco todas las preguntas ya generadas en intentos, sin
 * validarlas (decision del usuario). El banco descarta copias exactas y limpia las retroalimentaciones que citan
 * letras de opciones.
 *
 *  - Bloques generados (intentos por bloques): pasan tal cual, con su estimulo y sus preguntas.
 *  - Preguntas anteriores a los bloques: cada una pasa como bloque individual, con su estimulo convertido al formato
 *    actual (legacy_stimulus).
 * Las filas de origen quedan apuntando al banco (bankblockid / bankitemid): la tarea es idempotente y esos
 * estudiantes ya cuentan esas preguntas como vistas.
 *
 * La encola el upgrade de mod_saberpro; si las tablas del banco todavia no existen (el plugin local se actualiza
 * despues), falla y Moodle la reintenta.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class import_bank extends \core\task\adhoc_task {

    /**
     * @return string
     */
    public function get_name() {
        return get_string('task_importbank', 'mod_saberpro');
    }

    /**
     * @return void
     */
    public function execute() {
        global $DB;

        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('local_saberpro_rag_bank_block')) {
            throw new \moodle_exception('banknotready', 'mod_saberpro');
        }
        \core_php_time_limit::raise(0);

        $levels = $DB->get_records_menu('saberpro_attempt', null, '', 'id, examlevel');
        $comps = $DB->get_records_menu('saberpro_attempt', null, '', 'id, competencytag');

        // 1. Bloques ya generados que todavia no estan en el banco.
        $blocks = $DB->get_records_select('saberpro_attempt_block', "bankblockid IS NULL AND status = 'generated'", null,
            'attemptid, blockorder');
        $added = 0;
        foreach (array_chunk($blocks, 50, true) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($chunk));
            $items = $DB->get_records_select('saberpro_attempt_item', "blockid $insql AND questionpayload IS NOT NULL", $params,
                'sortorder');
            $byblock = [];
            foreach ($items as $item) {
                $byblock[(int) $item->blockid][] = $item;
            }
            $bloques = [];
            foreach ($chunk as $block) {
                $tag = (string) ($block->competencytag ?: ($comps[$block->attemptid] ?? ''));
                if ($tag === '' || empty($byblock[(int) $block->id])) {
                    continue;
                }
                $plan = json_decode((string) $block->plan, true) ?? [];
                $bloques[(int) $block->id] = [
                    'competencytag' => $tag,
                    'nivel' => (string) ($levels[$block->attemptid] ?? 'pro'),
                    'tipo' => (string) $block->tipo,
                    'recurso' => (string) $block->recurso,
                    'tema' => (string) ($plan['tema'] ?? ''),
                    'estimulo' => json_decode((string) $block->estimulo, true),
                    'sourceref' => 'attemptblock:' . $block->id,
                    'items' => self::items($byblock[(int) $block->id]),
                ];
            }
            $results = rag_orchestrator::bank_add_blocks($bloques, 'importado');
            foreach ($results as $blockid => $result) {
                if ($result === null) {
                    continue;
                }
                $DB->set_field('saberpro_attempt_block', 'bankblockid', $result['blockid'], ['id' => $blockid]);
                self::link_items($byblock[$blockid], $result['itemids']);
                $added++;
            }
        }
        mtrace("mod_saberpro: {$added} bloque(s) generados llevados al banco.");

        // 2. Preguntas anteriores a los bloques: una por bloque individual.
        $legacy = $DB->get_records_select('saberpro_attempt_item',
            'blockid IS NULL AND bankitemid IS NULL AND questionpayload IS NOT NULL', null, 'id');
        $added = 0;
        foreach (array_chunk($legacy, 100, true) as $chunk) {
            $bloques = [];
            foreach ($chunk as $item) {
                $payload = json_decode((string) $item->questionpayload, true);
                $tag = (string) ($item->competencytag ?: ($comps[$item->attemptid] ?? ''));
                if (!is_array($payload) || $tag === '') {
                    continue;
                }
                $recurso = legacy_stimulus::recurso($payload);
                $bloques[(int) $item->id] = [
                    'competencytag' => $tag,
                    'nivel' => (string) ($levels[$item->attemptid] ?? 'pro'),
                    'tipo' => 'individual',
                    'recurso' => $recurso,
                    'tema' => '',
                    'estimulo' => legacy_stimulus::estimulo($payload, $recurso),
                    'sourceref' => 'attemptitem:' . $item->id,
                    'items' => self::items([$item]),
                ];
            }
            $results = rag_orchestrator::bank_add_blocks($bloques, 'importado');
            foreach ($results as $itemid => $result) {
                if ($result !== null && !empty($result['itemids'])) {
                    $DB->set_field('saberpro_attempt_item', 'bankitemid', $result['itemids'][0], ['id' => $itemid]);
                    $added++;
                }
            }
        }
        mtrace("mod_saberpro: {$added} pregunta(s) anteriores a los bloques llevadas al banco.");
    }

    /**
     * @param \stdClass[] $items
     * @return array
     */
    private static function items(array $items): array {
        $out = [];
        foreach (array_values($items) as $item) {
            $payload = json_decode((string) $item->questionpayload, true);
            $out[] = [
                'evidenciaid' => (int) $item->evidenciaid,
                'dificultad' => $item->dificultad,
                'payload' => is_array($payload) ? $payload : [],
            ];
        }
        return $out;
    }

    /**
     * @param \stdClass[] $items
     * @param int[] $bankitemids
     * @return void
     */
    private static function link_items(array $items, array $bankitemids): void {
        global $DB;

        foreach (array_values($items) as $k => $item) {
            if (isset($bankitemids[$k])) {
                $DB->set_field('saberpro_attempt_item', 'bankitemid', $bankitemids[$k], ['id' => $item->id]);
            }
        }
    }
}
