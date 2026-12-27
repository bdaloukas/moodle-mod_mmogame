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
 * Anagram callbacks.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Return the modes implemented by this game.
 *
 * @return array
 */
function mmogametype_anagram_get_modes(): array {
    return array_map(static fn($mode) => $mode->name, (new \mmogametype_anagram\local\provider())->modes());
}

/**
 * Compatibility form callback delegating to the installed type provider.
 *
 * @param object $mform Activity settings form.
 */
function mmogametype_anagram_definition(object $mform): void {
    (new \mmogametype_anagram\local\provider())->define_form($mform);
}
