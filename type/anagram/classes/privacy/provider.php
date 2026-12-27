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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mmogametype_anagram\privacy;

use core_privacy\local\metadata\collection;

/**
 * Metadata and approved private projection for Anagram attempts.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider implements \core_privacy\local\metadata\provider {
    /**
     * Declare the parent identity link and all Anagram attempt fields.
     *
     * @param collection $collection Privacy metadata collection.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_subsystem_link('mod_mmogame', [], 'privacy:metadata:mmogame');
        $tables = [
            'mmogame_anagram_attempts' => [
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
                'mmogame_anagram_attempts',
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
}
