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

use core_external\external_api;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mmogametype_crossword\local\mmogametype_crossword_split;
use mmogametype_crossword\local\provider;
use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\legacy_access;
use mod_mmogame\local\mmogame;

/**
 * Shared admission, atomic updates and explicit client response schema for Crossword.
 *
 * @package mmogametype_crossword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class station extends external_api {
    /**
     * Resolve every seat using the parent credential checks before any game mutation.
     *
     * @param array $keys Session credentials, in screen order.
     * @param callable $operation Called once per seat within the transaction.
     * @param bool $poll Do not refresh credentials, create grades or open boards during a status poll.
     * @param string|null $advance Null for individual actions, empty for an open, completed key to advance.
     * @return array
     */
    protected static function run(array $keys, callable $operation, bool $poll = false, ?string $advance = null): array {
        global $DB;
        if (!$keys || count($keys) > 9 || count(array_unique($keys)) !== count($keys)) {
            throw new \invalid_parameter_exception('Invalid station size or duplicate session');
        }
        foreach ($keys as $key) {
            if (!preg_match('/\A[a-f0-9]{64}\z/D', $key)) {
                throw new \invalid_parameter_exception('Invalid station credential');
            }
        }
        $reply = legacy_access::with_session_lock($keys[0], static function ($first) use ($DB, $keys, $operation, $poll, $advance) {
            $db = new mmogame_database_moodle();
            $id = (int)$first->mmogameid;
            legacy_access::require_type($id, 'crossword');
            $actors = [];
            $slots = [];
            foreach ($keys as $key) {
                $actor = mmogame::get_auser_from_sessionkey($db, $key);
                if (
                    !$actor || (int)$actor->mmogameid !== $id || $actor->kind !== $first->kind ||
                    (int)$actor->instanceid !== (int)$first->instanceid || isset($slots[$actor->splitnum]) ||
                    (int)$actor->splitnum < 0 || (int)$actor->splitnum >= 9
                ) {
                    throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
                }
                legacy_access::require_actor($actor);
                $slots[$actor->splitnum] = true;
                $actors[] = $actor;
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                $game = mmogame::create($db, $id);
                if (!$game instanceof mmogametype_crossword_split || !isset(provider::MODES[$game->get_mode()])) {
                    throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
                }
                $mode = $game->get_mode();
                if ($mode !== 'split') {
                    $count = provider::options($game->get_rgame())['seats'];
                    if (
                        max(array_keys($slots)) >= $count ||
                        ($advance !== null && array_keys($slots) !== range(0, $count - 1))
                    ) {
                        throw new \invalid_parameter_exception('Invalid seats for this crossword mode');
                    }
                }
                if (!$poll && $advance !== null) {
                    $game->prepare_round($actors, $advance);
                }
                $boards = [];
                foreach ($actors as $pos => $actor) {
                    if ($poll) {
                        $boards[] = ['feedback' => '', 'words' => []];
                    } else {
                        $game->login_user($actor);
                        $game->get_rgrade((int)$actor->id, true);
                        $boards[] = $operation($game, $pos);
                    }
                }
                [$grades, $ranks, $avatars] = $game->get_selection()->compute_ranks(array_column($actors, 'id'));
                if (count($grades) !== count($actors)) {
                    // A period change can precede this station's first login to the new period.
                    if (!$poll) {
                        throw new \LogicException('A seat is missing its period grade');
                    }
                    $transaction->allow_commit();
                    return ['state' => $game->get_state(), 'period' => $game->get_numgame(), 'boards' => []];
                }
                foreach ($actors as $pos => $actor) {
                    $boards[$pos] += $game->standings((int)$actor->id);
                    $boards[$pos] += [
                        'slot' => (int)$actor->splitnum,
                        'grade' => (int)$grades[$pos],
                        'rank' => (int)$ranks[$pos],
                        'avatar' => $avatars[$pos],
                    ];
                }
                $transaction->allow_commit();
                return ['state' => $game->get_state(), 'period' => $game->get_numgame(), 'boards' => $boards];
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        }, null);
        if ($reply === null) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
        return $reply;
    }

    /**
     * Return only public clue fields, playable board credentials and scores for the requested station.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        $word = new external_single_structure([
            'number' => new external_value(PARAM_INT, 'Clue number'),
            'x' => new external_value(PARAM_INT, 'Column'),
            'y' => new external_value(PARAM_INT, 'Row'),
            'dir' => new external_value(PARAM_INT, '1 across, 2 down'),
            'length' => new external_value(PARAM_INT, 'Cell count'),
            'clue' => new external_value(PARAM_RAW, 'Plain text clue'),
            'result' => new external_value(PARAM_ALPHA, 'Word state'),
            'letters' => new external_value(PARAM_RAW, 'Closed word only'),
        ]);
        $board = new external_single_structure([
            'slot' => new external_value(PARAM_INT, 'Seat number'),
            'avatar' => new external_value(PARAM_TEXT, 'Player avatar'),
            'grade' => new external_value(PARAM_INT, 'Period points'),
            'rank' => new external_value(PARAM_INT, 'Period rank'),
            'feedback' => new external_value(PARAM_ALPHA, 'Last operation'),
            'words' => new external_multiple_structure($word),
            'attemptkey' => new external_value(PARAM_ALPHANUM, 'Board credential', VALUE_OPTIONAL),
            'revision' => new external_value(PARAM_INT, 'Board revision', VALUE_OPTIONAL),
            'round' => new external_value(PARAM_INT, 'Board number', VALUE_OPTIONAL),
            'complete' => new external_value(PARAM_BOOL, 'Board finished', VALUE_OPTIONAL),
            'ready' => new external_value(PARAM_BOOL, 'All linked seats finished', VALUE_OPTIONAL),
            'teamscore' => new external_value(PARAM_INT, 'Points earned together in this round', VALUE_OPTIONAL),
            'finishpos' => new external_value(PARAM_INT, 'Finish order', VALUE_OPTIONAL),
            'place' => new external_value(PARAM_INT, 'Final rank for this race', VALUE_OPTIONAL),
            'challenger' => new external_value(PARAM_BOOL, 'Joined an earlier challenge', VALUE_OPTIONAL),
            'duelround' => new external_value(PARAM_INT, 'Most recently settled local board', VALUE_OPTIONAL),
            'lastscore' => new external_value(PARAM_INT, 'Own settled duel score', VALUE_OPTIONAL),
            'lastbonus' => new external_value(PARAM_INT, 'Exclusive solution bonus', VALUE_OPTIONAL),
            'lastrival' => new external_value(PARAM_INT, 'Other settled duel score', VALUE_OPTIONAL),
            'score' => new external_value(PARAM_INT, 'Board points', VALUE_OPTIONAL),
            'alphabet' => new external_value(PARAM_ALPHA, 'Keyboard language', VALUE_OPTIONAL),
        ]);
        return new external_single_structure([
            'state' => new external_value(PARAM_INT, 'Teacher control'),
            'period' => new external_value(PARAM_INT, 'Current period'),
            'boards' => new external_multiple_structure($board),
        ]);
    }
}
