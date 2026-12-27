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
 * Synthetic PWN fixtures for browser acceptance tests.
 *
 * @package mmogametype_pwn
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Generate a playable PWN activity without a question bank.
 */
class mmogametype_pwn_generator extends component_generator_base {
    /**
     * Create an enabled, initially stopped game.
     *
     * @param array|stdClass $record Course shortname, name and mode.
     * @return stdClass Created activity.
     */
    public function create_browser_game($record): stdClass {
        global $DB;
        $record = (array)$record;
        $course = $DB->get_record('course', ['shortname' => $record['course']], '*', MUST_EXIST);
        $mode = $record['mode'];
        if (!array_key_exists($mode, \mod_mmogame\local\type_registry::get('pwn')->modes())) {
            throw new \coding_exception('Unsupported PWN fixture mode.');
        }
        return $this->datagenerator->create_module('mmogame', [
            'course' => $course->id,
            'name' => $record['name'],
            'qbank' => '',
            'pin' => 123456,
            'numgame' => 1,
            'type' => 'pwn',
            'mode' => $mode,
            'typepwn_sequence' => 1,
            'typemode' => 'pwn-' . $mode,
            'kinduser' => 'moodle',
            'selection' => 'heuristic',
            'enabled' => 1,
            'language' => 'en',
        ]);
    }
}
