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
 * Resumen por estudiante y competencia (saberpro_user_comp). El tablero y la tabla de estudiantes leen solo esta
 * tabla (una fila por competencia), nunca los items crudos. Se recalcula para UN estudiante al cerrar un modulo, una
 * practica o un intento: son unas pocas consultas sobre sus propios intentos.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class summary {

    /**
     * @param int $saberproid
     * @param int $userid
     * @return void
     */
    public static function refresh(int $saberproid, int $userid): void {
        global $DB;

        $comps = array_keys(simulacro::comps($saberproid, false));

        // Resultado de cada intento en cada competencia (solo preguntas no omitidas).
        $sql = "SELECT a.id AS attemptid, a.mode, a.status, a.timestarted, a.timefinished, i.competencytag,
                       COUNT(1) AS total,
                       SUM(CASE WHEN i.iscorrect = 1 THEN 1 ELSE 0 END) AS correct,
                       SUM(CASE WHEN i.iscorrect IS NOT NULL THEN 1 ELSE 0 END) AS graded
                  FROM {saberpro_attempt} a
                  JOIN {saberpro_attempt_item} i ON i.attemptid = a.id AND i.skipped = 0
                 WHERE a.saberproid = :saberproid AND a.userid = :userid AND a.status <> :error
              GROUP BY a.id, a.mode, a.status, a.timestarted, a.timefinished, i.competencytag
              ORDER BY a.timestarted ASC, a.id ASC";
        $data = [];
        $lastactivity = 0;
        $rs = $DB->get_recordset_sql($sql, ['saberproid' => $saberproid, 'userid' => $userid, 'error' => 'error']);
        foreach ($rs as $r) {
            $tag = (string) $r->competencytag;
            if ($tag === '') {
                continue;
            }
            if (!isset($data[$tag])) {
                $data[$tag] = ['diagpct' => null, 'diagtime' => null, 'lastpct' => null, 'bestpct' => null,
                    'finalpct' => null, 'finaltime' => null, 'practiceanswered' => 0, 'practicecorrect' => 0,
                    'retos' => []];
            }
            $lastactivity = max($lastactivity, (int) $r->timestarted, (int) $r->timefinished);

            if ($r->mode === simulacro::MODE_RETO) {
                $data[$tag]['retos'][(int) $r->attemptid] = true;
            }
            if (simulacro::is_exam((string) $r->mode)) {
                // Un modulo cuenta cuando ya se califico completo (se cierra todo junto).
                if ((int) $r->graded < (int) $r->total) {
                    continue;
                }
                $pct = simulacro::pct((int) $r->correct, (int) $r->total);
                $data[$tag]['lastpct'] = $pct;
                $data[$tag]['bestpct'] = max((int) $data[$tag]['bestpct'], (int) $pct);
                $when = (int) ($r->timefinished ?: $r->timestarted);
                if ($r->mode === simulacro::MODE_DIAGNOSTICO && $data[$tag]['diagpct'] === null) {
                    $data[$tag]['diagpct'] = $pct;
                    $data[$tag]['diagtime'] = $when;
                }
                if ($r->mode === simulacro::MODE_FINAL) {
                    $data[$tag]['finalpct'] = $pct;
                    $data[$tag]['finaltime'] = $when;
                }
            } else {
                $data[$tag]['practiceanswered'] += (int) $r->graded;
                $data[$tag]['practicecorrect'] += (int) $r->correct;
            }
        }
        $rs->close();

        // Retos pedidos aunque todavia no tengan preguntas (generandose): tambien gastan el cupo.
        $retos = $DB->get_records_sql("SELECT id, competencytag FROM {saberpro_attempt}
                                        WHERE saberproid = ? AND userid = ? AND mode = ? AND status <> ?",
            [$saberproid, $userid, simulacro::MODE_RETO, 'error']);
        foreach ($retos as $reto) {
            $tag = (string) $reto->competencytag;
            if ($tag !== '' && isset($data[$tag])) {
                $data[$tag]['retos'][(int) $reto->id] = true;
            } else if ($tag !== '') {
                $data[$tag] = ['diagpct' => null, 'diagtime' => null, 'lastpct' => null, 'bestpct' => null,
                    'finalpct' => null, 'finaltime' => null, 'practiceanswered' => 0, 'practicecorrect' => 0,
                    'retos' => [(int) $reto->id => true]];
            }
        }

        // Dominio actual (perfil global por evidencia del estudiante).
        $mastery = $DB->get_records_sql_menu("SELECT competencytag, AVG(masterylevel) AS m
                                                FROM {saberpro_skill_profile}
                                               WHERE userid = ?
                                            GROUP BY competencytag", [$userid]);

        $existing = [];
        foreach ($DB->get_records('saberpro_user_comp', ['saberproid' => $saberproid, 'userid' => $userid]) as $row) {
            $existing[$row->competencytag] = $row;
        }

        $now = time();
        foreach (array_unique(array_merge($comps, array_keys($data))) as $tag) {
            $d = $data[$tag] ?? null;
            if ($d === null && !isset($mastery[$tag]) && !isset($existing[$tag])) {
                continue;
            }
            $record = (object) [
                'saberproid' => $saberproid,
                'userid' => $userid,
                'competencytag' => $tag,
                'diagpct' => $d['diagpct'] ?? null,
                'diagtime' => $d['diagtime'] ?? null,
                'lastpct' => $d['lastpct'] ?? null,
                'bestpct' => $d === null || $d['lastpct'] === null ? null : $d['bestpct'],
                'finalpct' => $d['finalpct'] ?? null,
                'finaltime' => $d['finaltime'] ?? null,
                'practiceanswered' => (int) ($d['practiceanswered'] ?? 0),
                'practicecorrect' => (int) ($d['practicecorrect'] ?? 0),
                'retosused' => $d === null ? 0 : count($d['retos']),
                'mastery' => isset($mastery[$tag]) ? (int) round(100 * (float) $mastery[$tag]) : null,
                'lastactivity' => $lastactivity,
                'timemodified' => $now,
            ];
            if (isset($existing[$tag])) {
                $record->id = $existing[$tag]->id;
                $DB->update_record('saberpro_user_comp', $record);
            } else {
                $DB->insert_record('saberpro_user_comp', $record);
            }
        }

        // El tablero docente se arma desde esta tabla: su cache queda vieja.
        \cache::make('mod_saberpro', 'teacherhub')->delete((string) $saberproid);
    }

    /**
     * Filas del resumen de un estudiante.
     *
     * @param int $saberproid
     * @param int $userid
     * @return \stdClass[] competencytag => fila
     */
    public static function for_user(int $saberproid, int $userid): array {
        global $DB;

        $out = [];
        foreach ($DB->get_records('saberpro_user_comp', ['saberproid' => $saberproid, 'userid' => $userid]) as $row) {
            $out[$row->competencytag] = $row;
        }
        return $out;
    }
}
