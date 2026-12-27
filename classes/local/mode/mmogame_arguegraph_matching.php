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
 * ArgueGraph matching for two players per workstation.
 *
 * @package mod_mmogame
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @copyright 2026 Vasilis Daloukas
 */

namespace mod_mmogame\local\mode;

/**
 * Pure matching logic independent of Moodle storage and UI.
 */
final class mmogame_arguegraph_matching {
    /**
     * Matching strategy maximising disagreement.
     */
    public const MAX_DISAGREEMENT = 'max_disagreement';
    /**
     * Matching strategy maximising disagreement and then minimising moves.
     */
    public const MIN_MOVES = 'max_disagreement_min_moves';

    /**
     * Compute Hamming distances on complete vectors of actual answer IDs.
     * Outer arrays have consecutive zero-based workstation indices; each row
     * must have identical question keys (including order) across both sides.
     *
     * @param array $left Left players' responses.
     * @param array $right Right players' responses.
     * @return array Square disagreement matrix.
     */
    public static function disagreements(array $left, array $right): array {
        $n = count($left);
        if (
            $n === 0 || count($right) !== $n || array_keys($left) !== range(0, $n - 1)
                || array_keys($right) !== range(0, $n - 1) || !is_array($left[0]) || !$left[0]
        ) {
            throw new \InvalidArgumentException('Expected non-empty equally sized indexed player sets');
        }
        $keys = array_keys($left[0]);
        foreach ([$left, $right] as $side) {
            foreach ($side as $responses) {
                if (!is_array($responses) || array_keys($responses) !== $keys) {
                    throw new \InvalidArgumentException('All players must answer the same questions in the same order');
                }
                foreach ($responses as $answer) {
                    if (!is_int($answer) || $answer <= 0) {
                        throw new \InvalidArgumentException('Missing or invalid answer ID');
                    }
                }
            }
        }
        $d = [];
        for ($i = 0; $i < $n; ++$i) {
            $d[$i] = [];
            for ($j = 0; $j < $n; ++$j) {
                $distance = 0;
                foreach ($keys as $key) {
                    if ($left[$i][$key] !== $right[$j][$key]) {
                        ++$distance;
                    }
                }
                $d[$i][$j] = $distance;
            }
        }
        return $d;
    }

    /**
     * Missing responses are not disagreements. Vectors contain only submitted positive IDs.
     *
     * @param array $left Left-player data.
     * @param array $right Right-player data.
     */
    public static function partial_disagreements(array $left, array $right): array {
        $n = count($left);
        if (!$n || count($right) !== $n || !array_is_list($left) || !array_is_list($right)) {
            throw new \InvalidArgumentException('Invalid partial player sets');
        }
        foreach (array_merge($left, $right) as $vector) {
            if (!is_array($vector)) {
                throw new \InvalidArgumentException('Invalid response vector');
            }
            foreach ($vector as $id => $answer) {
                if (!is_int($id) || $id <= 0 || !is_int($answer) || $answer <= 0) {
                    throw new \InvalidArgumentException('Invalid partial response');
                }
            }
        }
        $d = [];
        foreach ($left as $i => $a) {
            foreach ($right as $j => $b) {
                $d[$i][$j] = 0;
                foreach (array_intersect_key($a, $b) as $id => $choice) {
                    $d[$i][$j] += (int)($choice !== $b[$id]);
                }
            }
        }
        return $d;
    }

    /**
     * Maximise common-question disagreements first, then absolute difference in
     * submitted correct counts, then (if requested) minimise physical moves.
     * Answer keys are taken from the frozen server snapshot, never the client.
     * Return actual disagreement counts, not the internally weighted objective.
     *
     * @param array $left Left-player data.
     * @param array $right Right-player data.
     * @param array $correct Correct answer information.
     * @param string $strategy Matching or selection strategy identifier.
     */
    public static function solve_partial(array $left, array $right, array $correct, string $strategy): array {
        $d = self::partial_disagreements($left, $right);
        $n = count($d);
        if ($n > 100 || !$correct || count($correct) > 100) {
            throw new \InvalidArgumentException('Invalid partial matching limits');
        }
        foreach ($correct as $id => $answer) {
            if (!is_int($id) || $id <= 0 || !is_int($answer) || $answer <= 0) {
                throw new \InvalidArgumentException('Invalid correct-answer map');
            }
        }
        $countcorrect = static function (array $vector) use ($correct): int {
            $total = 0;
            foreach ($vector as $id => $choice) {
                if (!array_key_exists($id, $correct)) {
                    throw new \InvalidArgumentException('Unknown question');
                }
                $total += (int)($choice === $correct[$id]);
            }
            return $total;
        };
        $lc = array_map($countcorrect, $left);
        $rc = array_map($countcorrect, $right);
        // A one-unit difference in the total Hamming objective outweighs every
        // possible correct-count difference in the complete assignment.
        $factor = $n * count($correct) + 1;
        $weighted = $gap = [];
        foreach ($d as $i => $row) {
            foreach ($row as $j => $distance) {
                $gap[$i][$j] = abs($lc[$i] - $rc[$j]);
                $weighted[$i][$j] = $factor * $distance + $gap[$i][$j];
            }
        }
        $solution = self::solve($weighted, $strategy);
        $solution['total_disagreement'] = 0;
        $solution['total_correct_gap'] = 0;
        foreach ($solution['right_for_left'] as $i => $j) {
            $solution['total_disagreement'] += $d[$i][$j];
            $solution['total_correct_gap'] += $gap[$i][$j];
        }
        return $solution;
    }

    /**
     * Solve an ArgueGraph assignment from a nonnegative integer matrix.
     * Default: maximise total disagreements, then minimise moved right players.
     * For either strategy left players never move; staying is always permitted.
     *
     * @param array $d Square disagreement matrix with zero-based row/column indices.
     * @param string $strategy Objective.
     * @return array right_for_left[i] = original index of right player at station i;
     *               destination_for_right[j] = destination station for right player j.
     */
    public static function solve(array $d, string $strategy = self::MIN_MOVES): array {
        $n = count($d);
        if (
            $n === 0 || array_keys($d) !== range(0, $n - 1)
                || !in_array($strategy, [self::MAX_DISAGREEMENT, self::MIN_MOVES], true)
        ) {
            throw new \InvalidArgumentException('Invalid matrix or strategy');
        }
        // Bound all integer arithmetic, including sums and Hungarian potentials.
        $limit = intdiv(intdiv(intdiv(PHP_INT_MAX - 1, $n + 1), $n + 1), 8);
        $w = [];
        $maxweight = 0;
        foreach ($d as $i => $row) {
            if (!is_array($row) || array_keys($row) !== range(0, $n - 1)) {
                throw new \InvalidArgumentException('Expected square matrix with zero-based indices');
            }
            foreach ($row as $j => $value) {
                if (!is_int($value) || $value < 0 || $value > $limit) {
                    throw new \InvalidArgumentException('Expected nonnegative integer disagreement within safe bounds');
                }
                $weight = $strategy === self::MIN_MOVES ? ($n + 1) * $value + (int)($i === $j) : $value;
                $w[$i][$j] = $weight;
                $maxweight = max($maxweight, $weight);
            }
        }
        // Minimising maxweight-W is equivalent to maximising W for a perfect matching.
        foreach ($w as &$row) {
            foreach ($row as &$weight) {
                $weight = $maxweight - $weight;
            }
            unset($weight);
        }
        unset($row);
        $assignment = self::hungarian_minimise($w);
        $destination = array_fill(0, $n, 0);
        $sum = $moves = 0;
        foreach ($assignment as $i => $j) {
            $destination[$j] = $i;
            $sum += $d[$i][$j];
            $moves += (int)($i !== $j);
        }
        return [
            'strategy' => $strategy,
            'right_for_left' => $assignment,
            'destination_for_right' => $destination,
            'total_disagreement' => $sum,
            'moves' => $moves,
        ];
    }

    /**
     * Dense shortest augmenting path implementation of Hungarian assignment.
     * O(n^3) time, O(n) auxiliary memory beyond the cost matrix.
     * Potentials and temporary arrays use 1-based indices internally.
     * @param array $cost Square nonnegative integer cost matrix.
     * @return int[] Assignment from rows to columns, zero-based.
     */
    private static function hungarian_minimise(array $cost): array {
        $n = count($cost);
        $u = $v = $p = $way = array_fill(0, $n + 1, 0);
        for ($i = 1; $i <= $n; ++$i) {
            $p[0] = $i;
            $j0 = 0;
            $minv = array_fill(0, $n + 1, PHP_INT_MAX);
            $used = array_fill(0, $n + 1, false);
            do {
                $used[$j0] = true;
                $i0 = $p[$j0];
                $delta = PHP_INT_MAX;
                $j1 = 0;
                for ($j = 1; $j <= $n; ++$j) {
                    if ($used[$j]) {
                        continue;
                    }
                    $cur = $cost[$i0 - 1][$j - 1] - $u[$i0] - $v[$j];
                    if ($cur < $minv[$j]) {
                        $minv[$j] = $cur;
                        $way[$j] = $j0;
                    }
                    if ($minv[$j] < $delta) {
                        $delta = $minv[$j];
                        $j1 = $j;
                    }
                }
                for ($j = 0; $j <= $n; ++$j) {
                    if ($used[$j]) {
                        $u[$p[$j]] += $delta;
                        $v[$j] -= $delta;
                    } else {
                        $minv[$j] -= $delta;
                    }
                }
                $j0 = $j1;
            } while ($p[$j0] !== 0);
            do {
                $j1 = $way[$j0];
                $p[$j0] = $p[$j1];
                $j0 = $j1;
            } while ($j0 !== 0);
        }
        $result = array_fill(0, $n, 0);
        for ($j = 1; $j <= $n; ++$j) {
            $result[$p[$j] - 1] = $j - 1;
        }
        return $result;
    }
}
