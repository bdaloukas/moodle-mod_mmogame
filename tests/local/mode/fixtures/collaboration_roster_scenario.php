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
 * Shared regression scenario for roster on disposable game fixtures.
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
use mod_mmogame\local\mode\mmogame_collaborative_store as RosterStore;
use mod_mmogame\local\mode\mmogame_arguegraph_roster as Roster;
use mod_mmogame\local\mode\mmogame_arguegraph_matching as Matching;

/**
 * Synthetic answer vectors, not real bank answers; never used for live learning or scoring.
 *
 * @param int $gid Synthetic activity instance identifier.
 * @param int $epoch Synthetic game session number.
 * @param array $tokens Synthetic station credentials for the scenario.
 * @param callable $check Callback for checking scenario assertions.
 * @param callable $reject Callback for asserting rejected operations.
 * @param callable $seedprofile Callback to seed synthetic profile data.
 */
function roster_scenario(int $gid, int $epoch, array $tokens, callable $check, callable $reject, callable $seedprofile): void {
    global $DB;
    $enrol = fn($t) => RosterStore::roster_enrol($gid, $epoch, $t);
    $view = fn($t, $rev = null) => RosterStore::roster_view($gid, $epoch, $t, $rev);
    $reject(fn() => $view($tokens[0]), 'unknown station');
    $s = $enrol($tokens[0]);
    $check($s['revision'] === 1 && count($s['origin']) === 1, 'first pair');
    $check($enrol($tokens[0]) === $s, 'idempotent enrolment');
    $reject(fn() => RosterStore::roster_freeze($gid, $epoch, 1), 'one station cannot freeze');
    $s = $enrol($tokens[1]);
    $s = $enrol($tokens[2]);
    $origin = $s['origin'];
    $a = $origin[0]['actors'];
    $b = $origin[1]['actors'];
    $c = $origin[2]['actors'];
    $actors = array_merge($a, $b, $c);
    $check(count(array_unique($actors)) === 6 && $s['revision'] === 3, 'six distinct stable actors');
    $check($s['current'] === $origin, 'initial seating equals origin');
    foreach ($actors as $i => $actor) {
        $seedprofile($actor, 'P' . ($i + 1));
    }
    $before = [];
    foreach ($actors as $actor) {
        $before[$actor] = $DB->get_record('mmogame_aa_users', ['id' => $actor]);
        $check($before[$actor]->kind === 'arguegraph_g' && (int)$before[$actor]->sessionexpires === 0, 'isolated logical actor');
    }
    $reject(fn() => RosterStore::roster_freeze($gid, $epoch, 2), 'stale freeze');
    $s = RosterStore::roster_freeze($gid, $epoch, 3);
    $check($s['revision'] === 4 && $s['phase'] === 'initial', 'frozen roster');
    $reject(fn() => $enrol($tokens[3]), 'late station denied');
    $check(RosterStore::guid_instance($gid, $tokens[3]) === 0, 'late enrol creates no GUID');
    $check($view($tokens[0], 4)['actors'] === $a, 'initial seat lookup');
    // All origin pairs agree; rotating right players maximizes two disagreements per station.
    $responses = [$a[0] => [101 => 11, 102 => 21], $a[1] => [101 => 11, 102 => 21],
        $b[0] => [101 => 12, 102 => 22], $b[1] => [101 => 12, 102 => 22],
        $c[0] => [101 => 13, 102 => 23], $c[1] => [101 => 13, 102 => 23]];
    $bad = $responses;
    unset($bad[$a[1]]);
    $reject(fn() => RosterStore::roster_match($gid, $epoch, 4, $bad), 'incomplete vectors');
    $bad = $responses;
    $bad[$a[1]] = [102 => 21, 101 => 11];
    $reject(fn() => RosterStore::roster_match($gid, $epoch, 4, $bad), 'wrong common question order');
    $bad = $responses;
    $bad[$a[1]][101] = 0;
    $reject(fn() => RosterStore::roster_match($gid, $epoch, 4, $bad), 'missing response');
    $reject(fn() => RosterStore::roster_match($gid, $epoch, 3, $responses), 'stale match');
    $reject(fn() => Roster::relocate($origin, [0, 0, 2]), 'duplicate destination');
    $reject(fn() => Roster::relocate($origin, [0, 1, 3]), 'invalid destination');
    $bad = $origin;
    $bad[1]['actors'][1] = $a[0];
    $reject(fn() => Roster::relocate($bad, [0, 1, 2]), 'duplicate actor');
    $s = RosterStore::roster_match($gid, $epoch, 4, $responses);
    $check($s['phase'] === 'matched' && $s['revision'] === 5, 'atomic transition');
    $check($s['solution']['total_disagreement'] === 6 && $s['solution']['moves'] === 3, 'optimal matching');
    $check($s['origin'] === $origin && $s['initial'] === $responses, 'immutable origin and responses');
    $check($s['solution']['strategy'] === Matching::MIN_MOVES, 'default strategy');
    $newactors = [];
    foreach ($s['current'] as $i => $pair) {
        $v = $view($tokens[$i], 5);
        $check($pair['station'] === $origin[$i]['station'] && $pair['actors'][0] === $origin[$i]['actors'][0], 'left player fixed');
        $check($pair['actors'][1] !== $origin[$i]['actors'][1], 'right player moved');
        $check($v['actors'] === $pair['actors'], 'current station authority');
        $check(!in_array($origin[$i]['actors'][1], $v['actors'], true), 'old right no longer authorized here');
        foreach ($v['actors'] as $j => $actor) {
            $newactors[] = $actor;
            $check($v['profiles'][$j]['nickname'] === 'P' . (array_search($actor, $actors, true) + 1), 'profile follows actor');
            $check($DB->get_record('mmogame_aa_users', ['id' => $actor]) == $before[$actor], 'origin actor record unchanged');
        }
        $check(array_keys($v) === ['revision', 'phase', 'actors', 'profiles'], 'no response/foreign roster disclosure');
        $reject(fn() => $view($tokens[$i], 4), 'stale seat denied');
    }
    sort($newactors);
    sort($actors);
    $check($newactors === $actors, 'all actors present exactly once');
    $reject(fn() => $view($tokens[3]), 'unregistered station denied');
    $reject(fn() => RosterStore::roster_match($gid, $epoch, 5, $responses), 'cannot rematch');
    $reject(fn() => RosterStore::roster_enrol($gid, $epoch + 1, $tokens[0]), 'foreign epoch');
    $check(!$DB->record_exists(RosterStore::ROUNDS, ['mmogameid' => $gid]), 'no gameplay rounds created');
    $check(!$DB->record_exists('mmogame_aa_grades', ['mmogameid' => $gid]), 'no legacy grades created');
    $check(!$DB->record_exists('mmogame_quiz_attempts', ['mmogameid' => $gid]), 'no legacy attempts created');
    $row = $DB->get_record(RosterStore::ARGROSTER, ['mmogameid' => $gid, 'numgame' => $epoch]);
    $check(json_decode($row->rosterstate, true) === $s, 'persisted exact assignment');
    foreach ($tokens as $token) {
        $check(!str_contains($row->rosterstate, $token), 'no credential in roster');
    }
    $same = array_fill_keys($actors, [101 => 11, 102 => 21]);
    $match = Roster::match($origin, $same, Matching::MIN_MOVES);
    $check($match['current'] === $origin && $match['solution']['moves'] === 0, 'minimize moves under tie');
    $match = Roster::match($origin, $responses, Matching::MAX_DISAGREEMENT);
    $check($match['solution']['total_disagreement'] === 6, 'alternative strategy');
}
