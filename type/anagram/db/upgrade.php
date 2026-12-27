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
 * Database upgrades for Anagram.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Move legacy Anagram attempts into the type's own store.
 *
 * @param int $oldversion Installed component version.
 * @return bool
 */
function xmldb_mmogametype_anagram_upgrade(int $oldversion): bool {
    global $DB;

    if ($oldversion < 2026121406) {
        $manager = $DB->get_manager();
        if (!$manager->table_exists('mmogame_anagram_attempts')) {
            $manager->install_from_xmldb_file(__DIR__ . '/install.xml');
        }
        if ($manager->table_exists('mmogame_quiz_attempts')) {
            \mmogametype_anagram\local\legacy_attempts::migrate();
        }
        upgrade_plugin_savepoint(true, 2026121406, 'mmogametype', 'anagram');
    }
    return true;
}
