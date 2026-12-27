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
 * Shared regression scenario for arguegraph delete on disposable game fixtures.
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
use mod_mmogame\local\mode\mmogame_collaborative_store as DeleteStore;
use mod_mmogame\local\mode\mmogame_arguegraph_browser as DeleteBrowser;
use mod_mmogame\local\mode\mmogame_collaborative_guid as DeleteGuid;
use mod_mmogame\local\mode\mmogame_arguegraph_results as DeleteResults;

/**
 * Run after restart_scenario(..., true), on the same disposable fixture only.
 *
 * @param stdClass $game Activity record.
 * @param array $tokens Synthetic station credentials for the scenario.
 * @param callable $check Callback for checking scenario assertions.
 * @param callable $reject Callback for asserting rejected operations.
 * @param callable|null $delete Whether to exercise deletion.
 */
function arguegraph_delete_scenario(
    stdClass $game,
    array $tokens,
    callable $check,
    callable $reject,
    ?callable $delete = null
): void {
    global $DB;
    $gid = (int)$game->id;
    $first = (int)$game->numgame;
    $second = $first + 1;
    $current = $first + 2;
    $scope = fn($n)=>['mmogameid' => $gid, 'numgame' => $n];
    $delete ??= fn($n, $expected)=>DeleteStore::arguegraph_delete_session($gid, $n, $expected);
    $currentgame = $DB->get_record('mmogame', ['id' => $gid], '*', MUST_EXIST);
    $teacher = fn($action, $p = [])=>DeleteBrowser::teacher($currentgame, $action, $p + ['epoch' => $current]);
    $check((int)$currentgame->numgame === $current, 'fixture at third period');
    $check($DB->count_records(DeleteStore::PROFILES, $scope($first)) > 0, 'completed profiles exist');
    $check($DB->count_records(DeleteStore::PROFILES, $scope($second)) > 0, 'cancelled profiles exist');
    $cancelcsv = DeleteResults::csv(DeleteStore::arguegraph_results($gid, $second, true), 99, 'initial');
    $identities = fn()=>serialize([$DB->get_records('mmogame_aa_users', ['mmogameid' => $gid], 'id ASC'),
        array_map(fn($token)=>DeleteStore::guid_instance($gid, $token), $tokens)]);
    $other = fn($n)=>serialize([$DB->get_records(DeleteStore::ARGROSTER, $scope($n), 'id ASC'),
        $DB->get_records(DeleteStore::PROFILES, $scope($n), 'id ASC')]);
    $original = serialize($currentgame);
    $prioridentities = $identities();
    $priorcancel = $other($second);
    foreach ([0, -1, $current, $current + 1, 999] as $n) {
        $reject(fn()=>$delete($n, $current), 'invalid/current/future deletion ' . $n);
    }
    foreach ([$first, $second, $current + 1] as $stale) {
        $reject(fn()=>$delete($first, $stale), 'stale current pointer');
    }
    $check($delete($first, $current) === ['epoch' => $first, 'currentepoch' => $current], 'delete completed session');
    foreach ([DeleteStore::ARGROSTER, DeleteStore::PROFILES] as $table) {
        $check(!$DB->record_exists($table, $scope($first)), 'selected completed records removed ' . $table);
    }
    $check($priorcancel === $other($second), 'cancelled session records byte unchanged');
    $check(
        $cancelcsv === DeleteResults::csv(DeleteStore::arguegraph_results($gid, $second, true), 99, 'initial'),
        'retained CSV byte identical'
    );
    $check($prioridentities === $identities(), 'station identity registry unchanged');
    $check($original === serialize($DB->get_record('mmogame', ['id' => $gid])), 'current pointer and activity unchanged');
    $reject(fn()=>DeleteStore::arguegraph_results($gid, $first), 'deleted report unavailable');
    $reject(fn()=>$delete($first, $current), 'repeat delete denied');
    $history = DeleteStore::arguegraph_history($gid, $current);
    $check(array_column($history['sessions'], 'epoch') === [$second], 'deleted session absent in history');
    $teacher('configure', ['stations' => 2, 'questions' => 2, 'strategy' => 'max_disagreement_min_moves']);
    $reject(
        fn()=>DeleteGuid::dispatch($currentgame, $tokens[0], 'arg_enrol', ['epoch' => $current]),
        'old credential remains retired after deletion'
    );
    $reject(fn()=>$delete($current, $current), 'active current protected');
    $third = $other($current);
    $check($delete($second, $current) === ['epoch' => $second, 'currentepoch' => $current], 'delete cancelled session');
    foreach ([DeleteStore::ARGROSTER, DeleteStore::PROFILES] as $table) {
        $check(!$DB->record_exists($table, $scope($second)), 'selected cancelled records removed ' . $table);
    }
    $check($third === $other($current), 'active current roster byte unchanged');
    $check($prioridentities === $identities(), 'identities unchanged after both deletions');
    $reject(fn()=>DeleteStore::arguegraph_results($gid, $second), 'deleted partial report unavailable');
    $reject(
        fn()=>DeleteGuid::dispatch($currentgame, $tokens[4], 'arg_enrol', ['epoch' => $current]),
        'cancelled old credential remains retired'
    );
    $teacher('abort', ['revision' => $teacher('status')['revision'], 'reason' => 'time']);
    $reject(fn()=>$delete($current, $current), 'terminal current protected');
    $check(
        $teacher('restart', ['revision' => $teacher('status')['revision']])['epoch'] === $current + 1,
        'next number monotonically advances'
    );
    $history = DeleteStore::arguegraph_history($gid, $current + 1);
    $check(array_column($history['sessions'], 'epoch') === [$current] && !$history['currentsaved'], 'no reuse of deleted numbers');
    $check(!$DB->is_transaction_started(), 'deletion releases transactions');
}
