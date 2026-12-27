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

/**
 * Upgrade existing WordSearch activities without changing their independent boards.
 *
 * @package mmogametype_wordsearch
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */


/**
 * Extend the existing board table for linked wordsearch rounds.
 *
 * @param int $oldversion Previous version.
 * @return bool
 */
function xmldb_mmogametype_wordsearch_upgrade(int $oldversion): bool {
    global $DB;
    if ($oldversion < 2026121524) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('mmogame_wordsearch_attempts');
        $previous = 'timeanswer';
        foreach (['roundid' => 10, 'finishpos' => 2, 'bonus' => 2] as $name => $size) {
            $field = new xmldb_field($name, XMLDB_TYPE_INTEGER, $size, null, XMLDB_NOTNULL, null, '0', $previous);
            if (!$manager->field_exists($table, $field)) {
                $manager->add_field($table, $field);
            }
            $previous = $name;
        }
        $index = new xmldb_index('linkedround', XMLDB_INDEX_NOTUNIQUE, ['mmogameid', 'numgame', 'roundid']);
        if (!$manager->index_exists($table, $index)) {
            $manager->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026121524, 'mmogametype', 'wordsearch');
    }
    return true;
}
