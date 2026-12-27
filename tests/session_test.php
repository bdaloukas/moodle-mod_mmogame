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
 * Integration tests for legacy quiz session web services.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame;

use mod_mmogame\external\start_session;
use mod_mmogame\external\start_sessions;
use mod_mmogame\local\legacy_access;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
/**
 * Tests session creation and optional appearance data against Moodle.
 *
 * @coversNothing
 */
final class session_test extends \advanced_testcase {
    /**
     * Verify the legacy single- and multi-session service contracts.
     */
    public function test_services(): void {
        global $DB, $USER;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $data = $this->getDataGenerator();
        $course = $data->create_course();
        $generator = $data->get_plugin_generator('mod_mmogame');
        $category = $generator->create_bank_category((int)$course->id);
        $game = $data->create_module('mmogame', [
            'course' => $course->id,
            'qbank' => 'moodlequestion',
            'categoryid1' => $category->id,
            'pin' => 123456,
            'numgame' => 1,
            'type' => 'quiz',
            'mode' => 'aduel',
            'typemode' => 'quiz-aduel',
            'kinduser' => 'moodle',
            'selection' => 'heuristic',
            'enabled' => 1,
        ]);
        $first = start_session::execute((int)$game->id, 'moodle', (string)$USER->id);
        $this->assertArrayNotHasKey('errorcode', $first);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $first['sessionkey']);
        $this->assertArrayNotHasKey('avatars', $first);
        $this->assertArrayNotHasKey('colorpalettes', $first);
        foreach ([1, 10] as $count) {
            $result = start_session::execute((int)$game->id, 'moodle', (string)$USER->id, $count, $count);
            $this->assertArrayNotHasKey('errorcode', $result);
            $this->assertSame($first['sessionkey'], $result['sessionkey']);
            $this->assertCount($count, $result['avatars']);
            $this->assertCount($count, $result['avatarids']);
            $this->assertCount($count, $result['colorpalettes']);
            $this->assertCount($count, $result['colorpaletteids']);
        }
        $result = start_sessions::execute((int)$game->id, 'moodle', (string)$USER->id, 8, 10, 10);
        $this->assertArrayNotHasKey('errorcode', $result);
        $this->assertCount(8, $result['sessionkeys']);
        $this->assertCount(8, array_unique($result['sessionkeys']));
        $this->assertSame($first['sessionkey'], $result['sessionkeys'][0]);
        foreach ($result['sessionkeys'] as $index => $key) {
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $key);
            $user = $DB->get_record('mmogame_aa_users', ['sessionkey' => $key], '*', MUST_EXIST);
            $this->assertEquals($game->id, $user->mmogameid);
            $this->assertEquals($USER->id, $user->instanceid);
            $this->assertEquals($index, $user->splitnum);
        }
    }

    /**
     * Moodle account sessions cannot be issued or reused for a different account.
     */
    public function test_account_identity_boundary(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $data = $this->getDataGenerator();
        $course = $data->create_course();
        $category = $data->get_plugin_generator('mod_mmogame')->create_bank_category((int)$course->id);
        $game = $data->create_module('mmogame', [
            'course' => $course->id, 'qbank' => 'moodlequestion', 'categoryid1' => $category->id,
            'pin' => 123456, 'type' => 'quiz', 'mode' => 'alone', 'typemode' => 'quiz-alone',
            'kinduser' => 'moodle', 'selection' => 'heuristic', 'enabled' => 1,
        ]);
        $a = $data->create_user();
        $b = $data->create_user();
        $data->enrol_user($a->id, $course->id);
        $data->enrol_user($b->id, $course->id);
        $gid = (int)$game->id;
        $this->setUser($a);
        $own = start_session::execute($gid, 'moodle', (string)$a->id);
        $this->assertArrayHasKey('sessionkey', $own);
        $before = $DB->get_records('mmogame_aa_users', ['mmogameid' => $gid], 'id ASC');
        $operations = [
            static fn() => start_session::execute($gid, 'moodle', (string)$b->id),
            static fn() => start_sessions::execute($gid, 'moodle', (string)$b->id, 2),
            static fn() => start_session::execute($gid, 'guid', 'fixture-guid'),
            static fn() => start_sessions::execute($gid, 'guid', 'fixture-guid', 2),
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('Unexpected session authorization');
            } catch (\moodle_exception $e) {
                $this->assertSame('collaborationaccessdenied', $e->errorcode);
            }
        }
        $this->setUser($b);
        $key = $own['sessionkey'];
        $operations = [
            static fn() => \mmogametype_quiz\external\get_highscore::execute($key, 1),
            static fn() => \mmogametype_quiz\external\get_attempt::execute($key),
            static fn() => \mmogametype_quiz\external\set_answer::execute($key, str_repeat('a', 64), '1', ''),
            static fn() => \mmogametype_quiz\external\get_attempts_split::execute($key),
            static fn() => \mmogametype_quiz\external\send_answers_split::execute(
                $key,
                str_repeat('a', 64),
                '1',
                '1',
                '2',
                $key,
                '0'
            ),
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('Unexpected session reuse');
            } catch (\moodle_exception $e) {
                $this->assertSame('collaborationaccessdenied', $e->errorcode);
            }
        }
        $this->assertEquals($before, $DB->get_records('mmogame_aa_users', ['mmogameid' => $gid], 'id ASC'));
    }

    /**
     * Build a legacy GUID activity in a disposable Moodle course.
     *
     * @return \stdClass Activity record.
     */
    private function guid_game(): \stdClass {
        $data = $this->getDataGenerator();
        $course = $data->create_course(['visible' => 1, 'groupmode' => 0]);
        $category = $data->get_plugin_generator('mod_mmogame')->create_bank_category((int)$course->id);
        return $data->create_module('mmogame', [
            'course' => $course->id,
            'qbank' => 'moodlequestion',
            'categoryid1' => $category->id,
            'pin' => 123456,
            'numgame' => 1,
            'type' => 'quiz',
            'mode' => 'alone',
            'typemode' => 'quiz-alone',
            'kinduser' => 'guid',
            'selection' => 'heuristic',
            'enabled' => 1,
            'visible' => 1,
            'groupmode' => 0,
        ]);
    }

    /**
     * Assert a denied external request without accepting unrelated exceptions.
     *
     * @param callable $operation Operation under test.
     * @param string $errorcode Expected Moodle error code.
     */
    private function assert_access_denied(callable $operation, string $errorcode = 'collaborationaccessdenied'): void {
        try {
            $operation();
            $this->fail('Unexpected legacy access');
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
        }
    }

    /**
     * Require PIN admission before creating GUID rows, and revalidate the activity on subsequent calls.
     */
    public function test_guid_pin_boundary(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $game = $this->guid_game();
        $gid = (int)$game->id;
        $cm = get_coursemodule_from_instance('mmogame', $gid, $game->course, false, MUST_EXIST);
        $uuid = 'b98e2a74-26b4-4f91-a9d5-916710b80e18';
        $root = $CFG->wwwroot;
        $dir = $CFG->dataroot . '/mmogame_legacy_guid_limits/' . $gid;
        // PHPUnit uses a synthetic wwwroot; exercise the configured HTTPS policy explicitly.
        $CFG->wwwroot = 'https://www.example.com/moodle';
        set_config('forcelogin', 0);
        $this->setUser($DB->get_record('user', ['username' => 'guest'], '*', MUST_EXIST));
        try {
            $users = $DB->count_records('mmogame_aa_users', ['mmogameid' => $gid]);
            $guids = $DB->count_records('mmogame_aa_users_guid');
            $operations = [
                static fn() => start_session::execute($gid, 'guid', $uuid),
                static fn() => start_session::execute($gid, 'guid', $uuid, 0, 0, 999999),
                static fn() => start_sessions::execute($gid, 'guid', $uuid, 2, 0, 0, 999999),
                static fn() => start_session::execute($gid, 'guid', 'predictable', 0, 0, 123456),
                static fn() => legacy_access::require_guid_gate($gid, 999999),
            ];
            foreach ($operations as $operation) {
                $this->assert_access_denied($operation);
            }
            $this->assertSame($users, $DB->count_records('mmogame_aa_users', ['mmogameid' => $gid]));
            $this->assertSame($guids, $DB->count_records('mmogame_aa_users_guid'));
            set_config('forcelogin', 1);
            $this->assert_access_denied(static fn() => start_session::execute($gid, 'guid', $uuid, 0, 0, 123456));
            set_config('forcelogin', 0);
            $DB->set_field('course_modules', 'visible', 0, ['id' => $cm->id]);
            $this->assert_access_denied(static fn() => start_session::execute($gid, 'guid', $uuid, 0, 0, 123456));
            $DB->set_field('course_modules', 'visible', 1, ['id' => $cm->id]);
            $DB->set_field('course_modules', 'groupmode', 1, ['id' => $cm->id]);
            $this->assert_access_denied(static fn() => start_session::execute($gid, 'guid', $uuid, 0, 0, 123456));
            $DB->set_field('course_modules', 'groupmode', 0, ['id' => $cm->id]);
            $this->assertSame($users, $DB->count_records('mmogame_aa_users', ['mmogameid' => $gid]));
            $this->assertSame($guids, $DB->count_records('mmogame_aa_users_guid'));
            legacy_access::require_guid_gate($gid, 123456);
            $first = start_session::execute($gid, 'guid', $uuid, 0, 0, 123456);
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $first['sessionkey']);
            $group = start_sessions::execute($gid, 'guid', $uuid, 2, 0, 0, 123456);
            $this->assertSame([], $group['colorpalettes']);
            $this->assertCount(2, $group['sessionkeys']);
            $this->assertSame($first['sessionkey'], $group['sessionkeys'][0]);
            $actor = $DB->get_record('mmogame_aa_users', ['sessionkey' => $first['sessionkey']], '*', MUST_EXIST);
            legacy_access::require_actor($actor);
            $DB->set_field('mmogame', 'enabled', 0, ['id' => $gid]);
            $this->assert_access_denied(static fn() => start_session::execute($gid, 'guid', $uuid, 0, 0, 123456));
            $this->assert_access_denied(static fn() => legacy_access::require_actor($actor));
            $this->assert_access_denied(
                static fn() => \mmogametype_quiz\external\get_highscore::execute($first['sessionkey'], 1)
            );
            $this->assertSame($users + 2, $DB->count_records('mmogame_aa_users', ['mmogameid' => $gid]));
            $this->assertSame($guids + 1, $DB->count_records('mmogame_aa_users_guid'));
        } finally {
            $CFG->wwwroot = $root;
            if (is_dir($dir)) {
                remove_dir($dir);
            }
        }
    }

    /**
     * An expired credential must never become valid again after a legitimate new admission.
     */
    public function test_expired_guid_keys_are_rotated(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $game = $this->guid_game();
        $gid = (int)$game->id;
        $uuid = 'b98e2a74-26b4-4f91-a9d5-916710b80e18';
        $root = $CFG->wwwroot;
        $dir = $CFG->dataroot . '/mmogame_legacy_guid_limits/' . $gid;
        $CFG->wwwroot = 'https://www.example.com/moodle';
        set_config('forcelogin', 0);
        $this->setUser($DB->get_record('user', ['username' => 'guest'], '*', MUST_EXIST));
        try {
            $first = start_sessions::execute($gid, 'guid', $uuid, 2, 0, 0, 123456)['sessionkeys'];
            $actors = $DB->get_records('mmogame_aa_users', ['mmogameid' => $gid], 'splitnum ASC');
            $this->assertCount(2, $actors);
            $DB->set_field('mmogame_aa_users', 'sessionexpires', time() - 1, ['mmogameid' => $gid]);
            $renewed = start_session::execute($gid, 'guid', $uuid, 0, 0, 123456)['sessionkey'];
            $this->assertNotSame($first[0], $renewed);
            $new = start_sessions::execute($gid, 'guid', $uuid, 2, 0, 0, 123456)['sessionkeys'];
            $this->assertSame($renewed, $new[0]);
            $this->assertNotSame($first[1], $new[1]);
            $this->assertSame([], array_intersect($first, $new));
            $this->assertEquals(array_keys($actors), array_keys(
                $DB->get_records('mmogame_aa_users', ['mmogameid' => $gid], 'splitnum ASC')
            ));
            foreach ($first as $oldkey) {
                $this->assertFalse($DB->record_exists('mmogame_aa_users', ['sessionkey' => $oldkey]));
                $result = \mmogametype_quiz\external\get_highscore::execute($oldkey, 1);
                $this->assertSame('no_user', json_decode($result, true, 512, JSON_THROW_ON_ERROR)['errorcode']);
            }
        } finally {
            $CFG->wwwroot = $root;
            if (is_dir($dir)) {
                remove_dir($dir);
            }
        }
    }

    /**
     * Updating a PIN expires every local legacy GUID key, without changing actor identity or another activity.
     */
    public function test_guid_pin_change_revokes_sessions(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/mod/mmogame/lib.php');
        $game = $this->guid_game();
        $other = $this->guid_game();
        $gid = (int)$game->id;
        $otherid = (int)$other->id;
        $uuid = 'b98e2a74-26b4-4f91-a9d5-916710b80e18';
        $root = $CFG->wwwroot;
        $CFG->wwwroot = 'https://www.example.com/moodle';
        set_config('forcelogin', 0);
        $this->setUser($DB->get_record('user', ['username' => 'guest'], '*', MUST_EXIST));
        try {
            $old = start_sessions::execute($gid, 'guid', $uuid, 2, 0, 0, 123456)['sessionkeys'];
            $otherkey = start_session::execute($otherid, 'guid', $uuid, 0, 0, 123456)['sessionkey'];
            $actors = $DB->get_records('mmogame_aa_users', ['mmogameid' => $gid], 'id ASC');
            $otheractor = $DB->get_record('mmogame_aa_users', ['sessionkey' => $otherkey], '*', MUST_EXIST);
            $this->assertCount(2, $actors);
            $this->setAdminUser();
            $this->assertTrue(mmogame_update_instance((object)['instance' => $gid, 'pin' => 123456]));
            $this->assertEquals($actors, $DB->get_records('mmogame_aa_users', ['mmogameid' => $gid], 'id ASC'));
            $this->assert_access_denied(
                static fn() => mmogame_update_instance((object)['instance' => $gid, 'pin' => 0]),
                'missing_pin'
            );
            $this->assertEquals(123456, $DB->get_field('mmogame', 'pin', ['id' => $gid]));
            $this->assertEquals($actors, $DB->get_records('mmogame_aa_users', ['mmogameid' => $gid], 'id ASC'));
            $this->assertTrue(mmogame_update_instance((object)['instance' => $gid, 'pin' => 654321]));
            $this->assertEquals(654321, $DB->get_field('mmogame', 'pin', ['id' => $gid]));
            $this->assertEquals($otheractor, $DB->get_record('mmogame_aa_users', ['id' => $otheractor->id]));
            $expired = $DB->get_records('mmogame_aa_users', ['mmogameid' => $gid], 'id ASC');
            foreach ($actors as $id => $actor) {
                $actor->sessionexpires = 0;
                $this->assertEquals($actor, $expired[$id]);
            }
            $this->setUser($DB->get_record('user', ['username' => 'guest'], '*', MUST_EXIST));
            $this->assert_access_denied(static fn() => start_session::execute($gid, 'guid', $uuid, 0, 0, 123456));
            foreach ($old as $key) {
                $result = \mmogametype_quiz\external\get_highscore::execute($key, 1);
                $this->assertSame('no_user', json_decode($result, true, 512, JSON_THROW_ON_ERROR)['errorcode']);
            }
            $new = start_sessions::execute($gid, 'guid', $uuid, 2, 0, 0, 654321)['sessionkeys'];
            $this->assertCount(2, $new);
            $this->assertSame([], array_intersect($old, $new));
            $this->assertEquals(array_keys($actors), array_keys(
                $DB->get_records('mmogame_aa_users', ['mmogameid' => $gid], 'id ASC')
            ));
            $this->setAdminUser();
            $this->assertTrue(mmogame_update_instance((object)['instance' => $gid, 'pin' => 123456]));
            $this->setUser($DB->get_record('user', ['username' => 'guest'], '*', MUST_EXIST));
            foreach (array_merge($old, $new) as $key) {
                $result = \mmogametype_quiz\external\get_highscore::execute($key, 1);
                $this->assertSame('no_user', json_decode($result, true, 512, JSON_THROW_ON_ERROR)['errorcode']);
            }
            $this->assertSame($otherkey, start_session::execute($otherid, 'guid', $uuid, 0, 0, 123456)['sessionkey']);
        } finally {
            $CFG->wwwroot = $root;
            foreach ([$gid, $otherid] as $id) {
                $dir = $CFG->dataroot . '/mmogame_legacy_guid_limits/' . $id;
                if (is_dir($dir)) {
                    remove_dir($dir);
                }
            }
        }
    }

    /**
     * Same-activity nested operations are supported; cross-activity nesting fails and releases the lock.
     */
    public function test_legacy_activity_lock_scope(): void {
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->assertSame(
            42,
            legacy_access::with_game_lock(1, static fn() => legacy_access::with_game_lock(1, static fn() => 42))
        );
        try {
            legacy_access::with_game_lock(1, static fn() => legacy_access::with_game_lock(2, static fn() => null));
            $this->fail('Nested cross-activity lock unexpectedly succeeded');
        } catch (\LogicException $e) {
            $this->assertSame('Nested legacy operation changed activity', $e->getMessage());
        }
        $factory = \core\lock\lock_config::get_lock_factory('mod_mmogame_collaboration');
        $lock = $factory->get_lock('game_1', 1);
        $this->assertNotFalse($lock);
        $lock->release();
        $this->assertSame('released', legacy_access::with_game_lock(2, static fn() => 'released'));
    }

    /**
     * Gate and both session APIs share a bounded failed-PIN counter before issuing any credential.
     */
    public function test_guid_admission_rate(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $game = $this->guid_game();
        $gid = (int)$game->id;
        $uuid = 'a4d5ef2c-9b18-4537-b16f-8fd71ac78535';
        $root = $CFG->wwwroot;
        $dir = $CFG->dataroot . '/mmogame_legacy_guid_limits/' . $gid;
        $CFG->wwwroot = 'https://www.example.com/moodle';
        set_config('forcelogin', 0);
        $this->setUser($DB->get_record('user', ['username' => 'guest'], '*', MUST_EXIST));
        try {
            $before = $DB->count_records('mmogame_aa_users_guid');
            for ($i = 0; $i < 20; $i++) {
                if ($i % 2 === 0) {
                    $this->assert_access_denied(static fn() => legacy_access::require_guid_gate($gid, 999999));
                } else {
                    $this->assert_access_denied(static fn() => start_sessions::execute($gid, 'guid', $uuid, 2, 0, 0, 999999));
                }
            }
            $this->assert_access_denied(
                static fn() => start_session::execute($gid, 'guid', $uuid, 0, 0, 123456),
                'collaborationratelimited'
            );
            $this->assertSame(0, $DB->count_records('mmogame_aa_users', ['mmogameid' => $gid]));
            $this->assertSame($before, $DB->count_records('mmogame_aa_users_guid'));
        } finally {
            $CFG->wwwroot = $root;
            if (is_dir($dir)) {
                remove_dir($dir);
            }
        }
    }

    /**
     * Teacher controls reuse the activity lock and always act on the freshly loaded game.
     */
    public function test_teacher_controls_reload_state_under_lock(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $game = $this->guid_game();
        $other = $this->guid_game();
        $gid = (int)$game->id;
        $cm = get_coursemodule_from_instance('mmogame', $gid, $game->course, false, MUST_EXIST);
        $cmid = (int)$cm->id;
        $scope = ['mmogameid' => $gid, 'numgame' => 1];
        $this->assertFalse($DB->record_exists('mmogame_aa_states', $scope));
        $snapshot = legacy_access::with_page_game($cmid, static fn($fresh) => $fresh);
        $this->assertSame(0, $snapshot->get_state());
        $this->assertSame(1, $DB->count_records('mmogame_aa_states', $scope));
        legacy_access::with_game_lock($gid, static function () use ($cmid): void {
            \mmogametype_quiz\local\legacy_teacher::apply($cmid, ['nextstate']);
        });
        $this->assertEquals(1, $DB->get_field('mmogame_aa_states', 'state', $scope));
        $this->assertSame(0, $snapshot->get_state());
        \mmogametype_quiz\local\legacy_teacher::apply($cmid, ['nextstate']);
        $this->assertEquals(1, $DB->get_field('mmogame_aa_states', 'state', $scope));
        \mmogametype_quiz\local\legacy_teacher::apply($cmid, ['prevstate']);
        $this->assertEquals(0, $DB->get_field('mmogame_aa_states', 'state', $scope));
        \mmogametype_quiz\local\legacy_teacher::apply($cmid, ['prevnumgame']);
        $this->assertEquals(1, $DB->get_field('mmogame', 'numgame', ['id' => $gid]));
        \mmogametype_quiz\local\legacy_teacher::apply($cmid, ['nextnumgame']);
        $this->assertEquals(2, $DB->get_field('mmogame', 'numgame', ['id' => $gid]));
        $this->assertFalse($DB->record_exists('mmogame_aa_states', ['mmogameid' => $other->id]));
        $data = $this->getDataGenerator();
        $student = $data->create_user();
        $data->enrol_user($student->id, $game->course, 'student');
        $this->setUser($student);
        try {
            \mmogametype_quiz\local\legacy_teacher::apply($cmid, ['nextstate']);
            $this->fail('Student was allowed to change teacher controls');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('mmogame_aa_states', ['mmogameid' => $gid, 'numgame' => 2]));
    }

    /**
     * Course-local report permissions must not grant access to another activity or all restricted groups.
     */
    public function test_report_context_boundary(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $game = $this->guid_game();
        $other = $this->guid_game();
        $cm = get_coursemodule_from_instance('mmogame', $game->id, $game->course, false, MUST_EXIST);
        $othercm = get_coursemodule_from_instance('mmogame', $other->id, $other->course, false, MUST_EXIST);
        $data = $this->getDataGenerator();
        $teacher = $data->create_user();
        $data->enrol_user($teacher->id, $game->course, 'editingteacher');
        $data->enrol_user($teacher->id, $other->course, 'student');
        $this->setUser($teacher);
        $context = legacy_access::require_report_context($cm);
        $this->assertEquals($cm->id, $context->instanceid);
        try {
            legacy_access::require_report_context($othercm);
            $this->fail('Report access granted in an unrelated course');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->setAdminUser();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $context->id, true);
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $cm->id]);
        rebuild_course_cache($game->course, true);
        $cm = get_coursemodule_from_id('mmogame', $cm->id, 0, false, MUST_EXIST);
        $this->setUser($teacher);
        $this->assertFalse(has_capability('moodle/site:accessallgroups', $context));
        try {
            legacy_access::require_report_context($cm);
            $this->fail('Unfiltered report access granted without all-groups capability');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
    }
}
