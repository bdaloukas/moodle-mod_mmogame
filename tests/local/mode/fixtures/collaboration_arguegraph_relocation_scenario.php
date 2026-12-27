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
 * Shared regression scenario for arguegraph relocation on disposable game fixtures.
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
use mod_mmogame\local\mode\mmogame_arguegraph_browser as MoveBrowser;
use mod_mmogame\local\mode\mmogame_collaborative_guid as MoveGuid;
use mod_mmogame\local\mode\mmogame_arguegraph_matching as MoveMatching;

/**
 * Exercise a complete supervised relocation, with a forced swap or an already optimal layout.
 *
 * @param stdClass $game Activity record.
 * @param array $tokens Synthetic station credentials for the scenario.
 * @param callable $check Callback for checking scenario assertions.
 * @param callable $reject Callback for asserting rejected operations.
 * @param bool $swap Whether the scenario forces a player swap.
 */
function arguegraph_relocation_scenario(
    stdClass $game,
    array $tokens,
    callable $check,
    callable $reject,
    bool $swap = true
): void {
    $epoch = (int)$game->numgame;
    $teacher = fn($cmd, $args = []) => MoveBrowser::teacher($game, $cmd, $args + ['epoch' => $epoch]);
    $station = fn($i, $cmd, $args = []) => MoveGuid::dispatch($game, $tokens[$i], $cmd, $args + ['epoch' => $epoch]);
    $rev = fn() => $teacher('status')['revision'];
    $safe = function (array $v) use ($check) {
        $walk = function (array $a) use (&$walk, $check) {
            foreach ($a as $k => $x) {
                if (is_string($k)) {
                    $check(
                        !in_array($k, ['correctid', 'correctanswerid', 'fraction', 'initial', 'current', 'origin',
                        'actors', 'auserid', 'sessionkey', 'credential', 'solution', 'bank', 'answerid'], true),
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
    $teacher('configure', ['stations' => 2, 'questions' => 2, 'strategy' => MoveMatching::MIN_MOVES]);
    $profiles = [];
    foreach ([0, 1] as $i) {
        $station($i, 'arg_enrol');
        $empty = $station($i, 'arg_profiles');
        // Include nonzero appearance IDs from the existing catalog when available.
        $catalog = \mod_mmogame\local\mode\mmogame_collaborative_catalog::load();
        $avatars = array_column($catalog['avatars'], 'id');
        $palettes = array_column($catalog['palettes'], 'id');
        $profiles[$i] = [
            ['nickname' => 'Left ' . ($i + 1), 'avatar' => $avatars[2 * $i] ?? 0, 'palette' => $palettes[2 * $i] ?? 0],
            ['nickname' => 'Right ' . ($i + 1), 'avatar' => $avatars[2 * $i + 1] ?? 0, 'palette' => $palettes[2 * $i + 1] ?? 0],
        ];
        $check($station($i, 'arg_save_profiles', ['token' => $empty['token'], 'profiles' =>
            $profiles[$i]])['profiles'] === $profiles[$i], 'saved distinct profiles');
    }
    $reject(fn()=> $station(0, 'arg_confirm_seats'), 'confirmation before match');
    $reject(fn()=> $teacher('release', ['revision' => $rev()]), 'release before match');
    $teacher('freeze', ['revision' => $rev()]);
    $reject(fn()=> $station(0, 'arg_confirm_seats'), 'confirmation during individual phase');
    foreach ([0, 1] as $i) {
        foreach ([0, 1] as $slot) {
            for ($n = 0; $n < 2; $n++) {
                $q = $station($i, 'arg_status')['slots'][$slot]['question'];
                // Swap: within-station agreement, between-station disagreement. Stay: within-station disagreement.
                $index = $swap ? $i : $slot;
                $station($i, 'arg_vote', ['slot' => $slot, 'entryid' => $q['entryid'], 'answerid' => $q['options'][$index]['id']]);
            }
        }
    }
    $teacher('match', ['revision' => $rev()]);
    $s = $teacher('status');
    $safe($s);
    $dest = $swap ? [2, 1] : [1, 2];
    $check($s['destinations'] === $dest && $s['matching']['moves'] === ($swap ? 2 : 0)
        && $s['matching']['total_disagreement'] === 4, 'expected optimal seating');
    $check(
        $s['relocation'] === ['confirmed' => [false, false], 'count' => 0, 'expected' => 2, 'released' => false],
        'initial confirmation state'
    );
    foreach ([0, 1] as $i) {
        $v = $station($i, 'arg_status');
        $safe($v);
        $check($v['destination'] === $dest[$i] && $v['incomingfrom'] === $dest[$i] && !$v['confirmed'], 'local instructions');
        $check($station($i, 'arg_profiles')['profiles'] === $profiles[$i], 'origin profiles before release');
    }
    $reject(fn()=> $station(2, 'arg_confirm_seats'), 'unknown station cannot confirm');
    $reject(fn()=> $station(0, 'release', ['revision' => $rev()]), 'station cannot release');
    $reject(fn()=> $teacher('release', ['revision' => $rev()]), 'release with no confirmations');
    $oldrev = $rev();
    $check($station(0, 'arg_confirm_seats', ['station' => 2])['confirmed'], 'confirm own station only');
    $check($teacher('status')['relocation']['confirmed'] === [true, false], 'cannot confirm another station');
    $check($rev() === $oldrev + 1, 'confirm increments revision');
    $oldrev = $rev();
    $station(0, 'arg_confirm_seats');
    $check($rev() === $oldrev, 'duplicate confirm idempotent');
    $reject(fn()=> $teacher('release', ['revision' => $rev()]), 'release with one confirmation');
    $station(1, 'arg_confirm_seats');
    $check($teacher('status')['relocation']['count'] === 2, 'all confirmed');
    $oldrev = $rev();
    $check(!$station(0, 'arg_withdraw_seats')['confirmed'], 'withdraw confirmation');
    $reject(fn()=> $teacher('release', ['revision' => $oldrev]), 'stale teacher release');
    $reject(fn()=> $teacher('release', ['revision' => $rev()]), 'withdraw blocks release');
    $station(0, 'arg_confirm_seats');
    $check($teacher('release', ['revision' => $rev()])['phase'] === 'relocated', 'teacher releases after all confirmations');
    $s = $teacher('status');
    $safe($s);
    $check(
        $s['relocation']['released'] && $s['relocation']['count'] === 2 && $s['destinations'] === $dest,
        'released status persists'
    );
    foreach ([0, 1] as $i) {
        $v = $station($i, 'arg_status');
        $safe($v);
        $check($v['phase'] === 'relocated' && $v['confirmed'] && $v['slots'][0]['question'] === null
            && $v['slots'][1]['question'] === null, 'no phase two access');
        $expected = [$profiles[$i][0], $profiles[$dest[$i] - 1][1]];
        $result = $station($i, 'arg_profiles');
        $safe($result);
        $check($result['profiles'] === $expected, 'current profiles at correct station');
        $check($station($i, 'arg_profiles') === $result, 'current profiles persist');
        $reject(
            fn()=> $station($i, 'arg_save_profiles', ['token' => $result['token'], 'profiles' => $expected]),
            'released profiles locked'
        );
        $reject(fn()=> $station($i, 'arg_confirm_seats'), 'late confirmation rejected');
        $reject(fn()=> $station($i, 'arg_withdraw_seats'), 'late withdrawal rejected');
        $reject(
            fn()=> $station($i, 'arg_vote', ['slot' => 0, 'entryid' => $q['entryid'], 'answerid' => $q['options'][0]['id']]),
            'no more initial answers'
        );
    }
    $reject(fn()=> $teacher('match', ['revision' => $rev()]), 'no rematching after release');
    $reject(fn()=> $teacher('release', ['revision' => $rev()]), 'no second release');
    $reject(fn()=> $station(2, 'arg_profiles'), 'unregistered cannot see moved profiles');
    $reject(fn()=> $station(2, 'arg_enrol'), 'no joining after release');
}
