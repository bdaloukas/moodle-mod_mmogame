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
use mod_mmogame\local\mode\mmogame_collaborative_question as Question;
use InvalidArgumentException;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\mode\mmogame_collaborative_question::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\mode\mmogame_collaborative_round::class)]
/**
 * Regression coverage for mmogame collaborative question.
 *
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_question
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_round
 */
final class mmogame_collaborative_question_test extends \basic_testcase {
    /**
     * Check snapshots, hidden grades, scoring and invalid questions.
     */
    public function test_regression(): void {
        $answers = [(object)['id' => 10, 'answer' => '<p>Correct &amp; text</p>', 'fraction' => 1],
            (object)['id' => 20, 'answer' => 'Wrong', 'fraction' => 0], (object)['id' => 30, 'answer' => 'Wrong 2',
                'fraction' => -0.5]];
        $q = Question::snapshot(100, 200, '<p>Question &amp; text</p>', $answers);
        $this->assertTrue($q['correctid'] === 10 && $q['entryid'] === 100 && $q['questionid'] === 200, 'identity');
        $this->assertTrue($q['text'] === 'Question & text', 'plain text');
        $this->assertTrue(count($q['options']) === 3 && !isset($q['options'][0]['fraction']), 'options no fractions');
        $ids = array_column($q['options'], 'id');
        sort($ids);
        $this->assertTrue($ids === [10, 20, 30], 'all options');
        foreach ([Round::MAJORITY, Round::UNANIMITY] as $mode) {
            $s = Round::create([1, 2, 3], array_column($q['options'], 'id'), $mode);
            $s['question'] = $q;
            $v = Question::project($s);
            $this->assertTrue(!$v['graded'] && $v['groupscore'] === -1 && $v['correctanswerid'] === 0, 'initial grade hidden');
            $this->assertTrue($v['slotscores'][0]['initialcorrect'] === -1, 'initial slot hidden');
            $s = Round::submit($s, 1, 10);
            $s = Round::submit($s, 2, 10);
            $this->assertTrue(Question::project($s)['correctanswerid'] === 0, 'incomplete hidden');
            $s = Round::submit($s, 3, 20);
            if ($mode === Round::UNANIMITY) {
                $this->assertTrue($s['phase'] === Round::DISCUSSION && !Question::project($s)['graded'], 'discussion hidden');
                $s = Round::submit($s, 3, 10);
            }
            $v = Question::project($s);
            $this->assertTrue($v['graded'] && $v['groupscore'] === 1 && $v['correctanswerid'] === 10, 'group correctness');
            $this->assertTrue($v['slotscores'][2]['initialcorrect'] === 0 && $v['slotscores'][2]['finalcorrect'] ===
                (int)($mode === Round::UNANIMITY), 'individual initial and final distinction');
            $this->assertTrue(Question::project($s) === $v, 'idempotent score');
            $this->assertTrue($s['question'] === $q, 'snapshot survives mutation');
            $s2 = Round::create([1, 2], array_column($q['options'], 'id'), $mode);
            $s2['question'] = $q;
            $s2 = Round::submit($s2, 1, 20);
            $s2 = Round::submit($s2, 2, 20);
            $this->assertTrue(Question::project($s2)['groupscore'] === 0, 'wrong collective');
            $s3 = Round::create([1, 2], array_column($q['options'], 'id'), $mode);
            $s3['question'] = $q;
            $s3 = Round::submit($s3, 1, 10);
            $s3 = Round::close_unresolved($s3);
            $v = Question::project($s3);
            $this->assertTrue(!$v['graded'] && $v['groupscore'] === -1 && $v['correctanswerid'] === 0, 'unresolved is ungraded');
        }
        $this->assert_rejected(fn()=>Question::snapshot(100, 200, '<img src="x">', $answers), 'media rejected');
        $this->assert_rejected(fn()=>Question::snapshot(100, 200, 'Question', [(object)['id' => 10, 'answer' => 'A',
            'fraction' => 0.5], $answers[1]]), 'partial credit rejected');
        $this->assert_rejected(fn()=>Question::snapshot(100, 200, 'Question', [$answers[0], (object)['id' => 11, 'answer' => 'B',
            'fraction' => 1]]), 'two correct rejected');
        $this->assert_rejected(fn()=>Question::snapshot(100, 200, 'Question', [$answers[0], $answers[0]]), 'duplicates rejected');
        $this->assert_rejected(fn()=>Question::snapshot(100, 200, 'Question', [$answers[1], $answers[2]]), 'no correct rejected');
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
