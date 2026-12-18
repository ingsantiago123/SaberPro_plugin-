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

namespace local_saberpro_rag\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider.
 *
 * Los documentos del motor son institucionales (usermodified solo registra quien administra el catalogo, como en
 * local_labcatalog). El unico dato personal es el registro de gobernanza (local_saberpro_rag_audit): quien entro o
 * intento entrar a una funcion del simulador, desde que IP y cuando. Se guarda en el contexto del sitio.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\core_userlist_provider,
        \core_privacy\local\request\plugin\provider {

    /**
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_saberpro_rag_audit', [
            'userid' => 'privacy:metadata:audit:userid',
            'realuserid' => 'privacy:metadata:audit:realuserid',
            'func' => 'privacy:metadata:audit:func',
            'outcome' => 'privacy:metadata:audit:outcome',
            'detail' => 'privacy:metadata:audit:detail',
            'ip' => 'privacy:metadata:audit:ip',
            'timecreated' => 'privacy:metadata:audit:timecreated',
        ], 'privacy:metadata:audit');
        return $collection;
    }

    /**
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;
        $contextlist = new contextlist();
        if ($DB->record_exists_select('local_saberpro_rag_audit', 'userid = ? OR realuserid = ?', [$userid, $userid])) {
            $contextlist->add_system_context();
        }
        return $contextlist;
    }

    /**
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        if (!$userlist->get_context() instanceof \context_system) {
            return;
        }
        $userlist->add_from_sql('userid', 'SELECT userid FROM {local_saberpro_rag_audit}', []);
        $userlist->add_from_sql('realuserid', 'SELECT realuserid FROM {local_saberpro_rag_audit} WHERE realuserid > 0', []);
    }

    /**
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_system) {
                continue;
            }
            $rows = $DB->get_records_select('local_saberpro_rag_audit', 'userid = ? OR realuserid = ?', [$userid, $userid],
                'timecreated ASC');
            $data = array_map(static fn($r) => (object) [
                'func' => $r->func,
                'outcome' => $r->outcome,
                'script' => $r->script,
                'detail' => $r->detail,
                'ip' => $r->ip,
                'loginas' => (int) $r->realuserid === $userid && (int) $r->userid !== $userid,
                'timecreated' => transform::datetime($r->timecreated),
            ], array_values($rows));
            if ($data) {
                writer::with_context($context)->export_data([get_string('privacy:metadata:audit', 'local_saberpro_rag')],
                    (object) ['entries' => $data]);
            }
        }
    }

    /**
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;
        if ($context instanceof \context_system) {
            $DB->delete_records('local_saberpro_rag_audit');
        }
    }

    /**
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_system) {
                $DB->delete_records_select('local_saberpro_rag_audit', 'userid = ? OR realuserid = ?', [$userid, $userid]);
            }
        }
    }

    /**
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;
        if (!$userlist->get_context() instanceof \context_system || !$userlist->get_userids()) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($userlist->get_userids());
        $DB->delete_records_select('local_saberpro_rag_audit', "userid $in", $params);
        $DB->delete_records_select('local_saberpro_rag_audit', "realuserid $in", $params);
    }
}
