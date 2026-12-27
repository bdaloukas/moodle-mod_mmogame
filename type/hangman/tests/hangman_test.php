<?php
// This file is part of Moodle - https://moodle.org/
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

namespace mmogametype_hangman;

use mmogametype_hangman\local\bank;
use mmogametype_hangman\local\mmogametype_hangman as game;
use mmogametype_hangman\local\rules;
use mod_mmogame\local\backup\participant_backup;
use mod_mmogame\local\backup\settings;
use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\lifecycle\activity_deletion;
use mod_mmogame\local\mmogame;
use mod_mmogame\local\type_registry;
use mod_mmogame\privacy\account_export;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
/**
 * Hangman contract and gameplay tests against real Moodle question, user and module records.
 *
 * @package mmogametype_hangman
 * @copyright 2026 Vasilis Daloukas
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @coversNothing
 */
final class hangman_test extends \advanced_testcase {
    /**
     * Prepare a site with transaction boundaries controlled by MMOGame.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /**
     * Make a real question bank with four eligible words and two ineligible answers.
     *
     * @param string $mode Stored mode name.
     * @param string $selection Selection policy.
     * @return game New, initially stopped game.
     */
    private function activity(string $mode, string $selection = 'heuristic'): game {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $category = $generator->get_plugin_generator('mod_mmogame')->create_bank_category((int)$course->id);
        $questions = $generator->get_plugin_generator('core_question');
        foreach (['Γάτα', 'Νερό', 'Ήλιος', 'Μήλο', 'λέξ*', 'ABC123'] as $i => $word) {
            $questions->create_question('shortanswer', 'frogtoad', [
                'category' => $category->id, 'name' => 'Hangman ' . $i,
                'questiontext' => ['text' => '<p>Clue ' . $i . '</p>', 'format' => FORMAT_HTML],
                'answer' => [$word, 'incomplete', '*'], 'fraction' => [1.0, 0.5, 0],
            ]);
        }
        $record = $generator->create_module('mmogame', [
            'course' => $course->id, 'name' => 'Hangman ' . $mode, 'qbank' => 'moodlequestion',
            'categoryid1' => $category->id, 'numgame' => 1, 'kinduser' => 'moodle', 'pin' => 414140,
            'typemode' => 'hangman-' . $mode, 'selection' => $selection, 'enabled' => 1,
        ]);
        $instance = mmogame::create(new mmogame_database_moodle(), (int)$record->id);
        $this->assertInstanceOf(game::class, $instance);
        $this->assertCount(4, bank::words($instance->get_rgame()));
        return $instance;
    }

    /**
     * Test registry discovery, type identity, seats and strict parameter handling.
     */
    public function test_registry(): void {
        global $CFG, $DB;
        $type = type_registry::get('hangman');
        $this->assertInstanceOf(local\provider::class, $type);
        $this->assertSame(['alone', 'aduel', 'step'], array_keys($type->modes()));
        $this->assertTrue($DB->record_exists('external_functions', ['name' => 'mmogametype_hangman_play']));
        foreach ($type->modes() as $name => $mode) {
            $this->assertSame(['shortanswer'], $mode->qtypes);
            $this->assertTrue(is_subclass_of($mode->gameclass, game::class));
            $this->assertTrue($mode->accepts_seats(1));
            $this->assertSame($name !== 'step', $mode->accepts_seats(2));
            $this->assertFalse($mode->accepts_seats(3));
            $this->assertFalse($mode->accepts_seats(0));
            $this->assertFileExists($CFG->dirroot . '/mod/mmogame/type/hangman/amd/build/' .
                basename($mode->amdmodule) . '.min.js');
        }
        $bad = (object)['type' => 'hangman', 'mode' => 'alone', 'qbank' => '', 'kinduser' => 'usercode'];
        $this->assertArrayHasKey('kinduser', type_registry::validate($bad));
        $this->assertArrayHasKey('qbank', type_registry::validate($bad));
        $this->expectException(\LogicException::class);
        $type->portable_params((object)['modeparams' => '{"pin":1}']);
    }

    /**
     * The larger confirmation screen receives the full bounded avatar and palette catalogues.
     */
    public function test_expanded_gate_catalogue(): void {
        global $DB;
        $g = $this->activity('alone');
        $user = (string)$this->getDataGenerator()->create_user()->id;
        $g->teacher('start', 0);
        // Use the normal installed catalogue, which provides enough options for the new gate.
        $this->assertGreaterThanOrEqual(50, $DB->count_records('mmogame_aa_avatars'));
        $this->assertGreaterThanOrEqual(24, $DB->count_records('mmogame_aa_colorpalettes'));
        foreach ([1 => 48, 2 => 32] as $count => $expected) {
            $info = $g->open_seats($count, $user);
            $this->assertCount($count, $info['sessionkeys']);
            $this->assertCount($count, array_unique($info['sessionkeys']));
            $this->assertSame(array_fill(0, $count, $expected), $info['numavatars']);
            $this->assertCount($count * $expected, $info['avatarids']);
            $this->assertCount($count * $expected, $info['avatars']);
            $this->assertCount(24, $info['colorpalettes']);
            $this->assertCount(24, array_unique($info['colorpaletteids']));
        }
    }

    /**
     * Complete the active word in a known number of misses.
     *
     * @param game $g Game instance.
     * @param array $state Initial response.
     * @param int $misses Number of deliberate wrong guesses.
     * @return array
     */
    private function finish_word(game $g, array $state, int $misses = 0): array {
        global $DB;
        $word = $DB->get_field(game::ATTEMPTS, 'concept', ['attemptkey' => $state['attemptkey']], MUST_EXIST);
        $letters = rules::fold($word);
        foreach (mb_str_split(rules::EL) as $letter) {
            if ($misses && !str_contains($letters, $letter)) {
                $misses--;
                $state = $g->move('guess', $state['attemptkey'], $letter);
            }
        }
        foreach (mb_str_split($letters) as $letter) {
            $state = $g->move('guess', $state['attemptkey'], $letter);
        }
        $this->assertTrue($state['done']);
        return $state;
    }

    /**
     * A second seat changes attribution and may not advance the first seat's attempt.
     */
    public function test_seats_and_exports(): void {
        $g = $this->activity('alone');
        $user = $this->getDataGenerator()->create_user();
        $id = (string)$user->id;
        $context = \core\context\module::instance(get_coursemodule_from_instance('mmogame', $g->get_id())->id);
        $g->teacher('start', 0);
        $key = $g->open_seats(1, $id)['sessionkeys'][0];
        $g->seat($id, 0, $key, 'device');
        $state = $g->move('start', '', '');
        $this->assertSame(5, $this->finish_word($g, $state, 1)['grade']);
        $export = account_export::collect($context, (int)$id);
        $this->assertCount(1, $export['actors'][0]['hangman_attempts']);
        $this->assertSame(5, (int)$export['actors'][0]['hangman_attempts'][0]['score']);
        foreach (['attemptkey', 'devicehash', 'concept', 'definition', 'sessionkey'] as $secret) {
            $this->assertArrayNotHasKey($secret, $export['actors'][0]['hangman_attempts'][0]);
        }
        $next = $g->move('next', $state['attemptkey'], '');
        $this->assertSame($next['attemptkey'], $g->move('next', $state['attemptkey'], '')['attemptkey']);
        [$left, $right] = $g->open_seats(2, $id)['sessionkeys'];
        $this->assertNotSame($left, $right);
        $g->seat($id, 1, $right, 'device');
        $other = $g->move('guess', $next['attemptkey'], 'Α');
        $this->assertSame('', $other['used']);
        $this->assertSame(0, $other['grade']);
        $this->assertSame(0, $this->finish_word($g, $other, 6)['points']);
        $shared = account_export::collect($context, (int)$id);
        $this->assertCount(2, $shared['actors']);
        foreach ($shared['actors'] as $actor) {
            $this->assertArrayNotHasKey('hangman_attempts', $actor);
            $this->assertArrayHasKey('hangman_attempts', $actor['record_counts']);
        }
        $g->teacher('pause', 0);
        $this->assertSame('wait', $g->move('sync', '', '')['state']);
        $this->expectException(\invalid_parameter_exception::class);
        $g->open_seats(3, $id);
    }

    /**
     * Exercise the same account admission, avatar selection and start request as the browser.
     */
    public function test_browser_account_start(): void {
        global $DB;
        $data = $this->getDataGenerator();
        $course = $data->create_course(['shortname' => 'HMAPI']);
        $record = $data->get_plugin_generator('mmogametype_hangman')->create_browser_game([
            'course' => 'HMAPI', 'name' => 'Hangman API', 'mode' => 'alone',
        ]);
        $g = mmogame::create(new mmogame_database_moodle(), (int)$record->id);
        $g->teacher('start', 0);
        $student = $data->create_user();
        $data->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);
        $post = $_POST;
        $_POST['sesskey'] = sesskey();
        try {
            $call = static function (
                string $action,
                string $session = '',
                string $attempt = '',
                string $letter = '',
                int $avatar = 0,
                int $palette = 0
            ) use ($record): array {
                $response = \mmogametype_hangman\external\play::execute(
                    (int)$record->id,
                    123456,
                    '12345678-56de-4ad0-88ef-42c10bf9ab10',
                    $action,
                    1,
                    0,
                    $session,
                    $attempt,
                    $letter,
                    $avatar,
                    $palette
                );
                return json_decode($response['payload'], true, 16, JSON_THROW_ON_ERROR);
            };
            $this->assertSame('alone', $call('intro')['mode']);
            $open = $call('open');
            $this->assertCount(1, $open['sessionkeys']);
            $key = $open['sessionkeys'][0];
            $avatar = (int)$open['avatarids'][0];
            $palette = (int)$open['colorpaletteids'][0];
            $this->assertGreaterThan(0, $avatar);
            $this->assertGreaterThan(0, $palette);
            $start = $call('start', $key, '', '', $avatar, $palette);
            $this->assertSame('play', $start['state']);
            $this->assertStringContainsString('Browser clue', $start['clue']);
            $this->assertSame('en', $start['lang']);
            $this->assertStringContainsString('_', $start['word']);
            $guess = $call('guess', $key, $start['attemptkey'], 'A');
            $this->assertSame($start['attemptkey'], $guess['attemptkey']);
            $this->assertStringContainsString('A', $guess['word']);
            $this->assertSame(0, $guess['errors']);
            $actor = $DB->get_record('mmogame_aa_users', [
                'mmogameid' => $record->id, 'kind' => 'moodle', 'instanceid' => $student->id, 'splitnum' => 0,
            ], '*', MUST_EXIST);
            $grade = $DB->get_record('mmogame_aa_grades', [
                'mmogameid' => $record->id, 'numgame' => 1, 'auserid' => $actor->id,
            ], '*', MUST_EXIST);
            $this->assertEquals($avatar, $grade->avatarid);
            $this->assertEquals($palette, $grade->colorpaletteid);
        } finally {
            $_POST = $post;
        }
    }

    /**
     * A common word remains masked until the teacher closes the round.
     */
    public function test_step(): void {
        $g = $this->activity('step');
        $g->teacher('start', 0);
        $first = null;
        foreach (['phone1', 'phone2'] as $device) {
            $id = (string)$this->getDataGenerator()->create_user()->id;
            $g->seat($id, 0, $g->open_seats(1, $id)['sessionkeys'][0], $device);
            $state = $g->move('start', '', '');
            $first ??= $state['clue'];
            $this->assertSame($first, $state['clue']);
        }
        $failed = $this->finish_word($g, $state, 6);
        $this->assertStringContainsString('_', $failed['word']);
        $g->teacher('close', 1);
        $this->assertStringNotContainsString('_', $g->move('sync', '', '')['word']);
        $g->teacher('next', 1);
        $g->teacher('next', 1);
        $next = $g->move('guess', $state['attemptkey'], 'Α');
        $this->assertSame(2, $next['round']);
        $this->assertNotSame($first, $next['clue']);
        $this->assertSame('', $next['used']);
        $this->expectException(\invalid_parameter_exception::class);
        $g->open_seats(2, $id);
    }

    /**
     * Opposite seats cannot be rivals. The offline winner receives exactly one bonus per word.
     */
    public function test_aduel(): void {
        global $DB;
        $g = $this->activity('aduel');
        $g->teacher('start', 0);
        $id = (string)$this->getDataGenerator()->create_user()->id;
        [$token, $neighbour] = $g->open_seats(2, $id)['sessionkeys'];
        $g->seat($id, 0, $token, 'device1');
        $first = $g->get_auserid();
        $words = [];
        $state = $g->move('start', '', '');
        for ($i = 0; $i < 4; $i++) {
            $words[] = $state['clue'];
            $state = $this->finish_word($g, $state);
            if ($i < 3) {
                $state = $g->move('next', $state['attemptkey'], '');
            }
        }
        $this->assertSame(24, $state['grade']);
        $g->seat($id, 1, $neighbour, 'device1');
        $g->move('start', '', '');
        $this->assertSame(2, $DB->count_records(game::PAIRS, $g->scope()));
        $id = (string)$this->getDataGenerator()->create_user()->id;
        $g->seat($id, 0, $g->open_seats(1, $id)['sessionkeys'][0], 'device2');
        $state = $g->move('start', '', '');
        foreach ($words as $i => $clue) {
            $this->assertSame($clue, $state['clue']);
            $state = $this->finish_word($g, $state, 1);
            $g->move('guess', $state['attemptkey'], 'Α');
            if ($i < 3) {
                $state = $g->move('next', $state['attemptkey'], '');
            }
        }
        $this->assertSame(20, $state['grade']);
        $points = $DB->get_field('mmogame_aa_grades', 'grade', $g->scope() + ['auserid' => $first], MUST_EXIST);
        $this->assertSame(32, (int)$points);
    }

    /**
     * Roll back an invalid cross-activity dependency. Delete only the selected activity.
     */
    public function test_isolated_deletion(): void {
        global $DB;
        $first = $this->activity('step');
        $other = $this->activity('alone');
        foreach ([$first, $other] as $g) {
            $id = (string)$this->getDataGenerator()->create_user()->id;
            $g->teacher('start', 0);
            $g->seat($id, 0, $g->open_seats(1, $id)['sessionkeys'][0], 'station');
            $g->move('start', '', '');
        }
        $before = $DB->get_records(game::ATTEMPTS, $other->scope());
        $DB->set_field(game::ATTEMPTS, 'auserid', $other->get_auserid(), $first->scope());
        try {
            activity_deletion::delete($first->get_id());
            $this->fail('A foreign actor must block deletion.');
        } catch (\LogicException $e) {
            $this->assertTrue($DB->record_exists(game::ROUNDS, $first->scope()));
            $this->assertTrue($DB->record_exists(game::ATTEMPTS, $first->scope()));
        }
        $DB->set_field(game::ATTEMPTS, 'auserid', $first->get_auserid(), $first->scope());
        $this->assertTrue(activity_deletion::delete($first->get_id()));
        $this->assertFalse($DB->record_exists(game::ROUNDS, $first->scope()));
        $this->assertFalse($DB->record_exists(game::ATTEMPTS, $first->scope()));
        $this->assertEquals($before, $DB->get_records(game::ATTEMPTS, $other->scope()));
        $this->assertSame(0, activity_deletion::orphan_counts()[game::ATTEMPTS]);
    }

    /**
     * The two locale files describe every stored attempt field.
     */
    public function test_metadata(): void {
        $collection = new \core_privacy\local\metadata\collection('mmogametype_hangman');
        $items = privacy\provider::get_metadata($collection)->get_collection();
        $this->assertCount(1, $items);
        $table = reset($items);
        $this->assertSame(game::ATTEMPTS, $table->get_name());
        $inventory = json_decode(file_get_contents(__DIR__ . '/../docs/privacy_inventory.json'), true, 512, JSON_THROW_ON_ERROR);
        $fields = $table->get_privacy_fields();
        $this->assertSame($inventory['tables'][game::ATTEMPTS]['fields'], array_keys($fields));
        foreach (['el', 'en'] as $lang) {
            $string = [];
            require(__DIR__ . '/../lang/' . $lang . '/mmogametype_hangman.php');
            foreach (array_merge([$table->get_summary()], $fields) as $key) {
                $this->assertNotEmpty($string[$key]);
            }
        }
    }

    /**
     * Exercise a Moodle activity edit and a real settings-only backup after a player has started.
     */
    public function test_backup_and_restore(): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        require_once($CFG->dirroot . '/mod/mmogame/lib.php');
        $g = $this->activity('alone');
        $cm = get_coursemodule_from_instance('mmogame', $g->get_id(), 0, false, MUST_EXIST);
        $this->assertTrue(mmogame_update_instance((object)['instance' => $g->get_id(), 'name' => 'Restorable']));
        $g->teacher('start', 0);
        $id = (string)$this->getDataGenerator()->create_user()->id;
        $g->seat($id, 0, $g->open_seats(1, $id)['sessionkeys'][0], 'desk');
        $state = $g->move('start', '', '');
        $this->assertNotEmpty($state['attemptkey']);
        $target = $this->getDataGenerator()->create_course();
        $bc = $rc = $file = null;
        try {
            $bc = new \backup_controller(
                \backup::TYPE_1ACTIVITY,
                $cm->id,
                \backup::FORMAT_MOODLE,
                \backup::INTERACTIVE_YES,
                \backup::MODE_GENERAL,
                (int)$USER->id
            );
            $bc->get_plan()->get_setting('users')->set_value(false);
            $bc->get_plan()->get_setting('filename')->set_value('hangman-' . bin2hex(random_bytes(6)) . '.mbz');
            $bc->finish_ui();
            $bc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $bc->get_status());
            $file = $bc->get_results()['backup_destination'];
            $mbz = make_request_directory() . '/hangman.mbz';
            $this->assertTrue($file->copy_content_to($mbz));
            $bc->destroy();
            $bc = null;
            $name = \restore_controller::get_tempdir_name(SITEID, (int)$USER->id);
            $path = make_backup_temp_directory($name);
            $this->assertNotFalse(get_file_packer('application/vnd.moodle.backup')->extract_to_pathname($mbz, $path));
            $files = glob($path . '/activities/mmogame_*/mmogame.xml');
            $this->assertCount(1, $files);
            $xml = file_get_contents($files[0]);
            $this->assertStringNotContainsString($state['attemptkey'], $xml);
            $this->assertStringNotContainsString('<pin>', $xml);
            $rc = new \restore_controller(
                $name,
                $target->id,
                \backup::INTERACTIVE_NO,
                \backup::MODE_GENERAL,
                (int)$USER->id,
                \backup::TARGET_EXISTING_ADDING
            );
            $this->assertTrue($rc->execute_precheck());
            $rc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $rc->get_status());
            $copy = $DB->get_record('mmogame', ['course' => $target->id], '*', MUST_EXIST);
            $this->assertSame('Restorable', $copy->name);
            $this->assertSame('hangman', $copy->type);
            $this->assertSame('alone', $copy->mode);
            $this->assertEquals(0, $copy->enabled);
            $this->assertCount(1, settings::categories($copy->qbankparams));
            $this->assertCount(4, bank::words($copy));
            $this->assertFalse(type_registry::get('hangman')->has_activity_data((int)$copy->id));
            $this->assertTrue($DB->record_exists(game::ATTEMPTS, $g->scope()));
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
     * Independent privacy callbacks must not block other activities or unrelated accounts.
     */
    public function test_privacy_callback_scope(): void {
        global $DB;
        $g = $this->activity('alone');
        $cm = get_coursemodule_from_instance('mmogame', $g->get_id(), 0, false, MUST_EXIST);
        $context = \core\context\module::instance($cm->id);
        $owner = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $g->teacher('start', 0);
        $id = (string)$owner->id;
        $g->seat($id, 0, $g->open_seats(1, $id)['sessionkeys'][0], 'desk');
        $g->move('start', '', '');
        $before = $DB->get_records(game::ATTEMPTS, $g->scope());
        $this->assertNotEmpty($before);
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->get_plugin_generator('mod_mmogame')->create_browser_game([
            'course' => $course->shortname, 'name' => 'Other type', 'mode' => 'alone',
        ]);
        $quizcm = get_coursemodule_from_instance('mmogame', $quiz->id, 0, false, MUST_EXIST);
        $quizcontext = \core\context\module::instance($quizcm->id);
        privacy\provider::delete_data_for_users(new \core_privacy\local\request\approved_userlist(
            $quizcontext,
            'mmogametype_hangman',
            [$owner->id]
        ));
        privacy\provider::delete_data_for_users(new \core_privacy\local\request\approved_userlist(
            $context,
            'mmogametype_hangman',
            [$other->id]
        ));
        privacy\provider::delete_data_for_users(new \core_privacy\local\request\approved_userlist(
            $context,
            'mod_mmogame',
            [$owner->id]
        ));
        try {
            privacy\provider::delete_data_for_users(new \core_privacy\local\request\approved_userlist(
                $context,
                'mmogametype_hangman',
                [$owner->id]
            ));
            $this->fail('An unsupported erasure was reported as completed.');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertEquals($before, $DB->get_records(game::ATTEMPTS, $g->scope()));
    }

    /**
     * Populated Hangman cannot silently fall back to an empty participant backup.
     */
    public function test_populated_userinfo_is_unsupported(): void {
        $g = $this->activity('aduel');
        $cm = get_coursemodule_from_instance('mmogame', $g->get_id(), 0, false, MUST_EXIST);
        $g->teacher('start', 0);
        $id = (string)$this->getDataGenerator()->create_user()->id;
        $g->seat($id, 0, $g->open_seats(1, $id)['sessionkeys'][0], 'desk');
        $g->move('start', '', '');
        $this->assertFalse(\mod_mmogame\local\backup\participant_backup::supports($g->get_rgame()));
        $this->expectException(\LogicException::class);
        \mod_mmogame\local\backup\empty_userinfo::project($g->get_id(), (int)$cm->id);
    }

    /**
     * Finish one word and start the next, leaving two untouched reservations.
     *
     * @param string $selection Selection policy.
     * @return array
     */
    private function played_private_hangman(string $selection): array {
        global $DB;
        $g = $this->activity('alone', $selection);
        $source = $g->get_rgame();
        $cm = get_coursemodule_from_instance('mmogame', $g->get_id(), 0, false, MUST_EXIST);
        $pupil = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($pupil->id, $source->course, 'student');
        $g->teacher('start', 0);
        $this->setUser($pupil);
        $id = (string)$pupil->id;
        $key = $g->open_seats(1, $id)['sessionkeys'][0];
        $g->seat($id, 0, $key, 'desk');
        $state = $g->move('start', '', '');
        $state = $this->finish_word($g, $state, 1);
        $state = $g->move('next', $state['attemptkey'], '');
        // The letter Ζ does not occur in any eligible answer.
        $state = $g->move('guess', $state['attemptkey'], 'Ζ');
        $this->assertFalse($state['done']);
        $this->setAdminUser();
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $source->id]);
        return [$DB->get_record('mmogame', ['id' => $source->id], '*', MUST_EXIST), (int)$cm->id, $key, (int)$pupil->id];
    }

    /**
     * Validate the native Moodle archive with the heuristic selection policy.
     */
    public function test_native_participant_backup_restore(): void {
        $this->native_private_hangman('heuristic');
    }

    /**
     * Validate the native Moodle archive with online IRT, preserving stored calibration.
     */
    public function test_native_online_irt_backup_restore(): void {
        $this->native_private_hangman('irt');
    }

    /**
     * Transport independent history through native backup and restore, not an identity-only map.
     *
     * @param string $selection Selection method.
     */
    private function native_private_hangman(string $selection): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        [$source, $cmid, $key, $studentid] = $this->played_private_hangman($selection);
        $scope = ['mmogameid' => $source->id];
        $before = array_values($DB->get_records(game::ATTEMPTS, $scope, 'numattempt ASC'));
        $this->assertCount(4, $before);
        $this->assertEquals(5, $before[0]->score);
        $this->assertGreaterThan(0, $before[0]->timeanswer);
        $this->assertNotEmpty($before[1]->letters);
        $this->assertEquals(0, $before[1]->timeanswer);
        $this->assertEquals(0, $before[2]->timestart);
        $this->assertEquals(0, $before[3]->timestart);
        $sourceactor = $DB->get_record('mmogame_aa_users', $scope, '*', MUST_EXIST);
        $sourcegrade = $DB->get_record('mmogame_aa_grades', $scope, '*', MUST_EXIST);
        $sourceirt = $DB->get_records('mmogame_as_irt', $scope, 'queryid ASC');
        $sourcestats = $DB->get_records('mmogame_aa_stats', $scope, 'queryid ASC');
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
            $bc->get_plan()->get_setting('filename')->set_value('hangman-users-' . bin2hex(random_bytes(6)) . '.mbz');
            $bc->finish_ui();
            $bc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $bc->get_status());
            $file = $bc->get_results()['backup_destination'];
            $mbz = make_request_directory() . '/hangman-users.mbz';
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
            $this->assertStringNotContainsString('devicehash', $payload);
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
            $this->assertSame('hangman', $copy->type);
            $this->assertSame('alone', $copy->mode);
            $this->assertSame($selection, $copy->selection);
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
            $after = array_values($DB->get_records(game::ATTEMPTS, $destination, 'numattempt ASC'));
            $this->assertCount(4, $after);
            $bank = bank::words($copy);
            $querymap = [];
            foreach ($before as $i => $row) {
                $restored = $after[$i];
                $this->assertEquals($actor->id, $restored->auserid);
                $this->assertNotSame($row->attemptkey, $restored->attemptkey);
                $this->assertSame('', $restored->devicehash);
                foreach (
                    ['numgame', 'numattempt', 'positionnum', 'batchsize', 'definition', 'concept', 'lang',
                        'letters', 'errors', 'iscorrect', 'score', 'timestart', 'timeanswer'] as $field
                ) {
                    $this->assertEquals($row->$field, $restored->$field);
                }
                $this->assertSame($row->concept, $bank[$restored->queryid]->concept);
                $querymap[$row->queryid] = $restored->queryid;
            }
            $this->assertCount(count($sourcestats), $DB->get_records('mmogame_aa_stats', $destination));
            foreach ($sourcestats as $stat) {
                $mapped = $DB->get_record('mmogame_aa_stats', $destination + [
                    'numgame' => $stat->numgame, 'auserid' => $actor->id, 'queryid' => $querymap[$stat->queryid],
                ], '*', MUST_EXIST);
                foreach (['countcorrect', 'countused', 'counterror', 'timeerror', 'nextattempt', 'serialcorrects'] as $field) {
                    $this->assertEquals($stat->$field, $mapped->$field);
                }
            }
            $this->assertCount(count($sourceirt), $DB->get_records('mmogame_as_irt', $destination));
            if ($selection === 'irt') {
                $this->assertNotEmpty($sourceirt);
            }
            foreach ($sourceirt as $item) {
                $mapped = $DB->get_record('mmogame_as_irt', $destination + [
                    'numgame' => $item->numgame, 'queryid' => $querymap[$item->queryid],
                ], '*', MUST_EXIST);
                foreach (['difficulty', 'difficultyfull', 'irtrank', 'timemodified', 'isvalid'] as $field) {
                    $this->assertEquals($item->$field, $mapped->$field);
                }
            }
            $this->assertEquals($before, array_values($DB->get_records(game::ATTEMPTS, $scope, 'numattempt ASC')));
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
     * Reject stale source snapshots and roll back bad attempts on restore.
     */
    public function test_participant_restore_rollback(): void {
        global $DB;
        [$source, $cmid] = $this->played_private_hangman('heuristic');
        [$settings] = participant_backup::backup($source->id, $cmid);
        $data = participant_backup::prepare_restore($settings, true, $source->course);
        $this->assertCount(4, $data['typedata']['attempts']);
        $target = $this->getDataGenerator()->create_module('mmogame', [
            'course' => $source->course, 'typemode' => 'hangman-alone', 'kinduser' => 'moodle', 'enabled' => 0,
            'pin' => 416372, 'selection' => 'heuristic', 'qbank' => 'moodlequestion', 'categoryid1' => $source->qbankparams,
        ]);
        $badscore = $badletters = $badword = $badbatch = $badkey = $data;
        $badscore['typedata']['attempts'][0]['score'] = 99;
        $badletters['typedata']['attempts'][1]['letters'] = 'ΖΖ';
        $badword['typedata']['attempts'][2]['concept'] = 'OTHER';
        array_pop($badbatch['typedata']['attempts']);
        $badkey['typedata']['attempts'][0]['attemptkey'] = 'unexpected';
        foreach ([$badscore, $badletters, $badword, $badbatch, $badkey] as $invalid) {
            try {
                participant_backup::restore($target->id, $target->cmid, $invalid, static fn(string $kind, int $id): int => $id);
                $this->fail('Manipulated Hangman attempt was accepted');
            } catch (\LogicException $e) {
                $this->assertNotEmpty($e->getMessage());
                foreach (
                    [game::ATTEMPTS, 'mmogame_aa_users', 'mmogame_aa_grades', 'mmogame_aa_stats',
                        'mmogame_aa_states', 'mmogame_as_heuristic'] as $table
                ) {
                    $this->assertFalse($DB->record_exists($table, ['mmogameid' => $target->id]));
                }
            }
        }
        $row = $DB->get_record(game::ATTEMPTS, ['mmogameid' => $source->id, 'numattempt' => 1], '*', MUST_EXIST);
        $DB->set_field(game::ATTEMPTS, 'concept', 'OTHER', ['id' => $row->id]);
        try {
            participant_backup::backup($source->id, $cmid);
            $this->fail('Changed Hangman snapshot was accepted');
        } catch (\LogicException $e) {
            $this->assertSame('Hangman word snapshot changed', $e->getMessage());
        } finally {
            $DB->set_field(game::ATTEMPTS, 'concept', $row->concept, ['id' => $row->id]);
        }
    }

    /**
     * Check Greek, English, repeated letters, mistakes and score ties.
     */
    public function test_rules(): void {
        $this->assertSame('ΗΛΙΟΣ Ι Υ Σ', rules::fold('Ήλιος ΐ ΰ ς'));
        $this->assertSame('el', rules::language('Μαΐου'));
        $this->assertSame('en', rules::language('ice cream'));
        foreach (['*', 'abc*', '2026', 'ΓάταA', '!!!', ''] as $bad) {
            $this->assertNull(rules::language($bad));
        }
        $row = (object)['concept' => 'Μαμά', 'lang' => 'el', 'letters' => '', 'errors' => 0, 'timeanswer' => 0];
        $this->assertTrue(rules::guess($row, 'ά'));
        $this->assertSame('_Α_Α', rules::mask($row->concept, $row->letters));
        foreach (['Α', 'AM', 'B'] as $invalid) {
            $this->assertFalse(rules::guess($row, $invalid));
        }
        $this->assertTrue(rules::guess($row, 'χ'));
        $this->assertFalse(rules::guess($row, 'Χ'));
        $this->assertSame(1, $row->errors);
        $this->assertTrue(rules::guess($row, 'μ'));
        $this->assertSame(5, $row->score);
        $this->assertFalse(rules::guess($row, 'Κ'));
        $this->assertSame(0, rules::bonus(3, 3));
        $this->assertSame(2, rules::bonus(4, 3));
        $this->assertSame(0, rules::bonus(0, 0));
        $this->assertSame('I__ ___A_', rules::mask('ice cream', 'IA'));
    }

    /**
     * Reject a cross-seat token, then remove only the chosen player's data via the parent's helper.
     */
    public function test_actor_isolation(): void {
        global $DB;
        $g = $this->activity('alone');
        $id = (string)$this->getDataGenerator()->create_user()->id;
        $g->teacher('start', 0);
        [$left, $right] = $g->open_seats(2, $id)['sessionkeys'];
        try {
            $g->seat($id, 1, $left, 'test');
            $this->fail('A seat token was accepted on the wrong side.');
        } catch (\moodle_exception $e) {
            $this->assertSame('expired', $e->errorcode);
        }
        $g->seat($id, 0, $left, 'test');
        $g->move('start', '', '');
        $actor = $g->get_auserid();
        $g->seat($id, 1, $right, 'test');
        $g->move('start', '', '');
        $scope = $g->scope() + ['auserid' => $g->get_auserid()];
        $before = $DB->get_records(game::ATTEMPTS, $scope);
        $this->assertCount(4, $before);
        local\guard::run($g->get_id(), static function () use ($g, $actor): void {
            mmogame::delete_auser($g->get_db(), $g->get_rgame(), $actor);
        });
        $this->assertFalse($DB->record_exists(game::ATTEMPTS, $g->scope() + ['auserid' => $actor]));
        $this->assertEquals($before, $DB->get_records(game::ATTEMPTS, $scope));
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $g->get_auserid()]));
    }

    /**
     * A failure after a write must roll back and release the shared activity lock.
     */
    public function test_failure_rollback(): void {
        global $DB;
        $g = $this->activity('step');
        try {
            local\guard::run($g->get_id(), static function () use ($g): void {
                $g->teacher('start', 0);
                throw new \RuntimeException('Expected test failure');
            });
            $this->fail('The expected exception was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Expected test failure', $e->getMessage());
        }
        $this->assertFalse($DB->record_exists(game::ROUNDS, $g->scope()));
        $this->assertEquals(0, $DB->get_field('mmogame_aa_states', 'state', $g->scope()));
        local\guard::run($g->get_id(), static function () use ($g): void {
            $fresh = mmogame::create($g->get_db(), $g->get_id());
            $fresh->teacher('start', 0);
        });
        $this->assertSame(1, $DB->count_records(game::ROUNDS, $g->scope()));
    }

    /**
     * Verify personal export, approved deletion and another pupil's surviving records.
     */
    public function test_private_account_privacy(): void {
        $this->private_account_privacy('heuristic');
    }

    /**
     * Preserve online IRT calibration while erasing the approved pupil only.
     */
    public function test_private_online_irt_privacy(): void {
        $this->private_account_privacy('irt');
    }

    /**
     * Play a second independent pupil in the same activity, then exercise the parent privacy pipeline.
     *
     * @param string $selection Selection policy.
     */
    private function private_account_privacy(string $selection): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/mmogame/tests/local/private_type_privacy_scenario.php');
        [$source, $cmid, , $studentid] = $this->played_private_hangman($selection);
        $pupil = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($pupil->id, $source->course, 'student');
        $DB->set_field('mmogame', 'enabled', 1, ['id' => $source->id]);
        $this->setUser($pupil);
        $g = mmogame::create(new mmogame_database_moodle(), (int)$source->id);
        $this->assertInstanceOf(game::class, $g);
        $id = (string)$pupil->id;
        $key = $g->open_seats(1, $id)['sessionkeys'][0];
        $g->seat($id, 0, $key, 'privacy-test');
        $this->finish_word($g, $g->move('start', '', ''), 0);
        $this->setAdminUser();
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $source->id]);
        \mod_mmogame\private_type_privacy_scenario::check(
            $this,
            $source,
            $cmid,
            $studentid,
            (int)$pupil->id,
            game::ATTEMPTS,
            'hangman_attempts'
        );
        // Whole-context erasure is also reviewed, but only for the disabled private configuration.
        \mod_mmogame\privacy\provider::delete_data_for_all_users_in_context(\core\context\module::instance($cmid));
        $this->assertFalse($DB->record_exists(game::ATTEMPTS, ['mmogameid' => $source->id]));
        $this->assertTrue($DB->record_exists('mmogame', ['id' => $source->id]));
    }
}
