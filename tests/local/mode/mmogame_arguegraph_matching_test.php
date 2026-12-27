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
 * Regression tests migrated from the standalone selftests.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame\local\mode;

use mod_mmogame\local\mode\mmogame_arguegraph_matching as Matchmaker;
use InvalidArgumentException;
use LogicException;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\mode\mmogame_arguegraph_matching::class)]
/**
 * Regression coverage for mmogame arguegraph matching.
 *
 * @covers \mod_mmogame\local\mode\mmogame_arguegraph_matching
 */
final class mmogame_arguegraph_matching_test extends \basic_testcase {
    /**
     * Check Hamming distance, the lexicographic objective and invalid inputs.
     */
    public function test_examples_and_invalid_inputs(): void {
        $d = Matchmaker::disagreements([[1, 1, 1, 1], [1, 1, 2, 2], [2, 2, 1, 1]], [[2, 2, 2, 2], [2, 2, 1, 1], [2, 2, 2, 1]]);
        $this->assertTrue($d === [[4, 2, 3], [2, 4, 3], [2, 0, 1]], 'Hamming distance example from dissertation discussion');
        $a = Matchmaker::solve($d);
        $this->assertTrue($a['total_disagreement'] === 9 && $a['moves'] === 0, 'lexicographic example');
        $this->assert_rejected(fn() => Matchmaker::disagreements([[1, 2]], [[1, null]]), 'missing initial answer');
        $this->assert_rejected(
            fn() => Matchmaker::disagreements([[1 => 1, 2 => 2]], [[2 => 2, 1 => 1]]),
            'inconsistent question key order'
        );
        $this->assert_rejected(fn() => Matchmaker::solve([[0, 1], [0, -1]]), 'negative matrix value');
        $this->assert_rejected(fn() => Matchmaker::solve([[0, 1]]), 'non-square matrix');
    }

    /**
     * Compare 350 matrices with exhaustive search and check a 30-player instance.
     */
    public function test_exhaustive_reference_and_classroom_scale(): void {
        // Use a local generator so the test cannot change the suite's global RNG state.
        $next = $this->sample_generator(20261209);
        $matrices = 0;
        for ($n = 1; $n <= 7; ++$n) {
            for ($sample = 0; $sample < 50; ++$sample) {
                $d = [];
                for ($i = 0; $i < $n; ++$i) {
                    for ($j = 0; $j < $n; ++$j) {
                        $d[$i][$j] = $sample === 0 ? 0 : ($sample === 1 ? 3 : $next(0, 5));
                    }
                }
                [$maxsum, $minmoves] = $this->reference($d, range(0, $n - 1));
                foreach ([Matchmaker::MAX_DISAGREEMENT, Matchmaker::MIN_MOVES] as $strategy) {
                    $r = Matchmaker::solve($d, $strategy);
                    $perm = $r['right_for_left'];
                    sort($perm);
                    $this->assertTrue($perm === range(0, $n - 1), 'valid permutation');
                    $sum = $moves = 0;
                    foreach ($r['right_for_left'] as $i => $j) {
                        $sum += $d[$i][$j];
                        $moves += (int)($i !== $j);
                        $this->assertTrue($r['destination_for_right'][$j] === $i, 'correct inverse destination');
                    }
                    $this->assertTrue($sum === $maxsum && $r['total_disagreement'] === $sum, 'maximum total disagreement');
                    $this->assertTrue($r['moves'] === $moves, 'correct move count');
                    if ($strategy === Matchmaker::MIN_MOVES) {
                        $this->assertTrue($moves === $minmoves, 'minimum moves among maximum-disagreement solutions');
                    }
                }
                ++$matrices;
            }
        }
        $this->assertSame(350, $matrices);
        // Classroom-scale smoke test, no timing or classroom validity claim.
        $left = $right = [];
        for ($i = 0; $i < 15; ++$i) {
            for ($j = 0; $j < 36; ++$j) {
                $left[$i][$j] = $next(1, 4);
                $right[$i][$j] = $next(1, 4);
            }
        }
        $d = Matchmaker::disagreements($left, $right);
        $a = Matchmaker::solve($d, Matchmaker::MAX_DISAGREEMENT);
        $b = Matchmaker::solve($d);
        $this->assertTrue(
            $a['total_disagreement'] === $b['total_disagreement'] && $b['moves'] <= $a['moves'],
            '30-player smoke test'
        );
    }

    /**
     * Partial responses compare only common questions; correct counts break ties.
     */
    public function test_partial_examples_and_invalid_inputs(): void {
        $correct = [1 => 11, 2 => 21, 3 => 31, 4 => 41];
        $left = [[1 => 11, 2 => 21], [1 => 11]];
        $right = $left;
        $result = Matchmaker::solve_partial($left, $right, $correct, Matchmaker::MIN_MOVES);
        $this->assertSame([1, 0], $result['right_for_left']);
        $this->assertSame(0, $result['total_disagreement']);
        $this->assertSame(2, $result['total_correct_gap']);
        $this->assertSame([[0, 1], [0, 0]], Matchmaker::partial_disagreements(
            [[1 => 11], []],
            [[2 => 21], [1 => 12]]
        ));
        $this->assert_rejected(fn() => Matchmaker::solve_partial(
            [[9 => 11]],
            [[]],
            $correct,
            Matchmaker::MIN_MOVES
        ), 'unknown question denied');
    }

    /**
     * Compare both partial matching objectives against exhaustive independent enumeration.
     */
    public function test_partial_exhaustive_reference(): void {
        $correct = [1 => 11, 2 => 21, 3 => 31, 4 => 41];
        $next = $this->sample_generator(123);
        for ($i = 0; $i < 250; ++$i) {
            $n = 2 + $i % 3;
            $left = $right = [];
            for ($j = 0; $j < $n; ++$j) {
                foreach ([&$left, &$right] as &$side) {
                    $vector = [];
                    foreach ($correct as $q => $c) {
                        if ($next(0, 2)) {
                            $vector[$q] = $c + $next(0, 1);
                        }
                    }
                    $side[] = $vector;
                }
                unset($side);
            }
            $best = [-1, -1, -PHP_INT_MAX];
            foreach ($this->permutations(range(0, $n - 1)) as $p) {
                $tuple = [0, 0, 0];
                foreach ($p as $j => $k) {
                    foreach ($left[$j] as $q => $answer) {
                        if (isset($right[$k][$q]) && $right[$k][$q] !== $answer) {
                            ++$tuple[0];
                        }
                    }
                    $tuple[1] += abs(count(array_intersect_assoc($left[$j], $correct)) -
                        count(array_intersect_assoc($right[$k], $correct)));
                    $tuple[2] -= (int)($j !== $k);
                }
                if ($tuple > $best) {
                    $best = $tuple;
                }
            }
            $result = Matchmaker::solve_partial($left, $right, $correct, Matchmaker::MIN_MOVES);
            $this->assertSame(
                $best,
                [$result['total_disagreement'], $result['total_correct_gap'], -$result['moves']],
                'exhaustive three objectives ' . $i
            );
            $result = Matchmaker::solve_partial($left, $right, $correct, Matchmaker::MAX_DISAGREEMENT);
            $this->assertSame(
                array_slice($best, 0, 2),
                [$result['total_disagreement'], $result['total_correct_gap']],
                'exhaustive two objectives ' . $i
            );
        }
    }

    /**
     * Return a seeded sampler that does not alter the global RNG, including on PHP 8.1.
     *
     * @param int $seed Local deterministic fixture seed.
     * @return callable The sampler, with inclusive minimum and maximum bounds.
     */
    private function sample_generator(int $seed): callable {
        if (class_exists(\Random\Randomizer::class)) {
            $random = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
            return static fn(int $min, int $max): int => $random->getInt($min, $max);
        }
        $counter = 0;
        return static function (int $min, int $max) use ($seed, &$counter): int {
            $bytes = hash('sha256', $seed . ':' . $counter++, true);
            return $min + unpack('n', $bytes)[1] % ($max - $min + 1);
        };
    }

    /**
     * Enumerate all permutations for the independent partial-matching reference.
     *
     * @param array $remaining Remaining indices.
     * @return iterable Permutations.
     */
    private function permutations(array $remaining): iterable {
        if (!$remaining) {
            yield [];
            return;
        }
        foreach ($remaining as $index => $value) {
            $rest = $remaining;
            unset($rest[$index]);
            foreach ($this->permutations($rest) as $p) {
                yield [$value, ...$p];
            }
        }
    }

    /**
     * Verify rejection without ending a multi-case regression test.
     *
     * @param callable $operation Operation expected to fail.
     * @param string $label Failure context.
     */
    private function assert_rejected(callable $operation, string $label): void {
        try {
            $operation();
        } catch (InvalidArgumentException | LogicException $e) {
            $this->assertTrue(true, $label);
            return;
        }
        $this->fail($label . ': expected exception was not thrown');
    }

    /**
     * Exhaustive optimum reference for small matrices.
     *
     * @param array $d Disagreement matrix.
     * @param array $remaining Remaining right players.
     * @param int $i Current left player.
     * @param int $sum Total disagreement.
     * @param int $moves Number of moves.
     * @return array Optimum disagreement and minimum moves.
     */
    private function reference(array $d, array $remaining, int $i = 0, int $sum = 0, int $moves = 0): array {
        if (!$remaining) {
            return [$sum, $moves];
        }
        $best = [-1, PHP_INT_MAX];
        foreach ($remaining as $index => $j) {
            $rest = $remaining;
            unset($rest[$index]);
            $r = $this->reference($d, $rest, $i + 1, $sum + $d[$i][$j], $moves + (int)($i !== $j));
            if ($r[0] > $best[0] || ($r[0] === $best[0] && $r[1] < $best[1])) {
                $best = $r;
            }
        }
        return $best;
    }
}
