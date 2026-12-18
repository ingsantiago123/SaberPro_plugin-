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
 * Constantes y consultas comunes de un simulacro (instancia): modos de intento y competencias configuradas.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class simulacro {

    /** @var string Primer examen completo de la ruta: mide el punto de partida. */
    const MODE_DIAGNOSTICO = 'diagnostico';
    /** @var string Examen completo adicional (si la actividad lo permite). */
    const MODE_REAL = 'real';
    /** @var string Simulacro final: solo preguntas nunca vistas. */
    const MODE_FINAL = 'final';
    /** @var string Corto representativo de una competencia. */
    const MODE_CORTO = 'corto';
    /** @var string Practica adaptativa de una competencia (ataca lo que mas falla). */
    const MODE_GIMNASIO = 'gimnasio';
    /** @var string Examen personalizado generado en vivo por IA. */
    const MODE_RETO = 'reto';

    /** @var string El intento sale del banco al instante. */
    const SOURCE_BANCO = 'banco';
    /** @var string El intento se genera en vivo con IA. */
    const SOURCE_IA = 'ia';

    /**
     * @return string[] Todos los modos.
     */
    public static function modes(): array {
        return [self::MODE_DIAGNOSTICO, self::MODE_REAL, self::MODE_FINAL, self::MODE_CORTO, self::MODE_GIMNASIO,
            self::MODE_RETO];
    }

    /**
     * Examen por modulos cronometrados: sin retroalimentacion hasta cerrar cada modulo.
     *
     * @param string $mode
     * @return bool
     */
    public static function is_exam(string $mode): bool {
        return in_array($mode, [self::MODE_DIAGNOSTICO, self::MODE_REAL, self::MODE_FINAL], true);
    }

    /**
     * Competencias de la instancia, en orden.
     *
     * @param int $saberproid
     * @param bool $onlyenabled
     * @return \stdClass[] competencytag => fila de saberpro_comp
     */
    public static function comps(int $saberproid, bool $onlyenabled = true): array {
        global $DB;

        $conditions = ['saberproid' => $saberproid];
        if ($onlyenabled) {
            $conditions['enabled'] = 1;
        }
        $out = [];
        foreach ($DB->get_records('saberpro_comp', $conditions, 'sortorder, id') as $comp) {
            $out[$comp->competencytag] = $comp;
        }
        return $out;
    }

    /**
     * @param string $tag
     * @return string Nombre legible de la competencia.
     */
    public static function label(string $tag): string {
        return rag_orchestrator::competency_label($tag);
    }

    /**
     * @param string $mode
     * @return string Nombre legible del modo.
     */
    public static function mode_label(string $mode): string {
        return get_string('mode_' . (in_array($mode, self::modes(), true) ? $mode : self::MODE_RETO), 'mod_saberpro');
    }

    /**
     * Clase de color estable para una competencia (sp-c1 a sp-c6), por su posicion en la instancia.
     *
     * @param int $index Desde 0.
     * @return string
     */
    public static function color(int $index): string {
        return 'sp-c' . (($index % 6) + 1);
    }

    /**
     * Porcentaje entero, o null si no hay base.
     *
     * @param int $correct
     * @param int $total
     * @return int|null
     */
    public static function pct(int $correct, int $total): ?int {
        return $total > 0 ? (int) round(100 * $correct / $total) : null;
    }
}
