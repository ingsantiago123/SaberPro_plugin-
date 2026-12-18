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

namespace mod_saberpro\output;

defined('MOODLE_INTERNAL') || die();

use local_saberpro_rag\services\rag_orchestrator;
use mod_saberpro\local\route;
use mod_saberpro\local\simulacro;
use moodle_url;

/**
 * Tablero del simulacro: lo que se ve en la pagina del curso (portada) y en view.php. Uno para el estudiante (su
 * ruta, sus competencias, su siguiente paso) y otro para el docente (resumen del curso por competencia). Solo lee
 * tablas resumen (saberpro_user_comp y el perfil del estudiante): se pinta en cada visita al curso y debe ser barato.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hub {

    /**
     * HTML del tablero que corresponde al usuario actual (vacio si no puede ver nada).
     *
     * @param \stdClass $saberpro
     * @param \cm_info|\stdClass $cm
     * @param bool $oncoursepage Si se pinta en la pagina del curso (agrega el aviso de portada para el docente).
     * @return string
     */
    public static function render(\stdClass $saberpro, $cm, bool $oncoursepage = false): string {
        global $OUTPUT, $USER;

        $context = \context_module::instance($cm->id);
        $comps = simulacro::comps((int) $saberpro->id);

        // Diseno INCConnection Plus: plantillas propias; en la pagina del curso van en una "isla" con su fondo.
        if (\local_saberpro_rag\local\plus::enabled()) {
            $html = '';
            if (\local_saberpro_rag\local\governance::can('simulador.inicio', $context)) {
                $html = $OUTPUT->render_from_template('mod_saberpro/plus_hub_student',
                    self::plus_student(self::student($saberpro, $cm, $comps, (int) $USER->id), $saberpro));
            } else if (\local_saberpro_rag\local\governance::can('curso.tablero', $context)) {
                $html = $OUTPUT->render_from_template('mod_saberpro/plus_hub_teacher',
                    self::plus_teacher(self::teacher($saberpro, $cm, $comps, $oncoursepage), $saberpro));
            }
            if ($html !== '' && $oncoursepage) {
                \local_saberpro_rag\local\plus::mark_active();
                $html = $OUTPUT->render_from_template('mod_saberpro/plus_island', ['content' => $html,
                    'viewurl' => (new moodle_url('/mod/saberpro/view.php', ['id' => $cm->id]))->out(false)]);
            }
            return $html;
        }

        // Sin "doanything": un administrador del sitio no es estudiante y ve el tablero del docente.
        // preview::apply cambia la clase raiz en modo preview (interfaz minima); apagado devuelve el HTML tal cual.
        if (\local_saberpro_rag\local\governance::can('simulador.inicio', $context)) {
            return \local_saberpro_rag\local\preview::apply($OUTPUT->render_from_template('mod_saberpro/hub_student',
                self::student($saberpro, $cm, $comps, (int) $USER->id)));
        }
        if (\local_saberpro_rag\local\governance::can('curso.tablero', $context)) {
            return \local_saberpro_rag\local\preview::apply($OUTPUT->render_from_template('mod_saberpro/hub_teacher',
                self::teacher($saberpro, $cm, $comps, $oncoursepage)));
        }
        return '';
    }

    /**
     * Contexto del tablero del estudiante.
     *
     * @param \stdClass $saberpro
     * @param \cm_info|\stdClass $cm
     * @param \stdClass[] $comps
     * @param int $userid
     * @return array
     */
    public static function student(\stdClass $saberpro, $cm, array $comps, int $userid): array {
        global $DB, $USER;

        $state = route::state($saberpro, $comps, $userid);
        $url = static fn(array $params): string => (new moodle_url('/mod/saberpro/attempt.php', ['id' => $cm->id] + $params))->out(false);
        $resume = static fn(int $attemptid): string => $url(['attemptid' => $attemptid]);

        // Evidencia mas debil por competencia (perfil del estudiante).
        $weakest = [];
        $profiles = $DB->get_records_select('saberpro_skill_profile', 'userid = ?', [$userid], 'masterylevel ASC',
            'id, competencytag, evidenciaid, masterylevel');
        foreach ($profiles as $p) {
            if (!isset($weakest[$p->competencytag]) && (float) $p->masterylevel < 0.6) {
                $weakest[$p->competencytag] = (int) $p->evidenciaid;
            }
        }
        $labels = rag_orchestrator::get_evidencias_labels(array_values($weakest));

        // Tarjetas de competencia.
        $cards = [];
        $masteries = [];
        $index = 0;
        foreach ($state['comps'] as $tag => $c) {
            $s = $c['summary'];
            $mastery = $c['mastery'];
            if ($mastery !== null) {
                $masteries[] = $mastery;
            }
            $reto = $c['reto'];
            $cards[] = [
                'tag' => $tag,
                'label' => $c['label'],
                'color' => simulacro::color($index++),
                'hasmastery' => $mastery !== null,
                'mastery' => (int) $mastery,
                'masteryband' => self::band($mastery),
                'diagpct' => $s && $s->diagpct !== null ? (int) $s->diagpct : null,
                'hasdiag' => $s && $s->diagpct !== null,
                'finalpct' => $s && $s->finalpct !== null ? (int) $s->finalpct : null,
                'hasfinal' => $s && $s->finalpct !== null,
                'practice' => $c['practice'],
                'weakest' => isset($weakest[$tag]) ? ($labels[$weakest[$tag]]['evidencia'] ?? '') : '',
                'practiceopen' => $c['practiceopen'],
                'cortourl' => $c['corto'] ? $resume($c['corto']) : $url(['mode' => simulacro::MODE_CORTO, 'comp' => $tag]),
                'cortoactive' => (bool) $c['corto'],
                'gymurl' => $c['gimnasio'] ? $resume($c['gimnasio']) : $url(['mode' => simulacro::MODE_GIMNASIO, 'comp' => $tag]),
                'gymactive' => (bool) $c['gimnasio'],
                'retoavailable' => $reto['available'] || $reto['active'],
                'retourl' => $reto['active'] ? $resume($reto['active']) : $url(['mode' => simulacro::MODE_RETO, 'comp' => $tag]),
                'retoactive' => (bool) $reto['active'],
                'retoreason' => $reto['reason'],
                'retoleft' => $reto['left'],
                'hasretoleft' => $reto['left'] !== null,
                'detailurl' => (new moodle_url('/mod/saberpro/competency.php', ['id' => $cm->id, 'comp' => $tag]))->out(false),
            ];
        }
        $overall = empty($masteries) ? null : (int) round(array_sum($masteries) / count($masteries));

        // Pasos de la ruta.
        $steps = [];
        $next = null;
        if ($state['isroute']) {
            $diag = $state['diagnostic'];
            $steps[] = self::step(1, 'diag', $diag['done'] ? 'done' : ($diag['active'] ? 'active' : 'open'),
                get_string('step_diag_text', 'mod_saberpro', count($comps)), $diag['active'] ? $resume($diag['active'])
                    : ($diag['done'] ? '' : $url(['mode' => simulacro::MODE_DIAGNOSTICO])));

            $practicetotal = array_sum(array_column($state['comps'], 'practice'));
            $steps[] = self::step(2, 'train', $diag['done'] ? ($practicetotal > 0 ? 'progress' : 'open') : 'locked',
                $diag['done'] ? get_string('step_train_text', 'mod_saberpro', $practicetotal)
                    : get_string('reason_needdiag', 'mod_saberpro'), '');

            $retoopen = array_filter($state['comps'], static fn(array $c): bool => $c['reto']['available']);
            $retoused = array_sum(array_map(static fn(array $c): int => $c['reto']['used'], $state['comps']));
            $retotext = !empty($retoopen) ? get_string('step_reto_open', 'mod_saberpro', implode(', ',
                array_column($retoopen, 'label'))) : ($diag['done'] ? get_string('step_reto_wait', 'mod_saberpro',
                (object) ['umbral' => (int) $saberpro->iaumbral, 'practice' => (int) $saberpro->iaminpractica])
                : get_string('reason_needdiag', 'mod_saberpro'));
            $steps[] = self::step(3, 'reto', (int) $saberpro->iaattempts <= 0 ? 'off'
                : (!empty($retoopen) ? 'open' : ($retoused > 0 ? 'progress' : 'locked')), $retotext, '');

            $final = $state['final'];
            if ($final['enabled']) {
                $steps[] = self::step(4, 'final', $final['done'] ? 'done' : ($final['active'] ? 'active'
                    : ($final['available'] ? 'open' : 'locked')), $final['done'] ? get_string('step_final_done', 'mod_saberpro')
                    : ($final['available'] || $final['active'] ? get_string('step_final_text', 'mod_saberpro')
                    : implode(' ', array_slice($final['reasons'], 0, 2))),
                    $final['active'] ? $resume($final['active']) : ($final['available'] ? $url(['mode' => simulacro::MODE_FINAL]) : ''));
            }

            // Siguiente paso recomendado: lo que esta en curso, luego la ruta en orden, luego la competencia mas debil.
            if ($state['activeexam']) {
                $next = ['label' => get_string('next_continue', 'mod_saberpro',
                    simulacro::mode_label($state['activeexam']['mode'])), 'url' => $resume($state['activeexam']['id'])];
            } else if (!$diag['done']) {
                $next = ['label' => get_string('next_diag', 'mod_saberpro'), 'url' => $url(['mode' => simulacro::MODE_DIAGNOSTICO])];
            } else if ($final['available']) {
                $next = ['label' => get_string('next_final', 'mod_saberpro'), 'url' => $url(['mode' => simulacro::MODE_FINAL])];
            } else {
                $weak = null;
                foreach ($state['comps'] as $tag => $c) {
                    if ($weak === null || (int) $c['mastery'] < (int) $state['comps'][$weak]['mastery']) {
                        $weak = $tag;
                    }
                }
                if ($weak !== null) {
                    $c = $state['comps'][$weak];
                    if ($c['reto']['available']) {
                        $next = ['label' => get_string('next_reto', 'mod_saberpro', $c['label']),
                            'url' => $url(['mode' => simulacro::MODE_RETO, 'comp' => $weak])];
                    } else {
                        $next = ['label' => get_string('next_gym', 'mod_saberpro', $c['label']),
                            'url' => $c['gimnasio'] ? $resume($c['gimnasio']) : $url(['mode' => simulacro::MODE_GIMNASIO, 'comp' => $weak])];
                    }
                }
            }
        }

        // Examenes completos adicionales.
        $real = $state['real'];

        // Historial reciente.
        $history = [];
        $attempts = $DB->get_records_select('saberpro_attempt', 'saberproid = ? AND userid = ? AND status IN (?, ?)',
            [$saberpro->id, $userid, 'completed', 'ready'], 'timestarted DESC', 'id, mode, competencytag, status, timestarted',
            0, 6);
        if (!empty($attempts)) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($attempts));
            $scores = $DB->get_records_sql("SELECT attemptid, COUNT(1) AS total, SUM(CASE WHEN iscorrect = 1 THEN 1 ELSE 0 END) AS correct
                                              FROM {saberpro_attempt_item}
                                             WHERE attemptid $insql AND skipped = 0
                                          GROUP BY attemptid", $params);
            foreach ($attempts as $a) {
                $score = $scores[$a->id] ?? null;
                $done = $a->status === 'completed';
                $history[] = [
                    'mode' => simulacro::mode_label((string) $a->mode),
                    'comp' => $a->competencytag ? simulacro::label((string) $a->competencytag) : get_string('allcompetencies', 'mod_saberpro'),
                    'date' => userdate((int) $a->timestarted, get_string('strftimedatetimeshort', 'langconfig')),
                    'done' => $done,
                    'pct' => $done && $score ? simulacro::pct((int) $score->correct, (int) $score->total) : null,
                    'url' => $resume((int) $a->id),
                ];
            }
        }

        $devlinks = [];
        if (route::devmode() && $state['isroute']) {
            foreach ([simulacro::MODE_DIAGNOSTICO, simulacro::MODE_REAL, simulacro::MODE_FINAL] as $m) {
                $devlinks[] = ['label' => simulacro::mode_label($m), 'url' => $url(['mode' => $m])];
            }
            foreach ($comps as $ctag => $c) {
                foreach ([simulacro::MODE_CORTO, simulacro::MODE_GIMNASIO, simulacro::MODE_RETO] as $m) {
                    $devlinks[] = ['label' => simulacro::mode_label($m) . ' - ' . simulacro::label($ctag),
                        'url' => $url(['mode' => $m, 'comp' => $ctag])];
                }
            }
        }

        return [
            'devlinks' => $devlinks,
            'hasdevlinks' => !empty($devlinks),
            'name' => format_string($saberpro->name),
            'firstname' => $USER->firstname,
            'levelbadge' => get_string('examlevelbadge', 'mod_saberpro', (object) [
                'level' => rag_orchestrator::nivel_label((string) $saberpro->examlevel),
                'preset' => rag_orchestrator::exigencia_label((string) $saberpro->dificultad),
            ]),
            'isroute' => $state['isroute'],
            'hasoverall' => $overall !== null,
            'overall' => (int) $overall,
            'overallband' => self::band($overall),
            'compcount' => count($comps),
            'practicetotal' => array_sum(array_column($state['comps'], 'practice')),
            'hasnext' => $next !== null,
            'next' => $next,
            'steps' => $steps,
            'hassteps' => !empty($steps),
            'cards' => $cards,
            'hascards' => !empty($cards),
            'realavailable' => $real['available'] || $real['active'],
            'realurl' => $real['active'] ? $resume($real['active']) : $url(['mode' => simulacro::MODE_REAL]),
            'realleft' => $real['left'],
            'history' => $history,
            'hashistory' => !empty($history),
        ];
    }

    /**
     * Contexto del tablero del docente (cache de 5 minutos por actividad).
     *
     * @param \stdClass $saberpro
     * @param \cm_info|\stdClass $cm
     * @param \stdClass[] $comps
     * @param bool $oncoursepage
     * @return array
     */
    public static function teacher(\stdClass $saberpro, $cm, array $comps, bool $oncoursepage = false): array {
        global $DB;

        $cache = \cache::make('mod_saberpro', 'teacherhub');
        $data = $cache->get((string) $saberpro->id);
        if ($data === false) {
            $rows = $DB->get_records_sql("SELECT competencytag, COUNT(1) AS students,
                                                 AVG(diagpct) AS diag, SUM(CASE WHEN diagpct IS NOT NULL THEN 1 ELSE 0 END) AS diagn,
                                                 AVG(finalpct) AS final, SUM(CASE WHEN finalpct IS NOT NULL THEN 1 ELSE 0 END) AS finaln,
                                                 AVG(mastery) AS mastery,
                                                 SUM(CASE WHEN mastery IS NOT NULL AND mastery < 50 THEN 1 ELSE 0 END) AS risk
                                            FROM {saberpro_user_comp}
                                           WHERE saberproid = ?
                                        GROUP BY competencytag", [$saberpro->id]);
            $totals = $DB->get_record_sql("SELECT COUNT(DISTINCT userid) AS students,
                                                  COUNT(DISTINCT CASE WHEN diagpct IS NOT NULL THEN userid END) AS diag,
                                                  COUNT(DISTINCT CASE WHEN finalpct IS NOT NULL THEN userid END) AS final,
                                                  COUNT(DISTINCT CASE WHEN mastery IS NOT NULL AND mastery < 50 THEN userid END) AS risk
                                             FROM {saberpro_user_comp} WHERE saberproid = ?", [$saberpro->id]);
            $data = ['rows' => array_map(static fn($r): array => (array) $r, $rows), 'totals' => (array) $totals];
            $cache->set((string) $saberpro->id, $data);
        }

        $reporturl = static fn(array $params): string => (new moodle_url('/mod/saberpro/report.php', ['id' => $cm->id] + $params))->out(false);
        $capacity = rag_orchestrator::bank_capacity();
        $nivel = (string) $saberpro->examlevel;

        $cards = [];
        $index = 0;
        foreach ($comps as $tag => $comp) {
            $r = $data['rows'][$tag] ?? null;
            $banked = (int) ($capacity[$tag][$nivel]['general'] ?? 0) + (int) ($capacity[$tag][$nivel]['final'] ?? 0);
            $needed = 2 * (int) $comp->questionsfull;
            $cards[] = [
                'label' => simulacro::label($tag),
                'color' => simulacro::color($index++),
                'students' => (int) ($r['students'] ?? 0),
                'hasdiag' => !empty($r['diagn']),
                'diag' => $r && $r['diagn'] ? (int) round((float) $r['diag']) : 0,
                'hasfinal' => !empty($r['finaln']),
                'final' => $r && $r['finaln'] ? (int) round((float) $r['final']) : 0,
                'hasmastery' => $r && $r['mastery'] !== null,
                'mastery' => $r && $r['mastery'] !== null ? (int) round((float) $r['mastery']) : 0,
                'masteryband' => self::band($r && $r['mastery'] !== null ? (int) round((float) $r['mastery']) : null),
                'risk' => (int) ($r['risk'] ?? 0),
                'banked' => $banked,
                'banklow' => (int) $saberpro->ruta === 1 && $banked < $needed,
                'needed' => $needed,
                'url' => $reporturl(['tab' => 'competencias', 'comp' => $tag]),
            ];
        }

        $context = \context_module::instance($cm->id);
        $t = $data['totals'];
        $students = (int) ($t['students'] ?? 0);
        return [
            'name' => format_string($saberpro->name),
            'levelbadge' => get_string('examlevelbadge', 'mod_saberpro', (object) [
                'level' => rag_orchestrator::nivel_label((string) $saberpro->examlevel),
                'preset' => rag_orchestrator::exigencia_label((string) $saberpro->dificultad),
            ]),
            'students' => $students,
            'diagdone' => (int) ($t['diag'] ?? 0),
            'finaldone' => (int) ($t['final'] ?? 0),
            'risk' => (int) ($t['risk'] ?? 0),
            'cards' => $cards,
            'hascards' => !empty($cards),
            'reporturl' => $reporturl([]),
            'studentsurl' => $reporturl(['tab' => 'estudiantes']),
            'editurl' => has_capability('moodle/course:manageactivities', $context)
                ? (new moodle_url('/course/modedit.php', ['update' => $cm->id]))->out(false) : '',
            'showportadahint' => $oncoursepage && (int) $cm->sectionnum !== 0
                && has_capability('moodle/course:manageactivities', $context),
            'portadaurl' => (new moodle_url('/mod/saberpro/view.php', ['id' => $cm->id, 'action' => 'portada',
                'sesskey' => sesskey()]))->out(false),
        ];
    }

    /**
     * @param int $num
     * @param string $key diag | train | reto | final
     * @param string $state done | active | open | progress | locked | off
     * @param string $text
     * @param string $url Accion del paso (vacio = sin boton).
     * @return array
     */
    private static function step(int $num, string $key, string $state, string $text, string $url): array {
        return [
            'num' => $num,
            'key' => $key,
            'title' => get_string('step_' . $key, 'mod_saberpro'),
            'text' => $text,
            'state' => $state,
            'statelabel' => get_string('stepstate_' . $state, 'mod_saberpro'),
            'isdone' => $state === 'done',
            'islocked' => $state === 'locked' || $state === 'off',
            'url' => $url,
            'hasurl' => $url !== '',
            'actionlabel' => get_string($state === 'active' ? 'stepaction_continue' : 'stepaction_start', 'mod_saberpro'),
        ];
    }

    /**
     * Campos extra del inicio del estudiante con el diseno INCConnection Plus (acentos, iconos, barra de estadisticas,
     * tarjetas de progreso y continuar, promedios para la banda "tu camino").
     *
     * @param array $ctx Contexto de self::student().
     * @param \stdClass $saberpro
     * @return array
     */
    public static function plus_student(array $ctx, \stdClass $saberpro): array {
        $level = (string) $saberpro->examlevel;
        $ctx['levelname'] = \mod_saberpro\local\plusnav::level_name($level);
        $ctx['levelshort'] = $level === 'tyt' ? 'TyT' : 'Pro';

        $done = 0;
        $status = '';
        foreach ($ctx['steps'] as $i => $step) {
            $meta = \mod_saberpro\local\plusnav::STEPS[$step['key']] ?? \mod_saberpro\local\plusnav::STEPS['diag'];
            $ctx['steps'][$i] += $meta;
            if ($step['isdone']) {
                $done++;
            } else if ($status === '' && $step['state'] !== 'off') {
                $status = $step['title'];
            }
        }
        $total = count($ctx['steps']);
        $ctx['routepct'] = $total ? (int) round(100 * $done / $total) : 0;

        // Estaciones de la escena del inicio (plus_scene): el estado real de cada paso de la ruta.
        $current = \mod_saberpro\local\plusnav::current_step($ctx['steps']);
        $slots = ['diag' => 's1', 'train' => 's2', 'reto' => 's3', 'final' => 's4'];
        $ctx['scene'] = [];
        foreach ($ctx['steps'] as $step) {
            if (isset($slots[$step['key']])) {
                $ctx['scene'][$slots[$step['key']]] = [
                    'isdone' => (bool) $step['isdone'],
                    'iscurrent' => $step['key'] === $current,
                    'islocked' => (bool) $step['islocked'],
                ];
            }
        }
        $ctx['routestatus'] = $status !== '' ? $status : get_string('plus_alldone', 'mod_saberpro');

        $diag = [];
        $final = [];
        $weak = null;
        foreach ($ctx['cards'] as $i => $card) {
            $ctx['cards'][$i]['accent'] = \mod_saberpro\local\plusnav::comp_accent($i);
            $ctx['cards'][$i]['icon'] = \mod_saberpro\local\plusnav::comp_icon($card['tag']);
            $ctx['cards'][$i]['masterybandlabel'] = get_string('plus_band_' . $card['masteryband'], 'mod_saberpro');
            if ($card['hasdiag']) {
                $diag[] = (int) $card['diagpct'];
            }
            if ($card['hasfinal']) {
                $final[] = (int) $card['finalpct'];
            }
            if ($card['hasmastery'] && ($weak === null || $card['mastery'] < $weak['mastery'])) {
                $weak = $card;
            }
        }
        $ctx['hasdiagavg'] = !empty($diag);
        $ctx['diagavg'] = $diag ? (int) round(array_sum($diag) / count($diag)) : 0;
        $ctx['hasfinalavg'] = !empty($final);
        $ctx['finalavg'] = $final ? (int) round(array_sum($final) / count($final)) : 0;

        if ($ctx['hasoverall']) {
            $ctx['progresstitle'] = get_string('plus_progress_title', 'mod_saberpro', $ctx['overall']);
            $ctx['progressline'] = $weak ? get_string('plus_progress_weak', 'mod_saberpro', $weak['label'])
                : get_string('plus_progress_keep', 'mod_saberpro');
        } else {
            $ctx['progresstitle'] = get_string('plus_progress_none', 'mod_saberpro');
            $ctx['progressline'] = get_string('plus_progress_none_line', 'mod_saberpro');
        }

        $ctx['continueurl'] = $ctx['hasnext'] ? $ctx['next']['url'] : '#spp-competencias';
        $ctx['continuetitle'] = $ctx['hasnext'] ? $ctx['next']['label'] : get_string('plus_keeppracticing', 'mod_saberpro');
        $ctx['continuesub'] = get_string('plus_continue_sub', 'mod_saberpro', $ctx['levelname']);
        $ctx['continueicon'] = 'book-open-check';
        $ctx['continuebutton'] = $ctx['hasnext'] ? get_string('continue', 'mod_saberpro')
            : get_string('plus_viewcompetencies', 'mod_saberpro');

        foreach ($ctx['history'] as $i => $h) {
            $pct = $h['pct'];
            $ctx['history'][$i]['scoreclass'] = $pct === null ? '' : ($pct >= 75 ? '' : ($pct >= 50
                ? 'inc-result__score--mid' : 'inc-result__score--low'));
        }
        return $ctx;
    }

    /**
     * Campos extra del tablero del docente con el diseno INCConnection Plus.
     *
     * @param array $ctx Contexto de self::teacher().
     * @param \stdClass $saberpro
     * @return array
     */
    public static function plus_teacher(array $ctx, \stdClass $saberpro): array {
        $ctx['levelname'] = \mod_saberpro\local\plusnav::level_name((string) $saberpro->examlevel);
        $tags = array_keys(simulacro::comps((int) $saberpro->id));
        foreach ($ctx['cards'] as $i => $card) {
            $ctx['cards'][$i]['accent'] = \mod_saberpro\local\plusnav::comp_accent($i);
            $ctx['cards'][$i]['icon'] = \mod_saberpro\local\plusnav::comp_icon((string) ($tags[$i] ?? ''));
            $ctx['cards'][$i]['masterybandlabel'] = get_string('plus_band_' . $card['masteryband'], 'mod_saberpro');
        }
        $ctx['diagpct'] = $ctx['students'] ? (int) round(100 * $ctx['diagdone'] / $ctx['students']) : 0;
        $ctx['finalpct'] = $ctx['students'] ? (int) round(100 * $ctx['finaldone'] / $ctx['students']) : 0;
        return $ctx;
    }

    /**
     * @param int|null $pct
     * @return string support | progress | mastery | none
     */
    public static function band(?int $pct): string {
        if ($pct === null) {
            return 'none';
        }
        // Mismos cortes que mod_saberpro_report_band(): menos de 50 apoyo, menos de 75 en progreso.
        return $pct < 50 ? 'support' : ($pct < 75 ? 'progress' : 'mastery');
    }
}
