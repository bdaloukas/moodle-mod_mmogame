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
 * Start a separate board store when the historical Syllable component is already present.
 *
 * @package mmogametype_syllable
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Leave the legacy instance-based records untouched. They are not RC1 attempts.
 *
 * @param int $oldversion Previous version.
 * @return bool
 */
function xmldb_mmogametype_syllable_upgrade(int $oldversion): bool {
    global $DB;
    if ($oldversion < 2026121600) {
        $manager = $DB->get_manager();
        if (!$manager->table_exists('mmogame_syllable_boards')) {
            $manager->install_from_xmldb_file(__DIR__ . '/install.xml');
        }
        upgrade_plugin_savepoint(true, 2026121600, 'mmogametype', 'syllable');
    }
    return true;
}
