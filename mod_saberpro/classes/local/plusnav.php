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

use local_saberpro_rag\local\plus;
use local_saberpro_rag\services\rag_orchestrator;
use mod_saberpro\output\hub;
use moodle_url;

/**
 * Menu lateral y barra superior del simulador con el diseno INCConnection Plus (local_saberpro_rag\local\plus).
 *
 * El estudiante ve su ruta (diagnostico, entrenamiento, reto IA, simulacro final) y sus competencias; el docente, el
 * tablero, los reportes y el banco. Tambien reune la identidad visual de cada paso y competencia (acento e icono
 * lucide) para que las pantallas la compartan.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class plusnav {

    /** @var array Acento e icono de cada paso de la ruta: los colores del logo INCCA (azul, verde, magenta) y el dorado del emblema. */
    const STEPS = [
        'diag' => ['accent' => '#4F7CFF', 'icon' => 'clipboard-check', 'tone' => 'blue'],
        'train' => ['accent' => '#5CC133', 'icon' => 'dumbbell', 'tone' => 'green'],
        'reto' => ['accent' => '#D04BB5', 'icon' => 'brain', 'tone' => 'magenta'],
        'final' => ['accent' => '#E2C06A', 'icon' => 'trophy', 'tone' => 'orange'],
    ];

    /** @var string[] Acentos de las competencias (en orden). */
    const ACCENTS = ['#65CBE3', '#FF00FF', '#F9A032', '#2B7FFF', '#34D399', '#A855F7'];

    /**
     * @param string $tag Etiqueta de la competencia.
     * @return string Icono lucide que la representa.
     */
    public static function comp_icon(string $tag): string {
        $map = [
            'lectura' => 'book-open',
            'razonamiento' => 'calculator',
            'cuantitativ' => 'calculator',
            'ciudadan' => 'landmark',
            'comunicacion' => 'pen-tool',
            'escrit' => 'pen-tool',
            'ingles' => 'languages',
            'english' => 'languages',
            'software' => 'code',
            'program' => 'code',
            'gestion' => 'briefcase',
            'salud' => 'heart-handshake',
            'ingenier' => 'cpu',
        ];
        foreach ($map as $needle => $icon) {
            if (strpos($tag, $needle) !== false) {
                return $icon;
            }
        }
        return 'target';
    }

    /**
     * @param int $index Posicion de la competencia.
     * @return string Acento hexadecimal.
     */
    public static function comp_accent(int $index): string {
        return self::ACCENTS[$index % count(self::ACCENTS)];
    }

    /**
     * @param string $level pro | tyt
     * @return string "Saber Pro" o "Saber TyT".
     */
    public static function level_name(string $level): string {
        return rag_orchestrator::nivel_label($level);
    }

    /**
     * Shell del estudiante.
     *
     * @param \stdClass $saberpro
     * @param \cm_info|\stdClass $cm
     * @param string $active home | diag | train | reto | final | comp:<tag>
     * @param array|null $hub Contexto de hub::student() si ya se calculo.
     * @param array $options Opciones extra de plus::shell (collapsed, title).
     * @return array
     */
    public static function student(\stdClass $saberpro, $cm, string $active, ?array $hub = null, array $options = []): array {
        global $USER;
        $hub = $hub ?? hub::student($saberpro, $cm, simulacro::comps((int) $saberpro->id), (int) $USER->id);
        $view = new moodle_url('/mod/saberpro/view.php', ['id' => $cm->id]);

        $main = [plus::item(get_string('plus_nav_home', 'mod_saberpro'), $view, 'house', $active === 'home')];

        // La ruta va como pasos (nodo con linea entre ellos): hecho, actual (el primero pendiente), abierto o bloqueado.
        $route = [];
        $current = self::current_step($hub['steps']);
        foreach ($hub['steps'] as $step) {
            $meta = self::STEPS[$step['key']] ?? self::STEPS['diag'];
            $href = $step['hasurl'] ? $step['url'] : $view->out(false) . '#spp-ruta';
            if ($step['key'] === 'train' || $step['key'] === 'reto') {
                $href = $view->out(false) . '#spp-competencias';
            }
            $state = $step['isdone'] ? 'done' : ($step['key'] === $current ? 'current' : ($step['islocked'] ? 'locked' : 'open'));
            $route[] = plus::item($step['title'], $href, $meta['icon'], $active === $step['key'], '', $step['islocked'],
                ['step' => true, 'state' => $state, 'accent' => $meta['accent']]);
        }
        if (!empty($hub['realavailable'])) {
            $route[] = plus::item(get_string('mode_real', 'mod_saberpro'), $hub['realurl'], 'timer', $active === 'real');
        }

        $comps = [];
        foreach (array_values($hub['cards']) as $i => $card) {
            $comps[] = plus::item($card['label'], $card['detailurl'], self::comp_icon($card['tag']),
                $active === 'comp:' . $card['tag'], $card['hasmastery'] ? $card['mastery'] . '%' : '', false,
                ['accent' => self::comp_accent($i), 'meter' => $card['hasmastery'] ? (int) $card['mastery'] : 0]);
        }

        $groups = [
            ['label' => get_string('plus_group_simulator', 'mod_saberpro'), 'items' => $main],
            ['label' => get_string('yourroute', 'mod_saberpro'), 'items' => $route, 'isroute' => true],
            ['label' => get_string('plus_group_competencies', 'mod_saberpro'), 'items' => $comps],
        ];

        $pill = $hub['hasoverall'] ? ['icon' => 'zap', 'text' => get_string('plus_pill_mastery', 'mod_saberpro', $hub['overall']),
            'title' => get_string('overallmastery', 'mod_saberpro')] : null;
        $cta = $hub['hasnext'] && $active !== 'home' ? ['label' => get_string('plus_cta_next', 'mod_saberpro'),
            'href' => $hub['next']['url']] : ['label' => get_string('plus_cta_course', 'mod_saberpro'),
            'href' => $view->out(false)];

        $extra = [
            'subtitle' => $hub['levelbadge'],
            'homeurl' => $view->out(false),
            'pill' => $pill,
            'cta' => $cta,
            'title' => $hub['name'],
            'brandtitle' => get_string('plus_brand_level', 'mod_saberpro', self::level_name((string) $saberpro->examlevel)),
        ];
        if ($hub['hasoverall']) {
            $extra += ['pct' => (int) $hub['overall'], 'pctlabel' => get_string('overallmastery', 'mod_saberpro')];
        }
        return plus::shell($groups, $options + $extra);
    }

    /**
     * @param array $steps Pasos de hub::student().
     * @return string Clave del paso en el que va el estudiante (el primero sin hacer que no este apagado ni
     *     bloqueado), o '' si ya los hizo todos.
     */
    public static function current_step(array $steps): string {
        foreach ($steps as $step) {
            if (!$step['isdone'] && !$step['islocked'] && $step['state'] !== 'off') {
                return $step['key'];
            }
        }
        return '';
    }

    /**
     * Shell del docente.
     *
     * @param \stdClass $saberpro
     * @param \cm_info|\stdClass $cm
     * @param string $active home | report | students | bank | global | comp:<tag>
     * @param array $options
     * @return array
     */
    public static function teacher(\stdClass $saberpro, $cm, string $active, array $options = []): array {
        $context = \context_module::instance($cm->id);
        $view = new moodle_url('/mod/saberpro/view.php', ['id' => $cm->id]);
        $report = static fn(array $p): moodle_url => new moodle_url('/mod/saberpro/report.php', ['id' => $cm->id] + $p);

        $main = [plus::item(get_string('plus_nav_dashboard', 'mod_saberpro'), $view, 'layout-dashboard', $active === 'home')];
        if (\local_saberpro_rag\local\governance::can('curso.reporte', $context)) {
            $main[] = plus::item(get_string('plus_nav_report', 'mod_saberpro'), $report([]), 'chart-column', $active === 'report');
            $main[] = plus::item(get_string('plus_nav_students', 'mod_saberpro'), $report(['tab' => 'estudiantes']), 'users',
                $active === 'students');
        }
        if (\local_saberpro_rag\local\governance::can('motor.banco', $context)) {
            $main[] = plus::item(get_string('plus_nav_bank', 'mod_saberpro'),
                new moodle_url('/local/saberpro_rag/manage_bank.php'), 'library', $active === 'bank');
        }
        if (\local_saberpro_rag\local\governance::can('sitio.reporte', $context)) {
            $main[] = plus::item(get_string('plus_nav_global', 'mod_saberpro'), new moodle_url('/mod/saberpro/global_report.php'),
                'globe', $active === 'global');
        }

        $comps = [];
        $i = 0;
        foreach (simulacro::comps((int) $saberpro->id) as $tag => $comp) {
            $comps[] = plus::item(simulacro::label($tag), $report(['tab' => 'competencias', 'comp' => $tag]),
                self::comp_icon($tag), $active === 'comp:' . $tag, '', false, ['accent' => self::comp_accent($i)]);
            $i++;
        }

        $footer = [];
        if (has_capability('moodle/course:manageactivities', $context)) {
            $footer[] = plus::item(get_string('plus_nav_settings', 'mod_saberpro'),
                new moodle_url('/course/modedit.php', ['update' => $cm->id]), 'settings');
        }
        if (\local_saberpro_rag\local\governance::can('motor.panel', $context)) {
            $footer[] = plus::item(get_string('plus_nav_engine', 'mod_saberpro'), new moodle_url('/local/saberpro_rag/index.php'),
                'cpu');
        }

        return plus::shell([
            ['label' => get_string('plus_group_teacher', 'mod_saberpro'), 'items' => $main],
            ['label' => get_string('plus_group_competencies', 'mod_saberpro'), 'items' => $comps],
        ], $options + [
            'subtitle' => get_string('plus_teacherrole', 'mod_saberpro'),
            'brandtitle' => get_string('plus_brand_level', 'mod_saberpro', self::level_name((string) $saberpro->examlevel)),
            'homeurl' => $view->out(false),
            'footer' => $footer,
            'cta' => ['label' => get_string('plus_nav_report', 'mod_saberpro'), 'href' => $report([])->out(false)],
            'title' => format_string($saberpro->name),
        ]);
    }

    /**
     * Shell de quien abre la pantalla (estudiante o docente).
     *
     * @param \stdClass $saberpro
     * @param \cm_info|\stdClass $cm
     * @param string $active
     * @param array $options
     * @return array
     */
    public static function for_user(\stdClass $saberpro, $cm, string $active, array $options = []): array {
        $context = \context_module::instance($cm->id);
        if (\local_saberpro_rag\local\governance::can('simulador.inicio', $context)) {
            return self::student($saberpro, $cm, $active, null, $options);
        }
        return self::teacher($saberpro, $cm, $active, $options);
    }
}
