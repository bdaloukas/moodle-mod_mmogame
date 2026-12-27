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

namespace mod_mmogame\local\mode;

/**
 * Pure collaborative phase; all state is persisted by the locked roster store.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogame_arguegraph_phase2 {
    /**
     * State of an active collaborative phase.
     */
    public const ACTIVE = 'collaborative';
    /**
     * State of a completed collaborative phase.
     */
    public const COMPLETE = 'collaborative_complete';

    /**
     * Check whether the collaborative phase is active or complete.
     *
     * @param array $state Current game or round state.
     * @return bool Whether the check succeeds.
     */
    public static function started(array $state): bool {
        return in_array($state['phase'], [self::ACTIVE, self::COMPLETE], true);
    }

    /**
     * Build the per-destination queue from the immutable shared bank and current actors.
     *
     * @param array $state Current game or round state.
     * @param array $bank Additional candidate snapshots.
     * @param string $algorithm Activity selection algorithm.
     */
    public static function start(array $state, array $bank = [], string $algorithm = 'heuristic'): array {
        if ($state['phase'] !== 'relocated' || isset($state['phase2'])) {
            throw new \LogicException('Collaborative phase already started or seating not released');
        }
        $pairs = [];
        foreach ($state['current'] as $pair) {
            [$left, $right] = $pair['actors'];
            $queue = [];
            $comparable = 0;
            foreach ($state['phase1']['bank'] as $q) {
                $id = $q['entryid'];
                $a = $state['initial'][$left][$id] ?? null;
                $b = $state['initial'][$right][$id] ?? null;
                $valid = array_column($q['options'], 'id');
                if (!empty($state['phase1']['flexible']) && ($a === null || $b === null)) {
                    if (($a !== null && !in_array($a, $valid, true)) || ($b !== null && !in_array($b, $valid, true))) {
                        throw new \LogicException('Invalid stored initial answer');
                    }
                    continue;
                }
                ++$comparable;
                if (!in_array($a, $valid, true) || !in_array($b, $valid, true)) {
                    throw new \LogicException('Incomplete or invalid stored initial answer');
                }
                if ($a !== $b) {
                    $queue[] = $id;
                }
            }
            $pairs[$pair['station']] = ['queue' => $queue, 'agreed' => [], 'attempt' => 1,
                'pending' => [], 'previous' => []];
            if (!empty($state['phase1']['flexible'])) {
                $pairs[$pair['station']]['comparable'] = $comparable;
            }
        }
        $state['phase2'] = ['pairs' => $pairs];
        $state['phase'] = self::ACTIVE;
        mmogame_arguegraph_practice::initialize($state, $bank, $algorithm);
        self::finish($state);
        ++$state['revision'];
        return $state;
    }

    /**
     * Return the collaborative pair for the specified station.
     *
     * @param array $state Current game or round state.
     * @param int $station Station identifier.
     * @return array Operation result or validated data.
     */
    private static function pair(array $state, int $station): array {
        if (!self::started($state) || !isset($state['phase2']['pairs'][$station])) {
            throw new \LogicException('Collaborative phase or station unavailable');
        }
        return $state['phase2']['pairs'][$station];
    }

    /**
     * Return the frozen question for a question bank entry.
     *
     * @param array $state Current game or round state.
     * @param int $entryid Question bank entry identifier.
     * @return array Operation result or validated data.
     */
    private static function question(array $state, int $entryid): array {
        foreach ($state['phase1']['bank'] as $q) {
            if ($q['entryid'] === $entryid) {
                return $q;
            }
        }
        if (isset($state['phase2']['practice']['bank'][$entryid])) {
            return $state['phase2']['practice']['bank'][$entryid];
        }
        throw new \LogicException('Unknown snapshot question');
    }

    /**
     * Mark the collaborative phase complete when every pair has resolved its queue.
     *
     * @param array $state Current game or round state.
     * @return void
     */
    private static function finish(array &$state): void {
        foreach (array_keys($state['phase2']['pairs']) as $station) {
            mmogame_arguegraph_practice::extend($state, $station);
        }
        foreach ($state['phase2']['pairs'] as $p) {
            if (count($p['agreed']) !== count($p['queue'])) {
                return;
            }
        }
        $state['phase'] = self::COMPLETE;
    }

    /**
     * Teacher ends only the current disagreement, without inventing a final choice.
     *
     * @param array $state Current game or round state.
     * @param int $station Station number.
     * @param int $entryid Question or response entry identifier.
     */
    public static function close_unresolved(array $state, int $station, int $entryid): array {
        if ($state['phase'] !== self::ACTIVE) {
            throw new \LogicException('Collaborative phase unavailable');
        }
        $p = self::pair($state, $station);
        if (($p['queue'][count($p['agreed'])] ?? null) !== $entryid) {
            throw new \LogicException('Stale question');
        }
        // Count completed bilateral ballots; an unfinished ballot is discarded, not scored.
        $p['agreed'][$entryid] = ['choice' => null, 'attempts' => $p['attempt'] - ($p['attemptbase'] ?? 0) - 1];
        $p['pending'] = $p['previous'] = [];
        $p['attempt'] = 1;
        unset($p['attemptbase']);
        $state['phase2']['pairs'][$station] = $p;
        ++$state['revision'];
        self::finish($state);
        return $state;
    }

    /**
     * Atomically finish all remaining disagreements without assigning a final choice.
     *
     * @param array $state Current game or round state.
     */
    public static function stop(array $state): array {
        if ($state['phase'] !== self::ACTIVE) {
            throw new \LogicException('Only active collaboration can be stopped');
        }
        foreach ($state['phase2']['pairs'] as $station => $p) {
            $remaining = array_slice($p['queue'], count($p['agreed']));
            if (!$remaining) {
                continue;
            }
            // Preserve the last unfinished ballot internally; it is not a collective answer.
            $p['stopballot'] = ['entryid' => $remaining[0], 'attempt' => $p['attempt'],
                'pending' => $p['pending'], 'previous' => $p['previous']];
            foreach ($remaining as $index => $id) {
                $p['agreed'][$id] = ['choice' => null,
                    'attempts' => $index === 0 ? $p['attempt'] - ($p['attemptbase'] ?? 0) - 1 : 0,
                    'reason' => $index === 0 ? 'stop_current' : 'stop_not_reached'];
            }
            $p['pending'] = $p['previous'] = [];
            $p['attempt'] = 1;
            unset($p['attemptbase']);
            $state['phase2']['pairs'][$station] = $p;
        }
        $state['phase2']['teacherstopped'] = true;
        ++$state['revision'];
        self::finish($state);
        return $state;
    }

    /**
     * A player leaves an incomplete pair. No substitute actor or fabricated answer.
     *
     * @param array $state Current game or round state.
     * @param int $station Station number.
     * @param int $seat Player seat number.
     */
    public static function withdraw(array $state, int $station, int $seat): array {
        if ($state['phase'] !== self::ACTIVE || !in_array($seat, [1, 2], true)) {
            throw new \LogicException('Invalid withdrawal');
        }
        $p = self::pair($state, $station);
        $remaining = array_slice($p['queue'], count($p['agreed']));
        if (!$remaining || isset($p['withdrawnseat'])) {
            throw new \LogicException('Pair already closed');
        }
        $p['withdrawnseat'] = $seat;
        $p['withdrawalballot'] = ['entryid' => $remaining[0], 'attempt' => $p['attempt'],
            'pending' => $p['pending'], 'previous' => $p['previous']];
        foreach ($remaining as $index => $id) {
            $p['agreed'][$id] = ['choice' => null, 'attempts' => $index === 0 ? $p['attempt'] - ($p['attemptbase'] ?? 0) - 1 : 0,
                'reason' => $index === 0 ? 'withdrawal_current' : 'withdrawal_not_reached'];
        }
        $p['pending'] = $p['previous'] = [];
        $p['attempt'] = 1;
        unset($p['attemptbase']);
        $state['phase2']['pairs'][$station] = $p;
        ++$state['revision'];
        self::finish($state);
        return $state;
    }

    /**
     * Local projection. Extra correctness is disclosed only after a complete bilateral ballot.
     *
     * @param array $state Current game or round state.
     * @param int $station Station number.
     * @param bool $feedback Whether specific explanations are enabled.
     */
    public static function project(array $state, int $station, bool $feedback = false): array {
        $p = self::pair($state, $station);
        $done = count($p['agreed']);
        $entryid = $p['queue'][$done] ?? null;
        $original = mmogame_arguegraph_practice::progress($p, mmogame_arguegraph_practice::disagreements($p));
        $out = $original + [
            'skipped' => ($p['comparable'] ?? count($state['phase1']['bank'])) - $original['required'],
            'teacherstopped' => !empty($state['phase2']['teacherstopped']),
            'question' => null, 'attempt' => $p['attempt'], 'submitted' => [false, false],
            'initialchoices' => [], 'previouschoices' => [], 'lastagreement' => null];
        if (isset($p['practicefeedback'])) {
            $out['practicefeedback'] = $p['practicefeedback'];
            unset($out['practicefeedback']['choices']);
            if ($feedback && isset($p['practicefeedback']['choices'])) {
                $q = self::question($state, $p['practicefeedback']['entryid']);
                $out['practicefeedback']['specificfeedback'] = array_map(
                    static fn($id) => $id === $q['correctid'] ? '' :
                        \mod_mmogame\local\qbank\specific_feedback::for_answer($q['questionid'], $id),
                    $p['practicefeedback']['choices']
                );
            }
        }
        if (isset($p['attemptbase'])) {
            $out['discussionattempt'] = $p['attempt'] - $p['attemptbase'];
        }
        if (isset($p['practiceids'])) {
            $out['practice'] = mmogame_arguegraph_practice::progress($p, $p['practiceids']);
        }
        if (isset($p['withdrawnseat'])) {
            $out['withdrawnseat'] = $p['withdrawnseat'];
        }
        if ($done) {
            $lastid = $p['queue'][$done - 1];
            $q = self::question($state, $lastid);
            $result = $p['agreed'][$lastid];
            $out['lastagreement'] = ['entryid' => $lastid, 'text' => $q['text'],
                'options' => $q['options'], 'choice' => $result['choice'], 'attempts' => $result['attempts'],
                'reason' => $result['reason'] ?? ($result['choice'] === null ? 'teacher_unresolved' : 'agreed')];
        }
        if ($entryid === null) {
            return $out;
        }
        $q = self::question($state, $entryid);
        $actors = mmogame_arguegraph_roster::actors($state['current'], $station);
        $out['question'] = ['entryid' => $entryid, 'text' => $q['text'], 'options' => $q['options']];
        $additional = in_array($entryid, $p['practiceids'] ?? [], true);
        if ($additional) {
            $out['question']['practice'] = true;
            if (isset($p['practicehistory'][$entryid])) {
                $out['question']['retry'] = true;
            }
        }
        foreach ($actors as $slot => $actor) {
            if (!$additional) {
                $out['initialchoices'][] = $state['initial'][$actor][$entryid];
            }
            $out['submitted'][$slot] = isset($p['pending'][$slot]);
        }
        $out['previouschoices'] = $p['previous'];
        return $out;
    }

    /**
     * Current seat, question and attempt are resolved server-side. First submission immutable per attempt.
     *
     * @param array $state Current game or round state.
     * @param int $station Station number.
     * @param int $slot Player slot number.
     * @param int $entryid Question or response entry identifier.
     * @param int $attempt Attempt data.
     * @param int $choice Selected answer.
     * @param bool $feedback Remember the completed ballot for specific feedback.
     */
    public static function vote(
        array $state,
        int $station,
        int $slot,
        int $entryid,
        int $attempt,
        int $choice,
        bool $feedback = false
    ): array {
        if ($state['phase'] !== self::ACTIVE || !in_array($slot, [0, 1], true)) {
            throw new \LogicException('Collaborative voting unavailable');
        }
        $p = self::pair($state, $station);
        if (($p['queue'][count($p['agreed'])] ?? null) !== $entryid || $p['attempt'] !== $attempt) {
            throw new \LogicException('Stale question or discussion attempt');
        }
        $q = self::question($state, $entryid);
        if (!in_array($choice, array_column($q['options'], 'id'), true)) {
            throw new \InvalidArgumentException('Invalid answer option');
        }
        if (isset($p['pending'][$slot])) {
            if ($p['pending'][$slot] !== $choice) {
                throw new \LogicException('Already submitted');
            }
            return $state;
        }
        $p['pending'][$slot] = $choice;
        if (count($p['pending']) === 2) {
            $votes = [$p['pending'][0], $p['pending'][1]];
            $additional = in_array($entryid, $p['practiceids'] ?? [], true);
            if ($additional) {
                // Both ballots are now immutable. Do not expose correctness before both submit.
                $p['practicefeedback'] = ['entryid' => $entryid, 'text' => $q['text'],
                    'correct' => [$votes[0] === $q['correctid'], $votes[1] === $q['correctid']],
                    'agreed' => $votes[0] === $votes[1]];
                if ($feedback) {
                    $p['practicefeedback']['choices'] = $votes;
                }
            }
            if ($votes[0] === $votes[1]) {
                $p['agreed'][$entryid] = ['choice' => $votes[0], 'attempts' => $attempt - ($p['attemptbase'] ?? 0)];
                if ($additional) {
                    mmogame_arguegraph_practice::record_consensus($state, $p, $station, $q, $votes[0]);
                } else {
                    mmogame_arguegraph_practice::observe($state, $station, $q, $votes[0]);
                }
                $p['previous'] = [];
                $p['attempt'] = 1;
                unset($p['attemptbase']);
            } else {
                $p['previous'] = $votes;
                ++$p['attempt'];
            }
            $p['pending'] = [];
        }
        $state['phase2']['pairs'][$station] = $p;
        ++$state['revision'];
        self::finish($state);
        return $state;
    }

    /**
     * Teacher-safe counts, no answer IDs, actor IDs, or correctness.
     *
     * @param array $state Current game or round state.
     */
    public static function summary(array $state): array {
        $out = ['required' => 0, 'completed' => 0, 'completedstations' => 0, 'unresolved' => 0, 'stations' => [],
            'teacherstopped' => !empty($state['phase2']['teacherstopped'])];
        foreach ($state['origin'] as $i => $pair) {
            $p = self::pair($state, $pair['station']);
            $progress = mmogame_arguegraph_practice::progress($p, mmogame_arguegraph_practice::disagreements($p));
            $n = $progress['required'];
            $d = $progress['completed'];
            $out['required'] += $n;
            $out['completed'] += $d;
            $u = $progress['unresolved'];
            $complete = count($p['queue']) === count($p['agreed']);
            $out['unresolved'] += $u;
            $out['completedstations'] += (int)$complete;
            $out['stations'][] = ['number' => $i + 1, 'required' => $n, 'completed' => $d,
                'skipped' => ($p['comparable'] ?? count($state['phase1']['bank'])) - $n, 'unresolved' => $u,
                'entryid' => $p['queue'][count($p['agreed'])] ?? null, 'attempt' => $p['attempt'], 'complete' => $complete,
                'stopped' => isset($p['stopballot'])];
            if (isset($p['practiceids'])) {
                $out['stations'][$i]['practice'] = mmogame_arguegraph_practice::progress($p, $p['practiceids']);
            }
            if (isset($p['withdrawnseat'])) {
                $out['stations'][$i]['withdrawnseat'] = $p['withdrawnseat'];
            }
        }
        return $out;
    }
}
