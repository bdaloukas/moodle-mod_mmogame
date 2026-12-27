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
 * Submit one or more Anagram Split moves.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class send_answers_split extends external_api {
    /**
     * A move consists of positions, never client-supplied scores or words.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sessionkeys' => new external_multiple_structure(new external_value(PARAM_ALPHANUM, 'Session key')),
            'answers' => new external_multiple_structure(new external_single_structure([
                'slot' => new external_value(PARAM_INT, 'Zero-based position in this request'),
                'attemptkey' => new external_value(PARAM_ALPHANUM, 'Current attempt key'),
                'order' => new external_multiple_structure(new external_value(PARAM_INT, 'Tile position')),
                'skip' => new external_value(PARAM_BOOL, 'Skip this word', VALUE_DEFAULT, false),
            ])),
        ]);
    }

    /**
     * Submit moves atomically, each bound to the corresponding session and active puzzle.
     *
     * @param array $sessionkeys Local session keys.
     * @param array $answers Submitted moves.
     * @return array
     */
    public static function execute(array $sessionkeys, array $answers): array {
        $params = self::validate_parameters(self::execute_parameters(), compact('sessionkeys', 'answers'));
        $moves = [];
        foreach ($params['answers'] as $action) {
            $pos = $action['slot'];
            if (isset($moves[$pos]) || !isset($params['sessionkeys'][$pos]) || count($action['order']) > 100) {
                throw new \invalid_parameter_exception('Invalid anagram move');
            }
            $moves[$pos] = $action;
        }
        if (!$moves) {
            throw new \invalid_parameter_exception('Missing anagram moves');
        }
        return station::run($params['sessionkeys'], [], $moves);
    }

    /**
     * Use the same board format after a submission.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return get_attempts_split::execute_returns();
    }
}
