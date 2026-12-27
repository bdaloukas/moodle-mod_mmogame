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
 * Start or resume the station and poll teacher state.
 *
 * @package mmogametype_crossword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_attempts_split extends station {
    /**
     * Describe the request.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sessionkeys' => new external_value(PARAM_TEXT, 'Comma-separated seat credentials'),
            'avatarids' => new external_value(PARAM_TEXT, 'Comma-separated avatars', VALUE_DEFAULT, ''),
            'paletteid' => new external_value(PARAM_INT, 'Selected palette', VALUE_DEFAULT, 0),
            'statusonly' => new external_value(PARAM_BOOL, 'Poll state and scores only', VALUE_DEFAULT, false),
            'advance' => new external_value(PARAM_ALPHANUM, 'Completed first board for joint advance', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Validate station configuration before processing any board.
     *
     * @param string $sessionkeys Credentials.
     * @param string $avatarids Avatar choices in the same order.
     * @param int $paletteid Optional shared palette.
     * @param bool $statusonly Never create a board on a poll.
     * @param string $advance Completed board key when advancing the whole station.
     * @return array
     */
    public static function execute(
        string $sessionkeys,
        string $avatarids = '',
        int $paletteid = 0,
        bool $statusonly = false,
        string $advance = ''
    ): array {
        global $DB;
        $params = self::validate_parameters(self::execute_parameters(), compact(
            'sessionkeys',
            'avatarids',
            'paletteid',
            'statusonly',
            'advance'
        ));
        $keys = explode(',', $params['sessionkeys']);
        $ids = $params['avatarids'] === '' ? [] : explode(',', $params['avatarids']);
        if (
            ($ids && count($ids) !== count($keys)) || count($ids) !== count(array_unique($ids)) ||
            ($advance !== '' && (strlen($advance) !== 64 || $ids || $paletteid || $statusonly)) ||
            ($statusonly && ($ids || $paletteid)) || count($ids) > 9
        ) {
            throw new \invalid_parameter_exception('Invalid station choices');
        }
        foreach ($ids as $id) {
            if (!preg_match('/\A[1-9][0-9]{0,9}\z/D', $id) || !$DB->record_exists('mmogame_aa_avatars', ['id' => $id])) {
                throw new \invalid_parameter_exception('Invalid avatar');
            }
        }
        if ($paletteid && !$DB->record_exists('mmogame_aa_colorpalettes', ['id' => $paletteid])) {
            throw new \invalid_parameter_exception('Invalid palette');
        }
        $open = static function (mmogametype_crossword_split $game, int $pos) use ($ids, $paletteid): array {
            $fields = [];
            if ($ids) {
                $fields['avatarid'] = (int)$ids[$pos];
            }
            if ($paletteid) {
                $fields['colorpaletteid'] = $paletteid;
            }
            if ($fields) {
                $game->get_qbank()->update_grades($game->get_auserid(), 0, 0, $fields);
            }
            if ($game->get_state() !== 1) {
                return ['feedback' => '', 'words' => []];
            }
            return $game->open_board();
        };
        return self::run($keys, $open, $statusonly, $params['advance']);
    }
}
