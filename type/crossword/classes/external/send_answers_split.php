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

namespace mmogametype_crossword\external;

use core_external\external_function_parameters;
use core_external\external_value;
use mmogametype_crossword\local\mmogametype_crossword_split;

/**
 * Submit one word action for a single Split seat.
 *
 * @package mmogametype_crossword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class send_answers_split extends station {
    /**
     * Describe the request.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sessionkey' => new external_value(PARAM_ALPHANUM, 'Seat credential'),
            'attemptkey' => new external_value(PARAM_ALPHANUM, 'Board credential'),
            'revision' => new external_value(PARAM_INT, 'Expected board revision'),
            'word' => new external_value(PARAM_INT, 'Clue index'),
            'action' => new external_value(PARAM_ALPHA, 'check, reveal or next'),
            'answer' => new external_value(PARAM_RAW, 'Proposed text', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Apply the command under the shared game lock.
     *
     * @param string $sessionkey Seat key.
     * @param string $attemptkey Board key.
     * @param int $revision Expected revision.
     * @param int $word Zero-based word index.
     * @param string $action Command.
     * @param string $answer Proposed word.
     * @return array
     */
    public static function execute(
        string $sessionkey,
        string $attemptkey,
        int $revision,
        int $word,
        string $action,
        string $answer = ''
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), compact(
            'sessionkey',
            'attemptkey',
            'revision',
            'word',
            'action',
            'answer'
        ));
        if (
            !in_array($action, ['check', 'reveal', 'next'], true) || $revision < 0 || $word < 0 || $word > 7 ||
            strlen($attemptkey) !== 64 || strlen($answer) > 256
        ) {
            throw new \invalid_parameter_exception('Invalid crossword command');
        }
        return self::run([$params['sessionkey']], static function (mmogametype_crossword_split $game) use ($params): array {
            if ($game->get_state() !== 1) {
                return ['feedback' => '', 'words' => []];
            }
            return $game->move(
                $params['attemptkey'],
                $params['revision'],
                $params['word'],
                $params['action'],
                $params['answer']
            );
        });
    }
}
