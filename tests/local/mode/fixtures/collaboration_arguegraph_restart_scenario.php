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
 * Shared regression scenario for arguegraph restart on disposable game fixtures.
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
require_once(__DIR__ . '/collaboration_arguegraph_phase2_scenario.php');
use mod_mmogame\local\mode\mmogame_collaborative_store as RestartStore;
use mod_mmogame\local\mode\mmogame_arguegraph_browser as RestartBrowser;
use mod_mmogame\local\mode\mmogame_collaborative_guid as RestartGuid;
use mod_mmogame\local\mode\mmogame_arguegraph_matching as RestartMatching;
use mod_mmogame\local\mode\mmogame_arguegraph_results as RestartResults;
use mod_mmogame\local\mode\mmogame_arguegraph_csv as RestartCsv;

/**
 * Complete one session, start another, and cancel it. Shared fake and real DB test.
 *
 * @param stdClass $game Activity record.
 * @param array $tokens Synthetic station credentials for the scenario.
 * @param callable $check Callback for checking scenario assertions.
 * @param callable $reject Callback for asserting rejected operations.
 * @param bool $verifyresults Whether to verify the saved results.
 */
function arguegraph_restart_scenario(
    stdClass $game,
    array $tokens,
    callable $check,
    callable $reject,
    bool $verifyresults = false
): void {
    global $DB;
    $gid = (int)$game->id;
    $epoch = (int)$game->numgame;
    $old = clone $game;
    $teacher = fn($action, $p = [])=>RestartBrowser::teacher($old, $action, $p + ['epoch' => $epoch]);
    $reject(fn()=> $teacher('restart', ['revision' => 0]), 'unconfigured restart denied');
    $observe = function ($phase, $station) use ($teacher, $reject) {
        $rev = $teacher('status')['revision'];
        $reject(fn()=> $teacher('restart', ['revision' => $rev]), 'restart denied in ' . $phase);
    };
    arguegraph_phase2_scenario($old, $tokens, $check, $reject, 'swap', $observe);
    $rev = $teacher('status')['revision'];
    $reject(fn()=> $teacher('restart', ['revision' => $rev - 1]), 'stale revision denied');
    $reject(
        fn()=> RestartGuid::dispatch($old, $tokens[0], 'restart', ['epoch' => $epoch, 'revision' => $rev]),
        'station restart denied'
    );
    $issued = $teacher('recover', ['revision' => $rev, 'station' => 1]);
    $rev = $teacher('status')['revision'];
    $scope = ['mmogameid' => $gid, 'numgame' => $epoch];
    $datasets = ['players', 'pairs', 'questions', 'responses'];
    if ($verifyresults) {
        $current = $teacher('export');
        $currentview = $teacher('scores');
        $savedcsv = [];
        foreach ($datasets as $dataset) {
            $savedcsv[$dataset] = RestartCsv::render($current, $dataset, 99, $epoch);
        }
        $check(RestartStore::arguegraph_results($gid, $epoch, true)['data'] === $current, 'current full projection unchanged');
        $check(RestartStore::arguegraph_results($gid, $epoch)['data'] === $currentview, 'current view unchanged');
        $reject(fn()=>RestartStore::arguegraph_results($gid, $epoch + 1), 'future report denied');
    }
    $oldrow = serialize($DB->get_record(RestartStore::ARGROSTER, $scope));
    $oldprofiles = serialize($DB->get_records(RestartStore::PROFILES, $scope, 'id ASC'));
    $oldactors = serialize($DB->get_records('mmogame_aa_users', ['mmogameid' => $gid], 'id ASC'));
    $stations = [RestartStore::guid_instance($gid, $tokens[0]), RestartStore::guid_instance($gid, $tokens[1])];
    $oldguid = array_map(fn($id)=>serialize($DB->get_record('mmogame_aa_users_guid', ['id' => $id])), $stations);
    $check($teacher('restart', ['revision' => $rev]) === ['previousepoch' => $epoch, 'epoch' => $epoch + 1,
        'phase' => 'unconfigured'], 'new pointer');
    $new = clone $DB->get_record('mmogame', ['id' => $gid]);
    $check((int)$new->numgame === $epoch + 1 && (int)$new->pin === (int)$old->pin, 'epoch increments once, PIN unchanged');
    $check($oldrow === serialize($DB->get_record(RestartStore::ARGROSTER, $scope)), 'old roster byte unchanged');
    $check($oldprofiles === serialize($DB->get_records(RestartStore::PROFILES, $scope, 'id ASC')), 'old profiles unchanged');
    $check($oldactors === serialize($DB->get_records('mmogame_aa_users', ['mmogameid' => $gid], 'id ASC')), 'old actors unchanged');
    $reject(fn()=> $teacher('restart', ['revision' => $rev]), 'duplicate restart with stale game object');
    $reject(fn()=> $teacher('scores'), 'old score route remains inaccessible');
    foreach (['arg_status', 'arg_enrol', 'arg_profiles', 'arg_feedback'] as $action) {
        $reject(fn()=>RestartGuid::dispatch($old, $tokens[0], $action, ['epoch' => $epoch]), 'old tab ' . $action);
    }
    $next = fn($action, $p = [])=>RestartBrowser::teacher($new, $action, $p + ['epoch' => $epoch + 1]);
    $station = fn($i, $action, $p = [])=>RestartGuid::dispatch($new, $tokens[$i], $action, $p + ['epoch' => $epoch + 1]);
    $check($next('status') === ['phase' => 'unconfigured'], 'new session not configured');
    $reject(fn()=> $next('restart', ['revision' => 0]), 'cannot skip unsaved epoch');
    $check($station(4, 'arg_status') === ['phase' => 'unconfigured'], 'fresh station sees unconfigured');
    if ($verifyresults) {
        $reject(fn()=>RestartStore::arguegraph_results($gid, $epoch + 1), 'unsaved current report denied');
        $check(RestartStore::arguegraph_results($gid, $epoch)['data'] === $currentview, 'historical view after restart');
    }
    $next('configure', ['stations' => 2, 'questions' => 2, 'strategy' => RestartMatching::MIN_MOVES]);
    if ($verifyresults) {
        $reject(fn()=>RestartStore::arguegraph_results($gid, $epoch + 1), 'active current report denied');
    }
    $reject(fn()=> $station(0, 'arg_enrol'), 'old credential cannot reuse prior actors');
    $reject(fn()=> $station(4, 'arg_recover', ['code' => $issued['code']]), 'old recovery code cannot be redeemed');
    $station(4, 'arg_enrol');
    $station(5, 'arg_enrol');
    $check($next('status')['answered'] === 0 && $next('status')['enrolledstations'] === 2, 'new roster empty answers');
    $check(RestartStore::guid_instance($gid, $tokens[4]) !== $stations[0] && RestartStore::guid_instance(
        $gid,
        $tokens[5]
    ) !== $stations[1], 'new physical identities');
    $fresh = $station(4, 'arg_profiles');
    $check($fresh['profiles'] === [], 'new session has no previous profile');
    $saved = $station(4, 'arg_save_profiles', ['token' => $fresh['token'], 'profiles' => [
        ['nickname' => 'New left', 'avatar' => 0, 'palette' => 0], ['nickname' => 'New right', 'avatar' => 0, 'palette' => 0]]]);
    $check(
        $saved['status'] === 'ok' && $station(4, 'arg_profiles')['profiles'][0]['nickname'] === 'New left',
        'new profile saved independently'
    );
    $check($oldrow === serialize($DB->get_record(RestartStore::ARGROSTER, $scope)), 'old roster unchanged after new play');
    $check(
        $oldprofiles === serialize($DB->get_records(RestartStore::PROFILES, $scope, 'id ASC')),
        'old profiles unchanged after new enrolment'
    );
    $check(
        $oldguid === array_map(fn($id)=>serialize($DB->get_record('mmogame_aa_users_guid', ['id' => $id])), $stations),
        'old GUID mappings unchanged'
    );
    $next('abort', ['revision' => $next('status')['revision'], 'reason' => 'time']);
    if ($verifyresults) {
        $partial = RestartCsv::render_initial($next('exportinitial'), 99, $epoch + 1);
    }
    $check($next('restart', ['revision' => $next('status')['revision']])['epoch'] === $epoch + 2, 'restart after cancellation');
    if ($verifyresults) {
        $before = serialize($DB->get_records(RestartStore::ARGROSTER, ['mmogameid' => $gid], 'id ASC'));
        $report = RestartStore::arguegraph_results($gid, $epoch, true);
        $check($report['currentepoch'] === $epoch + 2 && $report['epoch'] === $epoch
            && $report['phase'] === 'collaborative_complete', 'historical report metadata');
        $check($report['data'] === $current, 'historical full report equals original');
        foreach ($datasets as $dataset) {
            $check(RestartResults::csv($report, 99, $dataset) === $savedcsv[$dataset], 'historical CSV byte equality ' . $dataset);
        }
        $cancel = RestartStore::arguegraph_results($gid, $epoch + 1, true);
        $check($cancel['phase'] === 'initial_cancelled', 'historical cancelled phase');
        $check(RestartResults::csv($cancel, 99, 'initial') === $partial, 'historical partial CSV byte equality');
        $reject(fn()=>RestartResults::csv($report, 99, 'initial'), 'initial dataset rejected for complete');
        foreach ($datasets as $dataset) {
            $reject(fn()=>RestartResults::csv($cancel, 99, $dataset), 'final dataset rejected for cancelled ' . $dataset);
        }
        $check(
            $before === serialize($DB->get_records(RestartStore::ARGROSTER, ['mmogameid' => $gid], 'id ASC')),
            'report reads leave all rosters unchanged'
        );
    }
    $history = RestartStore::arguegraph_history($gid, $epoch + 2);
    $check($history['total'] === 2 && !$history['currentsaved'] && array_column($history['sessions'], 'epoch') === [$epoch + 1,
        $epoch], 'both sessions retained');
    $check(
        array_column($history['sessions'], 'phase') === ['initial_cancelled', 'collaborative_complete'],
        'terminal states retained'
    );
}
