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
use core_external\external_single_structure;
use core_external\external_value;
use mmogametype_anagram\local\station;

/**
 * Single-player board and asynchronous round status.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_attempt extends external_api {
    /**
     * Describe admission and round parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sessionkey' => new external_value(PARAM_ALPHANUM, 'Session key'),
            'avatarid' => new external_value(PARAM_INT, 'Selected avatar or zero', VALUE_DEFAULT, 0),
            'begin' => new external_value(PARAM_BOOL, 'Begin a new round if necessary', VALUE_DEFAULT, true),
        ]);
    }

    /**
     * Open or resume one board. A poll can never start another duel.
     *
     * @param string $sessionkey Player credential.
     * @param int $avatarid Avatar, if chosen.
     * @param bool $begin Request a new round.
     * @return array
     */
    public static function execute(string $sessionkey, int $avatarid = 0, bool $begin = true): array {
        $p = self::validate_parameters(self::execute_parameters(), compact('sessionkey', 'avatarid', 'begin'));
        $avatars = $p['avatarid'] ? [$p['avatarid']] : [];
        return station::run([$p['sessionkey']], $avatars, [], false, $p['begin']);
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
