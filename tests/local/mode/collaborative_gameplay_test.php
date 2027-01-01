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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Native Moodle fixed-group collaborative gameplay integration tests.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame\local\mode;

use mod_mmogame\external\collaboration_round as Api;
use mod_mmogame\local\mode\mmogame_collaborative_store as Store;
use mod_mmogame\local\mode\mmogame_collaborative_round as Round;
use mod_mmogame\local\mode\mmogame_collaborative_guid as Guid;
use mod_mmogame\local\mode\mmogame_collaborative_bank as Bank;
use mod_mmogame\local\mode\mmogame_collaborative_catalog as Catalog;
use core_external\external_api;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

#[CoversClass(Api::class)]
#[CoversClass(Store::class)]
#[CoversClass(Round::class)]
#[CoversClass(Guid::class)]
/**
 * Test Majority/Unanimity through both supported station identity mechanisms.
 *
 * @covers \mod_mmogame\external\collaboration_round
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_store
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_round
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_guid
 */
final class collaborative_gameplay_test extends \advanced_testcase {
    /**
     * Store requires real transactions, without an enclosing PHPUnit transaction.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /**
     * Create an enabled game with two eligible questions.
     *
     * @param string $mode Game mode identifier.
     * @param string $kind Participant identity kind.
     */
    private function game(string $mode, string $kind): stdClass {
        global $DB;
        $data = $this->getDataGenerator();
        $generator = $data->get_plugin_generator('mod_mmogame');
        $course = $data->create_course(['visible' => 1, 'groupmode' => 0]);
        $category = $generator->create_bank_category((int)$course->id);
        foreach ([1, 2] as $i) {
            $ids = $texts = [];
            $generator->create_multichoice_question(
                (int)$category->id,
                'Question ' . $i,
                'Choose ' . $i,
                ['First ' . $i, 'Second ' . $i, 'Third ' . $i],
                $ids,
                $texts
            );
        }
        $game = $data->create_module('mmogame', [
            'course' => $course->id, 'qbank' => 'moodlequestion', 'categoryid1' => $category->id,
            'pin' => 123456, 'numgame' => 1, 'type' => 'quiz', 'mode' => $mode,
            'typemode' => 'quiz-' . $mode, 'kinduser' => $kind, 'selection' => 'heuristic', 'enabled' => 1,
            'visible' => 1, 'groupmode' => 0,
        ]);
        $record = $DB->get_record('mmogame', ['id' => $game->id], '*', MUST_EXIST);
        $this->assertSame($mode, $record->mode);
        $this->assertSame($kind, $record->kinduser);
        $this->assertCount(2, Bank::candidates($record));
        $this->assertFalse($DB->is_transaction_started());
        return $record;
    }

    /**
     * Assert that a rejected call raises the same exception family as the legacy runner.
     *
     * @param callable $fn Callback to execute.
     * @param string $label Descriptive label.
     * @param string $exception Expected exception class name.
     */
    private function rejected(callable $fn, string $label, string $exception): void {
        global $DB;
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e, $label);
            $this->assertFalse($DB->is_transaction_started(), $label . ': transaction released');
            return;
        }
        $this->fail($label . ': unexpectedly accepted');
    }

    /**
     * Shared GUID scenario, adapted from collaboration_guid_moodle_selftest.php.
     *
     * @param string $mode Game mode identifier.
     */
    private function run_guid(string $mode): void {
        global $DB;
        $game = $this->game($mode, 'guid');
        $gid = (int)$game->id;
        $cm = get_coursemodule_from_instance('mmogame', $gid, $game->course, false, MUST_EXIST);
        $course = get_course($cm->course);
        $section = $DB->get_record('course_sections', ['id' => $cm->section], '*', MUST_EXIST);
        $tokens = [bin2hex(random_bytes(32)), bin2hex(random_bytes(32))];
        $catalog = Catalog::load();
        $this->assertGreaterThanOrEqual(4, count($catalog['avatars']));
        $this->assertNotEmpty($catalog['palettes']);
        // PHPUnit uses a synthetic wwwroot, so exercise the loopback policy with a fixed local URL.
        Guid::check_activity($game, $cm, $course, $section, (int)$game->pin, false, 'http://localhost', '127.0.0.1');
        $https = ['HTTPS' => 'on', 'SERVER_ADDR' => '192.0.2.10', 'HTTP_HOST' => 'moodle.example.org'];
        Guid::check_activity(
            $game,
            $cm,
            $course,
            $section,
            (int)$game->pin,
            false,
            'https://moodle.example.org',
            '198.51.100.20',
            $https
        );
        $check = fn(bool $ok, string $label) => $this->assertTrue($ok, $label);
        $reject = fn(callable $fn, string $label) => $this->rejected($fn, $label, \LogicException::class);
        $call = fn($action, $p, $t = 0)=>Guid::dispatch($game, $tokens[$t], $action, $p);
        $reject(fn()=>Guid::check_activity($game, $cm, $course, $section, 0, false, 'http://localhost', '127.0.0.1'), 'bad PIN');
        $weakpin = clone $game;
        $weakpin->pin = 12345;
        $reject(fn()=>Guid::check_activity(
            $weakpin,
            $cm,
            $course,
            $section,
            12345,
            false,
            'https://moodle.example.org',
            '198.51.100.20',
            $https
        ), 'short PIN');
        $reject(fn()=>Guid::check_activity(
            $game,
            $cm,
            $course,
            $section,
            (int)$game->pin,
            true,
            'https://moodle.example.org',
            '198.51.100.20',
            $https
        ), 'forced login');
        $reject(fn()=>Guid::check_activity(
            $game,
            $cm,
            $course,
            $section,
            (int)$game->pin,
            false,
            'http://moodle.example.org',
            '198.51.100.20',
            $https
        ), 'cleartext denied');
        $reject(fn()=>Guid::check_activity(
            $game,
            $cm,
            $course,
            $section,
            (int)$game->pin,
            false,
            'http://localhost',
            '192.168.1.1'
        ), 'remote IP denied');
        $check($call('start', ['count' => 0, 'mode' => $mode])['roundid'] === 0, 'new browser lookup');
        $check(Store::guid_instance($gid, $tokens[0]) === 0, 'no identity row on lookup');
        $r = $call('start', ['count' => 4, 'mode' => $mode])['roundid'];
        $check($r > 0 && $call('start', ['count' => 0, 'mode' => $mode])['roundid'] === $r, 'resume station');
        $reject(fn()=> $call('start', ['count' => 3, 'mode' => $mode]), 'size fixed');
        $r2 = $call('start', ['count' => 2, 'mode' => $mode], 1)['roundid'];
        $check($r2 !== $r, 'separate browser');
        $p = ['roundid' => $r];
        foreach (['read', 'question', 'profiles', 'save_profiles', 'vote', 'advance'] as $action) {
            $reject(fn()=> $call($action, $p, 1), 'foreign browser ' . $action);
        }
        $reject(fn()=> $call('close', $p), 'no anonymous teacher close');
        $profile = $call('profiles', $p);
        $check($profile['profiles'] === [], 'empty profile');
        $data = [];
        for ($i = 0; $i < 4; $i++) {
            $data[] = ['nickname' => 'Δοκιμή ' . ($i + 1), 'avatar' => $catalog['avatars'][$i]['id'],
            'palette' => $catalog['palettes'][0]['id']];
        }
        $saved = $call('save_profiles', $p + ['token' => $profile['token'], 'profiles' => $data]);
        $check($saved['profiles'] === $data && $call('profiles', $p) === $saved, 'persistent profiles');
        $check($call('profiles', ['roundid' => $r2], 1)['profiles'] === [], 'separate profiles');
        $changed = $data;
        $changed[0]['nickname'] = 'new';
        $check(
            $call('save_profiles', $p + ['token' => $profile['token'], 'profiles' => $changed])['status'] === 'conflict',
            'stale profile conflict'
        );
        $row = $DB->get_record(Store::ROUNDS, ['id' => $r], '*', MUST_EXIST);
        $state = json_decode($row->roundstate, true, 512, JSON_THROW_ON_ERROR);
        $right = $state['question']['correctid'];
        $wrong = array_values(array_diff($state['answers'], [$right]))[0];
        $v = $call('read', $p);
        $check(!$v['choicesvisible'] && $call('question', $p)['correctanswerid'] === 0, 'initial privacy');
        for ($i = 0; $i < 4; $i++) {
            $v = $call('vote', $p + ['slot' => $i, 'answerid' => $i === 3 ? $wrong : $right, 'expectedrevision' => $v['revision'],
                'requestkey' => 'guid_' . $i]);
            if ($i < 3) {
                $check(!$v['choicesvisible'], 'no early reveal');
            }
        }
        if ($mode === 'unanimity') {
            $check($v['phase'] === 'discussion', 'unanimity discussion');
            $v = $call('vote', $p + ['slot' => 3, 'answerid' => $right, 'expectedrevision' => $v['revision'],
                'requestkey' => 'guid_revision']);
        }
        $check($v['phase'] === 'agreed', 'agreement');
        $totals = $call('question', $p)['progress'];
        $check($totals['groupcorrect'] === 1 && $totals['agreed'] === 1, 'group score');
        $check(
            $totals['slots'][3]['initialcorrect'] === 0 && $totals['slots'][3]['finalcorrect'] === (int)($mode === 'unanimity'),
            'individual scores'
        );
        $next = $call('advance', $p)['roundid'];
        $check(
            $next > 0 && $next !== $r && $call('start', ['count' => 0, 'mode' => $mode])['roundid'] === $next,
            'resume next round'
        );
        $check($call('profiles', ['roundid' => $next]) === $saved, 'profiles across rounds');
        $check($call('question', ['roundid' => $next])['progress'] === $totals, 'cumulative score');
        foreach ($tokens as $token) {
            $station = Store::guid_instance($gid, $token);
            $guidrow = $DB->get_record('mmogame_aa_users_guid', ['id' => $station], '*', MUST_EXIST);
            $check($guidrow->guid !== $token && str_starts_with($guidrow->guid, 'cg_'), 'hashed credential');
        }
        $check(!$DB->record_exists('mmogame_aa_grades', ['mmogameid' => $gid]) &&
            !$DB->record_exists('mmogame_quiz_attempts', ['mmogameid' => $gid]), 'no legacy gameplay data');
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Shared Moodle account scenario, adapted from collaboration_profiles_moodle_selftest.php.
     *
     * @param string $mode Game mode identifier.
     */
    private function run_moodle(string $mode): void {
        global $DB;
        $game = $this->game($mode, 'moodle');
        $gameid = (int)$game->id;
        $cm = get_coursemodule_from_instance('mmogame', $gameid, $game->course, false, MUST_EXIST);
        $cmid = (int)$cm->id;
        $student = $this->getDataGenerator()->create_user();
        $userid = (int)$student->id;
        $this->getDataGenerator()->enrol_user($userid, (int)$game->course, 'student');
        $context = \core\context\module::instance($cmid);
        $this->assertTrue(has_capability('mod/mmogame:play', $context, $student));
        $this->assertFalse(has_capability('mod/mmogame:manage', $context, $student));
        $wrongmode = $mode === Round::MAJORITY ? Round::UNANIMITY : Round::MAJORITY;
        $check = fn(bool $ok, string $label) => $this->assertTrue($ok, $label);
        $reject = fn(callable $fn, string $label) => $this->rejected($fn, $label, \moodle_exception::class);
        $service = $DB->get_record('external_functions', ['name' => 'mod_mmogame_collaboration_start'], '*', MUST_EXIST);
        $check(ltrim($service->classname, '\\') === Api::class && $service->methodname === 'start', 'registered start');
        // The test uses an empty disposable activity, not a live browser session.
        $this->setUser($student);
        $check(Api::start($cmid, $mode, 0)['roundid'] === 0, 'read-only lookup for new station');
        $reject(fn() => Api::start($cmid, $wrongmode, 4), 'wrong rule denied');
        $reject(fn() => Api::start($cmid, $mode, 1), 'invalid size');
        $check(!$DB->record_exists('mmogame_aa_users', ['mmogameid' => $gameid]), 'lookup and invalid starts create no actors');
        $start = external_api::clean_returnvalue(Api::start_returns(), Api::start($cmid, $mode, 4));
        $r = $start['roundid'];
        $check($r > 0 && Api::start($cmid, $mode, 4)['roundid'] === $r, 'idempotent start');
        $check(Api::start($cmid, $mode, 0)['roundid'] === $r, 'automatic resume');
        $reject(fn() => Api::start($cmid, $mode, 3), 'fixed station size');
        foreach (['profiles', 'save_profiles'] as $method) {
            $service = $DB->get_record('external_functions', ['name' => 'mod_mmogame_collaboration_' . $method], '*', MUST_EXIST);
            $check(
                ltrim($service->classname, '\\') === Api::class && $service->methodname === $method,
                'registered ' . $method
            );
        }
        $before = external_api::clean_returnvalue(Api::profiles_returns(), Api::profiles($cmid, $r));
        $check($before['status'] === 'ok' && $before['profiles'] === [], 'read empty profiles');
        $check(!$DB->record_exists(Store::PROFILES, ['mmogameid' => $gameid]), 'read only');
        $catalog = \mod_mmogame\local\mode\mmogame_collaborative_catalog::load();
        if (count($catalog['avatars']) < 4 || !$catalog['palettes']) {
            throw new RuntimeException('At least four valid avatars and one palette required.');
        }
        $profiles = [];
        for ($i = 0; $i < 4; ++$i) {
            $profiles[] = ['nickname' => 'Δοκιμή ' . ($i + 1), 'avatar' => $catalog['avatars'][$i]['id'],
                'palette' => $catalog['palettes'][0]['id']];
        }
        $stored = external_api::clean_returnvalue(
            Api::save_profiles_returns(),
            Api::save_profiles($cmid, $r, $before['token'], $profiles)
        );
        $check($stored['status'] === 'ok' && $stored['profiles'] === $profiles, 'save complete group');
        $check($DB->count_records(Store::PROFILES, ['mmogameid' => $gameid]) === 4, 'four rows');
        $check(Api::profiles($cmid, $r) === $stored, 're-read saved profiles');
        $bad = $profiles;
        $bad[1]['avatar'] = $bad[0]['avatar'];
        $reject(fn() => Api::save_profiles($cmid, $r, $stored['token'], $bad), 'duplicate avatar denied');
        $reject(fn() => Api::save_profiles($cmid, $r, $stored['token'], array_slice($profiles, 0, 3)), 'partial group denied');
        $bad = $profiles;
        $bad[0]['nickname'] = str_repeat('α', 51);
        $reject(fn() => Api::save_profiles($cmid, $r, $stored['token'], $bad), 'long nickname denied');
        $bad = $profiles;
        $bad[0]['palette'] = -1;
        $reject(fn() => Api::save_profiles($cmid, $r, $stored['token'], $bad), 'unknown palette denied');
        $changed = $profiles;
        $changed[0]['nickname'] = 'New';
        $conflict = Api::save_profiles($cmid, $r, $before['token'], $changed);
        $check($conflict['status'] === 'conflict' && Api::profiles($cmid, $r) === $stored, 'stale token denied');
        $stored = Api::save_profiles($cmid, $r, $stored['token'], $changed);
        $check(
            $stored['profiles'] === $changed && $DB->count_records(Store::PROFILES, ['mmogameid' => $gameid]) === 4,
            'update without duplicates'
        );
        $record = $DB->get_record(Store::ROUNDS, ['id' => $r], '*', MUST_EXIST);
        $snapshot = json_decode($record->roundstate, true, 512, JSON_THROW_ON_ERROR);
        $right = $snapshot['question']['correctid'];
        $wrong = array_values(array_diff($snapshot['answers'], [$right]))[0];
        $v = Api::read($cmid, $r);
        $check(count($v['slots']) === 4 && !$v['choicesvisible'], 'correct size and privacy');
        $q = external_api::clean_returnvalue(Api::question_returns(), Api::question($cmid, $r));
        $check($q['progress']['agreed'] === 0 && !$q['graded'], 'no grade before voting');
        for ($i = 0; $i < 4; ++$i) {
            $v = Api::vote($cmid, $r, $i, $i === 3 ? $wrong : $right, $v['revision'], 'configured_' . $i);
        }
        if ($mode === Round::UNANIMITY) {
            $check($v['phase'] === Round::DISCUSSION, 'discussion');
            $v = Api::vote($cmid, $r, 3, $right, $v['revision'], 'configured_revision');
        }
        $check($v['phase'] === Round::AGREED, 'agreement');
        $q = external_api::clean_returnvalue(Api::question_returns(), Api::question($cmid, $r));
        $totals = $q['progress'];
        $check($totals['agreed'] === 1 && $totals['groupcorrect'] === 1, 'group totals');
        $check($totals['slots'][3]['initialcorrect'] === 0 &&
            $totals['slots'][3]['finalcorrect'] === (int)($mode === Round::UNANIMITY), 'individual totals');
        $check(Api::question($cmid, $r)['progress'] === $totals, 'no double counting');
        $next = Api::advance($cmid, $r);
        $check(!$next['finished'] && $next['roundid'] !== $r, 'advance');
        $check(Api::start($cmid, $mode, 0)['roundid'] === $next['roundid'], 'resume latest round');
        $check(Api::question($cmid, $next['roundid'])['progress'] === $totals, 'retain earlier totals');
        $check(Api::profiles($cmid, $next['roundid']) === $stored, 'persistent profiles follow actors between rounds');
        $this->setAdminUser();
        $reject(fn() => Api::profiles($cmid, $next['roundid']), 'foreign station profiles denied');
        $reject(fn() => Api::save_profiles($cmid, $next['roundid'], $stored['token'], $changed), 'foreign station save denied');
        $reject(fn() => Api::read($cmid, $next['roundid']), 'foreign station read denied');
        $this->setUser($student);
        $players = $DB->get_records('mmogame_aa_users', ['mmogameid' => $gameid, 'kind' => 'moodle', 'instanceid' => $userid]);
        $check(count($players) === 4, 'four stable station actors');
        foreach ($players as $player) {
            $check((int)$player->sessionexpires === 0, 'prototype does not issue active legacy key');
        }
        $check(!$DB->record_exists('mmogame_aa_grades', ['mmogameid' => $gameid]), 'legacy grades untouched');
        $check(!$DB->record_exists('mmogame_quiz_attempts', ['mmogameid' => $gameid]), 'legacy attempts untouched');
        $this->setAdminUser();
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Majority vote and station isolation through GUID dispatcher.
     */
    public function test_guid_majority(): void {
        $this->run_guid('majority');
    }

    /**
     * Unanimous vote and discussion through GUID dispatcher.
     */
    public function test_guid_unanimity(): void {
        $this->run_guid('unanimity');
    }

    /**
     * Native external API, role permissions, profiles, votes and persistence.
     */
    public function test_moodle_majority(): void {
        $this->run_moodle('majority');
    }

    /**
     * Native external API with disagreement and later consensus.
     */
    public function test_moodle_unanimity(): void {
        $this->run_moodle('unanimity');
    }
}
