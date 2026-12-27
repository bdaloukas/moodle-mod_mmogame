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

use mod_mmogame\local\selection\mmogame_selection;
use mod_mmogame\local\selection\mmogame_selection_heuristic;
use mod_mmogame\local\selection\mmogame_selection_irt;

/**
 * Additional collaborative questions, independent of the original disagreement measures.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogame_arguegraph_practice {
    /** @var int Maximum number of additional candidate snapshots per session. */
    public const MAX_QUESTIONS = 100;
    /** @var int Bound the number of presentations of a single additional question per pair. */
    public const MAX_PRESENTATIONS = 10;

    /**
     * Freeze available questions at the start of collaboration, retaining original versions.
     *
     * @param \stdClass $game Activity settings.
     * @param array $state Relocated roster.
     * @return array
     */
    public static function pool(\stdClass $game, array $state): array {
        $original = array_column($state['phase1']['bank'], null, 'entryid');
        $usedbyall = null;
        foreach ($state['current'] as $pair) {
            [$left, $right] = $pair['actors'];
            $seen = ($state['initial'][$left] ?? []) + ($state['initial'][$right] ?? []);
            $usedbyall = $usedbyall === null ? $seen : array_intersect_key($usedbyall, $seen);
        }
        $bank = [];
        $bytes = 0;
        foreach (mmogame_collaborative_bank::snapshots($game, array_keys($usedbyall ?? [])) as $q) {
            $id = $q['entryid'];
            $q = $original[$id] ?? $q;
            $size = strlen(json_encode($q, JSON_THROW_ON_ERROR));
            if ($bytes + $size > 1000000) {
                continue;
            }
            $bank[$id] = $q;
            $bytes += $size;
            if (count($bank) >= self::MAX_QUESTIONS) {
                break;
            }
        }
        return $bank;
    }

    /**
     * Initialize a separate, session-local adaptive model from the original individual ballots.
     *
     * @param array $state Collaborative roster.
     * @param array $bank Additional candidate snapshots keyed by entry ID.
     * @param string $algorithm Activity question selection algorithm.
     */
    public static function initialize(array &$state, array $bank, string $algorithm): void {
        if (!$bank) {
            return;
        }
        if (!in_array($algorithm, ['irt', 'heuristic'], true)) {
            throw new \LogicException('Unsupported collaborative selection algorithm');
        }
        $questions = array_column($state['phase1']['bank'], null, 'entryid') + $bank;
        $model = ['algorithm' => $algorithm, 'bank' => $bank, 'theta' => [], 'difficulty' => [], 'stats' => []];
        $abilities = [];
        foreach ($state['initial'] as $actor => $answers) {
            $theta = 0.0;
            foreach ($answers as $id => $answer) {
                $correct = $answer === $questions[$id]['correctid'];
                self::update($model, $theta, $id, $correct);
            }
            $abilities[$actor] = $theta;
        }
        foreach ($state['current'] as $pair) {
            [$left, $right] = $pair['actors'];
            $model['theta'][$pair['station']] = (($abilities[$left] ?? 0.0) + ($abilities[$right] ?? 0.0)) / 2;
        }
        $state['phase2']['practice'] = $model;
    }

    /**
     * Add a single scored observation using the common Rasch update and exposure counters.
     *
     * @param array $model Isolated session model.
     * @param float $theta Ability estimate.
     * @param int $id Question entry ID.
     * @param bool $correct Whether the response was correct.
     */
    private static function update(array &$model, float &$theta, int $id, bool $correct): void {
        $stats = $model['stats'][$id] ?? ['countused' => 0, 'countcorrect' => 0];
        ++$stats['countused'];
        $stats['countcorrect'] += (int)$correct;
        $model['stats'][$id] = $stats;
        if ($model['algorithm'] === 'irt') {
            $difficulty = (float)($model['difficulty'][$id] ?? 0.0);
            mmogame_selection_irt::rasch_step($theta, $difficulty, $correct ? 1.0 : 0.0);
            $model['difficulty'][$id] = $difficulty;
        }
    }

    /**
     * A genuine consensus is one group observation, not two independent learner responses.
     *
     * @param array $state Collaborative roster.
     * @param int $station Station identifier.
     * @param array $question Frozen question.
     * @param int $choice Agreed choice.
     */
    public static function observe(array &$state, int $station, array $question, int $choice): void {
        if (!isset($state['phase2']['practice'])) {
            return;
        }
        $model = &$state['phase2']['practice'];
        $theta = (float)$model['theta'][$station];
        self::update($model, $theta, $question['entryid'], $choice === $question['correctid']);
        $model['theta'][$station] = $theta;
    }

    /**
     * Record a completed extra consensus and its next eligible presentation.
     * The pair clock counts extra consensuses, not individual votes or initial disagreements.
     *
     * @param array $state Collaborative roster.
     * @param array $pair Pair state.
     * @param int $station Station identifier.
     * @param array $question Frozen question.
     * @param int $choice Agreed choice.
     */
    public static function record_consensus(array &$state, array &$pair, int $station, array $question, int $choice): void {
        self::observe($state, $station, $question, $choice);
        $id = $question['entryid'];
        $pair['practiceclock'] = ($pair['practiceclock'] ?? 0) + 1;
        if ($choice === $question['correctid']) {
            unset($pair['practicedue'][$id]);
            return;
        }
        $model = $state['phase2']['practice'];
        $delay = $model['algorithm'] === 'irt' ? mmogame_selection_irt::repeat_delay(
            false,
            (float)($model['difficulty'][$id] ?? 0),
            (float)$model['theta'][$station]
        ) : mmogame_selection_heuristic::repeat_delay(false);
        $pair['practicedue'][$id] = $pair['practiceclock'] + $delay;
    }

    /**
     * Append fresh or previously incorrect practice. Keep the queue unique for original scoring.
     * Reopening an item archives its earlier completed consensus and advances its ballot token.
     *
     * @param array $state Collaborative roster.
     * @param int $station Station identifier.
     */
    public static function extend(array &$state, int $station): void {
        if (!isset($state['phase2']['practice']) || !empty($state['phase2']['teacherstopped'])) {
            return;
        }
        $p = &$state['phase2']['pairs'][$station];
        if (isset($p['withdrawnseat']) || count($p['queue']) !== count($p['agreed'])) {
            return;
        }
        $model = $state['phase2']['practice'];
        [$left, $right] = mmogame_arguegraph_roster::actors($state['current'], $station);
        $initial = ($state['initial'][$left] ?? []) + ($state['initial'][$right] ?? []);
        $fresh = $retry = $due = [];
        foreach ($model['bank'] as $id => $q) {
            if (array_key_exists($id, $initial)) {
                continue;
            }
            $stats = $model['stats'][$id] ?? ['countused' => 0, 'countcorrect' => 0];
            $prior = $p['agreed'][$id] ?? null;
            $history = $p['practicehistory'][$id] ?? [];
            $used = count($history) + (int)($prior !== null);
            $row = ['serialcorrects' => 0, 'counterror' => 0,
                'countused' => $model['algorithm'] === 'irt' ? 0 : $stats['countused'],
                'countcorrect' => $stats['countcorrect'], 'timeerror' => 0,
                'distance' => abs(($model['difficulty'][$id] ?? 0.0) - $model['theta'][$station]),
                'randkey' => mt_rand(0, PHP_INT_MAX)];
            if (!in_array($id, $p['queue'], true)) {
                $fresh[$id] = $row;
            } else if (
                in_array($id, $p['practiceids'] ?? [], true) && $prior !== null && $prior['choice'] !== null &&
                $prior['choice'] !== $q['correctid'] && $used < self::MAX_PRESENTATIONS &&
                array_sum(array_column($history, 'attempts')) + $prior['attempts'] < 1000000
            ) {
                $row['serialcorrects'] = -1;
                $row['counterror'] = $used;
                $row['countused'] = $used;
                $row['countcorrect'] = 0;
                $row['timeerror'] = $p['practicedue'][$id] ?? 0;
                $retry[$id] = $row;
                if ($row['timeerror'] <= ($p['practiceclock'] ?? 0)) {
                    $due[$id] = $row;
                }
            }
        }
        // If there are no fresh questions, do not end the session solely because a retry is not yet due.
        $rows = $due ?: ($fresh ?: $retry);
        if (!$rows) {
            return;
        }
        $order = $model['algorithm'] === 'irt' ? mmogame_selection_irt::RANK_ORDER : mmogame_selection_heuristic::RANK_ORDER;
        $id = array_key_first(mmogame_selection::rank_rows($rows, $order));
        if (isset($retry[$id])) {
            $old = $p['agreed'][$id];
            $p['practicehistory'][$id][] = ['choice' => $old['choice'], 'attempts' => $old['attempts']];
            unset($p['agreed'][$id]);
            $p['queue'] = array_values(array_diff($p['queue'], [$id]));
            $p['practiceids'] = array_values(array_diff($p['practiceids'], [$id]));
            // Old requests for the same entry cannot become valid again on a later presentation.
            $p['attemptbase'] = array_sum(array_column($p['practicehistory'][$id], 'attempts'));
            $p['attempt'] = $p['attemptbase'] + 1;
        }
        $p['queue'][] = $id;
        $p['practiceids'][] = $id;
    }

    /**
     * Return the original disagreement queue, verifying the appended suffix.
     *
     * @param array $pair Pair state.
     * @return array
     */
    public static function disagreements(array $pair): array {
        $ids = $pair['practiceids'] ?? [];
        $n = count($pair['queue']) - count($ids);
        if ($n < 0 || array_slice($pair['queue'], $n) !== $ids || count(array_unique($pair['queue'])) !== count($pair['queue'])) {
            throw new \LogicException('Invalid additional question queue');
        }
        return array_slice($pair['queue'], 0, $n);
    }

    /**
     * Progress for one queue segment. Never expose answer keys during collaboration.
     *
     * @param array $pair Pair state.
     * @param array $ids Segment IDs.
     * @return array
     */
    public static function progress(array $pair, array $ids): array {
        $done = array_intersect_key($pair['agreed'], array_fill_keys($ids, true));
        return ['required' => count($ids), 'completed' => count($done),
            'unresolved' => count(array_filter($done, static fn($a) => $a['choice'] === null))];
    }

    /**
     * Produce a separate pseudonymised final report, including unanswered assigned questions.
     *
     * @param array $state Terminal roster.
     * @return array
     */
    public static function report(array $state): array {
        $result = [];
        foreach ($state['current'] as $i => $pair) {
            $p = $state['phase2']['pairs'][$pair['station']];
            self::disagreements($p);
            $ids = $p['practiceids'] ?? [];
            if (!$ids) {
                continue;
            }
            [$left, $right] = $pair['actors'];
            $seen = ($state['initial'][$left] ?? []) + ($state['initial'][$right] ?? []);
            $items = [];
            foreach ($ids as $id) {
                $q = $state['phase2']['practice']['bank'][$id] ?? null;
                $a = $p['agreed'][$id] ?? null;
                if (!$q || !$a || isset($seen[$id]) || !array_key_exists('choice', $a)) {
                    throw new \LogicException('Invalid additional question result');
                }
                $options = array_column($q['options'], 'id');
                $correct = array_search($q['correctid'], $options, true);
                $choice = $a['choice'] === null ? null : array_search($a['choice'], $options, true);
                if ($correct === false || $choice === false) {
                    throw new \LogicException('Invalid additional choice');
                }
                $item = ['text' => $q['text'], 'options' => array_column($q['options'], 'text'),
                    'correct_choice' => $correct + 1, 'choice' => $choice === null ? null : $choice + 1,
                    'attempts' => $a['attempts'],
                    'resolution' => $a['reason'] ?? ($choice === null ? 'teacher_unresolved' : 'agreed')];
                if (!empty($p['practicehistory'][$id])) {
                    $item['previous'] = [];
                    foreach ($p['practicehistory'][$id] as $prior) {
                        $index = array_search($prior['choice'], $options, true);
                        if ($index === false) {
                            throw new \LogicException('Invalid prior additional choice');
                        }
                        $item['previous'][] = ['choice' => $index + 1, 'attempts' => $prior['attempts']];
                    }
                }
                $items[] = $item;
            }
            $result[] = self::report_row($i + 1, $items);
        }
        return $result;
    }

    /**
     * Validate portable practice items and derive their independent counts.
     *
     * @param int $station Public station ordinal.
     * @param array $items Ordered, pseudonymised question results.
     * @return array
     */
    public static function report_row(int $station, array $items): array {
        if (
            $station < 1 || $station > mmogame_arguegraph_roster::MAX_STATIONS || !array_is_list($items) ||
            !$items || count($items) > self::MAX_QUESTIONS
        ) {
            throw new \LogicException('Invalid additional report');
        }
        $answered = $correct = 0;
        foreach ($items as $item) {
            $fields = ['text', 'options', 'correct_choice', 'choice', 'attempts', 'resolution'];
            if (is_array($item) && array_key_exists('previous', $item)) {
                $fields[] = 'previous';
            }
            if (
                !is_array($item) || array_keys($item) !== $fields ||
                !is_array($item['options']) || !array_is_list($item['options']) || count($item['options']) < 2 ||
                count($item['options']) > 9
            ) {
                throw new \LogicException('Invalid additional report item');
            }
            foreach ([$item['text'], ...$item['options']] as $text) {
                if (!is_string($text) || trim($text) === '' || strlen($text) > 16000 || preg_match('//u', $text) !== 1) {
                    throw new \LogicException('Invalid additional report text');
                }
            }
            $choice = $item['choice'];
            $key = $item['correct_choice'];
            $n = count($item['options']);
            if (
                !is_int($key) || $key < 1 || $key > $n ||
                ($choice !== null && (!is_int($choice) || $choice < 1 || $choice > $n)) ||
                !is_int($item['attempts']) || $item['attempts'] < ($choice === null ? 0 : 1) || $item['attempts'] > 1000000 ||
                !in_array(
                    $item['resolution'],
                    $choice === null ? ['teacher_unresolved', 'stop_current', 'withdrawal_current'] : ['agreed'],
                    true
                )
            ) {
                throw new \LogicException('Invalid additional report outcome');
            }
            if (array_key_exists('previous', $item)) {
                $previous = $item['previous'];
                if (
                    !is_array($previous) || !array_is_list($previous) || !$previous ||
                    count($previous) >= self::MAX_PRESENTATIONS
                ) {
                    throw new \LogicException('Invalid additional retry history');
                }
                $priorattempts = 0;
                foreach ($previous as $prior) {
                    if (
                        !is_array($prior) || array_keys($prior) !== ['choice', 'attempts'] ||
                        !is_int($prior['choice']) || $prior['choice'] < 1 || $prior['choice'] > $n ||
                        $prior['choice'] === $key || !is_int($prior['attempts']) || $prior['attempts'] < 1 ||
                        $prior['attempts'] > 1000000
                    ) {
                        throw new \LogicException('Invalid earlier additional answer');
                    }
                    $priorattempts += $prior['attempts'];
                }
                if ($priorattempts >= 1000000) {
                    throw new \LogicException('Invalid cumulative retry token');
                }
            }
            // An interrupted retry must not erase the earlier completed (incorrect) answer from the denominator.
            $answered += (int)($choice !== null || !empty($item['previous']));
            $correct += (int)($choice === $key);
        }
        return ['station' => $station, 'required' => count($items), 'answered' => $answered, 'correct' => $correct,
            'unresolved' => count($items) - $answered, 'items' => $items];
    }
}
