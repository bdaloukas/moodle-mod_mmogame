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
 * Read or create Anagram Split boards.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_attempts_split extends external_api {
    /**
     * Describe the request.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sessionkeys' => new external_multiple_structure(new external_value(PARAM_ALPHANUM, 'Session key')),
            'avatarids' => new external_multiple_structure(new external_value(PARAM_INT, 'Avatar ID'), '', VALUE_DEFAULT, []),
            'advance' => new external_value(PARAM_ALPHANUM, 'Completed word token', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Resume one or more slots at the same station.
     *
     * @param array $sessionkeys Local session keys.
     * @param array $avatarids Optional avatar IDs.
     * @param string $advance Completed word token to advance once.
     * @return array
     */
    public static function execute(array $sessionkeys, array $avatarids = [], string $advance = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), compact('sessionkeys', 'avatarids', 'advance'));
        return station::run($params['sessionkeys'], $params['avatarids'], [], true, true, $params['advance']);
    }

    /**
     * Only shuffled tiles are available for an unanswered puzzle.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        $attempt = new external_single_structure([
            'attemptkey' => new external_value(PARAM_ALPHANUM, 'Opaque attempt key'),
            'number' => new external_value(PARAM_INT, 'Attempt number'),
            'definition' => new external_value(PARAM_RAW, 'Plain text clue'),
            'tip' => new external_value(PARAM_RAW, 'Optional clue from general feedback'),
            'letters' => new external_multiple_structure(new external_value(PARAM_RAW, 'One grapheme')),
            'tileids' => new external_multiple_structure(new external_value(PARAM_INT, 'Station tile'), '', VALUE_OPTIONAL),
            'difficulty' => new external_value(PARAM_INT, 'Difficulty rank'),
        ]);
        $duel = new external_single_structure([
            'total' => new external_value(PARAM_INT, 'Round length'),
            'done' => new external_value(PARAM_INT, 'Answered words'),
            'mine' => new external_value(PARAM_INT, 'Personal round points'),
            'other' => new external_value(PARAM_INT, 'Opponent points for played positions or -1 while waiting'),
            'avatar' => new external_value(PARAM_TEXT, 'Opponent avatar when available'),
        ], 'Asynchronous round', VALUE_OPTIONAL);
        $player = new external_single_structure([
            'duel' => $duel,
            'recent' => clone $duel,
            'avatar' => new external_value(PARAM_TEXT, 'Avatar file'),
            'grade' => new external_value(PARAM_INT, 'Points'),
            'rank' => new external_value(PARAM_INT, 'Rank'),
            'mastered' => new external_value(PARAM_INT, 'Distinct words currently mastered'),
            'result' => new external_value(PARAM_ALPHA, 'Public result or waiting status'),
            'solution' => new external_value(PARAM_RAW, 'Completed or skipped word only'),
            'attempts' => new external_multiple_structure($attempt),
        ]);
        $ballot = [
            'number' => new external_value(PARAM_INT, 'Station word number'),
            'round' => new external_value(PARAM_INT, 'Ballot number for this word'),
            'done' => new external_value(PARAM_INT, 'Players who have submitted a proposal'),
            'proposals' => new external_multiple_structure(new external_single_structure([
                'order' => new external_multiple_structure(new external_value(PARAM_INT, 'Tile position')),
                'word' => new external_value(PARAM_RAW, 'Previous proposal or empty for a pass'),
            ]), 'Proposals from the last undecided ballot'),
            'answer' => new external_value(PARAM_RAW, 'Selected word when closed'),
            'result' => new external_value(PARAM_ALPHA, 'Final team outcome'),
            'token' => new external_value(PARAM_ALPHANUM, 'Advance token when closed'),
            'solution' => new external_value(PARAM_RAW, 'Solution on completion only'),
        ];
        return new external_single_structure([
            'state' => new external_value(PARAM_INT, 'Waiting, playing or results'),
            'numgame' => new external_value(PARAM_INT, 'Period'),
            'countqueries' => new external_value(PARAM_INT, 'Playable bank size'),
            'players' => new external_multiple_structure($player),
            'required' => new external_value(PARAM_INT, 'Players needed to resume a shared word', VALUE_OPTIONAL),
            'teamscore' => new external_value(PARAM_INT, 'Words solved by this station in this period', VALUE_OPTIONAL),
            'teamscores' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Total points for this team'),
                'Points per team in this period',
                VALUE_OPTIONAL
            ),
            'teamrace' => new external_single_structure([
                'number' => new external_value(PARAM_INT, 'Word number at this station'),
                'revision' => new external_value(PARAM_INT, 'Latest accepted move'),
                'teams' => new external_multiple_structure(new external_single_structure([
                    'seats' => new external_multiple_structure(new external_value(PARAM_INT, 'Team member seat')),
                    'finished' => new external_value(PARAM_BOOL, 'Team has submitted'),
                    'order' => new external_multiple_structure(new external_value(PARAM_INT, 'Placed tile')),
                    'votes' => new external_multiple_structure(new external_value(PARAM_INT, 'Seat requesting a pass')),
                    'answer' => new external_value(PARAM_RAW, 'Submitted word when both teams finish'),
                    'result' => new external_value(PARAM_ALPHA, 'Outcome when both teams finish'),
                ])),
                'token' => new external_value(PARAM_ALPHANUM, 'Advance token when both teams finish'),
                'solution' => new external_value(PARAM_RAW, 'Solution on completion only'),
            ], 'Team race progress', VALUE_OPTIONAL),
            'coop' => new external_single_structure([
                'number' => new external_value(PARAM_INT, 'Shared word number'),
                'revision' => new external_value(PARAM_INT, 'Last accepted update'),
                'order' => new external_multiple_structure(new external_value(PARAM_INT, 'Placed tile')),
                'votes' => new external_multiple_structure(new external_value(PARAM_INT, 'Seat requesting a pass')),
                'mistakes' => new external_value(PARAM_INT, 'Unsuccessful full attempts'),
                'token' => new external_value(PARAM_ALPHANUM, 'Advance token when closed'),
                'solution' => new external_value(PARAM_RAW, 'Revealed answer when closed'),
                'skipped' => new external_value(PARAM_BOOL, 'Unanimous pass'),
            ], 'Cooperative word progress', VALUE_OPTIONAL),
            'unanimity' => new external_single_structure($ballot, 'Unanimous team decision', VALUE_OPTIONAL),
            'majority' => new external_single_structure($ballot + [
                'threshold' => new external_value(PARAM_INT, 'Number of matching votes required'),
                'support' => new external_value(PARAM_INT, 'Votes for the winning choice, zero while open'),
            ], 'Majority team decision', VALUE_OPTIONAL),
            'relay' => new external_single_structure([
                'number' => new external_value(PARAM_INT, 'Station word number'),
                'seat' => new external_value(PARAM_INT, 'Active seat or the next starter on completion'),
                'done' => new external_value(PARAM_INT, 'Turns already taken for this word'),
                'last' => new external_value(PARAM_ALPHA, 'Most recent outcome, without the submitted word'),
                'token' => new external_value(PARAM_ALPHANUM, 'Advance token when the word is closed'),
                'solution' => new external_value(PARAM_RAW, 'Accepted answer or solution after all turns'),
            ], 'Shared relay progress', VALUE_OPTIONAL),
            'race' => new external_single_structure([
                'number' => new external_value(PARAM_INT, 'Word number at this station'),
                'done' => new external_value(PARAM_INT, 'Submitted moves'),
                'token' => new external_value(PARAM_ALPHANUM, 'Advance token only after all have played'),
                'solution' => new external_value(PARAM_RAW, 'Word revealed only after all have played'),
            ], 'Shared word progress', VALUE_OPTIONAL),
        ]);
    }
}
