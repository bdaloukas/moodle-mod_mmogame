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
 * Privacy metadata, account discovery, export and approved erasure for mod_mmogame.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame\privacy;

use context;
use core\context\module;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\core_userlist_provider;
use core_privacy\local\request\userlist;
use mod_mmogame\local\type_erasure_provider;
use mod_mmogame\local\type_registry;

/**
 * Activity privacy provider. Account discovery is not proof of an individual pupil's identity.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    core_userlist_provider {
    /**
     * Quiz subplugin contract retained for the next export stage.
     */
    const MMOGAMETYPE_INTERFACE = 'mod_mmogame\privacy\mmogametype_provider';

    /**
     * Declare stored data; this is not an export allowlist.
     *
     * @param collection $collection Privacy metadata collection.
     */
    public static function get_metadata(collection $collection): collection {
        $tables = [
            'mmogame' => [
                'id', 'name', 'course', 'intro', 'introformat', 'language', 'qbank', 'qbankparams',
                'subcategories', 'modeparams', 'selection', 'selectionsort', 'numgame', 'type', 'mode',
                'kinduser', 'pin', 'enabled', 'striptags', 'specificfeedback',
            ],
            'mmogame_aa_users' => [
                'id', 'mmogameid', 'kind', 'instanceid', 'splitnum', 'lastlogin', 'lastip', 'sessionkey',
                'sessionexpires', 'hashcompute',
            ],
            'mmogame_aa_avatars' => [
                'id', 'directory', 'filename', 'numused', 'randomkey',
            ],
            'mmogame_aa_users_guid' => [
                'id', 'guid', 'lastlogin',
            ],
            'mmogame_aa_users_code' => [
                'id', 'mmogameid', 'code', 'grade', 'enabled',
            ],
            'mmogame_aa_grades' => [
                'id', 'mmogameid', 'numgame', 'auserid', 'timemodified', 'avatarid', 'usercode', 'nickname',
                'colorpaletteid', 'grade', 'numteam', 'countmastered', 'theta', 'countalone', 'thetafull',
            ],
            'mmogame_aa_stats' => [
                'id', 'mmogameid', 'numgame', 'queryid', 'auserid', 'numteam', 'counterror', 'timeerror',
                'countcorrect', 'countused', 'percent', 'serialcorrects', 'nextattempt', 'isvalid', 'randkey',
            ],
            'mmogame_as_heuristic' => [
                'id', 'mmogameid', 'numgame', 'queryid', 'isvalid', 'countcorrect', 'countused', 'percent',
            ],
            'mmogame_aa_colorpalettes' => [
                'id', 'category', 'name', 'color1', 'color2', 'color3', 'color4', 'color5', 'colorsort1',
                'colorsort2', 'colorsort3', 'colorsort4', 'colorsort5', 'hue',
            ],
            'mmogame_aa_states' => [
                'id', 'mmogameid', 'numgame', 'state', 'statetime', 'param1', 'info', 'hashcompute',
                'countqueries',
            ],
            'mmogame_am_aduel_pairs' => [
                'id', 'mmogameid', 'numgame', 'auserid1', 'auserid2', 'timestart1', 'timestart2', 'timeclose',
                'timelimit', 'isclosed1', 'isclosed2', 'tools1', 'tools2', 'rankvalue1',
            ],
            'mmogame_as_irt' => [
                'id', 'mmogameid', 'numgame', 'queryid', 'isvalid', 'difficulty', 'timemodified', 'irtrank',
                'difficultyfull',
            ],
            'mmogame_as_irt_key' => [
                'id', 'mmogameid', 'numgame', 'userid', 'timecomputed', 'filter', 'removedpersons',
            ],
            'mmogame_as_irt_queries' => [
                'id', 'keyid', 'position', 'queryid', 'name', 'querytext', 'b', 'b_online', 'seb', 'infit',
                'std_infit', 'outfit', 'std_outfit', 'corrects', 'wrongs', 'nulls', 'percent',
            ],
            'mmogame_as_irt_ausers' => [
                'id', 'keyid', 'position', 'mmogameid', 'numgame', 'auserid', 'theta', 'theta_online',
                'corrects', 'wrongs', 'nulls', 'queries', 'percent',
            ],
            'mmogame_am_coll_rounds' => [
                'id', 'mmogameid', 'numgame', 'groupkey', 'roundno', 'queryid', 'roundstate', 'timecreated',
                'timemodified',
            ],
            'mmogame_am_coll_members' => [
                'id', 'roundid', 'auserid', 'slotnum',
            ],
            'mmogame_am_coll_events' => [
                'id', 'roundid', 'requestkey', 'auserid', 'action', 'answerid', 'baserevision', 'revision',
                'timecreated',
            ],
            'mmogame_am_coll_profiles' => [
                'id', 'mmogameid', 'numgame', 'auserid', 'nickname', 'avatar', 'palette',
            ],
            'mmogame_am_arg_roster' => [
                'id', 'mmogameid', 'numgame', 'rosterstate', 'timemodified',
            ],
        ];
        foreach ($tables as $table => $fields) {
            $metadata = [];
            foreach ($fields as $field) {
                $metadata[$field] = 'privacy:metadata:storage:' . $table . ':' . $field;
            }
            $collection->add_database_table($table, $metadata, 'privacy:metadata:storage:' . $table);
        }
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:core_files');
        $collection->add_plugintype_link('mmogametype', [], 'privacy:metadata:mmogametype');
        return $collection;
    }

    /**
     * Common activity/identity joins; never infer account ownership from numeric GUID IDs.
     */
    private static function account_scope(): string {
        return "FROM {mmogame_aa_users} au
                JOIN {mmogame} g ON g.id = au.mmogameid
                JOIN {course_modules} cm ON cm.instance = g.id AND cm.course = g.course
                JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                JOIN {context} c ON c.instanceid = cm.id AND c.contextlevel = :contextlevel
                JOIN {user} u ON u.id = au.instanceid
                WHERE au.kind IN (:moodlekind, :arguekind) AND au.instanceid > 0";
    }

    /**
     * Bound values shared by both discovery directions.
     */
    private static function scope_params(): array {
        return ['modname' => 'mmogame', 'contextlevel' => CONTEXT_MODULE,
            'moodlekind' => 'moodle', 'arguekind' => 'arguegraph_u'];
    }

    /**
     * Scope completed IRT reports to their Moodle operator, independently of player identities.
     * The 2026121300 upgrade invalidated legacy reports by setting timecomputed to zero.
     *
     * @return string SQL scope.
     */
    private static function irt_operator_scope(): string {
        return "FROM {mmogame_as_irt_key} k
                JOIN {mmogame} g ON g.id = k.mmogameid
                JOIN {course_modules} cm ON cm.instance = g.id AND cm.course = g.course
                JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                JOIN {context} c ON c.instanceid = cm.id AND c.contextlevel = :contextlevel
                JOIN {user} u ON u.id = k.userid
                WHERE k.userid > 0 AND k.timecomputed > 0";
    }

    /**
     * Discover account-linked identities even when no grade, vote or attempt exists.
     *
     * @param int $userid Moodle user identifier.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $result = new contextlist();
        if ($userid > 0) {
            $sql = 'SELECT DISTINCT c.id ' . self::account_scope() . ' AND au.instanceid = :accountid';
            $result->add_from_sql($sql, self::scope_params() + ['accountid' => $userid]);
            $result->add_from_sql(
                'SELECT DISTINCT c.id ' . self::irt_operator_scope() . ' AND k.userid = :accountid',
                ['modname' => 'mmogame', 'contextlevel' => CONTEXT_MODULE, 'accountid' => $userid]
            );
        }
        return $result;
    }

    /**
     * Find existing Moodle accounts linked to logical actors in the given module.
     *
     * @param userlist $userlist Privacy API user list.
     */
    public static function get_users_in_context(userlist $userlist): void {
        self::discover_users($userlist, false);
    }

    /**
     * Compatibility discovery optionally restricts the result to type-owned attempts.
     *
     * @param userlist $userlist Privacy API user list.
     * @param bool $attemptsonly Whether to restrict the operation to attempts.
     */
    public static function discover_users(userlist $userlist, bool $attemptsonly): void {
        global $DB;
        $context = $userlist->get_context();
        if (!$context instanceof module) {
            return;
        }
        $sql = 'SELECT DISTINCT au.instanceid AS userid ' . self::account_scope() . ' AND c.id = :contextid';
        if ($attemptsonly) {
            $cm = get_coursemodule_from_id('mmogame', $context->instanceid);
            if (!$cm) {
                return;
            }
            $game = $DB->get_record('mmogame', ['id' => $cm->instance, 'course' => $cm->course], '*', MUST_EXIST);
            $provider = type_registry::get($game->type);
            if (!$provider instanceof type_erasure_provider) {
                return;
            }
            $sql .= ' AND (' . $provider->attempt_exists_sql() . ')';
        }
        $userlist->add_from_sql('userid', $sql, self::scope_params() + ['contextid' => $context->id]);
        if (!$attemptsonly) {
            $userlist->add_from_sql(
                'userid',
                'SELECT DISTINCT k.userid AS userid ' . self::irt_operator_scope() . ' AND c.id = :contextid',
                ['modname' => 'mmogame', 'contextlevel' => CONTEXT_MODULE, 'contextid' => $context->id]
            );
        }
    }

    /**
     * Refuse unfinished callbacks explicitly, rather than signal a successful empty export or erase.
     */
    public static function require_privacy_implementation(): void {
        throw new \moodle_exception('privacy:operationpending', 'mod_mmogame');
    }

    /**
     * Is this an actual mmogame module context?
     *
     * @param context $context Moodle context for the operation.
     */
    private static function is_game_context(context $context): bool {
        return $context instanceof module && (bool)get_coursemodule_from_id('mmogame', $context->instanceid);
    }

    /**
     * Resolve the entire approved list before exporting or deleting any records.
     * A missing context must not turn a partially invalid request into a successful operation.
     *
     * @param approved_contextlist $contextlist Approved Moodle contexts.
     * @return array Resolved activity contexts.
     */
    private static function approved_game_contexts(approved_contextlist $contextlist): array {
        $contexts = [];
        // The Moodle context-list iterator can recurse when an approved ID no longer exists.
        // Resolve IDs explicitly and fail before exporting or mutating any activity.
        foreach ($contextlist->get_contextids() as $contextid) {
            $context = \core\context::instance_by_id((int)$contextid, IGNORE_MISSING);
            if (!$context) {
                self::require_privacy_implementation();
            }
            if (self::is_game_context($context)) {
                $contexts[$context->id] = $context;
            }
        }
        return $contexts;
    }

    /**
     * Export only the approved account's scoped projection through the core writer.
     *
     * @param approved_contextlist $contextlist Privacy API context list.
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        if ($contextlist->get_component() !== 'mod_mmogame') {
            return;
        }
        $userid = (int)$contextlist->get_user()->id;
        foreach (self::approved_game_contexts($contextlist) as $context) {
            $data = account_export::collect($context, $userid);
            if ($data !== null) {
                \core_privacy\local\request\writer::with_context($context)->export_data(
                    [get_string('privacy:export:title', 'mod_mmogame')],
                    (object)$data
                );
            }
        }
    }

    /**
     * Whole-context erasure uses a disabled activity and the shared activity lock.
     *
     * @param context $context Moodle context for the operation.
     */
    public static function delete_data_for_all_users_in_context(context $context): void {
        if (self::is_game_context($context)) {
            try {
                \mod_mmogame\local\lifecycle\activity_deletion::purge_context($context);
            } catch (\LogicException $e) {
                self::require_privacy_implementation();
            }
        }
    }

    /**
     * Approved account contexts only. All scopes succeed together or fail closed.
     * Unsupported shared and ambiguous scopes fail closed.
     *
     * @param approved_contextlist $contextlist Privacy API context list.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        if ($contextlist->get_component() !== 'mod_mmogame') {
            return;
        }
        $requests = [];
        $userid = (int)$contextlist->get_user()->id;
        foreach (self::approved_game_contexts($contextlist) as $context) {
            $requests[] = [$context, $userid];
        }
        self::erase_approved($requests);
    }

    /**
     * Approved users in one context. Never widen a subplugin's approval to parent data.
     *
     * @param approved_userlist $userlist Privacy API user list.
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        if ($userlist->get_component() !== 'mod_mmogame') {
            return;
        }
        $context = $userlist->get_context();
        if ($context === null) {
            self::require_privacy_implementation();
        }
        if (!self::is_game_context($context)) {
            return;
        }
        $requests = [];
        foreach ($userlist->get_userids() as $userid) {
            $requests[] = [$context, (int)$userid];
        }
        self::erase_approved($requests);
    }

    /**
     * Refuse unsupported scopes without leaking user IDs or internal data.
     *
     * @param array $requests Request data to process.
     */
    private static function erase_approved(array $requests): void {
        if (!$requests) {
            return;
        }
        try {
            // Moodle's approved lists are the authorization boundary, not the current interactive user.
            account_erasure::erase_approved($requests);
        } catch (\LogicException $e) {
            // Eligibility refusal occurs before deletion or rolls back the transaction.
            self::require_privacy_implementation();
        }
        // Unexpected DML/lock errors propagate: never report an unsuccessful erase as complete.
    }
}
