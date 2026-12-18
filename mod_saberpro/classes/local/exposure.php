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
 * Que preguntas del banco ya vio un estudiante (en cualquier curso: no se le repiten entre simulacros). Se deriva de
 * sus intentos, sin tabla propia: un bloque cuenta como visto si se vio alguna de sus preguntas (lo resuelve el
 * motor, que sabe a que bloque pertenece cada pregunta) y como completo si respondio todas.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class exposure {

    /**
     * @param int $userid
     * @return array bankitemid => ['times' => int, 'last' => int, 'failed' => bool]
     */
    public static function seen_items(int $userid): array {
        global $DB;

        $sql = "SELECT i.bankitemid, COUNT(1) AS times, MAX(a.timestarted) AS last,
                       SUM(CASE WHEN i.iscorrect = 0 THEN 1 ELSE 0 END) AS fails
                  FROM {saberpro_attempt_item} i
                  JOIN {saberpro_attempt} a ON a.id = i.attemptid
                 WHERE a.userid = :userid AND i.bankitemid IS NOT NULL AND a.status <> :error
              GROUP BY i.bankitemid";
        $out = [];
        $rs = $DB->get_recordset_sql($sql, ['userid' => $userid, 'error' => 'error']);
        foreach ($rs as $row) {
            $out[(int) $row->bankitemid] = [
                'times' => (int) $row->times,
                'last' => (int) $row->last,
                'failed' => (int) $row->fails > 0,
            ];
        }
        $rs->close();
        return $out;
    }

    /**
     * Bloques del banco que el estudiante ya completo (todas sus preguntas del intento respondidas).
     *
     * @param int $userid
     * @return int[] bankblockid
     */
    public static function completed_blocks(int $userid): array {
        global $DB;

        $sql = "SELECT b.bankblockid
                  FROM {saberpro_attempt_block} b
                  JOIN {saberpro_attempt} a ON a.id = b.attemptid
                 WHERE a.userid = :userid AND b.bankblockid IS NOT NULL
                   AND NOT EXISTS (SELECT 1 FROM {saberpro_attempt_item} i
                                    WHERE i.blockid = b.id AND i.timeanswered IS NULL)
              GROUP BY b.bankblockid";
        return array_map('intval', $DB->get_fieldset_sql($sql, ['userid' => $userid]));
    }
}
