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
 * Shared regression scenario for arguegraph recovery on disposable game fixtures.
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
use mod_mmogame\local\mode\mmogame_arguegraph_browser as RecoveryBrowser;
use mod_mmogame\local\mode\mmogame_collaborative_guid as RecoveryGuid;
use mod_mmogame\local\mode\mmogame_collaborative_store as RecoveryStore;

/**
 * Run against a completed fixture after a forced swap. Tokens 0/1 are the original stations; 2/3 are fresh.
 *
 * @param stdClass $game Activity record.
 * @param array $tokens Synthetic station credentials for the scenario.
 * @param callable $check Callback for checking scenario assertions.
 * @param callable $reject Callback for asserting rejected operations.
 */
function arguegraph_recovery_scenario(stdClass $game, array $tokens, callable $check, callable $reject): void {
    global $DB;
    $gid = (int)$game->id;
    $epoch = (int)$game->numgame;
    $teacher = fn($action, $p = [])=>RecoveryBrowser::teacher($game, $action, $p + ['epoch' => $epoch]);
    $station = fn($i, $action, $p = [])=>RecoveryGuid::dispatch($game, $tokens[$i], $action, $p + ['epoch' => $epoch]);
    $rev = fn()=>$teacher('status')['revision'];
    $read = fn()=>json_decode(
        $DB->get_record(RecoveryStore::ARGROSTER, ['mmogameid' => $gid, 'numgame' => $epoch])->rosterstate,
        true,
        512,
        JSON_THROW_ON_ERROR
    );
    $issue = fn($n)=>$teacher('recover', ['station' => $n, 'revision' => $rev()]);
    $old = $read();
    $scores = $teacher('export');
    $f = $station(0, 'arg_feedback');
    $other = $station(1, 'arg_feedback');
    $profiles = $station(0, 'arg_profiles');
    $id = RecoveryStore::guid_instance($gid, $tokens[0]);
    $actors = serialize($DB->get_records('mmogame_aa_users', ['mmogameid' => $gid]));
    $saved = serialize($DB->get_records(RecoveryStore::PROFILES, ['mmogameid' => $gid]));
    $check($old['solution']['moves'] === 2, 'forced swap fixture');
    $reject(fn()=>$teacher('recover', ['station' => 3, 'revision' => $rev()]), 'unknown station');
    $reject(fn()=>$station(0, 'recover', ['station' => 1, 'revision' => $rev()]), 'learner cannot issue');
    $reject(fn()=>$station(2, 'arg_recover', ['code' => str_repeat('0', 32)]), 'unknown code');
    $first = $issue(1);
    $check($first['station'] === 1 && preg_match('/^[0-9a-f]{32}$/D', $first['code']) === 1, 'high entropy code format');
    $check($first['expires'] > time() && $first['expires'] <= time() + 600, 'ten minute expiry');
    $check(!str_contains(json_encode($read()), $first['code']), 'clear code not stored');
    $check(
        !str_contains(json_encode($teacher('status')), $first['code']) && !isset($teacher('status')['recovery']),
        'no recovery secret in teacher status'
    );
    $check($station(0, 'arg_feedback') === $f, 'old station remains authorized before redemption');
    $reject(fn()=>$teacher('recover', ['station' => 1, 'revision' => $old['revision']]), 'stale revision');
    $second = $issue(1);
    $othercode = $issue(2);
    $reject(fn()=>$station(2, 'arg_recover', ['code' => $first['code']]), 'superseded code');
    $reject(fn()=>$station(1, 'arg_recover', ['code' => $second['code']]), 'registered other station cannot take over');
    $reject(fn()=>$station(2, 'arg_recover', ['code' => $second['code'], 'epoch' => $epoch + 1]), 'stale epoch');
    $reject(fn()=>$station(2, 'arg_recover', ['code' => $second['code'], 'station' => 2]), 'client cannot choose target station');
    $check($station(2, 'arg_recover', ['code' => $second['code']]) === ['station' => 1], 'recover original station');
    $check(
        RecoveryStore::guid_instance($gid, $tokens[2]) === $id && RecoveryStore::guid_instance($gid, $tokens[0]) === 0,
        'stable station id and revoked credential'
    );
    $check($station(0, 'arg_status')['phase'] === 'unregistered', 'old browser unregistered');
    $reject(fn()=>$station(0, 'arg_feedback'), 'old credential cannot see results');
    $reject(fn()=>$station(0, 'arg_profiles'), 'old credential cannot see profiles');
    $reject(fn()=>$station(3, 'arg_recover', ['code' => $second['code']]), 'used code denied');
    $check(
        $station(2, 'arg_feedback') === $f && $station(2, 'arg_profiles') === $profiles,
        'same local results and profiles after swap'
    );
    $check($station(1, 'arg_feedback') === $other, 'other station unaffected');
    $check($station(3, 'arg_recover', ['code' => $othercode['code']]) === ['station' => 2], 'independent second recovery');
    $check($station(3, 'arg_feedback') === $other, 'second station preserved');
    $after = $read();
    unset($old['revision'], $after['revision']);
    $check($old === $after, 'all gameplay data identical; used codes removed');
    $check($scores === $teacher('export'), 'scoring and research data unchanged');
    $check($actors === serialize($DB->get_records('mmogame_aa_users', ['mmogameid' => $gid])), 'actor records unchanged');
    $check($saved === serialize($DB->get_records(RecoveryStore::PROFILES, ['mmogameid' => $gid])), 'profile records unchanged');
}
