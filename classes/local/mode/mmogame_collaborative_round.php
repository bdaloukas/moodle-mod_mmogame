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
 * Pure decision logic for local collaborative modes.
 *
 * @package mod_mmogame
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @copyright 2026 Vasilis Daloukas
 */

namespace mod_mmogame\local\mode;

/**
 * A serialisable round state. Store and mutate it on the server only.
 * Persistence, access control, locks and grading belong to the caller.
 */
final class mmogame_collaborative_round {
    /**
     * Identifier of the majority voting mode.
     */
    public const MAJORITY = 'majority';
    /**
     * Identifier of the unanimity voting mode.
     */
    public const UNANIMITY = 'unanimity';
    /**
     * Initial independent voting phase.
     */
    public const INITIAL = 'initial';
    /**
     * Discussion phase of a voting round.
     */
    public const DISCUSSION = 'discussion';
    /**
     * Round state after agreement.
     */
    public const AGREED = 'agreed';
    /**
     * Closed round state.
     */
    public const CLOSED = 'closed';

    /**
     * Create a round with a fixed set of players and valid answer IDs.
     *
     * @param int[] $playerids Positive unique player IDs (not device IDs).
     * @param int[] $answerids Positive unique answer IDs for the common question.
     * @param string $mode Decision rule.
     * @return array Server-side state.
     */
    public static function create(array $playerids, array $answerids, string $mode): array {
        if (!in_array($mode, [self::MAJORITY, self::UNANIMITY], true)) {
            throw new \InvalidArgumentException('Unknown collaborative mode');
        }
        if (count($playerids) < 2 || count($playerids) > 4 || count($answerids) < 2) {
            throw new \InvalidArgumentException('Expected 2–4 players and at least two answer options');
        }
        self::validate_ids($playerids);
        self::validate_ids($answerids);
        $votes = array_fill_keys($playerids, null);
        return [
            'mode' => $mode,
            'players' => array_values($playerids),
            'answers' => array_values($answerids),
            'phase' => self::INITIAL,
            'initial' => $votes,
            'current' => $votes,
            'result' => null,
            'revision' => 0,
        ];
    }

    /**
     * Validate that IDs are positive integers and unique.
     *
     * @param int[] $ids
     */
    private static function validate_ids(array $ids): void {
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new \InvalidArgumentException('IDs must be positive integers');
            }
        }
        if (count(array_unique($ids)) !== count($ids)) {
            throw new \InvalidArgumentException('Duplicate IDs');
        }
    }

    /**
     * Return the threshold fixed by the rule and size of the group.
     * @param int $count Number of players.
     * @param string $mode Decision rule.
     * @return int
     */
    public static function threshold(int $count, string $mode): int {
        if ($count < 2 || $count > 4 || !in_array($mode, [self::MAJORITY, self::UNANIMITY], true)) {
            throw new \InvalidArgumentException('Invalid group size or mode');
        }
        return $mode === self::UNANIMITY ? $count : intdiv($count, 2) + 1;
    }

    /**
     * Submit or revise a response. Initial responses are immutable once submitted.
     * No decision is accepted until every player has submitted an initial answer.
     * The caller must persist the resulting state atomically.
     *
     * @param array $state Trusted server-side round state.
     * @param int $playerid Authenticated player ID.
     * @param int $answerid Selected answer ID.
     * @return array Updated state.
     */
    public static function submit(array $state, int $playerid, int $answerid): array {
        if (!array_key_exists($playerid, $state['current']) || !in_array($answerid, $state['answers'], true)) {
            throw new \InvalidArgumentException('Invalid player or answer');
        }
        if ($state['phase'] === self::AGREED || $state['phase'] === self::CLOSED) {
            // Harmless retry of the latest accepted response; no further edits.
            if ($state['current'][$playerid] === $answerid) {
                return $state;
            }
            throw new \LogicException('The round is already closed');
        }
        if ($state['phase'] === self::INITIAL && $state['initial'][$playerid] !== null) {
            if ($state['initial'][$playerid] === $answerid) {
                return $state;
            }
            throw new \LogicException('Initial response is already submitted');
        }
        if ($state['current'][$playerid] === $answerid) {
            return $state;
        }
        if ($state['phase'] === self::INITIAL) {
            $state['initial'][$playerid] = $answerid;
        }
        $state['current'][$playerid] = $answerid;
        ++$state['revision'];
        if (in_array(null, $state['initial'], true)) {
            return $state;
        }
        $counts = array_count_values($state['current']);
        $threshold = self::threshold(count($state['players']), $state['mode']);
        foreach ($counts as $candidate => $count) {
            if ($count >= $threshold) {
                $state['phase'] = self::AGREED;
                $state['result'] = (int)$candidate;
                return $state;
            }
        }
        $state['phase'] = self::DISCUSSION;
        return $state;
    }

    /**
     * Explicitly end an unresolved round without inventing a collective answer.
     * The teacher-controlled termination mechanism must authorise this call.
     * @param array $state Server-side state.
     * @return array
     */
    public static function close_unresolved(array $state): array {
        if ($state['phase'] === self::INITIAL || $state['phase'] === self::DISCUSSION) {
            $state['phase'] = self::CLOSED;
            ++$state['revision'];
        }
        return $state;
    }

    /**
     * Project state for the shared display. Initial choices remain hidden until
     * all participants have answered. No correctness or grading is returned.
     * @param array $state Trusted server-side state.
     * @return array Public view, without initial choices during initial phase.
     */
    public static function display_state(array $state): array {
        $complete = !in_array(null, $state['initial'], true);
        return [
            'phase' => $state['phase'],
            'submitted' => array_map(static function ($answer): bool {
                return $answer !== null;
            }, $state['initial']),
            'current' => $complete ? $state['current'] : null,
            'result' => $state['result'],
            'revision' => $state['revision'],
        ];
    }
}
