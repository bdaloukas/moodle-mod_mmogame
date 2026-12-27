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

use mod_mmogame\local\mode\mmogame_collaborative_round as Round;
use InvalidArgumentException;
use LogicException;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\mode\mmogame_collaborative_round::class)]
/**
 * Regression coverage for mmogame collaborative round.
 *
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_round
 */
final class mmogame_collaborative_round_test extends \basic_testcase {
    /**
     * Exhaust all 672 initial voting combinations for both rules.
     */
    public function test_all_initial_vote_combinations(): void {
        // All possible first-vote combinations for 2–4 people and 4 alternatives.
        foreach ([2, 3, 4] as $n) {
            foreach ([Round::MAJORITY, Round::UNANIMITY] as $mode) {
                $players = range(1, $n);
                $options = [11, 12, 13, 14];
                for ($case = 0; $case < 4 ** $n; ++$case) {
                    $state = Round::create($players, $options, $mode);
                    $votes = [];
                    $v = $case;
                    foreach ($players as $p) {
                        $votes[$p] = $options[$v % 4];
                        $v = intdiv($v, 4);
                        $state = Round::submit($state, $p, $votes[$p]);
                        if ($p < $n) {
                            $this->assertTrue($state['phase'] === Round::INITIAL && $state['result'] === null &&
                                Round::display_state($state)['current'] === null, 'initial privacy and all-vote barrier');
                        }
                    }
                    $counts = array_count_values($votes);
                    $threshold = $mode === Round::MAJORITY ? (int)floor($n / 2) + 1 : $n;
                    $expected = max($counts) >= $threshold ? array_search(max($counts), $counts, true) : null;
                    $this->assertTrue($state['result'] === $expected, 'correct voting result');
                    $this->assertTrue($state['initial'] === $votes, 'initial responses preserved');
                    if ($expected === null) {
                        foreach ($players as $p) {
                            $state = Round::submit($state, $p, 11);
                            if ($state['phase'] === Round::AGREED) {
                                break;
                            }
                        }
                        $this->assertTrue($state['result'] === 11 && $state['initial'] === $votes, 'revision and agreement');
                    }
                }
            }
        }
    }

    /**
     * Check invalid, immutable and closed rounds.
     */
    public function test_invalid_and_closed_rounds(): void {
        $s = Round::create([1, 2], [11, 12], Round::UNANIMITY);
        $s = Round::submit($s, 1, 11);
        $this->assertTrue(Round::submit($s, 1, 11) === $s, 'idempotent initial retry');
        $this->assert_rejected(fn() => Round::submit($s, 1, 12), 'initial response immutable');
        $this->assert_rejected(fn() => Round::submit($s, 3, 11), 'invalid player');
        $this->assert_rejected(fn() => Round::submit($s, 2, 99), 'invalid answer');
        $s = Round::submit($s, 2, 12);
        $s = Round::close_unresolved($s);
        $this->assertTrue(
            $s['phase'] === Round::CLOSED && $s['result'] === null,
            'unresolved round closes without fabricated answer'
        );
        $this->assert_rejected(fn() => Round::submit($s, 2, 11), 'closed round immutable');
        $this->assert_rejected(fn() => Round::create([1, 1], [11, 12], Round::MAJORITY), 'duplicate player');
        $this->assert_rejected(fn() => Round::create([1, 2, 3, 4, 5], [11, 12], Round::MAJORITY), 'size limit');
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
}
