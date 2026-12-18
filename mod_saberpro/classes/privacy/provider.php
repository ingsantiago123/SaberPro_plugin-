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

namespace mod_saberpro\privacy;

defined('MOODLE_INTERNAL') || die();

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider.
 *
 * A diferencia de local_saberpro_rag (null_provider - solo contenido
 * institucional), mod_saberpro SI guarda datos personales reales del
 * estudiante: sus intentos y las respuestas que eligio. Patron completo,
 * como local_visorincca en esta misma instalacion (no null_provider).
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\core_userlist_provider {

    /**
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('saberpro_attempt', [
            'userid' => 'privacy:metadata:saberpro_attempt:userid',
            'status' => 'privacy:metadata:saberpro_attempt:status',
            'examlevel' => 'privacy:metadata:saberpro_attempt:examlevel',
            'dificultad' => 'privacy:metadata:saberpro_attempt:dificultad',
            'timestarted' => 'privacy:metadata:saberpro_attempt:timestarted',
            'timefinished' => 'privacy:metadata:saberpro_attempt:timefinished',
        ], 'privacy:metadata:saberpro_attempt');

        $collection->add_database_table('saberpro_attempt_block', [
            'recurso' => 'privacy:metadata:saberpro_attempt_block:recurso',
            'plan' => 'privacy:metadata:saberpro_attempt_block:plan',
            'estimulo' => 'privacy:metadata:saberpro_attempt_block:estimulo',
        ], 'privacy:metadata:saberpro_attempt_block');

        $collection->add_database_table('saberpro_attempt_item', [
            'questionpayload' => 'privacy:metadata:saberpro_attempt_item:questionpayload',
            'chosenoption' => 'privacy:metadata:saberpro_attempt_item:chosenoption',
            'iscorrect' => 'privacy:metadata:saberpro_attempt_item:iscorrect',
            'dificultad' => 'privacy:metadata:saberpro_attempt_item:dificultad',
            'timeanswered' => 'privacy:metadata:saberpro_attempt_item:timeanswered',
        ], 'privacy:metadata:saberpro_attempt_item');

        $collection->add_database_table('saberpro_attempt_section', [
            'timestarted' => 'privacy:metadata:saberpro_attempt_section:timestarted',
            'timefinished' => 'privacy:metadata:saberpro_attempt_section:timefinished',
        ], 'privacy:metadata:saberpro_attempt_section');

        $collection->add_database_table('saberpro_user_comp', [
            'userid' => 'privacy:metadata:saberpro_user_comp:userid',
            'diagpct' => 'privacy:metadata:saberpro_user_comp:diagpct',
            'finalpct' => 'privacy:metadata:saberpro_user_comp:finalpct',
            'mastery' => 'privacy:metadata:saberpro_user_comp:mastery',
            'lastactivity' => 'privacy:metadata:saberpro_user_comp:lastactivity',
        ], 'privacy:metadata:saberpro_user_comp');

        $collection->add_database_table('saberpro_skill_profile', [
            'userid' => 'privacy:metadata:saberpro_skill_profile:userid',
            'competencytag' => 'privacy:metadata:saberpro_skill_profile:competencytag',
            'masterylevel' => 'privacy:metadata:saberpro_skill_profile:masterylevel',
            'lastdiagnostico' => 'privacy:metadata:saberpro_skill_profile:lastdiagnostico',
        ], 'privacy:metadata:saberpro_skill_profile');

        $collection->add_external_location_link('saberpro_rag_engine', [
            'competencytag' => 'privacy:metadata:saberpro_rag_engine:competencytag',
            'examlevel' => 'privacy:metadata:saberpro_rag_engine:examlevel',
        ], 'privacy:metadata:saberpro_rag_engine');

        return $collection;
    }

    /**
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'saberpro'
                  JOIN {saberpro} s ON s.id = cm.instance
                  JOIN {saberpro_attempt} a ON a.saberproid = s.id
                 WHERE a.userid = :userid";

        $contextlist = new contextlist();
        $contextlist->add_from_sql($sql, [
            'contextlevel' => CONTEXT_MODULE,
            'userid' => $userid,
        ]);

        // El perfil de dominio es global (no de una actividad): vive en el contexto del usuario.
        $contextlist->add_from_sql("SELECT ctx.id
                                      FROM {context} ctx
                                     WHERE ctx.contextlevel = :userlevel AND ctx.instanceid = :userid
                                       AND EXISTS (SELECT 1 FROM {saberpro_skill_profile} p WHERE p.userid = :userid2)", [
            'userlevel' => CONTEXT_USER,
            'userid' => $userid,
            'userid2' => $userid,
        ]);

        return $contextlist;
    }

    /**
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        global $DB;

        $context = $userlist->get_context();
        if ($context instanceof \context_user) {
            if ($DB->record_exists('saberpro_skill_profile', ['userid' => $context->instanceid])) {
                $userlist->add_user((int) $context->instanceid);
            }
            return;
        }
        if (!$context instanceof \context_module) {
            return;
        }

        $sql = "SELECT a.userid
                  FROM {course_modules} cm
                  JOIN {saberpro} s ON s.id = cm.instance
                  JOIN {saberpro_attempt} a ON a.saberproid = s.id
                 WHERE cm.id = :cmid";

        $userlist->add_from_sql('userid', $sql, ['cmid' => $context->instanceid]);
    }

    /**
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        $userid = $contextlist->get_user()->id;

        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_user && (int) $context->instanceid === (int) $userid) {
                $profile = array_values(array_map(static fn($p): array => [
                    'competencytag' => $p->competencytag,
                    'evidenciaid' => (int) $p->evidenciaid,
                    'timesattempted' => (int) $p->timesattempted,
                    'timescorrect' => (int) $p->timescorrect,
                    'masterylevel' => (float) $p->masterylevel,
                    'lastdiagnostico' => $p->lastdiagnostico,
                ], $DB->get_records('saberpro_skill_profile', ['userid' => $userid])));
                writer::with_context($context)->export_data(
                    [get_string('pluginname', 'mod_saberpro'), get_string('mastery', 'mod_saberpro')],
                    (object) ['profile' => $profile]
                );
                continue;
            }
            if (!$context instanceof \context_module) {
                continue;
            }

            $cm = get_coursemodule_from_id('saberpro', $context->instanceid);
            if (!$cm) {
                continue;
            }
            $saberpro = $DB->get_record('saberpro', ['id' => $cm->instance]);
            if (!$saberpro) {
                continue;
            }

            $attempts = $DB->get_records('saberpro_attempt', ['saberproid' => $saberpro->id, 'userid' => $userid]);

            $exportdata = [];
            foreach ($attempts as $attempt) {
                // El estimulo de cada bloque se guarda una sola vez en el bloque (no en cada pregunta): se exporta
                // junto con su recurso, y cada pregunta indica a que bloque pertenece.
                $blocks = $DB->get_records('saberpro_attempt_block', ['attemptid' => $attempt->id], 'blockorder');
                $exportblocks = [];
                foreach ($blocks as $block) {
                    $exportblocks[] = [
                        'blockorder' => (int) $block->blockorder,
                        'tipo' => $block->tipo,
                        'recurso' => $block->recurso,
                        'estimulo' => json_decode((string) $block->estimulo, true),
                    ];
                }

                $items = $DB->get_records('saberpro_attempt_item', ['attemptid' => $attempt->id], 'sortorder');
                $view = new \mod_saberpro\local\item_view($items, $blocks);
                $exportitems = [];
                foreach ($items as $item) {
                    $payload = $view->payload($item);
                    $exportitems[] = [
                        'blockorder' => $item->blockid && isset($blocks[$item->blockid])
                            ? (int) $blocks[$item->blockid]->blockorder : null,
                        'enunciado' => $payload['enunciado'] ?? '',
                        'dificultad' => $item->dificultad !== null ? (int) $item->dificultad : null,
                        'chosenoption' => $item->chosenoption,
                        'iscorrect' => (bool) $item->iscorrect,
                        'timeanswered' => $item->timeanswered ? \core_date::strftime('%c', $item->timeanswered) : null,
                    ];
                }

                $exportdata[] = (object) [
                    'competencytag' => $attempt->competencytag ?? $saberpro->competencytag,
                    'mode' => $attempt->mode,
                    'status' => $attempt->status,
                    'examlevel' => $attempt->examlevel,
                    'dificultad' => $attempt->dificultad,
                    'timestarted' => \core_date::strftime('%c', $attempt->timestarted),
                    'timefinished' => $attempt->timefinished ? \core_date::strftime('%c', $attempt->timefinished) : null,
                    'blocks' => $exportblocks,
                    'items' => $exportitems,
                ];
            }

            $summary = array_values(array_map(static fn($r): array => [
                'competencytag' => $r->competencytag,
                'diagpct' => $r->diagpct,
                'finalpct' => $r->finalpct,
                'mastery' => $r->mastery,
                'practiceanswered' => (int) $r->practiceanswered,
            ], $DB->get_records('saberpro_user_comp', ['saberproid' => $saberpro->id, 'userid' => $userid])));

            writer::with_context($context)->export_data(
                [get_string('pluginname', 'mod_saberpro')],
                (object) ['attempts' => $exportdata, 'summary' => $summary]
            );
        }
    }

    /**
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;

        if ($context instanceof \context_user) {
            $DB->delete_records('saberpro_skill_profile', ['userid' => $context->instanceid]);
            return;
        }
        if (!$context instanceof \context_module) {
            return;
        }

        $cm = get_coursemodule_from_id('saberpro', $context->instanceid);
        if (!$cm) {
            return;
        }

        self::delete_attempts_for_saberpro((int) $cm->instance);
        $DB->delete_records('saberpro_user_comp', ['saberproid' => $cm->instance]);
        $DB->delete_records('saberpro_agg', ['saberproid' => $cm->instance]);
    }

    /**
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;

        $userid = $contextlist->get_user()->id;

        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_user && (int) $context->instanceid === (int) $userid) {
                $DB->delete_records('saberpro_skill_profile', ['userid' => $userid]);
                continue;
            }
            if (!$context instanceof \context_module) {
                continue;
            }

            $cm = get_coursemodule_from_id('saberpro', $context->instanceid);
            if (!$cm) {
                continue;
            }

            $attemptids = $DB->get_fieldset_select(
                'saberpro_attempt',
                'id',
                'saberproid = ? AND userid = ?',
                [$cm->instance, $userid]
            );
            self::delete_attempts_by_id($attemptids);
            $DB->delete_records('saberpro_user_comp', ['saberproid' => $cm->instance, 'userid' => $userid]);
        }
    }

    /**
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;

        $context = $userlist->get_context();
        if ($context instanceof \context_user) {
            if (in_array((int) $context->instanceid, array_map('intval', $userlist->get_userids()), true)) {
                $DB->delete_records('saberpro_skill_profile', ['userid' => $context->instanceid]);
            }
            return;
        }
        if (!$context instanceof \context_module) {
            return;
        }

        $cm = get_coursemodule_from_id('saberpro', $context->instanceid);
        if (!$cm) {
            return;
        }

        foreach ($userlist->get_userids() as $userid) {
            $attemptids = $DB->get_fieldset_select(
                'saberpro_attempt',
                'id',
                'saberproid = ? AND userid = ?',
                [$cm->instance, $userid]
            );
            self::delete_attempts_by_id($attemptids);
            $DB->delete_records('saberpro_user_comp', ['saberproid' => $cm->instance, 'userid' => $userid]);
        }
    }

    /**
     * @param int $saberproid
     */
    private static function delete_attempts_for_saberpro(int $saberproid): void {
        global $DB;
        $attemptids = $DB->get_fieldset_select('saberpro_attempt', 'id', 'saberproid = ?', [$saberproid]);
        self::delete_attempts_by_id($attemptids);
    }

    /**
     * @param array $attemptids
     */
    private static function delete_attempts_by_id(array $attemptids): void {
        global $DB;

        if (empty($attemptids)) {
            return;
        }

        [$insql, $params] = $DB->get_in_or_equal($attemptids);
        $DB->delete_records_select('saberpro_attempt_item', "attemptid $insql", $params);
        $DB->delete_records_select('saberpro_attempt_block', "attemptid $insql", $params);
        $DB->delete_records_select('saberpro_attempt_section', "attemptid $insql", $params);
        $DB->delete_records_select('saberpro_attempt', "id $insql", $params);
    }
}
