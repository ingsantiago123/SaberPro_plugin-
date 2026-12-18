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
 * Arma un examen con bloques del banco. Clase PURA (sin base de datos ni IA): recibe el indice del banco y las
 * metas, devuelve que bloques y que preguntas van, en que orden. rag_orchestrator::assemble_from_bank() le pasa los
 * datos.
 *
 * Seleccion voraz: en cada paso elige el bloque que mas acerca el examen a sus metas.
 *  - Evidencias: cada una tiene una cuota (peso de su afirmacion; las debiles del estudiante pesan mas en practica).
 *    Un bloque suma por cada pregunta que cubre una evidencia todavia por debajo de su cuota.
 *  - Dificultad: mezcla del nivel y la exigencia (40/45/15 en TyT estandar, 15/45/40 en Pro). Las preguntas sin
 *    banda (anteriores al nivel de dificultad) cuentan como media.
 *  - Lo ya visto por el estudiante se castiga fuerte (o se excluye: diagnostico y final). En practica, un bloque
 *    fallado hace mas de REVIEW_DAYS dias vuelve a valer casi como nuevo: es un repaso.
 *  - Un bloque que no cabe en lo que falta se recorta (se toman sus primeras preguntas) solo si no hay otro mejor.
 * Al final se baraja con la semilla y se evita poner seguidos dos bloques del mismo recurso.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class bank_assembler {

    /** @var int Dias despues de los cuales un bloque fallado vuelve como repaso en practica. */
    const REVIEW_DAYS = 7;

    /** @var string Diagnostico y examenes reales: solo bloques no vistos (salvo allowseen). */
    const MODE_EXAMEN = 'examen';
    /** @var string Simulacro final: primero la reserva final, nunca bloques vistos. */
    const MODE_FINAL = 'final';
    /** @var string Cortos y gimnasio: lo visto se permite con castigo. */
    const MODE_PRACTICA = 'practica';

    /**
     * @param array $index blockid => ['id', 'tipo', 'recurso', 'pool', 'questioncount', 'items' => [['id', 'evidenciaid',
     *              'dificultad']]] (bank_service::index()).
     * @param int $total Preguntas pedidas.
     * @param array $opts [
     *     'mode' => self::MODE_*,
     *     'pesos' => [evidenciaid => float] cuota relativa de cada evidencia,
     *     'mix' => [basica, media, alta] porcentajes,
     *     'seen' => [blockid => ['times' => int, 'last' => int, 'failed' => bool]],
     *     'allowseen' => bool (solo examen: si faltan bloques nuevos, completar con vistos),
     *     'seed' => int, 'now' => int,
     * ]
     * @return array ['blocks' => [['id' => blockid, 'itemids' => int[]]], 'questions' => int, 'short' => bool]
     */
    public static function select(array $index, int $total, array $opts): array {
        $mode = $opts['mode'] ?? self::MODE_PRACTICA;
        $seen = $opts['seen'] ?? [];
        $now = (int) ($opts['now'] ?? time());
        $rng = self::rng((int) ($opts['seed'] ?? random_int(1, PHP_INT_MAX >> 1)));

        // Candidatos segun el modo.
        $candidates = [];
        foreach ($index as $block) {
            $isfinal = ($block['pool'] ?? 'general') === 'final';
            $wasseen = isset($seen[$block['id']]);
            if ($isfinal && $mode !== self::MODE_FINAL) {
                continue;
            }
            if ($wasseen && $mode === self::MODE_FINAL) {
                continue;
            }
            if (empty($block['items'])) {
                continue;
            }
            $candidates[$block['id']] = $block;
        }

        // Cuotas por evidencia y por banda.
        $pesos = array_filter($opts['pesos'] ?? [], static fn($w): bool => $w > 0);
        $sumapesos = array_sum($pesos);
        $evtarget = [];
        foreach ($pesos as $eid => $w) {
            $evtarget[(int) $eid] = $sumapesos > 0 ? $total * $w / $sumapesos : 0;
        }
        $mix = $opts['mix'] ?? [34, 33, 33];
        $sumamix = max(1, array_sum($mix));
        $bandtarget = [1 => $total * $mix[0] / $sumamix, 2 => $total * $mix[1] / $sumamix, 3 => $total * $mix[2] / $sumamix];

        $evcount = [];
        $bandcount = [1 => 0, 2 => 0, 3 => 0];
        $selected = [];
        $remaining = $total;

        // Examen sin "allowseen": primero se intenta solo con lo no visto; los vistos quedan como reserva.
        $pass = ($mode === self::MODE_EXAMEN && empty($opts['allowseen'])) ? ['unseen'] : ['all'];
        if ($mode === self::MODE_EXAMEN && !empty($opts['allowseen'])) {
            $pass = ['unseen', 'all'];
        }

        foreach ($pass as $phase) {
            while ($remaining > 0 && !empty($candidates)) {
                $best = null;
                $bestscore = -INF;
                foreach ($candidates as $id => $block) {
                    $wasseen = isset($seen[$id]);
                    if ($phase === 'unseen' && $wasseen) {
                        continue;
                    }
                    $size = count($block['items']);
                    $score = 0.0;
                    foreach ($block['items'] as $item) {
                        $eid = (int) $item['evidenciaid'];
                        if (isset($evtarget[$eid])) {
                            $score += $evtarget[$eid] - ($evcount[$eid] ?? 0);
                        }
                        $band = self::band($item['dificultad']);
                        $score += 0.6 * ($bandtarget[$band] - $bandcount[$band]);
                    }
                    $score /= $size;

                    if ($wasseen) {
                        $info = $seen[$id];
                        $review = $mode === self::MODE_PRACTICA && !empty($info['failed'])
                            && ($now - (int) ($info['last'] ?? 0)) >= self::REVIEW_DAYS * DAYSECS;
                        $score -= $review ? 0.5 : 5 * max(1, (int) ($info['times'] ?? 1));
                    }
                    if ($size > $remaining) {
                        $score -= 3;
                    }
                    if ($mode === self::MODE_FINAL && ($block['pool'] ?? '') === 'final') {
                        $score += 2;
                    }
                    $score += 0.3 * $rng();

                    if ($score > $bestscore) {
                        $bestscore = $score;
                        $best = $id;
                    }
                }
                if ($best === null) {
                    break;
                }

                $block = $candidates[$best];
                unset($candidates[$best]);
                $items = array_slice($block['items'], 0, min(count($block['items']), $remaining));
                foreach ($items as $item) {
                    $eid = (int) $item['evidenciaid'];
                    $evcount[$eid] = ($evcount[$eid] ?? 0) + 1;
                    $bandcount[self::band($item['dificultad'])]++;
                }
                $remaining -= count($items);
                $selected[] = [
                    'id' => (int) $block['id'],
                    'recurso' => (string) $block['recurso'],
                    'itemids' => array_map(static fn(array $i): int => (int) $i['id'], $items),
                ];
            }
        }

        $selected = self::order($selected, $rng);
        $questions = $total - $remaining;

        return [
            'blocks' => array_map(static fn(array $b): array => ['id' => $b['id'], 'itemids' => $b['itemids']], $selected),
            'questions' => $questions,
            'short' => $questions < $total,
        ];
    }

    /**
     * Baraja los bloques y separa los que repiten recurso seguido.
     *
     * @param array $selected
     * @param callable $rng
     * @return array
     */
    private static function order(array $selected, callable $rng): array {
        for ($i = count($selected) - 1; $i > 0; $i--) {
            $j = (int) floor($rng() * ($i + 1));
            [$selected[$i], $selected[$j]] = [$selected[$j], $selected[$i]];
        }
        $n = count($selected);
        for ($i = 1; $i < $n; $i++) {
            if ($selected[$i]['recurso'] !== $selected[$i - 1]['recurso']) {
                continue;
            }
            for ($j = $i + 1; $j < $n; $j++) {
                if ($selected[$j]['recurso'] !== $selected[$i - 1]['recurso']) {
                    [$selected[$i], $selected[$j]] = [$selected[$j], $selected[$i]];
                    break;
                }
            }
        }
        return $selected;
    }

    /**
     * @param int|null $dificultad
     * @return int Banda 1 a 3 (sin banda = media).
     */
    private static function band($dificultad): int {
        $d = (int) $dificultad;
        return $d >= 1 && $d <= 3 ? $d : 2;
    }

    /**
     * Generador pseudoaleatorio con semilla (xorshift32), en [0, 1).
     *
     * @param int $seed
     * @return callable
     */
    private static function rng(int $seed): callable {
        $state = ($seed & 0xffffffff) ?: 0x9e3779b9;
        return static function () use (&$state): float {
            $state ^= ($state << 13) & 0xffffffff;
            $state ^= $state >> 17;
            $state ^= ($state << 5) & 0xffffffff;
            $state &= 0xffffffff;
            return $state / 4294967296;
        };
    }
}
