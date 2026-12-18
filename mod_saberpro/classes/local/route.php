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

/**
 * Ruta del estudiante: que puede hacer ahora y por que no puede hacer lo demas. Las mismas reglas valen para el
 * tablero (que muestra) y para request_attempt (que permite): nunca se confia solo en la interfaz.
 *
 *  1. Diagnostico: obligatorio y primero. Abre todo lo demas.
 *  2. Entrenamiento: cortos y gimnasio, libres despues del diagnostico.
 *  3. Reto IA (por competencia): con practica minima (iaminpractica) y dominio por debajo del umbral (iaumbral);
 *     cupo de iaattempts. Si ya domina, no se gasta IA y se le sugiere el final.
 *  4. Final: practica minima en todas las competencias y, en cada una, reto usado o umbral superado. Un intento.
 * Actividades anteriores a la v3 (ruta = 0): solo reto IA por competencia, sin limites, como antes.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class route {

    /**
     * Estado completo de la ruta de un estudiante.
     *
     * @param \stdClass $saberpro
     * @param \stdClass[] $comps simulacro::comps()
     * @param int $userid
     * @return array
     */
    public static function state(\stdClass $saberpro, array $comps, int $userid): array {
        global $DB;

        $summary = summary::for_user((int) $saberpro->id, $userid);

        // Intentos del estudiante en esta actividad, por modo.
        $attempts = $DB->get_records_select('saberpro_attempt', 'saberproid = ? AND userid = ? AND status <> ?',
            [$saberpro->id, $userid, 'error'], 'timestarted ASC, id ASC', 'id, mode, competencytag, status, timestarted');
        $active = [];
        $count = [];
        foreach ($attempts as $a) {
            $key = $a->mode . '|' . ($a->competencytag ?? '');
            $count[$a->mode] = ($count[$a->mode] ?? 0) + ($a->status === 'completed' ? 1 : 0);
            if (in_array($a->status, ['pending', 'ready'], true)) {
                $active[$key] = (int) $a->id;
            }
        }
        $activeexam = null;
        foreach ([simulacro::MODE_DIAGNOSTICO, simulacro::MODE_REAL, simulacro::MODE_FINAL] as $mode) {
            if (isset($active[$mode . '|'])) {
                $activeexam = ['mode' => $mode, 'id' => $active[$mode . '|']];
            }
        }

        $isroute = (int) $saberpro->ruta === 1;
        $dev = self::devmode();
        $diagdone = ($count[simulacro::MODE_DIAGNOSTICO] ?? 0) > 0;
        // Con el modo desarrollo la ruta no bloquea: se actua como si el diagnostico ya estuviera hecho.
        $diagopen = $diagdone || $dev;
        $finaldone = ($count[simulacro::MODE_FINAL] ?? 0) > 0;
        $umbral = (int) $saberpro->iaumbral;

        $compstates = [];
        $finalblockers = [];
        foreach ($comps as $tag => $comp) {
            $s = $summary[$tag] ?? null;
            $practice = $s ? (int) $s->practiceanswered : 0;
            $mastery = $s && $s->mastery !== null ? (int) $s->mastery : null;
            $retosused = $s ? (int) $s->retosused : 0;

            // Reto IA.
            $reto = ['available' => false, 'reason' => '', 'used' => $retosused,
                'left' => max(0, (int) $saberpro->iaattempts - $retosused),
                'active' => $active[simulacro::MODE_RETO . '|' . $tag] ?? null];
            if (!$isroute) {
                $reto['available'] = true;
                $reto['left'] = null;
            } else if ($dev) {
                $reto['available'] = true;
            } else if ((int) $saberpro->iaattempts <= 0) {
                $reto['reason'] = get_string('reason_retodisabled', 'mod_saberpro');
            } else if (!$diagdone) {
                $reto['reason'] = get_string('reason_needdiag', 'mod_saberpro');
            } else if ($retosused >= (int) $saberpro->iaattempts) {
                $reto['reason'] = get_string('reason_noretos', 'mod_saberpro');
            } else if ($practice < (int) $saberpro->iaminpractica) {
                $reto['reason'] = get_string('reason_needpractice', 'mod_saberpro', (int) $saberpro->iaminpractica - $practice);
            } else if ($mastery !== null && $mastery >= $umbral) {
                $reto['reason'] = get_string('reason_masteryhigh', 'mod_saberpro', $umbral);
            } else {
                $reto['available'] = true;
            }

            // Bloqueos del final en esta competencia.
            if ($practice < (int) $saberpro->finalminpractica) {
                $finalblockers[] = get_string('reason_finalpractice', 'mod_saberpro', (object) [
                    'comp' => simulacro::label($tag), 'left' => (int) $saberpro->finalminpractica - $practice]);
            } else if ((int) $saberpro->iaattempts > 0 && $retosused === 0 && ($mastery === null || $mastery < $umbral)) {
                $finalblockers[] = get_string('reason_finalreto', 'mod_saberpro', simulacro::label($tag));
            }

            $compstates[$tag] = [
                'tag' => $tag,
                'label' => simulacro::label($tag),
                'summary' => $s,
                'practice' => $practice,
                'mastery' => $mastery,
                'practiceopen' => $isroute && $diagopen,
                'corto' => $active[simulacro::MODE_CORTO . '|' . $tag] ?? null,
                'gimnasio' => $active[simulacro::MODE_GIMNASIO . '|' . $tag] ?? null,
                'reto' => $reto,
            ];
        }

        $finalavailable = $isroute && ((int) $saberpro->finalenabled === 1 && $diagdone && !$finaldone
            && empty($finalblockers) || $dev);
        if (!$diagdone) {
            $finalblockers = [get_string('reason_needdiag', 'mod_saberpro')];
        }

        return [
            'isroute' => $isroute,
            'activeexam' => $activeexam,
            'diagnostic' => [
                'done' => $diagdone,
                'available' => $isroute && (!$diagdone || $dev),
                'active' => $active[simulacro::MODE_DIAGNOSTICO . '|'] ?? null,
            ],
            'real' => [
                'available' => $isroute && $diagopen && ($dev || ($count[simulacro::MODE_REAL] ?? 0) < (int) $saberpro->realextra),
                'left' => max(0, (int) $saberpro->realextra - ($count[simulacro::MODE_REAL] ?? 0)),
                'active' => $active[simulacro::MODE_REAL . '|'] ?? null,
            ],
            'final' => [
                'enabled' => $isroute && ((int) $saberpro->finalenabled === 1 || $dev),
                'done' => $finaldone && !$dev,
                'available' => $finalavailable,
                'active' => $active[simulacro::MODE_FINAL . '|'] ?? null,
                'reasons' => $finaldone ? [] : $finalblockers,
            ],
            'comps' => $compstates,
            'summary' => $summary,
        ];
    }

    /**
     * Modo desarrollo (ajuste de sitio mod_saberpro/devmode): la ruta no bloquea ningun modo, para poder probar.
     *
     * @return bool
     */
    public static function devmode(): bool {
        return (bool) get_config('mod_saberpro', 'devmode');
    }

    /**
     * Valida en el servidor que el estudiante pueda empezar un intento de ese modo. Un intento en curso del mismo
     * modo y competencia siempre se puede retomar (lo resuelve request_attempt antes de llamar aqui).
     *
     * @param \stdClass $saberpro
     * @param \stdClass[] $comps
     * @param int $userid
     * @param string $mode
     * @param string|null $tag
     * @return void
     * @throws \moodle_exception Con el motivo legible.
     */
    public static function require_allowed(\stdClass $saberpro, array $comps, int $userid, string $mode, ?string $tag): void {
        if (!in_array($mode, simulacro::modes(), true)) {
            throw new \moodle_exception('invalidmode', 'mod_saberpro');
        }
        if (!simulacro::is_exam($mode) && ($tag === null || !isset($comps[$tag]))) {
            throw new \moodle_exception('invalidcompetency', 'mod_saberpro');
        }
        $state = self::state($saberpro, $comps, $userid);

        // Solo un examen por modulos a la vez.
        if (simulacro::is_exam($mode) && $state['activeexam'] !== null) {
            throw new \moodle_exception('examinprogress', 'mod_saberpro');
        }

        $allowed = false;
        $reason = '';
        switch ($mode) {
            case simulacro::MODE_DIAGNOSTICO:
                $allowed = $state['diagnostic']['available'];
                $reason = get_string('reason_diagdone', 'mod_saberpro');
                break;
            case simulacro::MODE_REAL:
                $allowed = $state['real']['available'];
                $reason = get_string($state['diagnostic']['done'] ? 'reason_norealleft' : 'reason_needdiag', 'mod_saberpro');
                break;
            case simulacro::MODE_FINAL:
                $allowed = $state['final']['available'];
                $reason = $state['final']['done'] ? get_string('reason_finaldone', 'mod_saberpro')
                    : implode(' ', $state['final']['reasons']);
                break;
            case simulacro::MODE_CORTO:
            case simulacro::MODE_GIMNASIO:
                $allowed = $state['comps'][$tag]['practiceopen'];
                $reason = get_string('reason_needdiag', 'mod_saberpro');
                break;
            case simulacro::MODE_RETO:
                $allowed = $state['comps'][$tag]['reto']['available'];
                $reason = $state['comps'][$tag]['reto']['reason'];
                break;
        }
        if (!$allowed) {
            throw new \moodle_exception('modenotavailable', 'mod_saberpro', '', $reason);
        }
    }
}
