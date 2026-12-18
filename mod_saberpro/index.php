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

/**
 * Simulacros de un curso (enlace "todas las actividades de este tipo").
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$course = $DB->get_record('course', ['id' => $id], '*', MUST_EXIST);
require_course_login($course);

$context = context_course::instance($course->id);
$event = \mod_saberpro\event\course_module_instance_list_viewed::create(['context' => $context]);
$event->add_record_snapshot('course', $course);
$event->trigger();

$PAGE->set_url('/mod/saberpro/index.php', ['id' => $course->id]);
$PAGE->set_title(get_string('modulenameplural', 'mod_saberpro'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('modulenameplural', 'mod_saberpro'));

$instances = get_all_instances_in_course('saberpro', $course);
if (empty($instances)) {
    notice(get_string('thereareno', 'moodle', get_string('modulenameplural', 'mod_saberpro')),
        new moodle_url('/course/view.php', ['id' => $course->id]));
}

$table = new html_table();
$table->head = [get_string('name'), get_string('examlevel', 'mod_saberpro')];
foreach ($instances as $instance) {
    $link = html_writer::link(new moodle_url('/mod/saberpro/view.php', ['id' => $instance->coursemodule]),
        format_string($instance->name), $instance->visible ? [] : ['class' => 'dimmed']);
    $table->data[] = [$link, \local_saberpro_rag\services\rag_orchestrator::nivel_label((string) $instance->examlevel)];
}
echo html_writer::table($table);
echo $OUTPUT->footer();
