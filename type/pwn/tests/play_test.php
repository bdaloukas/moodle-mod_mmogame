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

namespace mmogametype_pwn;

use mmogametype_pwn\external\play;
use mmogametype_pwn\local\engine;
use mmogametype_pwn\local\provider;
use mmogametype_pwn\local\teacher;
use mod_mmogame\external\start_sessions;
use mod_mmogame\local\backup\participant_backup;
use mod_mmogame\local\backup\settings;
use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\lifecycle\activity_deletion;
use mod_mmogame\local\mmogame;

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * Test the arithmetic engine and the public station API on real activities.
 *
 * @package mmogametype_pwn
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @coversNothing
 */
final class play_test extends \advanced_testcase {
    /**
     * Exercise real parent locks with committed fixtures.
     */
    private function begin(): void {
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /**
     * Create an enabled game and ordered station keys without a question bank.
     * @param string $mode Game mode.
     * @param int $seats Participants.
     * @param string $kind Identity mechanism.
     * @param bool $student Create an enrolled player for native backup.
     */
    private function fixture(string $mode, int $seats = 1, string $kind = 'moodle', bool $student = false): array {
        global $USER;
        $data = $this->getDataGenerator();
        $course = $data->create_course(['groupmode' => 0]);
        $record = $data->create_module('mmogame', [
            'course' => $course->id, 'qbank' => '', 'typemode' => 'pwn-' . $mode, 'type' => 'pwn', 'mode' => $mode,
            'pin' => 145612, 'enabled' => 1, 'selection' => 'heuristic', 'numgame' => 1, 'kinduser' => $kind,
            'typepwn_sequence' => $kind === 'guid' ? 0 : 1, 'typepwn_limit' => 10, 'typepwn_seats' => $seats,
            'groupmode' => 0,
        ]);
        $game = mmogame::create(new mmogame_database_moodle(), (int)$record->id);
        $game->update_state(1);
        if ($student) {
            $pupil = $data->create_user();
            $data->enrol_user($pupil->id, $course->id, 'student');
            $this->setUser($pupil);
        }
        $user = $kind === 'moodle' ? (string)$USER->id : '12345678-56de-4ad0-88ef-42c10bf9ab10';
        $start = start_sessions::execute($game->get_id(), $kind, $user, $seats, 4, 8, 145612);
        $this->assertCount($seats, $start['sessionkeys']);
        return [$record, implode(',', $start['sessionkeys']), $game];
    }

    /**
     * Invoke the public endpoint.
     * @param mixed ...$args Arguments.
     */
    private function call(mixed ...$args): array {
        return json_decode(play::execute(...$args), true, 20, JSON_THROW_ON_ERROR);
    }

    /**
     * Drop into a column with the public credential.
     * @param string $keys Sessions.
     * @param array $user Credential.
     * @param int $column Destination.
     */
    private function drop(string $keys, array $user, int $column): array {
        return $this->call($keys, 'drop', '', $user['seat'], $user['key'], $user['revision'], $column);
    }

    /**
     * Compare a fixed sample from PWN 2025 and exercise both overflow and contiguous top matches.
     */
    public function test_original_rules(): void {
        $state = engine::start('alone', provider::DEFAULTS, [0], 1);
        $digits = '';
        for ($i = 0; $i < 40; $i++) {
            $digits .= engine::tasks($state)[0]['number'];
            engine::commit($state, 0, 1 + $i % 9);
        }
        $this->assertSame('2723488715657119512161945197939917166723', $digits);
        $this->assertSame(0, engine::match_count([2, 1, 7], 9));
        $this->assertSame(6, engine::match_count([8, 1, 1, 1, 1, 1, 4], 9));
        $state = engine::start('step', provider::DEFAULTS, [0], 1);
        $well = &$state['wells'][0];
        foreach ([8, 2, 3, 4, 9] as $n) {
            engine::land($well, provider::DEFAULTS, 4, $n);
        }
        $this->assertSame(4, $well['score']);
        $this->assertSame([8], $well['cols'][3]);
        $well['cols'][3] = array_fill(0, 10, 4);
        engine::land($well, provider::DEFAULTS, 4, 5);
        $this->assertTrue($well['lost']);
        $this->assertSame(4, $well['score']);
    }

    /**
     * Every generated puzzle is solvable for the full range of target sums.
     */
    public function test_puzzles(): void {
        foreach (range(5, 20) as $sum) {
            foreach (range(1, 20) as $seed) {
                $state = engine::start('puzzle', ['sum' => $sum] + provider::DEFAULTS, [0], $seed);
                for ($i = 0; $i < 5; $i++) {
                    $n = engine::tasks($state)[0]['number'];
                    foreach ($state['wells'][0]['cols'] as $k => $col) {
                        if (array_sum($col) + $n === $sum) {
                            engine::commit($state, 0, $k + 1);
                            break;
                        }
                    }
                    $this->assertSame($i + 1, $state['turn']);
                }
                $this->assertSame('solved', $state['end']);
            }
        }
    }

    /**
     * Test every registered mode with real station sessions, including two independent boards.
     */
    public function test_registered_modes(): void {
        $this->begin();
        foreach (provider::MODES as $mode => [$min, $max]) {
            $seats = $max === 1 ? 1 : max($min, 2);
            [$record, $keys, $game] = $this->fixture($mode, $seats);
            $backup = settings::project($game->get_rgame(), false);
            $this->assertSame('', $backup->qbank);
            $this->assertSame($seats, json_decode($backup->modeparams)->seats);
            $res = $this->call($keys, 'open');
            $this->assertSame($mode, $res['mode']);
            $this->assertCount($mode === 'split' ? 2 : 1, $res['tables']);
            foreach ($res['tables'] as $table) {
                $this->assertArrayNotHasKey('queue', $table);
                $this->assertArrayNotHasKey('pending', $table);
                $this->assertSame(in_array($mode, engine::MANUAL, true), $table['speed'] === 0);
                $users = array_column($table['users'], null, 'seat');
                foreach ($table['tasks'] as $task) {
                    $out = $this->drop($keys, $users[$task['seat']], $task['left']);
                }
                $this->assertSame('placed', $out['feedback']);
                $this->assertSame(1, $out['tables'][0]['turn']);
                $this->assertSame('stale', $this->drop($keys, $users[$task['seat']], $task['left'])['feedback']);
            }
            foreach ($this->call($keys, 'open')['tables'] as $table) {
                $this->assertSame(1, $table['turn']);
            }
        }
    }

    /**
     * Hide pending ballots, preserve votes on reload and resolve only with the required threshold.
     */
    public function test_vote(): void {
        $this->begin();
        foreach (['unanimity', 'majority'] as $mode) {
            [, $keys] = $this->fixture($mode, 3);
            $table = $this->call($keys, 'open')['tables'][0];
            $users = $table['users'];
            $this->drop($keys, $users[0], 6);
            $reload = $this->call($keys, 'open')['tables'][0];
            $this->assertTrue($reload['tasks'][0]['locked']);
            $this->assertSame([], $reload['votes']);
            $this->drop($keys, $users[1], 6);
            $out = $this->drop($keys, $users[2], 7);
            $this->assertSame([6 => 2, 7 => 1], $out['tables'][0]['votes']);
            if ($mode === 'unanimity') {
                $this->assertSame('revote', $out['feedback']);
                $this->assertSame(0, $out['tables'][0]['turn']);
                foreach ($out['tables'][0]['users'] as $user) {
                    $out = $this->drop($keys, $user, 6);
                }
            }
            $this->assertSame(1, $out['tables'][0]['turn']);
            $this->assertSame([2], $out['tables'][0]['wells'][0]['cols'][5]);
        }
    }

    /**
     * Verify period scores, scoring idempotency, teacher pause and activity isolation.
     */
    public function test_lifecycle(): void {
        global $DB;
        $this->begin();
        [$record, $keys] = $this->fixture('step');
        $user = $this->call($keys, 'open')['tables'][0]['users'][0];
        $next = $this->drop($keys, $user, 4)['tables'][0]['users'][0];
        $res = $this->drop($keys, $next, 4);
        $this->assertSame([2], array_values($res['grades']));
        $this->assertSame([2], array_values($this->drop($keys, $next, 4)['grades']));
        teacher::apply($record->cmid, 'state0', 1);
        $this->assertSame(0, $this->call($keys, 'sync')['state']);
        teacher::apply($record->cmid, 'nextperiod', 1);
        $this->assertSame(2, $this->call($keys, 'sync')['period']);
        teacher::apply($record->cmid, 'state1', 2);
        $this->assertSame(0, $this->call($keys, 'open')['tables'][0]['turn']);
        teacher::apply($record->cmid, 'previousperiod', 2);
        $this->assertSame(0, $this->call($keys, 'sync')['state']);
        teacher::apply($record->cmid, 'state1', 1);
        $this->assertSame(2, $this->call($keys, 'open')['tables'][0]['turn']);
        [$other, $otherkeys] = $this->fixture('split', 2);
        $this->call($otherkeys, 'open');
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $record->id]);
        activity_deletion::purge_context(\core\context\module::instance($record->cmid));
        $provider = new provider();
        $this->assertFalse($provider->has_activity_data($record->id));
        $this->assertTrue($provider->has_activity_data($other->id));
        $this->assertTrue(activity_deletion::delete((int)$other->id));
        $this->assertFalse($provider->has_activity_data($other->id));
    }

    /**
     * An asynchronous opponent must receive exactly the same ten random numbers.
     */
    public function test_async_duel(): void {
        global $CFG;
        $this->begin();
        $root = $CFG->wwwroot;
        try {
            $CFG->wwwroot = 'https://example.invalid';
            set_config('forcelogin', 0);
            [, $keys, $game] = $this->fixture('aduel', 1, 'guid');
            $digits = [];
            foreach ([0, 1] as $i) {
                if ($i) {
                    $uuid = 'f52e3e12-ddda-4c8c-82b5-aa335dc5a75d';
                    $rival = start_sessions::execute($game->get_id(), 'guid', $uuid, 1, 4, 8, 145612);
                    $keys = $rival['sessionkeys'][0];
                }
                $out = $this->call($keys, 'open');
                $this->assertSame($i ? 'duelplay' : 'duelnew', $out['duel']['status']);
                for ($k = 0; $k < 10; $k++) {
                    $table = $out['tables'][0];
                    $digits[$i][] = $table['tasks'][0]['number'];
                    $out = $this->drop($keys, $table['users'][0], 1 + $k % 9);
                }
            }
            $this->assertSame($digits[0], $digits[1]);
            $this->assertSame('draw', $out['duel']['outcome']);
        } finally {
            $CFG->wwwroot = $root;
        }
    }

    /**
     * Preview follows the player's next zone. Locked seats cannot submit twice.
     */
    public function test_rotating_zones(): void {
        foreach ([2, 3, 4] as $n) {
            $settings = ['preview' => 1] + provider::DEFAULTS;
            $state = engine::start('splitcoop', $settings, range(0, $n - 1), 1);
            for ($k = 0; $k < 5; $k++) {
                $tasks = engine::tasks($state);
                $columns = [];
                foreach ($tasks as $task) {
                    $columns = array_merge($columns, range($task['left'], $task['right']));
                    engine::commit($state, $task['seat'], $task['left']);
                }
                sort($columns);
                $this->assertSame(range(1, 9), $columns);
                $this->assertSame(array_column($tasks, 'next'), array_column(engine::tasks($state), 'number'));
            }
            $this->assertSame(5, $state['turn']);
        }
    }

    /**
     * Different game modes have distinct turn order, ranking and victory conditions.
     */
    public function test_finishes_and_rotation(): void {
        $state = engine::start('splitteamrace', provider::DEFAULTS, [0, 1, 2, 3, 4], 1);
        foreach ([[0, 1], [2, 3], [1, 4], [0, 3]] as $seats) {
            $tasks = engine::tasks($state);
            $this->assertSame($seats, array_keys($tasks));
            $this->assertCount(1, array_unique(array_column($tasks, 'number')));
            foreach ($seats as $seat) {
                engine::commit($state, $seat, 1);
            }
        }
        $this->assertSame([1, 1], array_column($state['wells'], 'rank'));
        $this->assertSame(engine::result($state, 0), engine::result($state, 4));
        $state = engine::start('splitrelay', provider::DEFAULTS, [0, 1, 2], 1);
        foreach ([0, 1, 2, 0] as $seat) {
            $this->assertSame([$seat], array_keys(engine::tasks($state)));
            engine::commit($state, $seat, 1);
        }
        $state = engine::start('cooperative', ['goal' => 5] + provider::DEFAULTS, [0, 1, 2], 1);
        for ($i = 0; $i < 2; $i++) {
            foreach ([0, 1, 2] as $seat) {
                engine::commit($state, $seat, 1);
            }
        }
        $this->assertSame('reached', $state['end']);
        foreach ([0, 1, 2] as $seat) {
            $this->assertSame([6, 2, 0], engine::result($state, $seat));
        }
        $state = engine::start('splitsurvival', provider::DEFAULTS, [0, 1], 1);
        $state['wells'][0]['cols'][0] = array_fill(0, 10, 4);
        engine::commit($state, 1, 1);
        engine::commit($state, 0, 1);
        $this->assertSame('survival', $state['end']);
        $this->assertSame([2, 1], array_column($state['wells'], 'rank'));
        $state = engine::start('marathon', provider::DEFAULTS, [0], 1);
        for ($i = 0; $i < 5; $i++) {
            engine::commit($state, 0, $i + 1);
        }
        $this->assertSame(2800, engine::project($state)['speed']);
        $this->assertSame(0, engine::project(engine::start('step', provider::DEFAULTS, [0], 1))['speed']);
    }

    /**
     * Invalid moves leave the snapshot unchanged, including an out-of-zone drop and a repeat proposal.
     */
    public function test_invalid_moves(): void {
        $this->begin();
        [, $keys] = $this->fixture('splitcoop', 2);
        $table = $this->call($keys, 'open')['tables'][0];
        $user = $table['users'][0];
        foreach ([0, 5, 10] as $col) {
            try {
                $this->drop($keys, $user, $col);
                $this->fail('Invalid column was accepted');
            } catch (\invalid_parameter_exception $ex) {
                $this->assertSame($table, $this->call($keys, 'open')['tables'][0]);
            }
        }
        $waiting = $this->drop($keys, $user, 1)['tables'][0];
        $this->assertSame('stale', $this->drop($keys, $user, 1)['feedback']);
        try {
            $this->drop($keys, $waiting['users'][0], 2);
            $this->fail('Locked proposal was accepted');
        } catch (\invalid_parameter_exception $ex) {
            $this->assertSame($waiting, $this->call($keys, 'open')['tables'][0]);
        }
        try {
            $this->call(implode(',', array_reverse(explode(',', $keys))), 'open');
            $this->fail('Reordered station was accepted');
        } catch (\moodle_exception $ex) {
            $this->assertSame('collaborationaccessdenied', $ex->errorcode);
        }
    }

    /**
     * Class challenge gives each identity one attempt per period using the same random stream.
     */
    public function test_class_challenge(): void {
        global $CFG;
        $this->begin();
        $root = $CFG->wwwroot;
        try {
            $CFG->wwwroot = 'https://example.invalid';
            set_config('forcelogin', 0);
            [, $keys, $game] = $this->fixture('classchallenge', 1, 'guid');
            $uuid = 'f52e3e12-ddda-4c8c-82b5-aa335dc5a75d';
            $second = start_sessions::execute($game->get_id(), 'guid', $uuid, 1, 4, 8, 145612);
            $digits = [];
            foreach ([$keys, $second['sessionkeys'][0]] as $i => $key) {
                $out = $this->call($key, 'open');
                for ($k = 0; $k < 10; $k++) {
                    $table = $out['tables'][0];
                    $digits[$i][] = $table['tasks'][0]['number'];
                    $out = $this->drop($key, $table['users'][0], 1 + $k % 9);
                }
                $this->assertSame('limitreached', $out['tables'][0]['end']);
                $user = $out['tables'][0]['users'][0];
                try {
                    $this->call($key, 'next', '', 0, $user['key'], $user['revision']);
                    $this->fail('Challenge could restart');
                } catch (\invalid_parameter_exception $ex) {
                    $this->assertSame(1, $this->call($key, 'open')['tables'][0]['round']);
                }
            }
            $this->assertSame($digits[0], $digits[1]);
        } finally {
            $CFG->wwwroot = $root;
        }
    }

    /**
     * Completing one board in Split never resets another player's progress or credentials.
     */
    public function test_independent_rounds(): void {
        $this->begin();
        [, $keys] = $this->fixture('split', 2);
        $tables = $this->call($keys, 'open')['tables'];
        $first = $this->drop($keys, $tables[0]['users'][0], 1)['tables'][0];
        $second = $tables[1];
        for ($i = 0; $i < 10; $i++) {
            $second = $this->drop($keys, $second['users'][0], $i % 9 + 1)['tables'][0];
        }
        $user = $second['users'][0];
        $new = $this->call($keys, 'next', '', 1, $user['key'], $user['revision'])['tables'][0];
        $this->assertSame(2, $new['round']);
        $this->assertNotSame($user['key'], $new['users'][0]['key']);
        $this->assertSame([$first, $new], $this->call($keys, 'open')['tables']);
    }

    /**
     * Finish one independent well and begin the next with a known number stream.
     *
     * @return array
     */
    private function played_private_pwn(): array {
        global $DB, $USER;
        $this->begin();
        [$record, $keys] = $this->fixture('alone', 1, 'moodle', true);
        $studentid = (int)$USER->id;
        $table = $this->call($keys, 'open')['tables'][0];
        for ($i = 0; $i < 10; $i++) {
            $column = $i < 2 ? 1 : $i;
            $table = $this->drop($keys, $table['users'][0], $column)['tables'][0];
        }
        $user = $table['users'][0];
        $table = $this->call($keys, 'next', '', 0, $user['key'], $user['revision'])['tables'][0];
        $this->drop($keys, $table['users'][0], 1);
        $this->setAdminUser();
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $record->id]);
        return [$DB->get_record('mmogame', ['id' => $record->id], '*', MUST_EXIST), (int)$record->cmid, $keys, $studentid];
    }

    /**
     * Validate the native Moodle archive with the heuristic selection policy.
     */
    public function test_native_participant_backup_restore(): void {
        $this->native_private_pwn();
    }

    /**
     * Transport independent history through native backup and restore, not an identity-only map.
     */
    private function native_private_pwn(): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        [$source, $cmid, $key, $studentid] = $this->played_private_pwn();
        $scope = ['mmogameid' => $source->id];
        $before = array_values($DB->get_records(provider::TABLE, $scope, 'numattempt ASC'));
        $this->assertCount(2, $before);
        $this->assertEquals(2, $before[0]->grade);
        $this->assertGreaterThan(0, $before[0]->timeanswer);
        $this->assertEquals(1, $before[1]->steps);
        $this->assertEquals(0, $before[1]->timeanswer);
        $sourceactor = $DB->get_record('mmogame_aa_users', $scope, '*', MUST_EXIST);
        $sourcegrade = $DB->get_record('mmogame_aa_grades', $scope, '*', MUST_EXIST);
        $target = $this->getDataGenerator()->create_course();
        $bc = $rc = $file = null;
        try {
            $bc = new \backup_controller(
                \backup::TYPE_1ACTIVITY,
                $cmid,
                \backup::FORMAT_MOODLE,
                \backup::INTERACTIVE_YES,
                \backup::MODE_GENERAL,
                (int)$USER->id
            );
            $bc->get_plan()->get_setting('users')->set_value(true);
            $bc->get_plan()->get_setting('filename')->set_value('pwn-users-' . bin2hex(random_bytes(6)) . '.mbz');
            $bc->finish_ui();
            $bc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $bc->get_status());
            $file = $bc->get_results()['backup_destination'];
            $mbz = make_request_directory() . '/pwn-users.mbz';
            $this->assertTrue($file->copy_content_to($mbz));
            $bc->destroy();
            $bc = null;
            $name = \restore_controller::get_tempdir_name(SITEID, (int)$USER->id);
            $path = make_backup_temp_directory($name);
            $this->assertNotFalse(get_file_packer('application/vnd.moodle.backup')->extract_to_pathname($mbz, $path));
            $files = glob($path . '/activities/mmogame_*/mmogame.xml');
            $this->assertCount(1, $files);
            $xml = simplexml_load_file($files[0], 'SimpleXMLElement', LIBXML_NONET);
            $this->assertNotFalse($xml);
            $this->assertSame('3', (string)$xml->mmogame->backupformat);
            $this->assertSame((string)$studentid, (string)$xml->mmogame->participantusers->participantuser->userid);
            $payload = base64_decode((string)$xml->mmogame->participantpayload, true);
            $this->assertNotFalse($payload);
            $this->assertStringNotContainsString($key, $payload);
            $this->assertStringNotContainsString('attemptkey', $payload);
            $this->assertStringNotContainsString('sessionkey', $payload);
            $this->assertStringNotContainsString('roundid', $payload);
            foreach ($before as $row) {
                $this->assertStringNotContainsString($row->attemptkey, $payload);
            }
            $rc = new \restore_controller(
                $name,
                $target->id,
                \backup::INTERACTIVE_NO,
                \backup::MODE_GENERAL,
                (int)$USER->id,
                \backup::TARGET_EXISTING_ADDING
            );
            $this->assertTrue((bool)$rc->get_plan()->get_setting('users')->get_value());
            $this->assertTrue($rc->execute_precheck());
            $rc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $rc->get_status());
            $copy = $DB->get_record('mmogame', ['course' => $target->id], '*', MUST_EXIST);
            $this->assertSame('pwn', $copy->type);
            $this->assertSame('alone', $copy->mode);
            $this->assertSame('heuristic', $copy->selection);
            $this->assertEquals(0, $copy->enabled);
            $destination = ['mmogameid' => $copy->id];
            $actor = $DB->get_record('mmogame_aa_users', $destination, '*', MUST_EXIST);
            $this->assertEquals($studentid, $actor->instanceid);
            $this->assertNotSame($sourceactor->sessionkey, $actor->sessionkey);
            $this->assertEquals(0, $actor->sessionexpires);
            $grade = $DB->get_record('mmogame_aa_grades', $destination, '*', MUST_EXIST);
            foreach (['grade', 'theta', 'thetafull', 'countalone', 'countmastered'] as $field) {
                $this->assertEquals($sourcegrade->$field, $grade->$field);
            }
            $after = array_values($DB->get_records(provider::TABLE, $destination, 'numattempt ASC'));
            $this->assertCount(2, $after);
            foreach ($before as $i => $row) {
                $restored = $after[$i];
                $this->assertEquals($actor->id, $restored->auserid);
                $this->assertEquals($restored->id, $restored->roundid);
                $this->assertNotSame($row->attemptkey, $restored->attemptkey);
                foreach (
                    ['numgame', 'numattempt', 'revision', 'grade', 'lost', 'steps', 'timestart', 'timeanswer', 'layout'] as $field
                ) {
                    $this->assertEquals($row->$field, $restored->$field);
                }
            }
            $this->assertFalse($DB->record_exists('mmogame_aa_stats', $destination));
            $this->assertFalse($DB->record_exists('mmogame_as_irt', $destination));
            $this->assertEquals($before, array_values($DB->get_records(provider::TABLE, $scope, 'numattempt ASC')));
        } finally {
            if ($rc) {
                $rc->destroy();
            }
            if ($bc) {
                $bc->destroy();
            }
            if ($file) {
                $file->delete();
            }
        }
    }

    /**
     * Refuse damaged state and roll back all common data.
     */
    public function test_participant_restore_rollback(): void {
        global $DB;
        [$source, $cmid] = $this->played_private_pwn();
        [$settings] = participant_backup::backup($source->id, $cmid);
        $data = participant_backup::prepare_restore($settings, true, $source->course);
        $this->assertSame([], $data['queries']);
        $target = $this->getDataGenerator()->create_module('mmogame', [
            'course' => $source->course, 'typemode' => 'pwn-alone', 'kinduser' => 'moodle', 'enabled' => 0,
            'pin' => 416372, 'selection' => 'heuristic', 'qbank' => '', 'typepwn_sequence' => 1, 'typepwn_limit' => 10,
        ]);
        $badscore = $badstream = $badseat = $badkey = $data;
        $badscore['typedata']['boards'][0]['grade'] = 99;
        $layout = json_decode($badstream['typedata']['boards'][0]['layout'], true, 16, JSON_THROW_ON_ERROR);
        $layout['queue'] = [9, 9];
        $badstream['typedata']['boards'][0]['layout'] = json_encode($layout, JSON_THROW_ON_ERROR);
        $layout['seats'] = [0, 1];
        $badseat['typedata']['boards'][0]['layout'] = json_encode($layout, JSON_THROW_ON_ERROR);
        $badkey['typedata']['boards'][0]['roundid'] = 1;
        foreach ([$badscore, $badstream, $badseat, $badkey] as $invalid) {
            try {
                participant_backup::restore($target->id, $target->cmid, $invalid, static fn(string $kind, int $id): int => $id);
                $this->fail('Manipulated PWN well was accepted');
            } catch (\LogicException $e) {
                $this->assertNotEmpty($e->getMessage());
                foreach ([provider::TABLE, 'mmogame_aa_users', 'mmogame_aa_grades', 'mmogame_aa_states'] as $table) {
                    $this->assertFalse($DB->record_exists($table, ['mmogameid' => $target->id]));
                }
            }
        }
        $unsupported = clone $source;
        $unsupported->mode = 'classchallenge';
        $this->assertFalse(participant_backup::supports($unsupported));
    }

    /**
     * Exercise the four other independent policies with portable snapshots.
     */
    public function test_participant_private_modes(): void {
        global $DB;
        $this->begin();
        foreach (['step', 'marathon', 'puzzle', 'sprint'] as $mode) {
            [$record, $keys] = $this->fixture($mode, 1, 'moodle', true);
            $table = $this->call($keys, 'open')['tables'][0];
            $this->drop($keys, $table['users'][0], 1);
            $this->setAdminUser();
            $DB->set_field('mmogame', 'enabled', 0, ['id' => $record->id]);
            [$settings] = participant_backup::backup($record->id, $record->cmid);
            $data = participant_backup::prepare_restore($settings, true, $record->course);
            $this->assertSame([], $data['queries']);
            $this->assertCount(1, $data['typedata']['boards']);
            $target = $this->getDataGenerator()->create_module('mmogame', [
                'course' => $record->course, 'typemode' => 'pwn-' . $mode, 'kinduser' => 'moodle', 'enabled' => 0,
                'pin' => 416372, 'selection' => 'heuristic', 'qbank' => '', 'typepwn_sequence' => 1, 'typepwn_limit' => 10,
            ]);
            participant_backup::restore($target->id, $target->cmid, $data, static fn(string $kind, int $id): int => $id);
            $row = $DB->get_record(provider::TABLE, ['mmogameid' => $target->id], '*', MUST_EXIST);
            $this->assertEquals($row->id, $row->roundid);
            $this->assertSame($data['typedata']['boards'][0]['layout'], $row->layout);
            $actor = $DB->get_record('mmogame_aa_users', ['mmogameid' => $target->id], '*', MUST_EXIST);
            $context = \core\context\module::instance($target->cmid);
            $export = \mod_mmogame\privacy\account_export::collect($context, (int)$actor->instanceid);
            $this->assertSame('account_linked_individual', $export['actors'][0]['attribution']);
            $this->assertNotEmpty($export['actors'][0]['pwn_boards']);
            \mod_mmogame\privacy\provider::delete_data_for_users(new \core_privacy\local\request\approved_userlist(
                $context,
                'mod_mmogame',
                [(int)$actor->instanceid]
            ));
            $this->assertFalse($DB->record_exists(provider::TABLE, ['mmogameid' => $target->id]));
            $this->assertTrue($DB->record_exists(provider::TABLE, ['mmogameid' => $record->id]));
        }
    }

    /**
     * Verify personal export, approved deletion and another pupil's surviving records.
     */
    public function test_private_account_privacy(): void {
        $this->private_account_privacy();
    }

    /**
     * Play a second independent pupil in the same activity, then exercise the parent privacy pipeline.
     */
    private function private_account_privacy(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/mmogame/tests/local/private_type_privacy_scenario.php');
        [$source, $cmid, , $studentid] = $this->played_private_pwn();
        $pupil = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($pupil->id, $source->course, 'student');
        $DB->set_field('mmogame', 'enabled', 1, ['id' => $source->id]);
        $this->setUser($pupil);
        $key = start_sessions::execute(
            (int)$source->id,
            'moodle',
            (string)$pupil->id,
            1,
            4,
            8,
            (int)$source->pin
        )['sessionkeys'][0];
        $table = $this->call($key, 'open')['tables'][0];
        $this->drop($key, $table['users'][0], 1);
        $this->setAdminUser();
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $source->id]);
        \mod_mmogame\private_type_privacy_scenario::check(
            $this,
            $source,
            $cmid,
            $studentid,
            (int)$pupil->id,
            provider::TABLE,
            'pwn_boards'
        );
    }

    /**
     * Refuse a foreign game archive and a wrong-type board before any backup or approved batch deletion.
     */
    public function test_release_cross_type_transport_boundary(): void {
        global $DB;
        [$source, $cmid, , $studentid] = $this->played_private_pwn();
        $course = $DB->get_record('course', ['id' => $source->course], '*', MUST_EXIST);
        $pupil = $DB->get_record('user', ['id' => $studentid], '*', MUST_EXIST);
        $target = $this->getDataGenerator()->get_plugin_generator('mod_mmogame')->create_browser_game([
            'course' => $course->shortname, 'name' => 'Foreign quiz', 'mode' => 'alone',
        ]);
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $target->id]);
        [$settings] = participant_backup::backup($source->id, $cmid);
        $payload = participant_backup::prepare_restore($settings, true, $source->course);
        $boards = $DB->get_records(provider::TABLE, ['mmogameid' => $source->id], 'id ASC');
        $this->assertNotEmpty($boards);
        try {
            participant_backup::restore($target->id, $target->cmid, $payload, static fn(string $kind, int $id): int => $id);
            $this->fail('A PWN archive was imported into a Quiz activity');
        } catch (\LogicException $e) {
            $this->assertSame('Foreign participant payload', $e->getMessage());
        }
        foreach ([provider::TABLE, 'mmogame_quiz_attempts', 'mmogame_aa_users', 'mmogame_aa_grades'] as $table) {
            $this->assertFalse($DB->record_exists($table, ['mmogameid' => $target->id]));
        }
        $this->assertEquals($boards, $DB->get_records(provider::TABLE, ['mmogameid' => $source->id], 'id ASC'));

        // Recreate a valid Moodle-account registration, then inject a single inconsistent type-owned
        // row with otherwise valid activity and actor references. A scope-only check would miss this.
        $DB->set_field('mmogame', 'enabled', 1, ['id' => $target->id]);
        $this->setUser($pupil);
        $started = start_sessions::execute((int)$target->id, 'moodle', (string)$studentid, 1, 2, 4, 123456);
        $this->assertCount(1, $started['sessionkeys']);
        $this->setAdminUser();
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $target->id]);
        $actor = $DB->get_record('mmogame_aa_users', ['sessionkey' => $started['sessionkeys'][0]], '*', MUST_EXIST);
        $board = reset($boards);
        $DB->update_record(provider::TABLE, (object)[
            'id' => $board->id, 'mmogameid' => $target->id, 'auserid' => $actor->id,
        ]);
        $before = $DB->get_records(provider::TABLE, [], 'id ASC');
        $users = $DB->get_records('mmogame_aa_users', [], 'id ASC');
        $grades = $DB->get_records('mmogame_aa_grades', [], 'id ASC');
        try {
            participant_backup::backup($target->id, $target->cmid);
            $this->fail('Backup silently omitted foreign type-owned records');
        } catch (\LogicException $e) {
            $this->assertSame('Unexpected data owned by a different game type', $e->getMessage());
        }
        $context = \core\context\module::instance($cmid);
        $targetcontext = \core\context\module::instance($target->cmid);
        $approval = new \core_privacy\local\request\approved_contextlist(
            $pupil,
            'mod_mmogame',
            [$context->id, $targetcontext->id]
        );
        try {
            \mod_mmogame\privacy\provider::delete_data_for_user($approval);
            $this->fail('Foreign type data did not block the approved batch');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertEquals($before, $DB->get_records(provider::TABLE, [], 'id ASC'));
        $this->assertEquals($users, $DB->get_records('mmogame_aa_users', [], 'id ASC'));
        $this->assertEquals($grades, $DB->get_records('mmogame_aa_grades', [], 'id ASC'));
        $this->assertFalse($DB->is_transaction_started());

        // Repair the deliberately corrupted test row, verify a fresh accepted backup and erase
        // only the approved PWN activity, keeping the other activity's registration unchanged.
        $DB->update_record(provider::TABLE, $board);
        [$settings] = participant_backup::backup($source->id, $cmid);
        $restored = participant_backup::prepare_restore($settings, true, $source->course);
        $this->assertEquals($payload, $restored);
        \mod_mmogame\privacy\provider::delete_data_for_users(new \core_privacy\local\request\approved_userlist(
            $context,
            'mod_mmogame',
            [$studentid]
        ));
        $this->assertFalse($DB->record_exists(provider::TABLE, ['mmogameid' => $source->id]));
        $this->assertEquals($actor, $DB->get_record('mmogame_aa_users', ['id' => $actor->id], '*', MUST_EXIST));
        $this->assertTrue($DB->record_exists('mmogame', ['id' => $target->id]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Nine independent wells accept a move from the ninth seat.
     */
    public function test_split_nine_players(): void {
        global $DB;
        $this->begin();
        [, $keys] = $this->fixture('split', 9);
        $avatars = array_keys($DB->get_records('mmogame_aa_avatars', [], 'id', 'id', 0, 9));
        $this->assertCount(9, $avatars);
        $tables = $this->call($keys, 'open', implode(',', $avatars))['tables'];
        $this->assertCount(9, $tables);
        $moved = $this->drop($keys, $tables[8]['users'][0], 1);
        $this->assertSame('placed', $moved['feedback']);
        $this->assertSame(1, $moved['tables'][0]['turn']);
        $this->assertSame($tables[0], $this->call($keys, 'open')['tables'][0]);
    }
}
