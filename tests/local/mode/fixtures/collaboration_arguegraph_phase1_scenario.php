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
 * Shared regression scenario for arguegraph phase1 on disposable game fixtures.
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
use mod_mmogame\local\mode\mmogame_collaborative_store as PhaseStore;
use mod_mmogame\local\mode\mmogame_arguegraph_matching as PhaseMatching;

/**
 * Shared scenario uses the actual selected bank answers, never a supplied response matrix.
 *
 * @param int $gid Synthetic activity instance identifier.
 * @param int $epoch Synthetic game session number.
 * @param array $tokens Synthetic station credentials for the scenario.
 * @param callable $check Callback for checking scenario assertions.
 * @param callable $reject Callback for asserting rejected operations.
 */
function arguegraph_phase1_scenario(int $gid, int $epoch, array $tokens, callable $check, callable $reject): void {
    global $DB;
    $configure = fn($n = 3, $q = 2, $strategy = PhaseMatching::MIN_MOVES) => PhaseStore::phase1_configure(
        $gid,
        $epoch,
        $n,
        $q,
        $strategy
    );
    $teacher = fn() => PhaseStore::phase1_teacher($gid, $epoch);
    $enrol = fn($token) => PhaseStore::roster_enrol($gid, $epoch, $token, true);
    $view = fn($token) => PhaseStore::phase1_view($gid, $epoch, $token);
    $freeze = fn($rev) => PhaseStore::phase1_freeze($gid, $epoch, $rev);
    $match = fn($rev) => PhaseStore::phase1_match($gid, $epoch, $rev);
    $vote = fn($token, $slot, $q, $a) => PhaseStore::phase1_vote($gid, $epoch, $token, $slot, $q, $a);
    $state = fn() => json_decode($DB->get_record(
        PhaseStore::ARGROSTER,
        ['mmogameid' => $gid, 'numgame' => $epoch],
        '*',
        MUST_EXIST
    )->rosterstate, true, 512, JSON_THROW_ON_ERROR);
    $safe = function (array $v) use ($check): void {
        $walk = function (array $a) use (&$walk, $check): void {
            foreach ($a as $k => $val) {
                if (is_string($k)) {
                    $check(
                        !in_array($k, ['correctid', 'correctanswerid', 'initial', 'current', 'origin', 'actors', 'auserid',
                        'sessionkey', 'credential', 'solution', 'bank', 'fraction', 'result', 'answerid', 'profiles'], true),
                        'no private field ' . $k
                    );
                }
                if (is_array($val)) {
                    $walk($val);
                }
            }
        };
        $walk($v);
    };
    $reject(fn()=> $teacher(), 'unconfigured teacher state');
    $reject(fn()=> $enrol($tokens[0]), 'enrol before configuration');
    $reject(fn()=> $configure(1), 'invalid station count');
    $reject(fn()=> $configure(101), 'oversized roster');
    $reject(fn()=> $configure(3, -1), 'invalid question count');
    $reject(fn()=> $configure(3, 101), 'oversized question count');
    $reject(fn()=> $configure(3, 2, 'unknown'), 'invalid strategy');
    $s = $configure();
    $check(
        $s['phase'] === 'enrolling' && $s['revision'] === 1 && $s['expectedstations'] === 3 && $s['questions'] === 2,
        'configuration'
    );
    $check($s['expectedanswers'] === 12 && $s['answered'] === 0 && $s['strategy'] === PhaseMatching::MIN_MOVES, 'initial progress');
    $safe($s);
    $bank = $state()['phase1']['bank'];
    $check(count(array_unique(array_column($bank, 'entryid'))) === 2, 'two distinct bank entries');
    foreach ($bank as $q) {
        $check(in_array($q['correctid'], array_column($q['options'], 'id'), true), 'valid internal answer key');
    }
    $reject(fn()=> $configure(), 'configuration immutable');
    $reject(fn()=> $view($tokens[3]), 'unknown station');
    $v = $enrol($tokens[0]);
    $check(
        $v['station'] === 1 && $v['phase'] === 'enrolling' && $v['slots'][0]['question'] === null,
        'waiting before teacher start'
    );
    $safe($v);
    $check($enrol($tokens[0]) === $v, 'idempotent enrolment');
    $reject(fn()=> $freeze($teacher()['revision']), 'not enough stations');
    $reject(fn()=> $vote($tokens[0], 0, $bank[0]['entryid'], $bank[0]['options'][0]['id']), 'no vote before start');
    $reject(fn()=> PhaseStore::roster_enrol($gid, $epoch, $tokens[1]), 'old enrolment cannot bypass phase');
    $check($enrol($tokens[1])['station'] === 2 && $enrol($tokens[2])['station'] === 3, 'ordered station numbers');
    $reject(fn()=> $enrol($tokens[3]), 'capacity enforced');
    $check(PhaseStore::guid_instance($gid, $tokens[3]) === 0, 'rejected enrolment leaves no credential');
    $rev = $teacher()['revision'];
    $reject(fn()=> PhaseStore::roster_freeze($gid, $epoch, $rev), 'old freeze blocked');
    $reject(fn()=> $freeze($rev - 1), 'stale teacher freeze');
    $check($freeze($rev)['phase'] === 'initial', 'teacher starts all stations');
    $reject(fn()=> $enrol($tokens[3]), 'late enrolment');
    $reject(fn()=> $match($teacher()['revision']), 'no premature matching');
    $reject(fn()=> PhaseStore::roster_match($gid, $epoch, $teacher()['revision'], []), 'old match cannot inject responses');
    $q0 = $view($tokens[0])['slots'][0]['question'];
    foreach (array_slice($tokens, 0, 3) as $token) {
        $p = $view($token);
        $check($p['slots'][0]['question'] === $q0 && $p['slots'][1]['question'] === $q0, 'same snapshot and option order');
        $safe($p);
    }
    $first = $bank[0]['entryid'];
    $second = $bank[1]['entryid'];
    $a = $bank[0]['options'][0]['id'];
    $b = $bank[0]['options'][1]['id'];
    $reject(fn()=> $vote($tokens[0], 2, $first, $a), 'foreign slot');
    $reject(fn()=> $vote($tokens[3], 0, $first, $a), 'unknown station vote');
    $reject(fn()=> $vote($tokens[0], 0, $second, $bank[1]['options'][0]['id']), 'out of sequence');
    $reject(fn()=> $vote($tokens[0], 0, $first, 0), 'invalid answer');
    $reject(fn()=> $vote($tokens[0], 0, $first, $bank[1]['options'][0]['id']), 'answer from other question');
    $v = $vote($tokens[0], 0, $first, $a);
    $check($v['slots'][0]['answered'] === 1 && $v['slots'][1]['answered'] === 0, 'independent player progress');
    $check($v['slots'][0]['question']['entryid'] === $second && $v['slots'][1]['question'] === $q0, 'independent next question');
    $safe($v);
    $rev = $teacher()['revision'];
    $check($vote($tokens[0], 0, $first, $a) === $v && $teacher()['revision'] === $rev, 'retry does not write or count again');
    $reject(fn()=> $vote($tokens[0], 0, $first, $b), 'immutable initial answer');
    $check($view($tokens[1])['slots'][0]['answered'] === 0, 'other station unaffected');
    $check($view($tokens[0]) === $v, 'station resumes independent progress');
    $reject(fn()=> $match($teacher()['revision']), 'partial vectors cannot match');
    // Stations 1 and 2 use the first option for both actors; station 3 uses the second.
    // The optimum is two mismatching pairs, and the lexicographic strategy moves two right actors.
    foreach (array_slice($tokens, 0, 3) as $i => $token) {
        foreach ([0, 1] as $slot) {
            foreach ($bank as $q) {
                $v = $vote($token, $slot, $q['entryid'], $q['options'][$i === 2 ? 1 : 0]['id']);
            }
            $check($v['slots'][$slot]['answered'] === 2 && $v['slots'][$slot]['question'] === null, 'player complete');
        }
        $safe($v);
    }
    $s = $teacher();
    $check($s['answered'] === 12 && $s['completedplayers'] === 6, 'all initial responses counted once');
    $check($state()['phase1']['bank'] === $bank, 'snapshot immutable');
    $before = $state();
    $reject(fn()=> $match($s['revision'] - 1), 'stale matching');
    $s = $match($s['revision']);
    $check(
        $s['phase'] === 'matched' && $s['matching']['total_disagreement'] === 4 && $s['matching']['moves'] === 2,
        'optimal persisted matching'
    );
    $after = $state();
    $check(
        $after['initial'] === $before['initial'] && $after['origin'] === $before['origin'],
        'original responses and seats immutable'
    );
    $check($after['phase1']['bank'] === $bank, 'bank remains immutable after matching');
    foreach ($after['current'] as $i => $pair) {
        $check($pair['actors'][0] === $before['origin'][$i]['actors'][0], 'left actor stays');
        $v = $view($tokens[$i]);
        $check(
            $v['phase'] === 'matched' && $v['slots'][0]['question'] === null && $v['slots'][1]['question'] === null,
            'phase closes without revealing answers'
        );
        $safe($v);
    }
    $safe($s);
    $reject(fn()=> $match($s['revision']), 'cannot match twice');
    $reject(fn()=> $vote($tokens[0], 0, $first, $a), 'no vote after match');
    $check(!$DB->record_exists(PhaseStore::ROUNDS, ['mmogameid' => $gid]), 'no fixed rounds');
    $check(!$DB->record_exists('mmogame_aa_grades', ['mmogameid' => $gid]), 'no legacy grades');
    $check(!$DB->record_exists('mmogame_quiz_attempts', ['mmogameid' => $gid]), 'no legacy attempts');
}
