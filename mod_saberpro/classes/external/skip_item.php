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

/**
 * "Plan B" de los estimulos visuales: cuando simulator_ui.js no logra
 * dibujar el grafico de un bloque (Chart.js lanza un error, el modulo no
 * carga, o los datos que trajo Gemini no alcanzan para renderizar algo
 * coherente), oculta el bloque y llama aqui para que el servidor marque como
 * resueltas TODAS sus preguntas sin responder - el estimulo se comparte, asi
 * que no se puede contestar ninguna. Sin esto, el intento se quedaria
 * esperando para siempre respuestas a preguntas que el estudiante ni siquiera
 * puede ver (submit_answer.php calcula "completado" contando items con
 * timeanswered NULL). Se manda el id de cualquier pregunta del bloque.
 *
 * A diferencia de submit_answer.php, esto NUNCA toca saberpro_skill_profile:
 * el estudiante no respondio nada, asi que no hay evidencia real de
 * dominio/fallo que registrar - omitir un item por un problema tecnico de
 * renderizado no debe contaminar su perfil de habilidades.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class skip_item extends external_api {

    /**
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'itemid' => new external_value(PARAM_INT, 'id de saberpro_attempt_item'),
        ]);
    }

    /**
     * @param int $itemid
     * @return array{attemptcompleted:bool}
     */
    public static function execute(int $itemid): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), ['itemid' => $itemid]);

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

        if ($attempt->status !== 'ready') {
            return ['attemptcompleted' => $attempt->status === 'completed'];
        }

        if (!empty($item->blockid)) {
            // El estimulo es del BLOQUE: si no se pudo dibujar, ninguna de sus preguntas se puede responder, asi que
            // se omiten TODAS las que siguen sin responder (no solo la que disparo el aviso). Las ya respondidas se
            // dejan tal cual.
            $DB->execute(
                'UPDATE {saberpro_attempt_item}
                    SET skipped = 1, timeanswered = :now
                  WHERE blockid = :blockid AND timeanswered IS NULL',
                ['now' => time(), 'blockid' => $item->blockid]
            );
            if (!$DB->record_exists('saberpro_attempt_item', ['blockid' => $item->blockid, 'skipped' => 0])) {
                $DB->set_field('saberpro_attempt_block', 'status', 'skipped', ['id' => $item->blockid]);
            }
        } else if (empty($item->timeanswered)) {
            // Pregunta de un intento anterior a los bloques: es su propio bloque virtual.
            $item->skipped = 1;
            $item->timeanswered = time();
            $DB->update_record('saberpro_attempt_item', $item);
        }

        // En un examen por modulos el intento se cierra al cerrar sus modulos (grader), no por respuestas.
        $remaining = $DB->count_records_select(
            'saberpro_attempt_item',
            'attemptid = ? AND timeanswered IS NULL',
            [$attempt->id]
        );
        if ($remaining === 0 && !\mod_saberpro\local\simulacro::is_exam((string) $attempt->mode)) {
            \mod_saberpro\local\grader::finish_attempt($attempt);
        }

        $attemptcompleted = $DB->get_field('saberpro_attempt', 'status', ['id' => $attempt->id]) === 'completed';

        return ['attemptcompleted' => $attemptcompleted];
    }

    /**
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'attemptcompleted' => new external_value(PARAM_BOOL, 'si esta era la ultima pregunta pendiente'),
        ]);
    }
}
