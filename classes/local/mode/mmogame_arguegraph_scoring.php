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
 * Read-only scoring of a completed ArgueGraph session using the immutable bank snapshot.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogame_arguegraph_scoring {
    /**
     * Reject an invalid or incomplete scoring state.
     *
     * @param bool $valid Whether the required condition holds.
     * @return void
     */
    private static function ensure(bool $valid): void {
        if (!$valid) {
            throw new \LogicException('Invalid or incomplete final scoring state');
        }
    }

    /**
     * Local feedback after global completion; station number must come from the authenticated roster.
     *
     * @param array $state Current game or round state.
     * @param int $number Number used by the operation.
     * @param bool $feedback Whether specific explanations are enabled.
     */
    public static function station_feedback(array $state, int $number, bool $feedback = false): array {
        $scores = self::calculate($state, true);
        $pair = $scores['pairs'][$number - 1] ?? null;
        self::ensure(is_array($pair) && $pair['station'] === $number);
        $players = array_column($scores['players'], null, 'player');
        $local = [];
        foreach (['left', 'right'] as $side) {
            $p = $players[$pair[$side]];
            $local[] = array_intersect_key($p, array_flip(['player', 'initialcorrect', 'finalcorrect', 'change', 'unresolved',
                'finalanswered', 'initialanswered', 'comparable']));
        }
        $responses = [];
        foreach ($scores['responses'] as $row) {
            if ($row['station'] === $number) {
                $responses[$row['question']][$row['seat']] = $row;
            }
        }
        $items = [];
        foreach ($state['phase1']['bank'] as $i => $q) {
            $rows = $responses[$i + 1];
            $l = $rows['L'];
            $r = $rows['R'];
            self::ensure($l['final_choice'] === $r['final_choice']);
            if ($l['initial_choice'] === null && $r['initial_choice'] === null) {
                continue;
            }
            $items[] = ['question' => $i + 1, 'text' => $q['text'],
                'options' => array_column($q['options'], 'text'),
                'correct_choice' => array_search($q['correctid'], array_column($q['options'], 'id'), true) + 1,
                'initial_choices' => [$l['initial_choice'], $r['initial_choice']],
                'final_choice' => $l['final_choice'], 'skipped' => $l['skipped'],
                'attempts' => $l['attempts'], 'resolution' => $l['resolution']];
            if ($feedback) {
                $index = array_key_last($items);
                $choices = array_unique(array_filter([$l['initial_choice'], $r['initial_choice'], $l['final_choice']]));
                foreach ($choices as $choice) {
                    $id = $q['options'][$choice - 1]['id'];
                    if ($id !== $q['correctid']) {
                        $message = \mod_mmogame\local\qbank\specific_feedback::for_answer($q['questionid'], $id);
                        if ($message !== '') {
                            $items[$index]['specificfeedback'][] = ['choice' => $choice, 'text' => $message];
                        }
                    }
                }
            }
        }
        $result = ['questions' => $scores['questions'], 'players' => $local,
            'groupcorrect' => $pair['finalcorrect'], 'groupanswered' => $pair['finalanswered'], 'items' => $items,
            'teacherstopped' => $scores['teacherstopped']];
        if (!empty($scores['flexible'])) {
            $result['flexible'] = true;
        }
        foreach ($scores['practice'] ?? [] as $practice) {
            if ($practice['station'] === $number) {
                $result['practice'] = $practice;
                if ($feedback) {
                    $station = $state['current'][$number - 1]['station'];
                    $ids = $state['phase2']['pairs'][$station]['practiceids'];
                    foreach ($result['practice']['items'] as $i => &$item) {
                        $q = $state['phase2']['practice']['bank'][$ids[$i]];
                        $choices = array_unique(array_filter([
                            $item['choice'], ...array_column($item['previous'] ?? [], 'choice'),
                        ]));
                        foreach ($choices as $choice) {
                            $id = $q['options'][$choice - 1]['id'];
                            if ($id !== $q['correctid']) {
                                $message = \mod_mmogame\local\qbank\specific_feedback::for_answer($q['questionid'], $id);
                                if ($message !== '') {
                                    $item['specificfeedback'][] = ['choice' => $choice, 'text' => $message];
                                }
                            }
                        }
                    }
                    unset($item);
                }
            }
        }
        if ($pair['withdrawn_seat']) {
            $result['withdrawnseat'] = $pair['withdrawn_seat'];
        }
        return $result;
    }

    /**
     * Initialise the score and transition counters.
     *
     * @return array Operation result or validated data.
     */
    private static function counts(): array {
        return ['initialcorrect' => 0, 'finalcorrect' => 0, 'finalanswered' => 0, 'unresolved' => 0, 'wrong_to_correct' => 0,
            'correct_to_wrong' => 0, 'correct_to_correct' => 0, 'wrong_to_wrong' => 0];
    }

    /**
     * Accumulate initial and final correctness and transition counts.
     *
     * @param array $counts Score counters to update.
     * @param bool $before Initial answer correctness.
     * @param bool|null $after Final answer correctness, or null when unresolved.
     * @return void
     */
    private static function add(array &$counts, bool $before, ?bool $after): void {
        $counts['initialcorrect'] += (int)$before;
        if ($after === null) {
            ++$counts['unresolved'];
            return;
        }
        ++$counts['finalanswered'];
        $counts['finalcorrect'] += (int)$after;
        ++$counts[($before ? 'correct' : 'wrong') . '_to_' . ($after ? 'correct' : 'wrong')];
    }

    /**
     * No database writes; caller must authenticate teacher. No raw actor/station IDs or answer keys returned.
     *
     * @param array $state Current game or round state.
     * @param bool $includeresponses Whether to include individual responses.
     */
    public static function calculate(array $state, bool $includeresponses = false): array {
        self::ensure(($state['phase'] ?? '') === mmogame_arguegraph_phase2::COMPLETE);
        $origin = $state['origin'];
        $current = $state['current'];
        $bank = $state['phase1']['bank'];
        $pairs = $state['phase2']['pairs'];
        $practice = mmogame_arguegraph_practice::report($state);
        $n = count($bank);
        $flexible = !empty($state['phase1']['flexible']);
        $extra = $flexible ? ['initialanswered' => 0, 'comparable' => 0] : [];
        $bankkeys = array_column($bank, 'entryid');
        self::ensure($n > 0 && $n <= 100 && array_is_list($bank));
        self::ensure(count($origin) === $state['phase1']['stations'] && count($pairs) === count($origin));
        // Validate that current seats are exactly the recorded permutation, including fixed left players.
        self::ensure($current === mmogame_arguegraph_roster::relocate($origin, $state['solution']['right_for_left']));
        $labels = [];
        foreach ($origin as $i => $p) {
            foreach ($p['actors'] as $slot => $actor) {
                $labels[$actor] = ['player' => 'S' . ($i + 1) . ($slot ? '-R' : '-L'), 'origin' => $i + 1];
                self::ensure(isset($state['initial'][$actor]) && is_array($state['initial'][$actor]) &&
                    array_keys($state['initial'][$actor]) === ($flexible ? array_slice(
                        $bankkeys,
                        0,
                        count($state['initial'][$actor])
                    ) : $bankkeys));
            }
        }
        self::ensure(count($state['initial']) === count($labels));
        $items = $keys = [];
        foreach ($bank as $i => $q) {
            $id = $q['entryid'];
            $valid = array_column($q['options'], 'id');
            self::ensure(is_int($id) && $id > 0 && !isset($keys[$id]) && count($valid) >= 2 &&
                in_array($q['correctid'], $valid, true) && count(array_unique($valid)) === count($valid));
            $keys[$id] = $valid;
            $items[$id] = ['question' => $i + 1, 'entryid' => $id, 'questionid' => $q['questionid'],
                'disagreements' => 0, 'groupcorrect' => 0, 'groupanswered' => 0, 'attempts' => 0] + self::counts() + $extra;
        }
        $players = $groups = $responses = [];
        $total = self::counts() + ['disagreements' => 0, 'attempts' => 0, 'groupcorrect' => 0, 'groupanswered' => 0,
            'retries' => 0] + $extra;
        foreach ($current as $i => $p) {
            $station = $p['station'];
            [$left, $right] = $p['actors'];
            $pair = $pairs[$station] ?? null;
            self::ensure(is_array($pair) && $pair['pending'] === [] && $pair['previous'] === []);
            self::ensure(count($pair['queue']) === count($pair['agreed']));
            $pair['queue'] = mmogame_arguegraph_practice::disagreements($pair);
            $pair['agreed'] = array_intersect_key($pair['agreed'], array_fill_keys($pair['queue'], true));
            $group = ['station' => $i + 1, 'left' => $labels[$left]['player'], 'right' => $labels[$right]['player'],
                'initialcorrect' => 0, 'finalcorrect' => 0, 'finalanswered' => 0, 'unresolved' => 0, 'disagreements' => 0,
                    'attempts' => 0, 'retries' => 0,
                'withdrawn_seat' => $pair['withdrawnseat'] ?? 0] + $extra;
            self::ensure(in_array($group['withdrawn_seat'], [0, 1, 2], true));
            foreach ([$left, $right] as $slot => $actor) {
                $players[$actor] = $labels[$actor] + ['station' => $i + 1, 'seat' => $slot ? 'R' : 'L',
                    'withdrawn' => (int)($group['withdrawn_seat'] === $slot + 1)] + self::counts() + $extra;
            }
            $queue = [];
            foreach ($bank as $q) {
                $id = $q['entryid'];
                $correct = $q['correctid'];
                $a = $state['initial'][$left][$id] ?? null;
                $b = $state['initial'][$right][$id] ?? null;
                self::ensure(($flexible && $a === null || in_array($a, $keys[$id], true)) &&
                    ($flexible && $b === null || in_array($b, $keys[$id], true)));
                $common = $a !== null && $b !== null;
                $different = $common && $a !== $b;
                if ($flexible) {
                    $group['comparable'] += (int)$common;
                    $group['initialanswered'] += (int)($a !== null) + (int)($b !== null);
                }
                $attempts = 0;
                if ($different) {
                    $queue[] = $id;
                    $agreement = $pair['agreed'][$id] ?? null;
                    self::ensure(is_array($agreement) && array_key_exists('choice', $agreement) &&
                        ($agreement['choice'] === null || in_array($agreement['choice'], $keys[$id], true)) &&
                        is_int($agreement['attempts'] ?? null) && $agreement['attempts'] >= (
                            $agreement['choice'] === null ? 0 : 1));
                    $final = $agreement['choice'];
                    $attempts = $agreement['attempts'];
                    $resolution = $final !== null ? 'agreed' : ($agreement['reason'] ?? 'teacher_unresolved');
                    self::ensure(in_array($resolution, ['agreed', 'teacher_unresolved', 'stop_current', 'stop_not_reached',
                        'withdrawal_current', 'withdrawal_not_reached'], true));
                    ++$group['disagreements'];
                    ++$items[$id]['disagreements'];
                } else {
                    self::ensure(!array_key_exists($id, $pair['agreed']));
                    $final = $common ? $a : null;
                    $resolution = $common ? 'initial_agreement' : 'not_comparable';
                }
                $after = $final === null ? null : $final === $correct;
                $group['finalanswered'] += (int)($after !== null);
                $group['unresolved'] += (int)($common && $after === null);
                $items[$id]['groupanswered'] += (int)($after !== null);
                $group['retries'] += max(0, $attempts - 1);
                $group['finalcorrect'] += (int)$after;
                $items[$id]['groupcorrect'] += (int)$after;
                $group['attempts'] += $attempts;
                $items[$id]['attempts'] += $attempts;
                foreach ([$left => $a, $right => $b] as $actor => $choice) {
                    $before = $choice === null ? null : $choice === $correct;
                    if ($flexible) {
                        foreach ([&$players[$actor], &$items[$id], &$total] as &$counts) {
                            $counts['initialanswered'] += (int)($choice !== null);
                            $counts['comparable'] += (int)$common;
                        }
                        unset($counts);
                    }
                    if ($common) {
                        self::add($players[$actor], $before, $after);
                        self::add($items[$id], $before, $after);
                        self::add($total, $before, $after);
                    } else if ($before === true) {
                        ++$players[$actor]['initialcorrect'];
                        ++$items[$id]['initialcorrect'];
                        ++$total['initialcorrect'];
                    }
                    $group['initialcorrect'] += (int)$before;
                    if ($includeresponses) {
                        $responses[] = $labels[$actor] + [
                            'station' => $i + 1, 'seat' => $actor === $left ? 'L' : 'R',
                            'question' => $items[$id]['question'], 'entryid' => $id, 'questionid' => $q['questionid'],
                            'initial_choice' => $choice === null ? null : array_search($choice, $keys[$id], true) + 1,
                            'final_choice' => $final === null ? null : array_search($final, $keys[$id], true) + 1,
                            'initialcorrect' => $before === null ? null : (int)$before, 'finalcorrect' =>
                                $after === null ? null : (int)$after,
                            'changed_choice' => $final === null ? null : (int)($choice !== $final),
                            'unresolved' => (int)($common && $final === null), 'resolution' => $resolution,
                            'withdrawn' => $players[$actor]['withdrawn'],
                            'disagreement' => (int)$different, 'skipped' => (int)($common && !$different),
                            'attempts' => $attempts, 'retries' => max(0, $attempts - 1),
                            'transition' => !$common ? 'not_comparable' : ($after === null ? 'unresolved' : (
                                $before ? 'correct' : 'wrong') . '_to_' . ($after ? 'correct' : 'wrong')),
                        ];
                    }
                }
            }
            self::ensure($queue === $pair['queue'] && count($pair['agreed']) === count($queue));
            $group['skipped'] = ($group['comparable'] ?? $n) - $group['disagreements'];
            if ($flexible && isset($pair['comparable'])) {
                self::ensure($pair['comparable'] === $group['comparable']);
            }
            $total['retries'] += $group['retries'];
            $total['groupanswered'] += $group['finalanswered'];
            $total['disagreements'] += $group['disagreements'];
            $total['attempts'] += $group['attempts'];
            $total['groupcorrect'] += $group['finalcorrect'];
            $groups[] = $group;
        }
        self::ensure($total['disagreements'] === $state['solution']['total_disagreement']);
        $ordered = [];
        foreach ($labels as $actor => $label) {
            $p = $players[$actor]; $p['change'] = ($p['unresolved'] || ($flexible && (!$p['initialanswered']
                || $p['initialanswered'] !== $p['finalanswered']))) ? null : $p['finalcorrect'] - $p['initialcorrect'];
                $ordered[] = $p;
        }
        $total['change'] = ($total['unresolved'] || ($flexible && (!$total['initialanswered']
            || $total['initialanswered'] !== $total['finalanswered']))) ? null : $total['finalcorrect'] - $total['initialcorrect'];
        $total['moves'] = $state['solution']['moves'];
        $total['skipped'] = ($flexible ? intdiv($total['comparable'], 2) : count($groups) * $n) - $total['disagreements'];
        $result = ['questions' => $n, 'players' => $ordered, 'pairs' => $groups, 'items' => array_values($items),
            'totals' => $total,
            'teacherstopped' => (int)!empty($state['phase2']['teacherstopped'])];
        if ($flexible) {
            $result['flexible'] = true;
        }
        if ($practice) {
            $result['practice'] = $practice;
        }
        if ($includeresponses) {
            $result['responses'] = $responses;
            $result['strategy'] = $state['phase1']['strategy'] ?? $state['strategy'] ?? '';
        }
        return $result;
    }
}
