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

use local_saberpro_rag\api\gemini_client;

/**
 * Calificacion de respuestas, en los dos modos:
 *  - Practica (corto, gimnasio, reto): se califica al responder, una sola vez, con retroalimentacion inmediata.
 *  - Examen por modulos (diagnostico, real, final): la respuesta se guarda y se puede cambiar mientras el modulo esta
 *    abierto; se califica todo junto al cerrarlo (boton, tiempo vencido o la tarea close_overdue_sections). Lo que
 *    quedo sin responder cuenta como incorrecto, como en el ICFES, pero no mueve el perfil de dominio (no hay
 *    evidencia de que no lo sepa).
 * En los dos el perfil de dominio por evidencia (saberpro_skill_profile) se actualiza con una media movil
 * exponencial. Todo con letras CANONICAS (ver item_view).
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class grader {

    /** @var float Peso de la respuesta mas reciente en la media movil del dominio. */
    const MASTERY_ALPHA = 0.3;

    /**
     * @var int Segundos de gracia despues de timedue: el navegador reintenta los guardados que fallaron por la red (cola
     *     de simulator_ui.js), asi que un corte corto justo antes de que se acabe el tiempo no pierde respuestas. El
     *     reloj del navegador cierra el modulo en timedue; la gracia solo recibe lo que ya estaba marcado.
     */
    const GRACE = 90;

    /** @var string Estados de un modulo. */
    const SECTION_PENDIENTE = 'pendiente';
    /** @var string */
    const SECTION_ACTIVA = 'activa';
    /** @var string */
    const SECTION_CERRADA = 'cerrada';

    /**
     * Practica: califica la respuesta (solo la primera cuenta) y cierra el intento si era la ultima.
     *
     * @param \stdClass $attempt
     * @param \stdClass $item
     * @param string $canonical Letra canonica elegida.
     * @param item_view $view
     * @return bool Si acerto.
     */
    public static function answer_practice(\stdClass $attempt, \stdClass $item, string $canonical, item_view $view): bool {
        global $DB;

        if (!empty($item->timeanswered)) {
            return (bool) $item->iscorrect;
        }

        $payload = $view->payload($item);
        [$iscorrect, $tipoerror] = self::evaluate($payload, $canonical);

        $item->chosenoption = $canonical;
        $item->iscorrect = $iscorrect ? 1 : 0;
        $item->tipoerrorseleccionado = $tipoerror;
        $item->timeanswered = time();
        $DB->update_record('saberpro_attempt_item', $item);

        if (!empty($item->evidenciaid)) {
            self::update_skill_profile((int) $attempt->userid, (string) $item->competencytag, (int) $item->evidenciaid,
                $iscorrect, $tipoerror);
        }

        if (!$DB->record_exists_select('saberpro_attempt_item', 'attemptid = ? AND timeanswered IS NULL', [$attempt->id])) {
            self::finish_attempt($attempt);
        }
        return $iscorrect;
    }

    /**
     * Examen: guarda (o cambia) la respuesta de una pregunta de un modulo abierto, sin calificarla.
     *
     * @param \stdClass $section
     * @param \stdClass $item
     * @param string $canonical
     * @return void
     * @throws \moodle_exception Si el modulo no esta abierto o se acabo el tiempo.
     */
    public static function save_exam_answer(\stdClass $section, \stdClass $item, string $canonical): void {
        global $DB;

        if ($section->status !== self::SECTION_ACTIVA || self::is_overdue($section, time())) {
            throw new \moodle_exception('sectionclosed', 'mod_saberpro');
        }
        $item->chosenoption = $canonical;
        $item->timeanswered = time();
        $DB->update_record('saberpro_attempt_item', $item);
    }

    /**
     * Abre un modulo. Si ya hay otro abierto, devuelve ese: solo corre un reloj a la vez.
     *
     * @param \stdClass $attempt
     * @param \stdClass $section
     * @return \stdClass El modulo activo.
     */
    public static function start_section(\stdClass $attempt, \stdClass $section): \stdClass {
        global $DB;

        $active = $DB->get_record('saberpro_attempt_section', ['attemptid' => $attempt->id, 'status' => self::SECTION_ACTIVA]);
        if ($active) {
            return $active;
        }
        if ($section->status !== self::SECTION_PENDIENTE) {
            return $section;
        }
        $now = time();
        $section->status = self::SECTION_ACTIVA;
        $section->timestarted = $now;
        $section->timedue = (int) $section->timelimit > 0 ? $now + (int) $section->timelimit : null;
        $DB->update_record('saberpro_attempt_section', $section);
        return $section;
    }

    /**
     * Cierra un modulo y califica todas sus preguntas. Idempotente y con candado: la tarea de vencidos y el boton
     * "terminar modulo" pueden llegar a la vez sin aplicar dos veces el perfil de dominio.
     *
     * @param int $sectionid
     * @return bool True si este llamado lo cerro.
     */
    public static function close_section(int $sectionid): bool {
        global $DB;

        $lock = \core\lock\lock_config::get_lock_factory('mod_saberpro_section')->get_lock('section_' . $sectionid, 10);
        if (!$lock) {
            return false;
        }
        try {
            $section = $DB->get_record('saberpro_attempt_section', ['id' => $sectionid]);
            if (!$section || $section->status === self::SECTION_CERRADA) {
                return false;
            }
            $attempt = $DB->get_record('saberpro_attempt', ['id' => $section->attemptid], '*', MUST_EXIST);
            $blocks = $DB->get_records('saberpro_attempt_block', ['attemptid' => $attempt->id, 'sectionid' => $section->id]);
            $items = [];
            if (!empty($blocks)) {
                [$insql, $params] = $DB->get_in_or_equal(array_keys($blocks));
                $items = $DB->get_records_select('saberpro_attempt_item', "blockid $insql", $params, 'timeanswered, sortorder');
            }
            $view = new item_view($items, $blocks);
            $now = time();

            $transaction = $DB->start_delegated_transaction();
            foreach ($items as $item) {
                if (!empty($item->skipped)) {
                    continue;
                }
                $answered = $item->chosenoption !== null && $item->chosenoption !== '';
                if ($answered) {
                    [$iscorrect, $tipoerror] = self::evaluate($view->payload($item), (string) $item->chosenoption);
                    $item->iscorrect = $iscorrect ? 1 : 0;
                    $item->tipoerrorseleccionado = $tipoerror;
                    if (!empty($item->evidenciaid)) {
                        self::update_skill_profile((int) $attempt->userid, (string) $item->competencytag,
                            (int) $item->evidenciaid, $iscorrect, $tipoerror);
                    }
                } else {
                    // Sin responder: incorrecta en el puntaje, sin mover el perfil.
                    $item->chosenoption = null;
                    $item->iscorrect = 0;
                    $item->tipoerrorseleccionado = null;
                    $item->timeanswered = $now;
                }
                $DB->update_record('saberpro_attempt_item', $item);
            }
            $section->status = self::SECTION_CERRADA;
            $section->timefinished = $now;
            if (empty($section->timestarted)) {
                $section->timestarted = $now;
            }
            $DB->update_record('saberpro_attempt_section', $section);
            $transaction->allow_commit();

            $open = $DB->record_exists_select('saberpro_attempt_section', 'attemptid = ? AND status <> ?',
                [$attempt->id, self::SECTION_CERRADA]);
            if (!$open) {
                self::finish_attempt($attempt);
            } else {
                summary::refresh((int) $attempt->saberproid, (int) $attempt->userid);
            }
            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Cierra los modulos vencidos de un intento (al abrir la pantalla del intento, sin esperar la tarea).
     *
     * @param int $attemptid
     * @return void
     */
    public static function close_overdue_for_attempt(int $attemptid): void {
        global $DB;

        $sections = $DB->get_records('saberpro_attempt_section', ['attemptid' => $attemptid, 'status' => self::SECTION_ACTIVA]);
        foreach ($sections as $section) {
            if (self::is_overdue($section, time())) {
                self::close_section((int) $section->id);
            }
        }
    }

    /**
     * Cierra todos los modulos vencidos del sitio (tarea programada).
     *
     * @return int Modulos cerrados.
     */
    public static function close_overdue(): int {
        global $DB;

        $limit = time() - self::GRACE;
        $ids = $DB->get_fieldset_select('saberpro_attempt_section', 'id', 'status = ? AND timedue IS NOT NULL AND timedue < ?',
            [self::SECTION_ACTIVA, $limit]);
        $closed = 0;
        foreach ($ids as $id) {
            if (self::close_section((int) $id)) {
                $closed++;
            }
        }
        return $closed;
    }

    /**
     * @param \stdClass $section
     * @param int $now
     * @return bool Si el tiempo del modulo ya se acabo (con la gracia).
     */
    public static function is_overdue(\stdClass $section, int $now): bool {
        return !empty($section->timedue) && $now > (int) $section->timedue + self::GRACE;
    }

    /**
     * Cierra el intento y actualiza el resumen del estudiante.
     *
     * @param \stdClass $attempt
     * @return void
     */
    public static function finish_attempt(\stdClass $attempt): void {
        global $DB;

        $attempt->status = 'completed';
        $attempt->timefinished = time();
        $DB->update_record('saberpro_attempt', $attempt);
        summary::refresh((int) $attempt->saberproid, (int) $attempt->userid);
    }

    /**
     * @param array $payload Pregunta con letras canonicas.
     * @param string $canonical Letra canonica elegida.
     * @return array [acerto, codigo del tipo de error del distractor elegido o null]
     */
    private static function evaluate(array $payload, string $canonical): array {
        $correct = strtoupper((string) ($payload['respuesta_correcta'] ?? ''));
        $iscorrect = $canonical !== '' && $canonical === $correct;
        $tipoerror = (string) (($payload['tipo_errores'] ?? [])[$canonical] ?? '');
        $tipoerror = (!$iscorrect && $tipoerror !== '' && $tipoerror !== gemini_client::NO_ERROR_SENTINEL) ? $tipoerror : null;
        return [$iscorrect, $tipoerror];
    }

    /**
     * Actualiza (o crea) el dominio del estudiante en una evidencia: arranca en 0.5 y se mueve con una media movil
     * exponencial (la respuesta reciente pesa MASTERY_ALPHA).
     *
     * @param int $userid
     * @param string $competencytag
     * @param int $evidenciaid
     * @param bool $iscorrect
     * @param string|null $tipoerror
     * @return void
     */
    private static function update_skill_profile(int $userid, string $competencytag, int $evidenciaid, bool $iscorrect,
            ?string $tipoerror): void {
        global $DB;

        $profile = $DB->get_record('saberpro_skill_profile', ['userid' => $userid, 'evidenciaid' => $evidenciaid]);
        if (!$profile) {
            $profile = (object) [
                'userid' => $userid,
                'competencytag' => $competencytag,
                'evidenciaid' => $evidenciaid,
                'timesattempted' => 0,
                'timescorrect' => 0,
                'masterylevel' => 0.5,
                'lastdiagnostico' => null,
            ];
        }
        $profile->timesattempted = (int) $profile->timesattempted + 1;
        if ($iscorrect) {
            $profile->timescorrect = (int) $profile->timescorrect + 1;
        }
        $profile->masterylevel = round(((1 - self::MASTERY_ALPHA) * (float) $profile->masterylevel)
            + (self::MASTERY_ALPHA * ($iscorrect ? 1.0 : 0.0)), 2);
        if (!$iscorrect && $tipoerror !== null) {
            $profile->lastdiagnostico = $tipoerror;
        }
        $profile->timemodified = time();

        if (!empty($profile->id)) {
            $DB->update_record('saberpro_skill_profile', $profile);
        } else {
            $DB->insert_record('saberpro_skill_profile', $profile);
        }
    }
}
