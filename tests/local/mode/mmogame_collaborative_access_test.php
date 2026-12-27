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
use mod_mmogame\local\mode\mmogame_collaborative_access as Access;
use InvalidArgumentException;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\mode\mmogame_collaborative_access::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\mode\mmogame_collaborative_round::class)]
/**
 * Regression coverage for mmogame collaborative access.
 *
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_access
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_round
 */
final class mmogame_collaborative_access_test extends \basic_testcase {
    /**
     * Check station identity, ordering, response privacy and final projection.
     */
    public function test_regression(): void {
        foreach ([2, 3, 4] as $n) {
            $members = $players = $ids = [];
            for ($i = 0; $i < $n; ++$i) {
                $id = 101 + $i;
                $ids[] = $id;
                $members[] = (object)['slotnum' => $i, 'auserid' => $id];
                $players[$id] = (object)['id' => $id, 'mmogameid' => 17, 'kind' => 'moodle',
                    'instanceid' => 19, 'splitnum' => $i, 'sessionkey' => 'secret'];
            }
            $this->assertTrue(Access::station_actors(array_reverse($members), $players, 17, 19) === $ids, 'slot ordering');
            $this->assert_rejected(fn() => Access::station_actors($members, $players, 17, 20), 'different account');
            $this->assert_rejected(fn() => Access::station_actors($members, $players, 18, 19), 'different activity');
            $this->assert_rejected(fn() => Access::station_actors($members, $players, 17, 0), 'guest');
            $bad = $players;
            $bad[101] = clone $players[101];
            foreach (['kind' => 'guid', 'instanceid' => 20, 'splitnum' => 1, 'mmogameid' => 18, 'id' => 100] as $field => $value) {
                $bad[101] = clone $players[101];
                $bad[101]->$field = $value;
                $this->assert_rejected(fn() => Access::station_actors($members, $bad, 17, 19), 'wrong ' . $field);
            }
            $missing = $players;
            unset($missing[101]);
            $this->assert_rejected(fn() => Access::station_actors($members, $missing, 17, 19), 'missing player');
            $duplicate = $members;
            $duplicate[1] = clone $duplicate[0];
            $this->assert_rejected(fn() => Access::station_actors($duplicate, $players, 17, 19), 'duplicate slot');
            $wrongslot = $members;
            $wrongslot[0] = clone $wrongslot[0];
            $wrongslot[0]->slotnum = -1;
            $this->assert_rejected(fn() => Access::station_actors($wrongslot, $players, 17, 19), 'negative slot');
            foreach ([Round::MAJORITY, Round::UNANIMITY] as $mode) {
                $state = Round::create($ids, [11, 12], $mode);
                $p = Access::project(Round::display_state($state), $ids, 5, 2, 'ok');
                $this->assertTrue(!$p['choicesvisible'] && $p['resultanswerid'] === 0, 'initial privacy');
                for ($i = 0; $i < $n; ++$i) {
                    $state = Round::submit($state, $ids[$i], 11);
                    $p = Access::project(Round::display_state($state), $ids, 5, 2, 'ok');
                    $this->assertTrue($p['choicesvisible'] === ($i === $n - 1), 'all responses barrier');
                    foreach ($p['slots'] as $j => $slot) {
                        $this->assertTrue($slot === ['slot' => $j, 'submitted' => $j <= $i,
                            'answerid' => $i === $n - 1 ? 11 : 0], 'slot projection');
                    }
                    $this->assertTrue(
                        !str_contains(json_encode($p), 'sessionkey') && !isset($p['players'], $p['initial']),
                        'no internal state'
                    );
                }
                $this->assertTrue($p['phase'] === Round::AGREED && $p['resultanswerid'] === 11, 'collective choice');
                $state = Round::submit(Round::create($ids, [11, 12], $mode), $ids[0], 11);
                $closed = Round::close_unresolved($state);
                $p = Access::project(Round::display_state($closed), $ids, 5, 2, 'ok');
                $this->assertTrue(
                    !$p['choicesvisible'] && $p['phase'] === Round::CLOSED && $p['slots'][0]['answerid'] === 0,
                    'early close does not disclose initial vote'
                );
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
        } catch (InvalidArgumentException $e) {
            $this->assertTrue(true, $label);
            return;
        }
        $this->fail($label . ': expected exception was not thrown');
    }
}
