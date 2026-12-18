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
 * Agregados del panel docente: acierto por evidencia, afirmacion, banda de dificultad, tipo de distractor elegido y
 * pregunta del banco, para todo el simulacro, solo el diagnostico o solo el final.
 *
 * Con miles de estudiantes no se recorren los items en cada visita: la tarea refresh_aggregates guarda el resultado
 * en saberpro_agg (solo de las actividades con movimiento desde el ultimo calculo) y el panel lee esa tabla. Para un
 * grupo (pocos estudiantes) se calcula en vivo con la misma funcion.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class aggregates {

    /** @var string[] Alcances guardados. */
    const SCOPES = ['todos', 'diagnostico', 'final'];

    /**
     * Calcula los agregados de una actividad.
     *
     * @param int $saberproid
     * @param int[]|null $userids Solo estos estudiantes (grupo); null = todos.
     * @return array scope => tag => dim => key => ['answered', 'correct', 'students']
     */
    public static function compute(int $saberproid, ?array $userids = null): array {
        global $DB;

        $out = [];
        if ($userids !== null && empty($userids)) {
            return $out;
        }

        $where = 'a.saberproid = :saberproid AND a.status <> :error AND i.skipped = 0 AND i.iscorrect IS NOT NULL';
        $params = ['saberproid' => $saberproid, 'error' => 'error'];
        if ($userids !== null) {
            [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
            $where .= " AND a.userid $insql";
            $params += $inparams;
        }

        $dims = [
            'evidencia' => 'i.evidenciaid',
            'banda' => 'COALESCE(i.dificultad, 2)',
            'distractor' => 'i.tipoerrorseleccionado',
            'item' => 'i.bankitemid',
        ];
        $evidencias = [];
        foreach ($dims as $dim => $expr) {
            $sql = "SELECT i.competencytag, $expr AS k,
                           COUNT(1) AS ans_todos, SUM(i.iscorrect) AS cor_todos, COUNT(DISTINCT a.userid) AS st_todos,
                           SUM(CASE WHEN a.mode = 'diagnostico' THEN 1 ELSE 0 END) AS ans_diagnostico,
                           SUM(CASE WHEN a.mode = 'diagnostico' THEN i.iscorrect ELSE 0 END) AS cor_diagnostico,
                           COUNT(DISTINCT CASE WHEN a.mode = 'diagnostico' THEN a.userid END) AS st_diagnostico,
                           SUM(CASE WHEN a.mode = 'final' THEN 1 ELSE 0 END) AS ans_final,
                           SUM(CASE WHEN a.mode = 'final' THEN i.iscorrect ELSE 0 END) AS cor_final,
                           COUNT(DISTINCT CASE WHEN a.mode = 'final' THEN a.userid END) AS st_final
                      FROM {saberpro_attempt_item} i
                      JOIN {saberpro_attempt} a ON a.id = i.attemptid
                     WHERE $where AND $expr IS NOT NULL
                  GROUP BY i.competencytag, $expr";
            $rs = $DB->get_recordset_sql($sql, $params);
            foreach ($rs as $r) {
                $tag = (string) $r->competencytag;
                $key = (string) $r->k;
                if ($tag === '' || $key === '' || ($dim !== 'banda' && $key === '0')) {
                    continue;
                }
                if ($dim === 'evidencia') {
                    $evidencias[(int) $key] = true;
                }
                foreach (self::SCOPES as $scope) {
                    $answered = (int) $r->{'ans_' . $scope};
                    if ($answered === 0) {
                        continue;
                    }
                    $out[$scope][$tag][$dim][$key] = [
                        'answered' => $answered,
                        'correct' => (int) $r->{'cor_' . $scope},
                        'students' => (int) $r->{'st_' . $scope},
                    ];
                }
            }
            $rs->close();
        }

        // Afirmacion: se suma desde las evidencias (el motor sabe a que afirmacion pertenece cada una). Los
        // estudiantes no se pueden sumar sin contar doble: se toma el mayor de sus evidencias.
        $labels = rag_orchestrator::get_evidencias_labels(array_keys($evidencias));
        foreach ($out as $scope => $tags) {
            foreach ($tags as $tag => $data) {
                foreach ($data['evidencia'] ?? [] as $eid => $row) {
                    $afid = (string) ($labels[(int) $eid]['afirmacionid'] ?? 0);
                    if ($afid === '0') {
                        continue;
                    }
                    $prev = $out[$scope][$tag]['afirmacion'][$afid] ?? ['answered' => 0, 'correct' => 0, 'students' => 0];
                    $out[$scope][$tag]['afirmacion'][$afid] = [
                        'answered' => $prev['answered'] + $row['answered'],
                        'correct' => $prev['correct'] + $row['correct'],
                        'students' => max($prev['students'], $row['students']),
                    ];
                }
            }
        }
        return $out;
    }

    /**
     * Recalcula y guarda los agregados de una actividad.
     *
     * @param int $saberproid
     * @return void
     */
    public static function refresh(int $saberproid): void {
        global $DB;

        $data = self::compute($saberproid);
        $now = time();
        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records('saberpro_agg', ['saberproid' => $saberproid]);
        $rows = [];
        foreach ($data as $scope => $tags) {
            foreach ($tags as $tag => $dims) {
                foreach ($dims as $dim => $keys) {
                    foreach ($keys as $key => $row) {
                        $rows[] = (object) [
                            'saberproid' => $saberproid,
                            'scope' => $scope,
                            'competencytag' => $tag,
                            'dim' => $dim,
                            'dkey' => \core_text::substr((string) $key, 0, 60),
                            'answered' => $row['answered'],
                            'correct' => $row['correct'],
                            'students' => $row['students'],
                            'timecomputed' => $now,
                        ];
                    }
                }
            }
        }
        if (!empty($rows)) {
            $DB->insert_records('saberpro_agg', $rows);
        } else {
            // Una fila vacia marca la hora del calculo aunque todavia no haya datos.
            $DB->insert_record('saberpro_agg', (object) ['saberproid' => $saberproid, 'scope' => 'todos',
                'competencytag' => '', 'dim' => 'marca', 'dkey' => '', 'answered' => 0, 'correct' => 0, 'students' => 0,
                'timecomputed' => $now]);
        }
        $transaction->allow_commit();
        \cache::make('mod_saberpro', 'teacherhub')->delete((string) $saberproid);
    }

    /**
     * Lee los agregados guardados de una actividad.
     *
     * @param int $saberproid
     * @param string $scope
     * @return array tag => dim => key => ['answered', 'correct', 'students']
     */
    public static function read(int $saberproid, string $scope): array {
        global $DB;

        $out = [];
        $rs = $DB->get_recordset('saberpro_agg', ['saberproid' => $saberproid, 'scope' => $scope]);
        foreach ($rs as $r) {
            if ($r->dim === 'marca') {
                continue;
            }
            $out[$r->competencytag][$r->dim][$r->dkey] = [
                'answered' => (int) $r->answered,
                'correct' => (int) $r->correct,
                'students' => (int) $r->students,
            ];
        }
        $rs->close();
        return $out;
    }

    /**
     * @param int $saberproid
     * @return int Hora del ultimo calculo (0 = nunca).
     */
    public static function last_computed(int $saberproid): int {
        global $DB;
        return (int) $DB->get_field_sql('SELECT MAX(timecomputed) FROM {saberpro_agg} WHERE saberproid = ?', [$saberproid]);
    }

    /**
     * Actividades con intentos movidos despues de su ultimo calculo (o nunca calculadas).
     *
     * @return int[]
     */
    public static function stale_instances(): array {
        global $DB;

        $sql = "SELECT s.id
                  FROM {saberpro} s
                 WHERE EXISTS (SELECT 1 FROM {saberpro_attempt} a
                                WHERE a.saberproid = s.id
                                  AND COALESCE(a.timefinished, a.timestarted) >
                                      COALESCE((SELECT MAX(g.timecomputed) FROM {saberpro_agg} g WHERE g.saberproid = s.id), 0))
                    OR EXISTS (SELECT 1 FROM {saberpro_attempt_section} sec
                                 JOIN {saberpro_attempt} a2 ON a2.id = sec.attemptid
                                WHERE a2.saberproid = s.id AND sec.timefinished >
                                      COALESCE((SELECT MAX(g2.timecomputed) FROM {saberpro_agg} g2 WHERE g2.saberproid = s.id), 0))";
        return array_map('intval', $DB->get_fieldset_sql($sql));
    }
}
