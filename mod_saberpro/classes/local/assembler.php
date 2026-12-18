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

use local_saberpro_rag\local\bank_assembler;
use local_saberpro_rag\services\rag_orchestrator;

/**
 * Crea un intento con preguntas del banco, al instante (sin IA ni tarea): el intento nace 'ready'.
 *
 *  - Diagnostico, real y final: un modulo por competencia habilitada, en su orden, con questionsfull preguntas y su
 *    tiempo. Diagnostico y final solo con bloques nunca vistos (el final usa primero la reserva final); un real
 *    adicional puede completar con vistos.
 *  - Corto: questionsshort preguntas de una competencia, representativas (peso de cada afirmacion).
 *  - Gimnasio: gymsize preguntas de una competencia, cargadas a lo que el estudiante mas falla (dominio bajo pesa 3,
 *    medio 2, alto 1: ataca lo debil sin descuidar el resto) y con repaso de lo fallado hace una semana o mas.
 * Las preguntas no se copian: el intento guarda bankitemid y una permutacion de opciones propia (optionmap).
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class assembler {

    /**
     * @param \stdClass $saberpro
     * @param \stdClass[] $comps simulacro::comps()
     * @param int $userid
     * @param string $mode
     * @param string|null $tag Competencia (practicas).
     * @return int Id del intento.
     * @throws \moodle_exception bankempty si el banco no tiene preguntas para lo pedido.
     */
    public static function create_bank_attempt(\stdClass $saberpro, array $comps, int $userid, string $mode, ?string $tag): int {
        global $DB;

        $nivel = (string) ($saberpro->examlevel ?: 'pro');
        $preset = (string) ($saberpro->dificultad ?: 'estandar');
        $vistos = exposure::seen_items($userid);
        $seed = random_int(1, 1 << 30);

        // Que pedirle al banco, por modulo.
        $plan = [];
        if (simulacro::is_exam($mode)) {
            $bankmode = $mode === simulacro::MODE_FINAL ? bank_assembler::MODE_FINAL : bank_assembler::MODE_EXAMEN;
            foreach ($comps as $comptag => $comp) {
                $plan[] = [
                    'tag' => $comptag,
                    'total' => max(1, (int) $comp->questionsfull),
                    'timelimit' => max(0, (int) $comp->minutes) * MINSECS,
                    'opts' => ['mode' => $bankmode, 'allowseen' => $mode === simulacro::MODE_REAL || route::devmode()],
                ];
            }
        } else {
            $comp = $comps[$tag];
            $opts = ['mode' => bank_assembler::MODE_PRACTICA];
            $total = max(1, (int) $comp->questionsshort);
            if ($mode === simulacro::MODE_GIMNASIO) {
                $total = max(1, (int) $saberpro->gymsize);
                $opts['debiles'] = self::weakness_factors($userid, $tag);
            }
            $plan[] = ['tag' => $tag, 'total' => $total, 'timelimit' => 0, 'opts' => $opts];
        }

        $sections = [];
        $bankblockids = [];
        foreach ($plan as $i => $p) {
            $result = rag_orchestrator::assemble_from_bank($p['tag'], $nivel, $p['total'], $p['opts'] + [
                'preset' => $preset,
                'vistos' => $vistos,
                'seed' => $seed + $i,
            ]);
            if ($result['questions'] === 0) {
                continue;
            }
            $sections[] = $p + ['blocks' => $result['blocks'], 'questions' => $result['questions']];
            foreach ($result['blocks'] as $b) {
                $bankblockids[] = $b['id'];
            }
        }
        if (empty($sections)) {
            throw new \moodle_exception('bankempty', 'mod_saberpro');
        }
        $bank = rag_orchestrator::bank_blocks($bankblockids);

        $now = time();
        $total = array_sum(array_column($sections, 'questions'));
        $transaction = $DB->start_delegated_transaction();
        $attemptid = $DB->insert_record('saberpro_attempt', (object) [
            'saberproid' => $saberpro->id,
            'userid' => $userid,
            'mode' => $mode,
            'source' => simulacro::SOURCE_BANCO,
            'competencytag' => simulacro::is_exam($mode) ? null : $tag,
            'status' => 'ready',
            'errormessage' => null,
            'questionsgenerated' => $total,
            'questionstotal' => $total,
            'examlevel' => $nivel,
            'dificultad' => $preset,
            'timestarted' => $now,
            'timefinished' => null,
        ]);

        // Bloques e items se insertan por lotes (antes: una escritura por fila, ~270 en un examen de 4 modulos, lo que
        // en el inicio de un salon completo era la llamada mas cara). Los items se enlazan a su bloque por blockorder.
        $sortorder = 0;
        $blockorder = 0;
        $blockrows = [];
        $itemrows = [];
        foreach ($sections as $s => $section) {
            $sectionid = null;
            if (simulacro::is_exam($mode)) {
                $sectionid = $DB->insert_record('saberpro_attempt_section', (object) [
                    'attemptid' => $attemptid,
                    'competencytag' => $section['tag'],
                    'sortorder' => $s,
                    'questioncount' => $section['questions'],
                    'timelimit' => $section['timelimit'],
                    'timestarted' => null,
                    'timedue' => null,
                    'timefinished' => null,
                    'status' => grader::SECTION_PENDIENTE,
                ]);
            }
            foreach ($section['blocks'] as $chosen) {
                $bankblock = $bank[$chosen['id']] ?? null;
                if ($bankblock === null) {
                    continue;
                }
                $count = count($chosen['itemids']);
                $order = ++$blockorder;
                $blockrows[] = (object) [
                    'attemptid' => $attemptid,
                    'sectionid' => $sectionid,
                    'competencytag' => $section['tag'],
                    'bankblockid' => $bankblock['id'],
                    'blockorder' => $order,
                    'tipo' => $count > 1 ? 'grupo' : 'individual',
                    'recurso' => $bankblock['recurso'],
                    'questioncount' => $count,
                    'firstsortorder' => $sortorder,
                    'plan' => null,
                    'estimulo' => null,
                    'status' => 'generated',
                    'timecreated' => $now,
                ];
                foreach ($chosen['itemids'] as $itemid) {
                    $bankitem = $bankblock['items'][$itemid] ?? null;
                    if ($bankitem === null) {
                        continue;
                    }
                    $itemrows[] = ['blockorder' => $order, 'row' => (object) [
                        'attemptid' => $attemptid,
                        'blockid' => 0,
                        'competencytag' => $section['tag'],
                        'bankitemid' => $itemid,
                        'optionmap' => item_view::random_map(),
                        'sortorder' => $sortorder++,
                        'questionpayload' => null,
                        'evidenciaid' => $bankitem['evidenciaid'] ?: null,
                        'dificultad' => $bankitem['dificultad'],
                        'chosenoption' => null,
                        'iscorrect' => null,
                        'tipoerrorseleccionado' => null,
                        'timeanswered' => null,
                        'skipped' => 0,
                    ]];
                }
            }
        }
        if ($blockrows) {
            $DB->insert_records('saberpro_attempt_block', $blockrows);
            $blockids = $DB->get_records_menu('saberpro_attempt_block', ['attemptid' => $attemptid], '', 'blockorder, id');
            $DB->insert_records('saberpro_attempt_item', array_map(static function(array $i) use ($blockids): \stdClass {
                $i['row']->blockid = (int) $blockids[$i['blockorder']];
                return $i['row'];
            }, $itemrows));
        }
        if ($sortorder !== $total) {
            $DB->set_field('saberpro_attempt', 'questionstotal', $sortorder, ['id' => $attemptid]);
            $DB->set_field('saberpro_attempt', 'questionsgenerated', $sortorder, ['id' => $attemptid]);
        }
        $transaction->allow_commit();

        return (int) $attemptid;
    }

    /**
     * Multiplicador de la cuota de cada evidencia en el gimnasio segun el dominio del estudiante.
     *
     * @param int $userid
     * @param string $tag
     * @return array evidenciaid => factor
     */
    private static function weakness_factors(int $userid, string $tag): array {
        global $DB;

        $out = [];
        foreach ($DB->get_records('saberpro_skill_profile', ['userid' => $userid, 'competencytag' => $tag], '',
                'id, evidenciaid, masterylevel') as $p) {
            $m = (float) $p->masterylevel;
            $out[(int) $p->evidenciaid] = $m < 0.5 ? 3.0 : ($m < 0.7 ? 2.0 : 1.0);
        }
        return $out;
    }
}
