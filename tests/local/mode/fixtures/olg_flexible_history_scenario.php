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
 * Shared regression scenario for flexible history on disposable game fixtures.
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
use mod_mmogame\local\mode\mmogame_collaborative_store as FlexStore;
use mod_mmogame\local\mode\mmogame_arguegraph_browser as FlexBrowser;
use mod_mmogame\local\mode\mmogame_arguegraph_phase2 as FlexP2;
use mod_mmogame\local\mode\mmogame_arguegraph_matching as FlexMatch;
use mod_mmogame\local\mode\mmogame_arguegraph_csv as FlexCsv;
use mod_mmogame\local\backup\arguegraph_history_validator as FlexValidator;

/**
 * Fresh synthetic game only; shared scenario for fake and real DML.
 *
 * @param stdClass $game Activity record.
 * @param array $tokens Synthetic station credentials for the scenario.
 * @param callable $check Callback for checking scenario assertions.
 * @param callable $reject Callback for asserting rejected operations.
 */
function olg_flexible_history_scenario(stdClass $game, array $tokens, callable $check, callable $reject): void {
    global $DB;
    $gid = (int)$game->id;
    $teacher = static fn($action, $p = [])=>FlexBrowser::teacher($game, $action, $p + ['epoch' => 1]);
    $station = static fn($i, $action, $p = [])=>FlexBrowser::station($game, $tokens[$i], $action, $p + ['epoch' => 1]);
    $read = static fn($e = 1)=>json_decode($DB->get_record(
        FlexStore::ARGROSTER,
        ['mmogameid' => $gid, 'numgame' => $e],
        '*',
        MUST_EXIST
    )->rosterstate, true, 512, JSON_THROW_ON_ERROR);
    $s = $teacher('configure', ['stations' => 2, 'questions' => 0, 'strategy' => FlexMatch::MIN_MOVES]);
    $check($s['flexible'] && $s['questions'] === 2, 'Two-question flexible snapshot');
    $station(0, 'arg_enrol');
    $station(1, 'arg_enrol');
    $rev = $teacher('freeze', ['revision' => $teacher('status')['revision']])['revision'];
    $reject(fn()=>$teacher('match', ['revision' => $rev]), 'Empty initial phase');
    [$a, $b] = $read()['phase1']['bank'];
    $wrong = array_values(array_diff(array_column($a['options'], 'id'), [$a['correctid']]))[0];
    $vote = static fn($i, $slot, $q, $id)=>$station($i, 'arg_vote', ['slot' => $slot, 'entryid' => $q['entryid'],
        'answerid' => $id]);
    $vote(0, 0, $a, $a['correctid']);
    $vote(0, 0, $b, $b['correctid']);
    $vote(1, 0, $a, $a['correctid']);
    $check(!$teacher('status')['canmatch'], 'No answers from right side yet');
    $vote(0, 1, $a, $wrong);
    $s = $teacher('status');
    $check($s['canmatch'] && $s['answered'] === 4 && $s['completedplayers'] === 1, 'Uneven submitted counts');
    $reject(fn()=>$teacher('match', ['revision' => $rev - 1]), 'Revision before initial phase');
    $s = $teacher('match', ['revision' => $rev]);
    $check(
        $s['phase'] === 'matched' && $s['matching']['total_disagreement'] === 1 && $s['matching']['total_correct_gap'] === 3,
        'Partial Hamming and correct-count gap'
    );
    $check(count($read()['initial']) === 4 && in_array([], $read()['initial'], true), 'Empty player vector retained');
    $reject(fn()=>$vote(1, 1, $a, $a['correctid']), 'Late answer after match');
    foreach ([0, 1] as $i) {
        $station($i, 'arg_confirm_seats');
    }
    $teacher('release', ['revision' => $teacher('status')['revision']]);
    $teacher('collaborate', ['revision' => $teacher('status')['revision']]);
    $state = $read();
    $check(FlexP2::summary($state)['required'] === 1, 'Only common disagreements enter discussion');
    foreach ($state['phase2']['pairs'] as $sid => $pair) {
        if (!in_array($a['entryid'], $pair['queue'], true)) {
            continue;
        }
        $i = array_search($sid, array_column($state['current'], 'station'), true);
        $check($i !== false, 'Discussion station identified');
        foreach ([0, 1] as $slot) {
            $station($i, 'arg_discuss', ['slot' => $slot, 'entryid' => $a['entryid'], 'attempt' => 1,
                'answerid' => $a['correctid']]);
        }
    }
    // Each pair can now receive a new item that neither member saw individually.
    $keys = array_column($read()['phase2']['practice']['bank'] ?? [], 'correctid', 'entryid');
    foreach ([0, 1] as $i) {
        $view = $station($i, 'arg_status');
        while (!empty($view['phase2']['question']['practice'])) {
            $q = $view['phase2']['question'];
            $check($view['phase2']['initialchoices'] === [], 'Additional items have no invented initial answer');
            foreach ([0, 1] as $slot) {
                $view = $station($i, 'arg_discuss', ['slot' => $slot, 'entryid' => $q['entryid'], 'attempt' => 1,
                    'answerid' => $keys[$q['entryid']]]);
            }
        }
    }
    $check($teacher('status')['phase'] === 'collaborative_complete', 'Uneven session completed');
    $scores = $teacher('export');
    $t = $scores['totals'];
    $check($t['initialanswered'] === 4 && $t['initialcorrect'] === 3 && $t['comparable'] === 2 && $t['finalanswered'] === 2
        && $t['unresolved'] === 0 && $t['change'] === null, 'Honest denominators');
    $check(
        count(array_filter($scores['responses'], fn($v)=>$v['transition'] === 'not_comparable')) === 6,
        'Missing comparisons explicit'
    );
    foreach ([0, 1] as $i) {
        $feedback = $station($i, 'arg_feedback');
        $check($feedback['flexible'] && count($feedback['players']) === 2, 'Flexible feedback');
        foreach ($feedback['items'] as $item) {
            $check($item['initial_choices'] !== [null, null], 'No unused item answer key exposed to pair');
        }
    }
    $csv = [];
    foreach (['players', 'pairs', 'questions', 'responses'] as $set) {
        $csv[$set] = FlexCsv::render($scores, $set, 1, 1);
        $check(strlen($csv[$set]) > 0, 'CSV ' . $set);
    }
    $before = serialize($DB->get_record(FlexStore::ARGROSTER, ['mmogameid' => $gid, 'numgame' => 1]));
    $check($teacher('restart', ['revision' => $teacher('status')['revision']])['epoch'] === 2, 'Restart to second epoch');
    $new = clone $DB->get_record('mmogame', ['id' => $gid], '*', MUST_EXIST);
    $next = static fn($action, $p = [])=>FlexBrowser::teacher($new, $action, $p + ['epoch' => 2]);
    $nextstation = static fn($i, $action, $p = [])=>FlexBrowser::station($new, $tokens[$i], $action, $p + ['epoch' => 2]);
    $next('configure', ['stations' => 2, 'questions' => 0, 'strategy' => FlexMatch::MIN_MOVES]);
    $reject(fn()=>$nextstation(0, 'arg_enrol'), 'Old credential cannot reuse prior actors');
    $nextstation(2, 'arg_enrol');
    $nextstation(3, 'arg_enrol');
    $next('freeze', ['revision' => $next('status')['revision']]);
    $q = $read(2)['phase1']['bank'][0];
    $nextstation(2, 'arg_vote', ['slot' => 0, 'entryid' => $q['entryid'], 'answerid' => $q['correctid']]);
    $next('abort', ['revision' => $next('status')['revision'], 'reason' => 'time']);
    $initial = $next('exportinitial');
    $check(array_sum(array_column($initial['rows'], 'initialanswered')) === 1, 'Cancelled partial answers retained');
    $partial = FlexCsv::render_initial($initial, 1, 2);
    $check($next('restart', ['revision' => $next('status')['revision']])['epoch'] === 3, 'Restart cancelled session');
    $check(
        $before === serialize($DB->get_record(FlexStore::ARGROSTER, ['mmogameid' => $gid, 'numgame' => 1])),
        'Old roster unchanged'
    );
    $report = FlexStore::arguegraph_results($gid, 1, true);
    $check($report['data'] === $scores, 'Historical score projection unchanged');
    foreach ($csv as $set => $bytes) {
        $check(FlexCsv::render($report['data'], $set, 1, 1) === $bytes, 'Historical CSV ' . $set);
    }
    $check(
        FlexCsv::render_initial(FlexStore::arguegraph_results($gid, 2, true)['data'], 1, 2) === $partial,
        'Cancelled CSV unchanged'
    );
    $archive = FlexStore::arguegraph_archive_history($gid);
    $check(
        array_column($archive['sessions'], 'epoch') === [1, 2] && !$archive['current_session_omitted'],
        'Historical epochs retained'
    );
    $check(FlexValidator::decode(FlexValidator::encode($archive)) === $archive, 'Canonical flexible history');
    $check(!$DB->is_transaction_started(), 'No open transaction');
}
