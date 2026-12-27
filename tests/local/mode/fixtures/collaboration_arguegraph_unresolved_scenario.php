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
 * Shared regression scenario for arguegraph unresolved on disposable game fixtures.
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
use mod_mmogame\local\mode\mmogame_arguegraph_browser as UnresolvedBrowser;
use mod_mmogame\local\mode\mmogame_collaborative_guid as UnresolvedGuid;
use mod_mmogame\local\mode\mmogame_arguegraph_matching as UnresolvedMatching;
use mod_mmogame\local\mode\mmogame_arguegraph_csv as UnresolvedCsv;
use mod_mmogame\local\mode\mmogame_collaborative_store as UnresolvedStore;

/**
 * A complete forced swap with three teacher-closed questions, including a pair with no final answers.
 *
 * @param stdClass $game Activity record.
 * @param array $tokens Synthetic station credentials for the scenario.
 * @param callable $check Callback for checking scenario assertions.
 * @param callable $reject Callback for asserting rejected operations.
 */
function arguegraph_unresolved_scenario(stdClass $game, array $tokens, callable $check, callable $reject): void {
    global $DB;
    $epoch = (int)$game->numgame;
    $gid = (int)$game->id;
    $teacher = fn($cmd, $args = []) => UnresolvedBrowser::teacher($game, $cmd, $args + ['epoch' => $epoch]);
    $station = fn($i, $cmd, $args = []) => UnresolvedGuid::dispatch($game, $tokens[$i], $cmd, $args + ['epoch' => $epoch]);
    $rev = fn() => $teacher('status')['revision'];
    $state = fn() => json_decode($DB->get_record(UnresolvedStore::ARGROSTER, ['mmogameid' => $gid,
        'numgame' => $epoch])->rosterstate, true, 512, JSON_THROW_ON_ERROR);
    $teacher('configure', ['stations' => 2, 'questions' => 2, 'strategy' => UnresolvedMatching::MIN_MOVES]);
    foreach ([0, 1] as $i) {
        $station($i, 'arg_enrol');
    }
    $reject(fn()=> $teacher('unresolved', ['revision' => $rev(), 'station' => 1, 'entryid' => 1]), 'no close before collaboration');
    $teacher('freeze', ['revision' => $rev()]);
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
    $start = $teacher('collaborate', ['revision' => $rev()]);
    $check($start['phase2']['required'] === 4 && $start['matching']['moves'] === 2, 'four disagreements after swap');
    $initial = $state()['initial'];
    $vote = fn($i, $slot, $k, $attempt, $choice)=>$station($i, 'arg_discuss', ['slot' => $slot, 'entryid' => $ids[$k],
        'attempt' => $attempt, 'answerid' => $opts[$k][$choice]]);
    $close = fn($number, $k, $revision)=>$teacher('unresolved', ['station' => $number, 'entryid' => $ids[$k],
        'revision' => $revision]);
    $reject(fn()=> $close(3, 0, $rev()), 'invalid station');
    $reject(fn()=> $close(1, 1, $rev()), 'future question denied');
    $reject(
        fn()=> $station(0, 'unresolved', ['station' => 1, 'entryid' => $ids[0], 'revision' => $rev()]),
        'station cannot close disagreement'
    );
    $reject(
        fn()=> $teacher('unresolved', ['station' => 1, 'entryid' => $ids[0], 'revision' => $rev(), 'epoch' => $epoch + 1]),
        'stale period'
    );
    $oldrev = $rev();
    $vote(0, 0, 0, 1, 0);
    $reject(fn()=> $close(1, 0, $oldrev), 'stale revision after vote');
    $close(1, 0, $rev());
    $p = $station(0, 'arg_status')['phase2'];
    $check($p['question']['entryid'] === $ids[1] && $p['unresolved'] === 1 && $p['completed'] === 1, 'advance after unresolved');
    $check(
        $p['lastagreement']['choice'] === null && $p['lastagreement']['attempts'] === 0,
        'no invented consensus or complete ballot'
    );
    $check($p['submitted'] === [false, false] && $p['previouschoices'] === [], 'pending and previous cleared');
    $reject(fn()=> $vote(0, 1, 0, 1, 0), 'late vote rejected');
    $reject(fn()=> $close(1, 0, $rev()), 'duplicate close rejected');
    $vote(0, 0, 1, 1, 0);
    $vote(0, 1, 1, 1, 0);
    $reject(fn()=> $station(0, 'arg_feedback'), 'early feedback denied');
    $reject(fn()=> $teacher('export'), 'early export denied');
    $reject(fn()=> $close(1, 1, $rev()), 'completed pair cannot be closed again');
    foreach ([1, 2] as $attempt) {
        $vote(1, 0, 0, $attempt, 0);
        $vote(1, 1, 0, $attempt, 1);
    }
    $p = $station(1, 'arg_status')['phase2'];
    $check($p['attempt'] === 3, 'two failed ballots');
    $close(2, 0, $rev());
    $p = $station(1, 'arg_status')['phase2'];
    $check($p['lastagreement']['attempts'] === 2 && $p['lastagreement']['choice'] === null, 'completed failed ballots counted');
    $end = $close(2, 1, $rev());
    $check($end['phase'] === 'collaborative_complete' && $end['phase2']['unresolved'] === 3 && $end['phase2']['completed'] === 4
        && $end['phase2']['completedstations'] === 2, 'completion includes unresolved, not consensus');
    $reject(fn()=> $close(2, 1, $rev()), 'terminal close rejected');
    $final = $state();
    $check($final['initial'] === $initial, 'initial responses untouched');
    $before = serialize($final);
    $scores = $teacher('export');
    $t = $scores['totals'];
    $check(
        $t['finalanswered'] === 2 && $t['groupanswered'] === 1 && $t['unresolved'] === 6 && $t['change'] === null,
        'correct final denominators'
    );
    $check($t['attempts'] === 3 && $t['retries'] === 1 && $t['skipped'] === 0, 'ballots and retries');
    $trans = ['wrong_to_correct', 'correct_to_wrong', 'correct_to_correct', 'wrong_to_wrong'];
    $check(array_sum(array_intersect_key($t, array_flip($trans))) === 2, 'unresolved excluded from correctness transitions');
    $check($scores['pairs'][0]['finalanswered'] === 1 && $scores['pairs'][1]['finalanswered'] === 0
        && $scores['pairs'][1]['unresolved'] === 2, 'pair coverage');
    foreach ($scores['players'] as $p) {
        $check($p['change'] === null && $p['finalanswered'] + $p['unresolved'] === 2, 'player coverage and missing change');
    }
    $check(count($scores['responses']) === 8, 'all response rows retained');
    foreach ($scores['responses'] as $row) {
        $missing = $row['station'] === 2 || $row['question'] === 1;
        $check($row['unresolved'] === (int)$missing, 'response coverage flag');
        if ($missing) {
            $check($row['final_choice'] === null && $row['finalcorrect'] === null && $row['changed_choice'] === null
                && $row['transition'] === 'unresolved', 'no artificial answer or correctness');
        }
    }
    foreach (['players' => 4, 'pairs' => 2, 'questions' => 2, 'responses' => 8] as $dataset => $expected) {
        $csv = UnresolvedCsv::render($scores, $dataset, $gid, $epoch);
        $f = fopen('php://temp', 'w+b');
        fwrite($f, $csv);
        rewind($f);
        $head = fgetcsv($f, 0, ',', '"', '');
        $count = 0;
        while (($values = fgetcsv($f, 0, ',', '"', '')) !== false) {
            ++$count;
            $row = array_combine($head, $values);
            if ($dataset === 'responses' && $row['unresolved'] === '1') {
                $check($row['final_choice'] === '' && $row['finalcorrect'] === '' && $row['changed_choice'] === ''
                    && $row['transition'] === 'unresolved', 'CSV missing values explicit');
            }
            if ($dataset === 'players') {
                $check($row['change'] === '', 'CSV change blank');
            }
        }
        fclose($f);
        $check($count === $expected, 'CSV row count ' . $dataset);
    }
    foreach ([0, 1] as $i) {
        $f = $station($i, 'arg_feedback');
        $check($f['groupanswered'] === 1 - $i && count($f['players']) === 2, 'local feedback coverage');
        $check($f['items'][0]['final_choice'] === null && $f['players'][0]['change'] === null, 'local feedback unresolved');
        $check(($f['items'][1]['final_choice'] === null) === ($i === 1), 'local feedback only own pair');
    }
    $check(serialize($state()) === $before, 'read-only reports preserve state');
}
