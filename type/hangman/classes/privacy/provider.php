<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Hangman for Octopus Learning Games.
 *
 * @package mmogametype_hangman
 * @copyright 2026 Vasilis Daloukas
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mmogametype_hangman\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\core_userlist_provider;
use core_privacy\local\request\userlist;
use mod_mmogame\privacy\mmogametype_provider;
use mod_mmogame\privacy\provider as game_provider;

/**
 * The parent coordinates scoped exports and distinguishes shared seats.
 */
final class provider implements \core_privacy\local\metadata\provider, core_userlist_provider, mmogametype_provider {
    /**
     * Describe the attempt fields. Teacher rounds contain no player data.
     *
     * @param collection $collection Metadata collection.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $fields = [];
        foreach (
            ['id', 'mmogameid', 'numgame', 'auserid', 'numattempt', 'numteam', 'positionnum', 'batchsize',
            'attemptkey', 'devicehash', 'queryid', 'definition', 'concept', 'lang', 'letters', 'errors', 'timestart',
            'timeanswer', 'timeclose', 'iscorrect', 'score', 'bonus'] as $name
        ) {
            $key = match ($name) {
                'letters' => 'letters',
                'errors' => 'errors',
                'auserid' => 'auserid',
                'attemptkey' => 'attemptkey',
                'score', 'bonus', 'iscorrect' => 'score',
                'timestart', 'timeanswer', 'timeclose' => 'timeanswer',
                'devicehash' => 'devicehash',
                default => 'mmogame_hangman_attempts',
            };
            $fields[$name] = 'privacy:metadata:' . $key;
        }
        $collection->add_database_table('mmogame_hangman_attempts', $fields, 'privacy:metadata:mmogame_hangman_attempts');
        return $collection;
    }

    /**
     * Find accounts linked to attempts within this activity context.
     *
     * @param userlist $userlist Users in this context.
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if (!$context instanceof \core\context\module) {
            return;
        }
        $sql = "SELECT DISTINCT au.instanceid AS userid
                  FROM {mmogame_hangman_attempts} a
                  JOIN {mmogame_aa_users} au ON au.id = a.auserid AND au.mmogameid = a.mmogameid
                  JOIN {mmogame} g ON g.id = a.mmogameid
                  JOIN {course_modules} cm ON cm.instance = g.id AND cm.course = g.course
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {user} u ON u.id = au.instanceid
                 WHERE cm.id = :cm AND g.type = :gametype AND au.kind = :kind AND au.instanceid > 0";
        $userlist->add_from_sql('userid', $sql, [
            'modname' => 'mmogame', 'cm' => $context->instanceid, 'kind' => 'moodle', 'gametype' => 'hangman',
        ]);
    }

    /**
     * Refuse a legacy export without a verified account scope.
     *
     * @param \context $context Activity context.
     * @param int $mmogameid Activity identifier.
     * @param string $model Legacy mode.
     * @param int $auserid Player identifier.
     * @param int $numgame Game period.
     * @param array $path Export path.
     */
    public static function export_type_user_data(
        \context $context,
        int $mmogameid,
        string $model,
        int $auserid,
        int $numgame,
        array $path
    ): void {
        game_provider::require_privacy_implementation();
    }

    /**
     * Reserve erasure across types and shared records for the parent.
     *
     * @param approved_userlist $userlist Users in this context.
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;
        $context = $userlist->get_context();
        if ($userlist->get_component() !== 'mmogametype_hangman' || !$context instanceof \core\context\module) {
            return;
        }
        $cm = get_coursemodule_from_id('mmogame', $context->instanceid);
        if (!$cm || !$DB->record_exists('mmogame', ['id' => $cm->instance, 'course' => $cm->course, 'type' => 'hangman'])) {
            return;
        }
        // Independent subplugin approval cannot authorize deletion of common parent records.
        foreach ($userlist->get_userids() as $userid) {
            $sql = "SELECT 1 FROM {mmogame_hangman_attempts} h
                      JOIN {mmogame_aa_users} a ON a.id = h.auserid AND a.mmogameid = h.mmogameid
                     WHERE h.mmogameid = ? AND a.instanceid = ? AND a.kind = ?";
            if ($DB->record_exists_sql($sql, [$cm->instance, $userid, 'moodle'])) {
                game_provider::require_privacy_implementation();
            }
        }
    }
}
