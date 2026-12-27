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

/**
 * Shared regression scenario for arguegraph phase2 on disposable game fixtures.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if (PHP_SAPI !== 'cli') {
    exit(1);
}
use mod_mmogame\local\mode\mmogame_arguegraph_browser as PhaseTwoBrowser;
use mod_mmogame\local\mode\mmogame_collaborative_guid as PhaseTwoGuid;
use mod_mmogame\local\mode\mmogame_arguegraph_matching as PhaseTwoMatching;

/**
 * Test real dispatcher calls; two stations, two questions, with a forced swap and one skipped question.
 *
 * @param stdClass $game Activity record.
 * @param array $tokens Synthetic station credentials for the scenario.
 * @param callable $check Callback for checking scenario assertions.
 * @param callable $reject Callback for asserting rejected operations.
 * @param string $case Scenario case to exercise.
 * @param callable|null $observe Callback to observe scenario state.
 */
function arguegraph_phase2_scenario(
    stdClass $game,
    array $tokens,
    callable $check,
    callable $reject,
    string $case = 'swap',
    ?callable $observe = null
): void {
    $epoch = (int)$game->numgame;
    $teacher = fn($cmd, $args = []) => PhaseTwoBrowser::teacher($game, $cmd, $args + ['epoch' => $epoch]);
    $station = fn($i, $cmd, $args = []) => PhaseTwoGuid::dispatch($game, $tokens[$i], $cmd, $args + ['epoch' => $epoch]);
    $rev = fn() => $teacher('status')['revision'];
    $safe = function (array $v) use ($check) {
        $walk = function (array $a) use (&$walk, $check) {
            foreach ($a as $k => $x) {
                if (is_string($k)) {
                    $check(
                        !in_array($k, ['correctid', 'correctanswerid', 'fraction', 'initial', 'current', 'origin',
                        'actors', 'auserid', 'sessionkey', 'credential', 'solution', 'bank', 'pending', 'groupscore',
                            'finalcorrect'], true),
                        'no private field ' . $k
                    );
                }
                if (is_array($x)) {
                    $walk($x);
                }
            }
        };
        $walk($v);
    };
    $teacher('configure', ['stations' => 2, 'questions' => 2, 'strategy' => PhaseTwoMatching::MIN_MOVES]);
    foreach ([0, 1] as $i) {
        $station($i, 'arg_enrol');
        $empty = $station($i, 'arg_profiles');
        $station($i, 'arg_save_profiles', ['token' => $empty['token'], 'profiles' => [
            ['nickname' => 'Left ' . ($i + 1), 'avatar' => 0, 'palette' => 0],
            ['nickname' => 'Right ' . ($i + 1), 'avatar' => 0, 'palette' => 0]]]);
    }
    $reject(fn()=> $teacher('collaborate', ['revision' => $rev()]), 'cannot start before relocation');
    if ($observe) {
        $observe('enrolling', $station);
    }
    $teacher('freeze', ['revision' => $rev()]);
    if ($observe) {
        $observe('initial', $station);
    }
    $qids = [];
    $options = [];
    foreach ([0, 1] as $i) {
        foreach ([0, 1] as $slot) {
            foreach ([0, 1] as $n) {
                $q = $station($i, 'arg_status')['slots'][$slot]['question'];
                $qids[$n] = $q['entryid'];
                $options[$n] = array_column($q['options'], 'id');
                $index = $n === 1 ? 0 : match ($case) {
                    'swap'=>$i, 'one'=>$i === 1 && $slot === 1 ? 1 : 0, default=>0
                };
                $station($i, 'arg_vote', ['slot' => $slot, 'entryid' => $q['entryid'], 'answerid' => $options[$n][$index]]);
            }
        }
    }
    $teacher('match', ['revision' => $rev()]);
    if ($observe) {
        $observe('matched', $station);
    }
    $reject(fn()=> $teacher('collaborate', ['revision' => $rev()]), 'cannot start before seating verified');
    foreach ([0, 1] as $i) {
        $station($i, 'arg_confirm_seats');
    }
    $teacher('release', ['revision' => $rev()]);
    if ($observe) {
        $observe('relocated', $station);
    }
    $reject(
        fn()=> $station(0, 'arg_discuss', ['slot' => 0, 'entryid' => $qids[0], 'attempt' => 1, 'answerid' => $options[0][0]]),
        'no early collaborative vote'
    );
    $reject(fn()=> $station(0, 'collaborate', ['revision' => $rev()]), 'station cannot start phase');
    $reject(fn()=> $teacher('collaborate', ['revision' => $rev() - 1]), 'stale teacher start');
    $start = $teacher('collaborate', ['revision' => $rev()]);
    $required = match ($case) {
        'swap'=>2, 'one'=>1, default=>0
    };
    $check($start['phase2']['required'] === $required, 'exact disagreement count');
    $check($start['phase'] === ($required ? 'collaborative' : 'collaborative_complete'), 'zero-disagreement completion');
    $check($start['phase2']['completedstations'] === 2 - $required, 'skip complete pairs');
    $safe($start);
    if ($observe && $required) {
        $observe('collaborative', $station);
    }
    $reject(fn()=> $teacher('collaborate', ['revision' => $rev()]), 'no restart');
    $reject(
        fn()=> $station(2, 'arg_discuss', ['slot' => 0, 'entryid' => $qids[0], 'attempt' => 1, 'answerid' => $options[0][0]]),
        'unknown station'
    );
    foreach ([0, 1] as $i) {
        $view = $station($i, 'arg_status');
        $safe($view);
        $p = $view['phase2'];
        $expected = $case === 'swap' || ($case === 'one' && $i === 1);
        $check($p['required'] === (int)$expected && $p['skipped'] === 2 - (int)$expected, 'pair-specific skip');
        $check(
            $station($i, 'arg_profiles')['profiles'][1]['nickname'] === 'Right ' . ($case === 'swap' ? 2 - $i : $i + 1),
            'profiles follow seats'
        );
        if (!$expected) {
            $check($p['question'] === null, 'no question for complete pair');
            $reject(fn()=> $station($i, 'arg_discuss', ['slot' => 0, 'entryid' => $qids[0], 'attempt' => 1,
                'answerid' => $options[0][0]]), 'completed pair cannot vote');
            continue;
        }
        $check($p['question']['entryid'] === $qids[0], 'only disagreeing question');
        $expectedchoices = $case === 'swap' ? [$options[0][$i], $options[0][1 - $i]] : [$options[0][0], $options[0][1]];
        $check($p['initialchoices'] === $expectedchoices, 'initial choices of new pair');
        $vote = fn($slot, $choice, $attempt = 1, $entry = null)=>$station($i, 'arg_discuss', ['slot' => $slot,
            'entryid' => $entry ?? $qids[0], 'attempt' => $attempt, 'answerid' => $choice]);
        $reject(fn()=> $vote(2, $options[0][0]), 'invalid slot');
        $reject(fn()=> $vote(0, $options[0][0], 1, $qids[1]), 'skipped question not votable');
        $reject(fn()=> $vote(0, max($options[0]) + 1000000), 'foreign option');
        $first = $vote(0, $options[0][0]);
        $safe($first);
        $check(
            $first['phase2']['submitted'] === [true, false] && $first['phase2']['previouschoices'] === [],
            'pending choice hidden'
        );
        $check($station($i, 'arg_status')['phase2'] === $first['phase2'], 'first vote persisted');
        $oldrev = $rev();
        $check($vote(0, $options[0][0]) === $first && $rev() === $oldrev, 'same submission retry');
        $reject(fn()=> $vote(0, $options[0][1]), 'immutable pending vote');
        $v = $vote(1, $options[0][1]);
        $safe($v);
        $check(
            $v['phase2']['attempt'] === 2 && $v['phase2']['submitted'] === [false, false] &&
            $v['phase2']['previouschoices'] === [$options[0][0], $options[0][1]] && $v['phase2']['completed'] === 0,
            'disagreement opens new attempt'
        );
        $reject(fn()=> $vote(0, $options[0][0], 1), 'stale attempt');
        // Consensus, not correctness, determines advancement.
        $vote(1, $options[0][1], 2);
        $v = $vote(0, $options[0][1], 2);
        $safe($v);
        $check(
            $v['phase2']['question'] === null && $v['phase2']['completed'] === 1 &&
            $v['phase2']['lastagreement']['choice'] === $options[0][1] && $v['phase2']['lastagreement']['attempts'] === 2,
            'immutable consensus'
        );
        $reject(fn()=> $vote(0, $options[0][1], 2), 'no replay after consensus');
        if ($observe && $case === 'swap' && $i === 0) {
            $observe('one pair complete', $station);
        }
    }
    $end = $teacher('status');
    $safe($end);
    $check($end['phase'] === 'collaborative_complete' && $end['phase2']['completed'] === $required &&
        $end['phase2']['completedstations'] === 2 && $end['answered'] === 8, 'all pairs complete; initial answers intact');
    foreach ([0, 1] as $i) {
        $check($station($i, 'arg_status')['phase'] === 'collaborative_complete', 'terminal resume');
    }
}
