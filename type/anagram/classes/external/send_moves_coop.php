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
 * Submit ordered moves for one Split Coop station.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class send_moves_coop extends external_api {
    /**
     * Bind an ordered move list to the last observed board.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sessionkeys' => new external_multiple_structure(new external_value(PARAM_ALPHANUM, 'Session key')),
            'revision' => new external_value(PARAM_INT, 'Expected board revision'),
            'actions' => new external_multiple_structure(new external_single_structure([
                'slot' => new external_value(PARAM_INT, 'Zero-based seat'),
                'attemptkey' => new external_value(PARAM_ALPHANUM, 'Seat key for the current word'),
                'action' => new external_value(PARAM_ALPHA, 'pick, undo, vote or unvote'),
                'tile' => new external_value(PARAM_INT, 'Station tile for a pick', VALUE_DEFAULT, -1),
            ])),
        ]);
    }

    /**
     * Commit the whole batch or leave the station untouched.
     *
     * @param array $sessionkeys Station session keys.
     * @param int $revision Last observed revision.
     * @param array $actions Ordered input events.
     * @return array
     */
    public static function execute(array $sessionkeys, int $revision, array $actions): array {
        $params = self::validate_parameters(self::execute_parameters(), compact('sessionkeys', 'revision', 'actions'));
        if (!$params['actions'] || count($params['actions']) > 100 || $params['revision'] < 0) {
            throw new \invalid_parameter_exception('Invalid cooperative move list');
        }
        $keys = $params['sessionkeys'];
        unset($params['sessionkeys']);
        return station::run($keys, [], $params);
    }

    /**
     * Use the shared board contract.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return get_attempts_split::execute_returns();
    }
}
