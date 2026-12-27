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

use mod_mmogame\local\selection\mmogame_selection;
use mod_mmogame\local\selection\mmogame_selection_irt;
use mod_mmogame\local\selection\mmogame_selection_heuristic;

#[\PHPUnit\Framework\Attributes\CoversClass(mmogame_arguegraph_practice::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(mmogame_arguegraph_phase2::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(mmogame_arguegraph_roster::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(mmogame_arguegraph_scoring::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(mmogame_arguegraph_csv::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\backup\arguegraph_history::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\backup\arguegraph_history_validator::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(mmogame_selection::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(mmogame_selection_irt::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(mmogame_selection_heuristic::class)]
/**
 * Pure tests of shared adaptive ranking and additional question reports.
 *
 * @covers \mod_mmogame\local\mode\mmogame_arguegraph_practice
 * @covers \mod_mmogame\local\mode\mmogame_arguegraph_phase2
 * @covers \mod_mmogame\local\mode\mmogame_arguegraph_roster
 * @covers \mod_mmogame\local\mode\mmogame_arguegraph_scoring
 * @covers \mod_mmogame\local\mode\mmogame_arguegraph_csv
 * @covers \mod_mmogame\local\backup\arguegraph_history
 * @covers \mod_mmogame\local\backup\arguegraph_history_validator
 * @covers \mod_mmogame\local\selection\mmogame_selection
 * @covers \mod_mmogame\local\selection\mmogame_selection_irt
 * @covers \mod_mmogame\local\selection\mmogame_selection_heuristic
 */
final class arguegraph_practice_test extends \basic_testcase {
    /**
     * Verify the ranking priorities and Rasch gradient are shared with normal selection.
     */
    public function test_rank_and_rasch_step(): void {
        $row = ['serialcorrects' => 0, 'counterror' => 0, 'countused' => 0, 'countcorrect' => 0,
            'timeerror' => 0, 'distance' => 0.1, 'randkey' => 1];
        $rows = [1 => array_replace($row, ['distance' => 1.0]), 2 => $row];
        $this->assertSame([2, 1], array_keys(mmogame_selection::rank_rows($rows, mmogame_selection_irt::RANK_ORDER)));
        $rows[2]['countused'] = 1;
        $this->assertSame([1, 2], array_keys(mmogame_selection::rank_rows($rows, mmogame_selection_heuristic::RANK_ORDER)));
        $theta = $difficulty = 0.0;
        mmogame_selection_irt::rasch_step($theta, $difficulty, 1.0);
        $this->assertEqualsWithDelta(0.025, $theta, 0.000001);
        $this->assertEqualsWithDelta(-0.025, $difficulty, 0.000001);
    }

    /**
     * Independent practice outcomes cannot inflate original disagreements or fabricate unresolved correctness.
     */
    public function test_practice_report_counts(): void {
        $row = ['text' => 'Question', 'options' => ['A', 'B'], 'correct_choice' => 1, 'choice' => 1,
            'attempts' => 1, 'resolution' => 'agreed'];
        $unresolved = array_replace($row, ['choice' => null, 'attempts' => 0, 'resolution' => 'stop_current']);
        $result = mmogame_arguegraph_practice::report_row(1, [$row, $unresolved]);
        $this->assertSame(2, $result['required']);
        $this->assertSame(1, $result['answered']);
        $this->assertSame(1, $result['correct']);
        $this->assertSame(1, $result['unresolved']);
        $this->expectException(\LogicException::class);
        mmogame_arguegraph_practice::report_row(1, [array_replace($unresolved, ['choice' => 2])]);
    }

    /**
     * Construct a pair roster with one agreed initial question and a small extra bank.
     *
     * @param string $algorithm Selection method.
     * @param int $count Extra questions.
     * @return array Started session.
     */
    private function practice_state(string $algorithm, int $count = 1): array {
        $bank = [];
        for ($id = 1; $id <= $count + 1; $id++) {
            $bank[$id] = ['entryid' => $id, 'text' => 'Question ' . $id, 'questionid' => $id,
                'options' => [['id' => 11, 'text' => 'A'], ['id' => 12, 'text' => 'B']], 'correctid' => 11];
        }
        $origin = [['station' => 1, 'actors' => [1, 2]], ['station' => 2, 'actors' => [3, 4]]];
        $state = ['phase' => 'relocated', 'revision' => 0, 'origin' => $origin, 'current' => $origin,
            'phase1' => ['bank' => [$bank[1]], 'stations' => 2, 'strategy' => mmogame_arguegraph_matching::MIN_MOVES],
            'solution' => ['right_for_left' => [0, 1], 'moves' => 0, 'total_disagreement' => 0],
            'initial' => array_fill_keys([1, 2, 3, 4], [1 => 11])];
        unset($bank[1]);
        return mmogame_arguegraph_phase2::start($state, $bank, $algorithm);
    }

    /**
     * Feedback is bilateral; a divergent extra remains open; wrong consensus is retried and old tokens fail.
     */
    public function test_retry_bilateral_feedback(): void {
        $phase = mmogame_arguegraph_phase2::class;
        foreach (['heuristic', 'irt'] as $algorithm) {
            $state = $this->practice_state($algorithm);
            $state = $phase::vote($state, 1, 0, 2, 1, 11);
            $this->assertArrayNotHasKey('practicefeedback', $phase::project($state, 1));
            $state = $phase::vote($state, 1, 1, 2, 1, 12);
            $view = $phase::project($state, 1);
            $this->assertSame([true, false], $view['practicefeedback']['correct']);
            $this->assertFalse($view['practicefeedback']['agreed']);
            $this->assertSame(2, $view['attempt']);
            $this->assertArrayNotHasKey('correctid', $view['question']);
            $this->assertArrayNotHasKey('practicefeedback', $phase::project($state, 2));
            $state = $phase::vote($state, 1, 0, 2, 2, 12);
            $state = $phase::vote($state, 1, 1, 2, 2, 12);
            $view = $phase::project($state, 1);
            $this->assertSame([false, false], $view['practicefeedback']['correct']);
            $this->assertTrue($view['question']['retry']);
            $this->assertSame(3, $view['attempt']);
            $this->assertSame(1, $view['discussionattempt']);
            try {
                $phase::vote($state, 1, 0, 2, 2, 12);
                $this->fail('Stale retry ballot accepted');
            } catch (\LogicException $e) {
                $this->assertSame('Stale question or discussion attempt', $e->getMessage());
            }
            $state = $phase::vote($state, 1, 0, 2, 3, 11);
            $state = $phase::vote($state, 1, 1, 2, 3, 11);
            $this->assertSame([true, true], $phase::project($state, 1)['practicefeedback']['correct']);
            $this->assertNull($phase::project($state, 1)['question']);
            $state = $phase::vote($state, 2, 0, 2, 1, 11);
            $state = $phase::vote($state, 2, 1, 2, 1, 11);
            $this->assertSame($phase::COMPLETE, $state['phase']);
            $report = mmogame_arguegraph_practice::report($state);
            $this->assertSame(1, $report[0]['correct']);
            $this->assertSame([['choice' => 2, 'attempts' => 2]], $report[0]['items'][0]['previous']);
            $this->assertSame(1, $report[0]['items'][0]['attempts']);
            $this->assertSame([], mmogame_arguegraph_practice::disagreements($state['phase2']['pairs'][1]));
        }
    }

    /**
     * Do not repeat a wrong item immediately while fresh candidates remain; stop retains prior wrong answers.
     */
    public function test_delayed_retry_and_stop(): void {
        $phase = mmogame_arguegraph_phase2::class;
        foreach (['heuristic', 'irt'] as $algorithm) {
            $state = $this->practice_state($algorithm, 3);
            $id = $phase::project($state, 1)['question']['entryid'];
            $state = $phase::vote($state, 1, 0, $id, 1, 12);
            $state = $phase::vote($state, 1, 1, $id, 1, 12);
            $seen = [];
            for ($i = 0; $i < 2; $i++) {
                $next = $phase::project($state, 1)['question']['entryid'];
                $this->assertNotSame($id, $next);
                $this->assertNotContains($next, $seen);
                $seen[] = $next;
                $state = $phase::vote($state, 1, 0, $next, 1, 11);
                $state = $phase::vote($state, 1, 1, $next, 1, 11);
            }
            $view = $phase::project($state, 1);
            $this->assertSame($id, $view['question']['entryid']);
            $state = $phase::vote($state, 1, 0, $id, $view['attempt'], 11);
            $state = $phase::stop($state);
            $this->assertSame($phase::COMPLETE, $state['phase']);
            $report = mmogame_arguegraph_practice::report($state)[0];
            $item = $report['items'][2];
            $this->assertSame([['choice' => 2, 'attempts' => 1]], $item['previous']);
            $this->assertSame('stop_current', $item['resolution']);
            $this->assertNull($item['choice']);
            $this->assertSame(0, $item['attempts']);
            $this->assertSame(2, $report['correct']);
            $this->assertSame(3, $report['answered']);
            $this->assertSame(0, $report['unresolved']);
            $history = \mod_mmogame\local\backup\arguegraph_history::project($state, 1);
            $archive = ['format' => 1, 'kind' => 'arguegraph_historical_reports',
                'current_session_omitted' => false, 'sessions' => [$history]];
            $validator = \mod_mmogame\local\backup\arguegraph_history_validator::class;
            $this->assertSame($archive, $validator::decode($validator::encode($archive)));
            $this->assertSame($report, $history['report']['practice'][0]);
        }
    }

    /**
     * Reuse the selection delays when fresh items exist and enforce the per-item safety bound.
     */
    public function test_retry_spacing_and_limit(): void {
        $phase = mmogame_arguegraph_phase2::class;
        foreach (['heuristic', 'irt'] as $algorithm) {
            $state = $this->practice_state($algorithm, 10);
            $id = $phase::project($state, 1)['question']['entryid'];
            $state = $phase::vote($state, 1, 0, $id, 1, 12);
            $state = $phase::vote($state, 1, 1, $id, 1, 12);
            $model = $state['phase2']['practice'];
            $this->assertSame(['countused' => 1, 'countcorrect' => 0], $model['stats'][$id]);
            $delay = $algorithm === 'irt' ? mmogame_selection_irt::repeat_delay(
                false,
                $model['difficulty'][$id],
                $model['theta'][1]
            ) : mmogame_selection_heuristic::repeat_delay(false);
            $seen = [];
            for ($i = 0; $i < $delay; $i++) {
                $next = $phase::project($state, 1)['question']['entryid'];
                $this->assertNotSame($id, $next);
                $this->assertNotContains($next, $seen);
                $seen[] = $next;
                $state = $phase::vote($state, 1, 0, $next, 1, 11);
                $state = $phase::vote($state, 1, 1, $next, 1, 11);
            }
            $this->assertSame($id, $phase::project($state, 1)['question']['entryid']);
            $state = $phase::vote($state, 1, 0, $id, 2, 11);
            $state = $phase::vote($state, 1, 1, $id, 2, 11);
            $this->assertSame(['countused' => 2, 'countcorrect' => 1], $state['phase2']['practice']['stats'][$id]);

            $state = $this->practice_state($algorithm);
            for ($n = 1; $n <= mmogame_arguegraph_practice::MAX_PRESENTATIONS; $n++) {
                $this->assertSame($n, $phase::project($state, 1)['attempt']);
                $state = $phase::vote($state, 1, 0, 2, $n, 12);
                $state = $phase::vote($state, 1, 1, 2, $n, 12);
            }
            $this->assertNull($phase::project($state, 1)['question']);
            $state = $phase::stop($state);
            $row = mmogame_arguegraph_practice::report($state)[0];
            $this->assertSame(1, $row['answered']);
            $this->assertSame(0, $row['correct']);
            $this->assertSame(9, count($row['items'][0]['previous']));
        }
    }

    /**
     * Delay values match individual selection; portable previous consensuses must really be incorrect.
     */
    public function test_retry_report_validation(): void {
        $this->assertSame(5, mmogame_selection_heuristic::repeat_delay(false));
        $this->assertSame(10, mmogame_selection_heuristic::repeat_delay(true));
        $this->assertSame(5, mmogame_selection_irt::repeat_delay(false, 1.0, 0.0));
        $this->assertSame(7, mmogame_selection_irt::repeat_delay(false, -1.0, 0.0));
        $this->assertSame(10, mmogame_selection_irt::repeat_delay(true, 1.0, 0.0));
        $item = ['text' => 'Question', 'options' => ['A', 'B'], 'correct_choice' => 1, 'choice' => 1,
            'attempts' => 1, 'resolution' => 'agreed', 'previous' => [['choice' => 2, 'attempts' => 1]]];
        $this->assertSame(1, mmogame_arguegraph_practice::report_row(1, [$item])['correct']);
        $item['previous'][0]['choice'] = 1;
        $this->expectException(\LogicException::class);
        mmogame_arguegraph_practice::report_row(1, [$item]);
    }
}
