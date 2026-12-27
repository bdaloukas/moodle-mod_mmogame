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

namespace mmogametype_wordsearch\privacy;

use core_privacy\local\metadata\collection;
use mod_mmogame\privacy\mmogametype_provider;

/**
 * WordSearch metadata. Account exports and approved erasure belong to the parent.
 *
 * @package mmogametype_wordsearch
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider implements \core_privacy\local\metadata\provider, mmogametype_provider {
    /**
     * Declare WordSearch board data.
     * @param collection $collection Privacy metadata collection.
     */
    public static function get_metadata(collection $collection): collection {
        $fields = [];
        foreach (
            ['id', 'mmogameid', 'numgame', 'auserid', 'numattempt', 'attemptkey', 'layout', 'revision',
                'mistakes', 'grade', 'timestart', 'timeanswer', 'roundid', 'finishpos', 'bonus'] as $name
        ) {
            $fields[$name] = 'privacy:metadata:board:' . $name;
        }
        $collection->add_database_table('mmogame_wordsearch_attempts', $fields, 'privacy:metadata:board');
        return $collection;
    }

    /**
     * The unscoped legacy callback cannot authorise private exports.
     * @param \context $context Context.
     * @param int $mmogameid Activity.
     * @param string $model Mode.
     * @param int $auserid Actor.
     * @param int $numgame Period.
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
        \mod_mmogame\privacy\provider::require_privacy_implementation();
    }
}
