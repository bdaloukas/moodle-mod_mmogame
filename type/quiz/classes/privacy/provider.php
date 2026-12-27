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
 * Quiz privacy metadata and account projections coordinated by the parent activity.
 *
 * @package mmogametype_quiz
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mmogametype_quiz\privacy;

use context;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\core_userlist_provider;
use core_privacy\local\request\userlist;
use mod_mmogame\privacy\mmogametype_provider;
use mod_mmogame\privacy\provider as game_provider;

/**
 * Quiz subplugin privacy provider.
 */
class provider implements \core_privacy\local\metadata\provider, core_userlist_provider, mmogametype_provider {
    /**
     * Declare stored data; this is not an export allowlist.
     *
     * @param collection $collection Privacy metadata collection.
     */
    public static function get_metadata(collection $collection): collection {
        $tables = [
            'mmogame_quiz_attempts' => [
                'id', 'mmogameid', 'auserid', 'numgame', 'numteam', 'numattempt', 'numqueryround', 'queryid',
                'useranswerid', 'useranswer', 'iscorrect', 'layout', 'timestart', 'timeclose', 'timeanswer',
                'grade', 'theta', 'difficulty', 'tools', 'attemptkey',
            ],
        ];
        foreach ($tables as $table => $fields) {
            $metadata = [];
            foreach ($fields as $field) {
                $metadata[$field] = 'privacy:metadata:storage:' . $table . ':' . $field;
            }
            $collection->add_database_table($table, $metadata, 'privacy:metadata:storage:' . $table);
        }
        return $collection;
    }

    /**
     * Parent discovery covers all quiz attempts. Do not generate duplicate approval lists.
     * Retain the interface for outstanding legacy quiz-only approvals, which must fail closed.
     *
     * @param userlist $userlist Privacy API user list.
     */
    public static function get_users_in_context(userlist $userlist): void {
        // Intentionally empty: the owning module discovers the same accounts and erases their dependent rows.
    }

    /**
     * Internal helper called only by the approved-account projection. No attempt/session key or layout.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $actorid Participant actor identifier.
     */
    public static function project_account_attempts(int $gameid, int $actorid): array {
        global $DB;
        $fields = ['numgame', 'numattempt', 'numqueryround', 'queryid', 'useranswerid', 'useranswer', 'iscorrect',
            'timestart', 'timeclose', 'timeanswer', 'grade', 'theta', 'difficulty', 'tools'];
        $out = [];
        foreach (
            $DB->get_records(
                'mmogame_quiz_attempts',
                ['mmogameid' => $gameid, 'auserid' => $actorid],
                'id ASC',
                'id,' . implode(',', $fields)
            ) as $row
        ) {
            $item = [];
            foreach ($fields as $field) {
                $item[$field] = $row->$field;
            }
            $out[] = $item;
        }
        return $out;
    }

    /**
     * Old unscoped callback cannot establish the approved account; use the parent provider.
     *
     * @param context $context Moodle context for the operation.
     * @param int $mmogameid Activity instance identifier.
     * @param string $model Game model identifier.
     * @param int $auserid Logical player identifier.
     * @param int $numgame Game session number.
     * @param array $path Path to the target file or resource.
     */
    public static function export_type_user_data(
        context $context,
        int $mmogameid,
        string $model,
        int $auserid,
        int $numgame,
        array $path
    ): void {
        game_provider::require_privacy_implementation();
    }

    /**
     * Individual erasure must be coordinated with the parent provider.
     *
     * @param approved_userlist $userlist Privacy API user list.
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        // The parent coordinates attempt and actor deletion in a single transaction.
        // A quiz-only approved list does not authorize removal of parent records.
        global $DB;
        $context = $userlist->get_context();
        if ($userlist->get_component() !== 'mmogametype_quiz' || !$context instanceof \core\context\module) {
            return;
        }
        $cm = get_coursemodule_from_id('mmogame', $context->instanceid);
        if (!$cm) {
            return;
        }
        // A legacy independent list cannot authorize parent erasure. After parent erasure, it is a no-op.
        foreach ($userlist->get_userids() as $userid) {
            $sql = "SELECT 1 FROM {mmogame_quiz_attempts} q
                      JOIN {mmogame_aa_users} a ON a.id = q.auserid AND a.mmogameid = q.mmogameid
                     WHERE q.mmogameid = ? AND a.instanceid = ? AND a.kind IN (?, ?)";
            if ($DB->record_exists_sql($sql, [$cm->instance, $userid, 'moodle', 'arguegraph_u'])) {
                game_provider::require_privacy_implementation();
            }
        }
    }
}
