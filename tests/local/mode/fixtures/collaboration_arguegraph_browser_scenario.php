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
 * Shared regression scenario for arguegraph browser on disposable game fixtures.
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
use mod_mmogame\local\mode\mmogame_arguegraph_browser as ArgBrowser;
use mod_mmogame\local\mode\mmogame_collaborative_guid as ArgGuid;
use mod_mmogame\local\mode\mmogame_collaborative_store as ArgStore;
use mod_mmogame\local\mode\mmogame_arguegraph_matching as ArgMatching;

/**
 * Exercise the ArgueGraph browser operations and response isolation.
 *
 * @param stdClass $game Activity record.
 * @param array $tokens Station credential tokens.
 * @param callable $check Assertion callback.
 * @param callable $reject Expected rejection callback.
 * @return void
 */
function arguegraph_browser_scenario(stdClass $game, array $tokens, callable $check, callable $reject): void {
    $epoch = (int)$game->numgame;
    $gid = (int)$game->id;
    $teacher = fn($cmd, $args = []) => ArgBrowser::teacher($game, $cmd, $args + ['epoch' => $epoch]);
    $station = fn($i, $cmd, $args = []) => ArgGuid::dispatch($game, $tokens[$i], $cmd, $args + ['epoch' => $epoch]);
    $safe = function (array $v) use ($check) {
        $walk = function (array $a) use (&$walk, $check) {
            foreach ($a as $k => $x) {
                if (is_string($k)) {
                    $check(!in_array($k, ['correctid', 'correctanswerid', 'fraction', 'initial', 'current', 'origin', 'actors',
                        'auserid', 'sessionkey', 'credential', 'solution', 'bank', 'answerid'], true), 'no private field ' . $k);
                }
                if (is_array($x)) {
                    $walk($x);
                }
            }
        };
        $walk($v);
    };
    $check($teacher('status') === ['phase' => 'unconfigured'], 'unconfigured teacher');
    $check($station(0, 'arg_status') === ['phase' => 'unconfigured'], 'unconfigured learner');
    $reject(fn()=> $station(0, 'arg_enrol'), 'early enrolment');
    foreach (['configure', 'freeze', 'match', 'status', 'start', 'vote', 'profiles'] as $cmd) {
        $reject(fn()=> $station(0, $cmd), 'wrong or teacher command ' . $cmd);
    }
    $reject(fn()=> $station(0, 'arg_status', ['epoch' => $epoch + 1]), 'stale epoch');
    $reject(fn()=> $teacher('configure', ['stations' => 2, 'questions' => 2, 'strategy' => ArgMatching::MIN_MOVES,
        'epoch' => $epoch + 1]), 'stale teacher epoch');
    $s = $teacher('configure', ['stations' => 2, 'questions' => 2, 'strategy' => ArgMatching::MIN_MOVES]);
    $safe($s);
    $check($s['expectedanswers'] === 8, 'teacher config');
    $check($station(0, 'arg_status')['enrolopen'] && ArgStore::guid_instance($gid, $tokens[0]) === 0, 'read only before join');
    $check($station(0, 'arg_enrol')['station'] === 1, 'station one');
    $check($station(1, 'arg_enrol')['station'] === 2, 'station two');
    $check(!$station(2, 'arg_status')['enrolopen'], 'capacity');
    $reject(fn()=> $station(2, 'arg_enrol'), 'third station rejected');
    $reject(fn()=> $station(2, 'arg_profiles'), 'unknown profile scope');
    $empty = $station(0, 'arg_profiles');
    $profiles = [['nickname' => 'Alpha', 'avatar' => 0, 'palette' => 0], ['nickname' => 'Beta', 'avatar' => 0, 'palette' => 0]];
    $saved = $station(0, 'arg_save_profiles', ['token' => $empty['token'], 'profiles' => $profiles]);
    $check($saved['profiles'] === $profiles && $station(0, 'arg_profiles') === $saved, 'persistent profiles');
    $check($station(1, 'arg_profiles')['profiles'] === [], 'other station profile isolation');
    $check(
        $station(0, 'arg_save_profiles', ['token' => $empty['token'], 'profiles' => $profiles])['status'] === 'conflict',
        'stale profile token'
    );
    $s = $teacher('status');
    $reject(fn()=> $teacher('freeze', ['revision' => $s['revision'] - 1]), 'stale start');
    $check($teacher('freeze', ['revision' => $s['revision']])['phase'] === 'initial', 'start');
    $reject(fn()=> $station(0, 'arg_save_profiles', ['token' => $saved['token'], 'profiles' => $profiles]), 'profiles locked');
    $q = $station(0, 'arg_status')['slots'][0]['question'];
    $check($q === $station(1, 'arg_status')['slots'][1]['question'], 'common question');
    $reject(
        fn()=> $station(2, 'arg_vote', ['slot' => 0, 'entryid' => $q['entryid'], 'answerid' => $q['options'][0]['id']]),
        'unregistered vote'
    );
    $reject(
        fn()=> $station(0, 'arg_vote', ['slot' => 2, 'entryid' => $q['entryid'], 'answerid' => $q['options'][0]['id']]),
        'foreign slot'
    );
    $reject(fn()=> $teacher('match', ['revision' => $teacher('status')['revision']]), 'premature matching');
    foreach ([0, 1] as $i) {
        foreach ([0, 1] as $slot) {
            for ($n = 0; $n < 2; $n++) {
                $q = $station($i, 'arg_status')['slots'][$slot]['question'];
                $p = ['slot' => $slot, 'entryid' => $q['entryid'], 'answerid' => $q['options'][$i]['id']];
                $v = $station($i, 'arg_vote', $p);
                $safe($v);
                $check($v['slots'][$slot]['answered'] === $n + 1, 'vote progress');
                $check($station($i, 'arg_vote', $p) === $v, 'retry');
            }
        }
    }
    $s = $teacher('status');
    $check($s['completedplayers'] === 4 && $s['answered'] === 8, 'all answers');
    $teacher('match', ['revision' => $s['revision']]);
    $s = $teacher('status');
    $safe($s);
    $check(
        $s['destinations'] === [2, 1] && $s['matching']['moves'] === 2 && $s['matching']['total_disagreement'] === 4,
        'optimal destination map'
    );
    foreach ([0, 1] as $i) {
        $v = $station($i, 'arg_status');
        $safe($v); $check($v['phase'] === 'matched' && $v['destination'] === 2 - $i
            && $v['slots'][0]['question'] === null, 'own destination only');
    }
    $check($station(0, 'arg_profiles') === $saved, 'original profiles remain');
    $reject(
        fn()=> $station(0, 'arg_vote', ['slot' => 0, 'entryid' => $q['entryid'], 'answerid' => $q['options'][0]['id']]),
        'vote after matching'
    );
}
