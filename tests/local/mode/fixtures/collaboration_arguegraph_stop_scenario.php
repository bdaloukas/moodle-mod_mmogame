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
 * Shared regression scenario for arguegraph stop on disposable game fixtures.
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
use mod_mmogame\local\mode\mmogame_arguegraph_browser as StopBrowser;
use mod_mmogame\local\mode\mmogame_collaborative_guid as StopGuid;
use mod_mmogame\local\mode\mmogame_arguegraph_matching as StopMatching;
use mod_mmogame\local\mode\mmogame_arguegraph_csv as StopCsv;
use mod_mmogame\local\mode\mmogame_collaborative_store as StopStore;

/**
 * Exercise early termination of the collaborative phase.
 *
 * @param stdClass $game Activity record.
 * @param array $tokens Station credential tokens.
 * @param callable $check Assertion callback.
 * @param callable $reject Expected rejection callback.
 * @return void
 */
function arguegraph_stop_scenario(stdClass $game, array $tokens, callable $check, callable $reject): void {
    global $DB;
    $epoch = (int)$game->numgame;
    $gid = (int)$game->id;
    $teacher = fn($cmd, $args = [])=>StopBrowser::teacher($game, $cmd, $args + ['epoch' => $epoch]);
    $station = fn($i, $cmd, $args = [])=>StopGuid::dispatch($game, $tokens[$i], $cmd, $args + ['epoch' => $epoch]);
    $rev = fn()=>$teacher('status')['revision'];
    $state = fn()=>json_decode(
        $DB->get_record(StopStore::ARGROSTER, ['mmogameid' => $gid, 'numgame' => $epoch])->rosterstate,
        true,
        512,
        JSON_THROW_ON_ERROR
    );
    $stop = fn($revision)=> $teacher('stop', ['revision' => $revision]);
    $teacher('configure', ['stations' => 2, 'questions' => 2, 'strategy' => StopMatching::MIN_MOVES]);
    $reject(fn()=> $stop($rev()), 'cannot stop during enrolment');
    foreach ([0, 1] as $i) {
        $station($i, 'arg_enrol');
    }
    $teacher('freeze', ['revision' => $rev()]);
    $reject(fn()=> $stop($rev()), 'cannot stop during initial phase');
    $ids = $opts = [];
    foreach ([0, 1] as $i) {
        foreach ([0, 1] as $slot) {
            foreach ([0, 1] as $k) {
                $q = $station($i, 'arg_status')['slots'][$slot]['question'];
                $ids[$k] = $q['entryid'];
                $opts[$k] = array_column($q['options'], 'id');
                $station($i, 'arg_vote', ['slot' => $slot, 'entryid' => $ids[$k], 'answerid' => $opts[$k][$i]]);
            }
        }
    }
    $teacher('match', ['revision' => $rev()]);
    foreach ([0, 1] as $i) {
        $station($i, 'arg_confirm_seats');
    }
    $teacher('release', ['revision' => $rev()]);
    $reject(fn()=> $stop($rev()), 'cannot stop before collaboration');
    $start = $teacher('collaborate', ['revision' => $rev()]);
    $check($start['phase2']['required'] === 4 && $start['matching']['moves'] === 2, 'four disagreements after swap');
    $vote = fn($i, $slot, $k, $attempt, $choice)=>$station($i, 'arg_discuss', ['slot' => $slot, 'entryid' => $ids[$k],
        'attempt' => $attempt, 'answerid' => $opts[$k][$choice]]);
    $vote(0, 0, 0, 1, 0);
    $vote(0, 1, 0, 1, 0); // Keep one genuine agreement.
    $vote(1, 0, 0, 1, 0);
    $vote(1, 1, 0, 1, 1); // One completed failed ballot.
    $oldrev = $rev();
    $vote(1, 0, 0, 2, 1); // One pending ballot, not a final answer.
    $reject(fn()=> $stop($oldrev), 'stale stop after vote');
    $reject(fn()=> $station(0, 'stop', ['revision' => $rev()]), 'station cannot stop');
    $reject(fn()=> $teacher('stop', ['revision' => $rev(), 'epoch' => $epoch + 1]), 'stale stop epoch');
    $reject(fn()=> $teacher('export'), 'no early export');
    $reject(fn()=> $station(0, 'arg_feedback'), 'no early feedback');
    $before = $state();
    $revision = $rev();
    $end = $stop($revision);
    $after = $state();
    $check($end['phase'] === 'collaborative_complete' && $end['phase2']['teacherstopped'] === true, 'terminal flag');
    $check($end['revision'] === $revision + 1, 'single revision increment');
    $check(
        $end['phase2']['completed'] === 4 && $end['phase2']['unresolved'] === 3 && $end['phase2']['completedstations'] === 2,
        'processed all, only one genuine agreement'
    );
    foreach (['origin', 'current', 'initial', 'phase1', 'solution', 'relocation'] as $k) {
        $check($before[$k] === $after[$k], 'preserve ' . $k);
    }
    $p0 = $after['phase2']['pairs'][$after['origin'][0]['station']];
    $p1 = $after['phase2']['pairs'][$after['origin'][1]['station']];
    $check(
        $p0['agreed'][$ids[0]] === $before['phase2']['pairs'][$after['origin'][0]['station']]['agreed'][$ids[0]],
        'agreement unchanged'
    );
    $check(
        $p0['agreed'][$ids[1]] === ['choice' => null, 'attempts' => 0, 'reason' => 'stop_current'],
        'station 1 current unanswered'
    );
    $check($p1['agreed'][$ids[0]] === ['choice' => null, 'attempts' => 1, 'reason' => 'stop_current'], 'failed ballot counted');
    $check(
        $p1['agreed'][$ids[1]] === ['choice' => null, 'attempts' => 0, 'reason' => 'stop_not_reached'],
        'future item not discussed'
    );
    $check(
        $p1['stopballot']['pending'] === [0 => $opts[0][1]] && $p1['stopballot']['previous'] === [$opts[0][0], $opts[0][1]],
        'partial ballot preserved internally'
    );
    foreach ([$p0, $p1] as $p) {
        $check($p['pending'] === [] && $p['previous'] === [], 'active ballots closed');
    }
    $reject(fn()=> $stop($rev()), 'repeat stop denied');
    $reject(fn()=> $vote(1, 1, 0, 2, 1), 'late vote denied');
    $reject(fn()=> $teacher('collaborate', ['revision' => $rev()]), 'restart denied');
    $scores = $teacher('export');
    $t = $scores['totals'];
    $check($scores['teacherstopped'] === 1 && $t['groupanswered'] === 1 && $t['finalanswered'] === 2 && $t['unresolved'] === 6
        && $t['change'] === null, 'partial scoring');
    $check($t['attempts'] === 2, 'one successful and one failed bilateral ballot');
    $reasons = array_count_values(array_column($scores['responses'], 'resolution'));
    $check($reasons === ['agreed' => 2, 'stop_current' => 4, 'stop_not_reached' => 2], 'response resolution counts');
    foreach ($scores['responses'] as $r) {
        if ($r['unresolved']) {
            $check(
                $r['final_choice'] === null && $r['finalcorrect'] === null && $r['changed_choice'] === null,
                'no fabricated outcome'
            );
        }
    }
    foreach (['players' => 4, 'pairs' => 2, 'questions' => 2, 'responses' => 8] as $dataset => $expected) {
        $csv = StopCsv::render($scores, $dataset, $gid, $epoch);
        $f = fopen('php://temp', 'w+b');
        fwrite($f, $csv);
        rewind($f);
        $head = fgetcsv($f, 0, ',', '"', '');
        $count = 0;
        while (($values = fgetcsv($f, 0, ',', '"', '')) !== false) {
            ++$count;
            $r = array_combine($head, $values);
            $check($r['teacherstopped'] === '1', 'CSV stop flag');
            if ($dataset === 'responses' && $r['unresolved'] === '1') {
                $check(
                    $r['final_choice'] === '' && $r['finalcorrect'] === '' && str_starts_with($r['resolution'], 'stop_'),
                    'CSV unresolved reason and blanks'
                );
            }
        }
        fclose($f);
        $check($count === $expected, 'CSV rows ' . $dataset);
    }
    foreach ([0, 1] as $i) {
        $p = $station($i, 'arg_status')['phase2'];
        $check(
            $p['teacherstopped'] && $p['question'] === null && !isset($p['stopballot']),
            'terminal station projection, no private ballot'
        );
        $f = $station($i, 'arg_feedback');
        $check($f['teacherstopped'] === 1 && $f['groupanswered'] === 1 - $i && count($f['players']) === 2, 'local final coverage');
        $check($f['items'][1]['final_choice'] === null && $f['items'][1]['resolution'] === (
            $i === 0 ? 'stop_current' : 'stop_not_reached'), 'local feedback reason');
    }
    $check($state() === $after, 'read-only reports preserve terminal state');
}
