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

namespace mod_saberpro\table;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/tablelib.php');

use mod_saberpro\local\simulacro;
use mod_saberpro\output\hub;

/**
 * Estudiantes del simulacro: una fila por estudiante inscrito (aunque no haya empezado) y, por competencia, el
 * diagnostico y el dominio actual; ademas el final, la practica y la ultima actividad. Paginada en el servidor,
 * ordenable y descargable (CSV, Excel...). Lee solo saberpro_user_comp (pivot por competencia), nunca los items.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class students_table extends \table_sql {

    /** @var \cm_info|\stdClass */
    private $cm;

    /** @var string[] Competencias en el orden de las columnas (indice => tag). */
    private $tags;

    /**
     * @param string $uniqueid
     * @param \stdClass $saberpro
     * @param \cm_info|\stdClass $cm
     * @param \stdClass[] $comps
     * @param int $groupid 0 = todos.
     */
    public function __construct(string $uniqueid, \stdClass $saberpro, $cm, array $comps, int $groupid) {
        global $DB;

        parent::__construct($uniqueid);
        $this->cm = $cm;
        $this->tags = array_values(array_keys($comps));

        $columns = ['fullname'];
        $headers = [get_string('student', 'mod_saberpro')];
        $pivot = [];
        $params = ['saberproid' => $saberpro->id];
        foreach ($this->tags as $i => $tag) {
            $columns[] = 'diag' . $i;
            $columns[] = 'mast' . $i;
            $headers[] = simulacro::label($tag) . ' · ' . get_string('mode_diagnostico', 'mod_saberpro');
            $headers[] = simulacro::label($tag) . ' · ' . get_string('mastery', 'mod_saberpro');
            $pivot[] = "MAX(CASE WHEN uc.competencytag = :tagd$i THEN uc.diagpct END) AS diag$i";
            $pivot[] = "MAX(CASE WHEN uc.competencytag = :tagm$i THEN uc.mastery END) AS mast$i";
            $params["tagd$i"] = $tag;
            $params["tagm$i"] = $tag;
        }
        $columns = array_merge($columns, ['avgfinal', 'avgmastery', 'practice', 'lastactivity']);
        $headers = array_merge($headers, [
            get_string('mode_final', 'mod_saberpro'),
            get_string('kpiavgmastery', 'mod_saberpro'),
            get_string('practiced', 'mod_saberpro'),
            get_string('lastactivity', 'mod_saberpro'),
        ]);
        $this->define_columns($columns);
        $this->define_headers($headers);
        $this->sortable(true, 'avgmastery', SORT_ASC);
        $this->no_sorting('fullname');
        $this->collapsible(false);
        $this->set_attribute('class', 'sp-table sp-students-table');

        $context = \context_module::instance($cm->id);
        [$esql, $eparams] = get_enrolled_sql($context, 'mod/saberpro:attempt', $groupid, true);
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;

        $subquery = "SELECT uc.userid, " . implode(', ', $pivot) . ",
                            AVG(uc.finalpct) AS avgfinal, AVG(uc.mastery) AS avgmastery,
                            SUM(uc.practiceanswered) AS practice, MAX(uc.lastactivity) AS lastactivity
                       FROM {saberpro_user_comp} uc
                      WHERE uc.saberproid = :saberproid
                   GROUP BY uc.userid";

        $fields = "u.id, $namefields, s.*";
        $from = "{user} u
                 JOIN ($esql) je ON je.id = u.id
            LEFT JOIN ($subquery) s ON s.userid = u.id";
        $this->set_sql($fields, $from, 'u.deleted = 0', $params + $eparams);
        $this->set_count_sql("SELECT COUNT(1) FROM {user} u JOIN ($esql) je ON je.id = u.id WHERE u.deleted = 0", $eparams);
        $this->pageable(true);
    }

    /**
     * @param \stdClass $row
     * @return string
     */
    public function col_fullname($row) {
        $name = fullname($row);
        if ($this->is_downloading()) {
            return $name;
        }
        $url = new \moodle_url('/mod/saberpro/report_student.php', ['id' => $this->cm->id, 'studentid' => $row->id]);
        return \html_writer::link($url, $name, ['class' => 'sp-link']);
    }

    /**
     * Columnas diagN y mastN (porcentajes con banda de color).
     *
     * @param string $column
     * @param \stdClass $row
     * @return string|null
     */
    public function other_cols($column, $row) {
        if (preg_match('/^(diag|mast)\d+$/', $column)) {
            return $this->pct($row->$column ?? null);
        }
        return null;
    }

    /**
     * @param \stdClass $row
     * @return string
     */
    public function col_avgfinal($row) {
        return $this->pct($row->avgfinal ?? null);
    }

    /**
     * @param \stdClass $row
     * @return string
     */
    public function col_avgmastery($row) {
        return $this->pct($row->avgmastery ?? null);
    }

    /**
     * @param \stdClass $row
     * @return string
     */
    public function col_practice($row) {
        return (string) (int) ($row->practice ?? 0);
    }

    /**
     * @param \stdClass $row
     * @return string
     */
    public function col_lastactivity($row) {
        if (empty($row->lastactivity)) {
            return $this->is_downloading() ? '' : \html_writer::span(get_string('notstarted', 'mod_saberpro'), 'sp-cell-sub');
        }
        return userdate((int) $row->lastactivity, get_string('strftimedatetimeshort', 'langconfig'));
    }

    /**
     * @param mixed $value
     * @return string
     */
    private function pct($value): string {
        if ($value === null || $value === '') {
            return $this->is_downloading() ? '' : '—';
        }
        $pct = (int) round((float) $value);
        if ($this->is_downloading()) {
            return (string) $pct;
        }
        return \html_writer::span($pct . '%', 'sp-band sp-band-' . hub::band($pct));
    }
}
