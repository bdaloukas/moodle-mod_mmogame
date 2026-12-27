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

namespace mmogametype_crossword\privacy;

use core_privacy\local\metadata\collection;
use mmogametype_crossword\local\provider as game;
use mod_mmogame\privacy\mmogametype_provider;

/**
 * Declare all board fields. The activity owns account discovery, approval, export and deletion.
 *
 * @package mmogametype_crossword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider implements \core_privacy\local\metadata\provider, mmogametype_provider {
    /**
     * Describe the board table without granting access to the board key or layout.
     *
     * @param collection $collection Privacy metadata collection.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $base = 'privacy:metadata:' . game::TABLE;
        $fields = ['id', 'mmogameid', 'numgame', 'auserid', 'numattempt', 'attemptkey',
            'revision', 'layout', 'timestart', 'timeanswer', 'grade', 'roundid', 'finishpos', 'bonus'];
        $columns = [];
        foreach ($fields as $field) {
            $columns[$field] = $base . ':' . $field;
        }
        $collection->add_database_table(game::TABLE, $columns, $base);
        return $collection;
    }

    /**
     * The old unscoped export cannot establish ownership on a shared device.
     *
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
