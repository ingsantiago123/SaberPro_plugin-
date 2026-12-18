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

namespace mod_saberpro\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use context_module;
use mod_saberpro\local\grader;
use mod_saberpro\local\item_view;
use mod_saberpro\local\simulacro;
use mod_saberpro\local\text_formatter;
use local_saberpro_rag\services\rag_orchestrator;

/**
 * Registra la respuesta de un estudiante. La letra que llega es la que VIO el estudiante: se traduce a la canonica
 * (optionmap del intento) antes de guardar o calificar. La correccion siempre se calcula en el servidor.
 *
 *  - Practica: califica en el momento (idempotente: solo cuenta la primera respuesta) y devuelve el resultado con la
 *    opcion elegida, la correcta y la retroalimentacion ya formateada: el navegador actualiza esa pregunta sin volver a
 *    pedir el estado completo del intento (antes eran 2 peticiones y ~32 KB por respuesta).
 *  - Examen por modulos: solo guarda la opcion (se puede cambiar mientras el modulo esta abierto y dentro del
 *    tiempo) y devuelve la hora del servidor y el limite del modulo, para que el reloj del navegador se corrija.
 * En los dos casos el intento debe estar 'ready' (antes no se validaba).
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class submit_answer extends external_api {

    /**
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'itemid' => new external_value(PARAM_INT, 'id de saberpro_attempt_item'),
            'chosenoption' => new external_value(PARAM_ALPHA, 'A, B, C o D (la letra que ve el estudiante)'),
        ]);
    }

    /**
     * @param int $itemid
     * @param string $chosenoption
     * @return array
     */
    public static function execute(int $itemid, string $chosenoption): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'itemid' => $itemid,
            'chosenoption' => $chosenoption,
        ]);

        $item = $DB->get_record('saberpro_attempt_item', ['id' => $params['itemid']], '*', MUST_EXIST);
        $attempt = $DB->get_record('saberpro_attempt', ['id' => $item->attemptid], '*', MUST_EXIST);
        $saberpro = $DB->get_record('saberpro', ['id' => $attempt->saberproid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('saberpro', $saberpro->id, $saberpro->course, false, MUST_EXIST);

        $context = context_module::instance($cm->id);
        self::validate_context($context);
        \local_saberpro_rag\local\governance::guard('simulador.servicios', $context);

        if ((int) $attempt->userid !== (int) $USER->id) {
            throw new \moodle_exception('noaccess', 'mod_saberpro');
        }
        if ($attempt->status !== 'ready' && empty($item->timeanswered)) {
            throw new \moodle_exception('attemptnotopen', 'mod_saberpro');
        }

        $canonical = item_view::to_canonical($item->optionmap ?? null, $params['chosenoption']);
        if ($canonical === '') {
            throw new \invalid_parameter_exception('chosenoption');
        }

        if (simulacro::is_exam((string) $attempt->mode)) {
            $block = $DB->get_record('saberpro_attempt_block', ['id' => $item->blockid], 'id, sectionid', MUST_EXIST);
            $section = $DB->get_record('saberpro_attempt_section', ['id' => $block->sectionid], '*', MUST_EXIST);
            grader::save_exam_answer($section, $item, $canonical);
            return [
                'saved' => true,
                'iscorrect' => false,
                'correctoption' => '',
                'attemptcompleted' => false,
                'servertime' => time(),
                'timedue' => (int) $section->timedue,
                'chosenoption' => '',
                'retroalimentacion' => '',
            ];
        }

        $view = new item_view([$item]);
        grader::answer_practice($attempt, $item, $canonical, $view);
        $payload = $view->payload($item);
        // La respuesta que cuenta es la primera: si se reenvia (reintento por red), se devuelve la ya guardada.
        $item = $DB->get_record('saberpro_attempt_item', ['id' => $item->id], '*', MUST_EXIST);
        $tag = (string) ($item->competencytag ?? '');
        $fmt = new text_formatter($context, $tag !== '' && rag_orchestrator::competency_uses_formulas($tag));

        return [
            'saved' => true,
            'iscorrect' => (bool) $item->iscorrect,
            'correctoption' => item_view::to_display($item->optionmap ?? null, (string) ($payload['respuesta_correcta'] ?? '')),
            'attemptcompleted' => $DB->get_field('saberpro_attempt', 'status', ['id' => $attempt->id]) === 'completed',
            'servertime' => time(),
            'timedue' => 0,
            'chosenoption' => item_view::to_display($item->optionmap ?? null, (string) $item->chosenoption),
            'retroalimentacion' => $fmt->block((string) ($payload['retroalimentacion'] ?? '')),
        ];
    }

    /**
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'saved' => new external_value(PARAM_BOOL, 'si la respuesta quedo guardada'),
            'iscorrect' => new external_value(PARAM_BOOL, 'si acerto (solo en practica)'),
            'correctoption' => new external_value(PARAM_ALPHA, 'opcion correcta (letra que ve el estudiante; vacio en examen)', VALUE_DEFAULT, ''),
            'attemptcompleted' => new external_value(PARAM_BOOL, 'si esta era la ultima pregunta sin responder (practica)'),
            'servertime' => new external_value(PARAM_INT, 'hora del servidor'),
            'timedue' => new external_value(PARAM_INT, 'hora limite del modulo (0 si no aplica)'),
            'chosenoption' => new external_value(PARAM_ALPHA, 'opcion guardada (letra que ve el estudiante; practica)',
                VALUE_DEFAULT, ''),
            'retroalimentacion' => new external_value(PARAM_RAW, 'retroalimentacion formateada (practica)', VALUE_DEFAULT, ''),
        ]);
    }
}
