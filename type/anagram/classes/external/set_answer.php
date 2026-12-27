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

namespace mmogametype_anagram\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mmogametype_anagram\local\station;

/**
 * Submit a single Anagram word without accepting a client-supplied score or player number.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class set_answer extends external_api {
    /**
     * Describe the submitted tile sequence.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sessionkey' => new external_value(PARAM_ALPHANUM, 'Session key'),
            'attemptkey' => new external_value(PARAM_ALPHANUM, 'Current puzzle key'),
            'order' => new external_multiple_structure(new external_value(PARAM_INT, 'Tile position')),
            'skip' => new external_value(PARAM_BOOL, 'Skip this word', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Check the submission inside the same lock as the read and grade update.
     *
     * @param string $sessionkey Player credential.
     * @param string $attemptkey Current puzzle key.
     * @param int[] $order Permutation of tile positions.
     * @param bool $skip Skip this word.
     * @return array
     */
    public static function execute(string $sessionkey, string $attemptkey, array $order, bool $skip = false): array {
        $p = self::validate_parameters(self::execute_parameters(), compact('sessionkey', 'attemptkey', 'order', 'skip'));
        if (count($p['order']) > 100) {
            throw new \invalid_parameter_exception('Invalid anagram word length');
        }
        $key = $p['sessionkey'];
        unset($p['sessionkey']);
        return station::run([$key], [], [$p], false, false);
    }

    /**
     * Return the common board schema with one player.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return get_attempts_split::execute_returns();
    }
}
