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
 * Shared regression scenario for arguegraph exceptions on disposable game fixtures.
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
use mod_mmogame\local\mode\mmogame_arguegraph_browser as ExBrowser;
use mod_mmogame\local\mode\mmogame_collaborative_guid as ExGuid;
use mod_mmogame\local\mode\mmogame_collaborative_store as ExStore;
use mod_mmogame\local\mode\mmogame_arguegraph_csv as ExCsv;

/**
 * Parse CSV rows for the exceptional session scenarios.
 *
 * @param string $csv CSV document to parse.
 * @return array Operation result or validated data.
 */
function arguegraph_exceptions_csv(string $csv): array {
    $f = fopen('php://temp', 'w+b');
    fwrite($f, $csv);
    rewind($f);
    $header = fgetcsv($f, 0, ',', '"', '');
    $rows = [];
    while (($v = fgetcsv($f, 0, ',', '"', '')) !== false) {
        $rows[] = array_combine($header, $v);
    }
    fclose($f);
    return $rows;
}

/**
 * Each case requires an empty disposable game. All mutations through real dispatcher methods.
 *
 * @param stdClass $game Activity record.
 * @param array $tokens Synthetic station credentials for the scenario.
 * @param callable $check Callback for checking scenario assertions.
 * @param callable $reject Callback for asserting rejected operations.
 * @param string $case Scenario case to exercise.
 */
function arguegraph_exceptions_scenario(stdClass $game, array $tokens, callable $check, callable $reject, string $case): void {
    global $DB;
    $gid = (int)$game->id;
    $epoch = (int)$game->numgame;
    $t = fn($action, $p = [])=>ExBrowser::teacher($game, $action, $p + ['epoch' => $epoch]);
    $s = fn($i, $action, $p = [])=>ExGuid::dispatch($game, $tokens[$i], $action, $p + ['epoch' => $epoch]);
    $rev = fn()=>$t('status')['revision'];
    $read = fn()=>json_decode(
        $DB->get_record(ExStore::ARGROSTER, ['mmogameid' => $gid, 'numgame' => $epoch])->rosterstate,
        true,
        512,
        JSON_THROW_ON_ERROR
    );
    $reject(fn()=>$t('exportinitial'), 'unconfigured partial export');
    $t('configure', ['stations' => 2, 'questions' => 2, 'strategy' => 'max_disagreement_min_moves']);
    if ($case !== 'empty') {
        $s(0, 'arg_enrol');
    }
    if (!in_array($case, ['empty', 'enrolment'], true)) {
        $s(1, 'arg_enrol');
        $t('freeze', ['revision' => $rev()]);
    }
    if ($case === 'initial') {
        $q = $s(0, 'arg_status')['slots'][0]['question'];
        $s(0, 'arg_vote', ['slot' => 0, 'entryid' => $q['entryid'], 'answerid' => $q['options'][0]['id']]);
    }
    if (in_array($case, ['matched', 'relocated', 'withdrawal'], true)) {
        foreach ([0, 1] as $i) {
            foreach ([0, 1] as $slot) {
                foreach ([0, 1] as $k) {
                    $q = $s($i, 'arg_status')['slots'][$slot]['question'];
                    $s($i, 'arg_vote', ['slot' => $slot, 'entryid' => $q['entryid'], 'answerid' => $q['options'][$i]['id']]);
                }
            }
        }
        $t('match', ['revision' => $rev()]);
        if ($case !== 'matched') {
            foreach ([0, 1] as $i) {
                $s($i, 'arg_confirm_seats');
            }
            $t('release', ['revision' => $rev()]);
        }
    }
    $reject(fn()=>$t('exportinitial'), 'no early data export');
    if ($case !== 'withdrawal') {
        $old = $read();
        $reason = $case === 'initial' ? 'time' : 'withdrawal';
        $reject(fn()=>$t('abort', ['revision' => $rev() - 1, 'reason' => $reason]), 'stale abort');
        $reject(fn()=>$t('abort', ['revision' => $rev(), 'reason' => 'unknown']), 'invalid reason');
        $reject(fn()=>$s(0, 'abort', ['revision' => $rev(), 'reason' => $reason]), 'student abort denied');
        $result = $t('abort', ['revision' => $rev(), 'reason' => $reason]);
        $new = $read();
        $check($result['phase'] === 'initial_cancelled' && $result['termination'] === ['phase' => $old['phase'],
            'reason' => $reason], 'terminal reason and phase');
        $check($new['revision'] === $old['revision'] + 1, 'atomic revision');
        foreach (['origin', 'current', 'initial', 'solution', 'phase1'] as $k) {
            $check($old[$k] === $new[$k], 'preserve ' . $k);
        }
        $reject(fn()=>$t('abort', ['revision' => $rev(), 'reason' => $reason]), 'repeat abort denied');
        $reject(fn()=>$t('freeze', ['revision' => $rev()]), 'cannot restart');
        $reject(fn()=>$t('match', ['revision' => $rev()]), 'cannot match cancelled');
        $reject(fn()=>$t('collaborate', ['revision' => $rev()]), 'cannot collaborate cancelled');
        $reject(fn()=>$s(2, 'arg_enrol'), 'registration closed');
        $reject(fn()=>$s(0, 'arg_vote', ['slot' => 0, 'entryid' => 1, 'answerid' => 1]), 'late vote denied');
        $reject(fn()=>$s(0, 'arg_feedback'), 'no final feedback');
        $reject(fn()=>$t('export'), 'no final export');
        $reject(fn()=>$s(0, 'exportinitial'), 'no student partial export');
        $data = $t('exportinitial');
        $csv = ExCsv::render_initial($data, 25, $epoch);
        $rows = arguegraph_exceptions_csv($csv);
        $check(count($rows) === count($old['origin']) * 4, 'rectangular data rows');
        $count = 0;
        foreach ($old['origin'] as $i => $pair) {
            foreach ($pair['actors'] as $slot => $actor) {
                foreach ($old['phase1']['bank'] as $j => $q) {
                    $r = $rows[$count++];
                    $a = $old['initial'][$actor][$q['entryid']] ?? null;
                    $check(
                        $r['player'] === 'S' . ($i + 1) . ($slot ? '-R' : '-L') && $r['question'] === (string)($j + 1),
                        'origin label and question'
                    );
                    $check($r['initialanswered'] === (string)(int)($a !== null), 'coverage');
                    $check($r['initial_choice'] === ($a === null ? '' : (string)(array_search(
                        $a,
                        array_column($q['options'], 'id'),
                        true
                    ) + 1)), 'choice or missing');
                    $check(
                        $r['initialcorrect'] === ($a === null ? '' : (string)(int)($a === $q['correctid'])),
                        'correctness or missing'
                    );
                    $check($r['stop_reason'] === $reason && $r['phase_at_stop'] === $old['phase'], 'cancellation metadata');
                    $check(!array_intersect(
                        ['pin', 'credential', 'nickname', 'actor', 'auserid', 'correctid', 'final_choice'],
                        array_keys($r)
                    ), 'no confidential or final data');
                }
            }
        }
        if ($case !== 'empty') {
            $status = $s(0, 'arg_status');
            $check($status['phase'] === 'initial_cancelled' && $status['slots'][0]['question'] === null
                && $status['slots'][1]['question'] === null, 'learner terminal state');
        }
        $check($read() === $new, 'read-only export');
        return;
    }
    $t('collaborate', ['revision' => $rev()]);
    $q = $s(0, 'arg_status')['phase2']['question'];
    $args = ['entryid' => $q['entryid'], 'attempt' => 1, 'answerid' => $q['options'][0]['id']];
    $s(0, 'arg_discuss', $args + ['slot' => 0]);
    $old = $read();
    $other = $s(1, 'arg_status');
    $check($old['solution']['moves'] === 2, 'forced swap');
    $reject(fn()=>$t('withdraw', ['station' => 1, 'seat' => 3, 'revision' => $rev()]), 'invalid seat');
    $reject(fn()=>$t('withdraw', ['station' => 3, 'seat' => 2, 'revision' => $rev()]), 'invalid station');
    $reject(fn()=>$t('withdraw', ['station' => 1, 'seat' => 2, 'revision' => $rev() - 1]), 'stale withdrawal');
    $reject(fn()=>$s(0, 'withdraw', ['station' => 1, 'seat' => 2, 'revision' => $rev()]), 'student withdrawal denied');
    $end = $t('withdraw', ['station' => 1, 'seat' => 2, 'revision' => $rev()]);
    $new = $read();
    $station = $old['origin'][0]['station'];
    $p = $new['phase2']['pairs'][$station];
    $check($end['phase'] === 'collaborative' && $end['phase2']['stations'][0]['withdrawnseat'] === 2, 'one pair closed');
    $check($end['phase2']['unresolved'] === 2 && $end['phase2']['completedstations'] === 1, 'remaining pair items unresolved');
    $check($p['withdrawalballot']['pending'] === [0 => $args['answerid']], 'pending choice preserved internally');
    $check($p['pending'] === [] && $p['previous'] === [], 'active ballot cleared');
    $check(
        $p['agreed'][$q['entryid']]['choice'] === null && $p['agreed'][$q['entryid']]['reason'] === 'withdrawal_current',
        'no invented consensus'
    );
    $check($s(1, 'arg_status') === $other, 'other station unaffected');
    foreach (['origin', 'current', 'initial', 'phase1', 'solution', 'relocation'] as $k) {
        $check($old[$k] === $new[$k], 'preserve ' . $k);
    }
    $reject(fn()=>$s(0, 'arg_discuss', $args + ['slot' => 1]), 'closed pair cannot vote');
    $reject(fn()=>$t('withdraw', ['station' => 1, 'seat' => 2, 'revision' => $rev()]), 'repeat withdrawal denied');
    $reject(fn()=>$s(0, 'arg_feedback'), 'no premature feedback');
    // Let the unaffected pair reach two genuine agreements.
    foreach ([0, 1] as $i) {
        $q = $s(1, 'arg_status')['phase2']['question'];
        foreach ([0, 1] as $slot) {
            $s(1, 'arg_discuss', ['slot' => $slot, 'entryid' => $q['entryid'], 'attempt' => 1,
                'answerid' => $q['options'][0]['id']]);
        }
    }
    $check($t('status')['phase'] === 'collaborative_complete', 'session can finish');
    $scores = $t('export');
    $players = array_column($scores['players'], null, 'player');
    $check(
        $players['S2-R']['withdrawn'] === 1 && $players['S1-R']['withdrawn'] === 0,
        'departure follows swapped actor, not origin station'
    );
    $check($scores['pairs'][0]['withdrawn_seat'] === 2 && $scores['pairs'][0]['finalanswered'] === 0
        && $scores['pairs'][1]['finalanswered'] === 2, 'coverage per pair');
    $check(
        $scores['totals']['finalanswered'] === 4 && $scores['totals']['unresolved'] === 4 && $scores['teacherstopped'] === 0,
        'not a global stop'
    );
    $rows = arguegraph_exceptions_csv(ExCsv::render($scores, 'responses', 25, $epoch));
    foreach ($rows as $r) {
        $check($r['withdrawn'] === ($r['player'] === 'S2-R' ? '1' : '0'), 'CSV withdrawal identity');
        if ($r['station'] === '1') {
            $check($r['final_choice'] === '' && $r['finalcorrect'] === '' && $r['resolution'] === (
                $r['question'] === '1' ? 'withdrawal_current' : 'withdrawal_not_reached'), 'missing and reason');
        }
    }
    $f = $s(0, 'arg_feedback');
    $check(
        $f['withdrawnseat'] === 2 && $f['groupanswered'] === 0 && $f['items'][0]['final_choice'] === null,
        'local feedback withdrawal'
    );
    $check(!isset($s(1, 'arg_feedback')['withdrawnseat']), 'other pair feedback unaffected');
    $reject(fn()=>$t('exportinitial'), 'no cancelled initial export for completed session');
}
