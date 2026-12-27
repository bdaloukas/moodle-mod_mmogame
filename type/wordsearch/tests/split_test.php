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

namespace mmogametype_wordsearch;

use mmogametype_wordsearch\external\play;
use mmogametype_wordsearch\local\mmogametype_wordsearch_split;
use mmogametype_wordsearch\local\provider;
use mmogametype_wordsearch\local\puzzle;
use mmogametype_wordsearch\local\teacher;
use mmogametype_wordsearch\local\word_bank;
use mod_mmogame\external\start_sessions;
use mod_mmogame\local\backup\participant_backup;
use mod_mmogame\local\backup\settings;
use mod_mmogame\local\backup\snapshot;
use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\lifecycle\activity_deletion;
use mod_mmogame\local\mmogame;
use mod_mmogame\local\type_registry;

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * WordSearch Split tests using Moodle question versions, admission, scoring and cleanup.
 *
 * @package mmogametype_wordsearch
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @coversNothing
 */
final class split_test extends \advanced_testcase {
    /**
     * Accent folding and literal answers.
     */
    public function test_normalisation(): void {
        $this->assertSame('ΟΔΥΣΣΕΑΣ', word_bank::normalise('<b>Οδυσσέας</b>'));
        $this->assertSame('ΑΘΗΝΑ', word_bank::normalise("Αθη\u{0301}να"));
        $this->assertSame('ΝΕΑΥΟΡΚΗ', word_bank::normalise('Νέα&nbsp;Υόρκη'));
        $this->assertSame('CAFE', word_bank::normalise('café'));
        foreach (['*', 'Α*Α', 'AB', 'X2Y', 'ABCDEFGHIJKLMNOPQ', '<img src="x">'] as $input) {
            $this->assertSame('', word_bank::normalise($input));
        }
    }

    /**
     * Exercise boundary checks and all directions with long and intersecting words.
     */
    public function test_geometry(): void {
        $this->assertSame([], puzzle::path(8, 7, 9));
        $this->assertSame([], puzzle::path(8, 0, 17));
        $this->assertSame([], puzzle::path(8, 15, 64));
        $this->assertSame([], puzzle::path(8, -1, 4));
        $this->assertSame([21, 14, 7], puzzle::path(8, 21, 7));
        $pool = [];
        foreach (['ΠΑΤΡΑ', 'ΣΠΑΡΤΗ', 'ΑΘΗΝΑ', 'ΚΟΡΙΝΘΟΣ', 'ABCDEFGHIJKLMNOP', 'ΑΡΓΟΣ'] as $i => $word) {
            $pool[$i + 1] = ['word' => $word, 'version' => 10 + $i, 'clue' => 'Clue'];
        }
        foreach ([2, 3, 8] as $directions) {
            $layout = puzzle::build($pool, $directions);
            $this->assertCount(256, $layout['cells']);
            $this->assertTrue(puzzle::valid($layout, $pool));
            $this->assertCount(6, $layout['targets']);
            foreach ($layout['targets'] as $index => $item) {
                $this->assertSame($index, puzzle::match($layout, $pool, $item['end'], $item['start']));
                $step = ($item['end'] - $item['start']) / ($item['length'] - 1);
                $this->assertContains($step, array_slice([1, 16, 17, -15, -1, -16, -17, 15], 0, $directions));
            }
        }
    }

    /**
     * Build a course with editable, real Moodle questions.
     * @param int $seats Number of seats.
     * @param string $selection Selector.
     * @param bool $empty Suppress questions.
     * @param string $kind Identity mechanism.
     * @param string $mode Ruleset.
     * @param bool $student Admit an enrolled student rather than the administrator.
     * @return array Activity, ordered credentials, game object.
     */
    private function fixture(
        int $seats = 2,
        string $selection = 'heuristic',
        bool $empty = false,
        string $kind = 'moodle',
        string $mode = 'split',
        bool $student = false
    ): array {
        global $USER;
        $data = $this->getDataGenerator();
        $course = $data->create_course(['groupmode' => 0]);
        $generator = $data->get_plugin_generator('mod_mmogame');
        $category = $generator->create_bank_category((int)$course->id);
        if (!$empty) {
            $q = $data->get_plugin_generator('core_question');
            foreach (['Οδυσσέας', 'Πάτρα', 'ΠΑΤΡΑ', 'Μακεδονία', 'X*Y'] as $i => $answer) {
                $q->create_question('shortanswer', 'frogtoad', [
                    'category' => $category->id,
                    'name' => 'Example ' . $i,
                    'questiontext' => ['text' => '<p>Ορισμός ' . $i . '</p>', 'format' => FORMAT_HTML],
                    'answer' => [$answer, 'other', '*'],
                ]);
            }
            $ids = $texts = [];
            $generator->create_multichoice_question(
                (int)$category->id,
                'Πόλεις',
                'Πρωτεύουσα της Ελλάδας',
                ['Αθήνα', 'Σπάρτη', 'Κόρινθος'],
                $ids,
                $texts
            );
        }
        $record = $data->create_module('mmogame', [
            'course' => $course->id, 'qbank' => 'moodlequestion', 'categoryid1' => $category->id,
            'pin' => 145612, 'numgame' => 1, 'type' => 'wordsearch', 'mode' => $mode, 'typewordsearch_seats' => $seats,
            'typemode' => 'wordsearch-' . $mode, 'selection' => $selection, 'enabled' => 1,
            'kinduser' => $kind, 'typewordsearch_directions' => 8, 'groupmode' => 0,
        ]);
        $game = mmogame::create(new mmogame_database_moodle(), (int)$record->id);
        $this->assertInstanceOf(mmogametype_wordsearch_split::class, $game);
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
     * Look up one private solution using only the test database.
     * @param array $board Public board.
     * @param int $index Target number.
     */
    private function solution(array $board, int $index = 0): array {
        global $DB;
        $layout = $DB->get_field(provider::TABLE, 'layout', ['attemptkey' => $board['key']], MUST_EXIST);
        return json_decode($layout, true, 16, JSON_THROW_ON_ERROR)['targets'][$index];
    }

    /**
     * Invoke the real public API and decode its JSON response.
     * @param mixed ...$args Arguments.
     */
    private function call(mixed ...$args): array {
        return json_decode(play::execute(...$args), true, 16, JSON_THROW_ON_ERROR);
    }

    /**
     * Start a test outside the rollback wrapper to exercise parent locks.
     */
    private function begin(): void {
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /**
     * Waiting, independent eight-way progress, replay, refresh, confirmed reveal and next board.
     */
    public function test_shared_screen(): void {
        global $DB;
        $this->begin();
        [$record, $keys, $game] = $this->fixture(8);
        $this->assertCount(4, word_bank::load($game->get_rgame()));
        $this->assertSame([], $this->call($keys, 'open')['boards']);
        $this->assertFalse($DB->record_exists(provider::TABLE, ['mmogameid' => $record->id]));
        teacher::apply($record->cmid, 'state1', 1);
        $opened = $this->call($keys, 'open');
        $boards = $opened['boards'];
        $this->assertCount(8, array_unique(array_column($boards, 'key')));
        $this->assertSame($boards, $this->call($keys, 'open')['boards']);
        $board = $boards[7];
        $this->assertCount(4, $board['clues']);
        foreach ($board['clues'] as $clue) {
            $this->assertSame(['text', 'length', 'status'], array_keys($clue));
        }
        $target = $this->solution($board);
        $args = [$keys, 'select', '', 7, $board['key'], 0, $target['end'], $target['start']];
        $hit = $this->call(...$args);
        $this->assertSame('correct', $hit['feedback']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 1], $hit['grades']);
        $this->assertSame([2, 2, 2, 2, 2, 2, 2, 1], $hit['ranks']);
        $this->assertSame('stale', $this->call(...$args)['feedback']);
        $args[5] = 1;
        $this->assertSame('already', $this->call(...$args)['feedback']);
        $again = $this->call($keys, 'open');
        $this->assertSame($boards[0], $again['boards'][0]);
        $this->assertSame($hit['boards'][0], $again['boards'][7]);
        for ($i = 1; $i <= 3; $i++) {
            $reveal = $this->call($keys, 'reveal', '', 7, $board['key'], $i, -1, -1, $i);
            $this->assertSame('shown', $reveal['feedback']);
            $this->assertSame(1, $reveal['grades'][7]);
        }
        $this->assertTrue($reveal['boards'][0]['complete']);
        $this->assertSame($reveal['boards'][0], $this->call($keys, 'open')['boards'][7]);
        $new = $this->call($keys, 'next', '', 7, $board['key'], 4);
        $this->assertNotSame($board['key'], $new['boards'][0]['key']);
        $this->assertSame(2, $new['boards'][0]['number']);
        $this->assertSame(9, $DB->count_records(provider::TABLE, ['mmogameid' => $record->id]));
    }

    /**
     * State changes, period switches, IRT and re-opening an older period.
     */
    public function test_teacher_and_periods(): void {
        global $DB;
        $this->begin();
        [$record, $keys, $game] = $this->fixture(2, 'irt');
        $game->update_state(1);
        $board = $this->call($keys, 'open')['boards'][0];
        $target = $this->solution($board);
        $args = [$keys, 'select', '', 0, $board['key'], 0, $target['start'], $target['end']];
        teacher::apply($record->cmid, 'state2', 1);
        $this->assertSame([], $this->call(...$args)['boards']);
        teacher::apply($record->cmid, 'nextperiod', 1);
        $this->assertSame(0, $this->call($keys, 'sync')['state']);
        teacher::apply($record->cmid, 'state1', 2);
        $other = $this->call($keys, 'open');
        $this->assertSame(2, $other['period']);
        $this->assertNotSame($board['key'], $other['boards'][0]['key']);
        $this->assertSame(4, $DB->count_records('mmogame_as_irt', ['mmogameid' => $record->id, 'numgame' => 2]));
        teacher::apply($record->cmid, 'previousperiod', 2);
        teacher::apply($record->cmid, 'state1', 1);
        $this->assertSame([1, 0], $this->call(...$args)['grades']);
        $this->assertSame([1, 0], $this->call($keys, 'sync')['grades']);
    }

    /**
     * No blank puzzle, invalid ranges, or attempts on an empty bank.
     */
    public function test_empty_bank(): void {
        $this->begin();
        [$record, $keys, $game] = $this->fixture(1, 'heuristic', true);
        $game->update_state(1);
        $this->assertSame('emptybank', $this->call($keys, 'open')['feedback']);
        $this->assertFalse((new provider())->has_activity_data($record->id));
    }

    /**
     * Reject a valid board owned by a different seat and preserve both scores.
     */
    public function test_foreign_seat(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture();
        $game->update_state(1);
        $opened = $this->call($keys, 'open');
        try {
            $this->call($keys, 'reveal', '', 0, $opened['boards'][1]['key'], 0, -1, -1, 0);
            $this->fail('A foreign board was accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('collaborationaccessdenied', $e->errorcode);
        }
        $this->assertSame($opened, $this->call($keys, 'open'));
    }

    /**
     * No partial writes on a mixed station.
     */
    public function test_mixed_activities(): void {
        $this->begin();
        [$record, $keys, $game] = $this->fixture();
        [, $other] = $this->fixture();
        $game->update_state(1);
        try {
            $this->call(explode(',', $keys)[0] . ',' . explode(',', $other)[1], 'open');
            $this->fail('Mixed activities were accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('collaborationaccessdenied', $e->errorcode);
        }
        $this->assertFalse((new provider())->has_activity_data($record->id));
    }

    /**
     * Exercise native settings-only backup after play and reject unsupported participant transport.
     */
    public function test_native_settings_backup_restore(): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $this->begin();
        [$record, $keys, $game] = $this->fixture();
        $game->update_state(1);
        $this->call($keys, 'open');
        $scope = ['mmogameid' => $record->id];
        $rows = $DB->get_records(provider::TABLE, $scope, 'id ASC');
        $this->assertCount(2, $rows);
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $record->id]);
        $source = $DB->get_record('mmogame', ['id' => $record->id], '*', MUST_EXIST);
        $actors = $DB->get_records('mmogame_aa_users', $scope, 'id ASC');
        $this->assertNotEmpty($actors);
        $this->assertFalse(participant_backup::supports($source));
        try {
            snapshot::capture((int)$source->id, (int)$record->cmid, true);
            $this->fail('Unsupported participant backup was silently accepted');
        } catch (\moodle_exception $e) {
            $this->assertContains($e->errorcode, ['mmogameuserinfobackupunsupported', 'mmogamehistorybackupunsupported']);
        }
        $this->assertEquals($rows, $DB->get_records(provider::TABLE, $scope, 'id ASC'));
        $this->assertEquals($actors, $DB->get_records('mmogame_aa_users', $scope, 'id ASC'));

        $target = $this->getDataGenerator()->create_course();
        $bc = $rc = $file = null;
        try {
            $bc = new \backup_controller(
                \backup::TYPE_1ACTIVITY,
                $record->cmid,
                \backup::FORMAT_MOODLE,
                \backup::INTERACTIVE_YES,
                \backup::MODE_GENERAL,
                (int)$USER->id
            );
            $bc->get_plan()->get_setting('users')->set_value(false);
            $bc->get_plan()->get_setting('filename')->set_value('wordsearch-' . bin2hex(random_bytes(6)) . '.mbz');
            $bc->finish_ui();
            $bc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $bc->get_status());
            $file = $bc->get_results()['backup_destination'];
            $mbz = make_request_directory() . '/wordsearch.mbz';
            $this->assertTrue($file->copy_content_to($mbz));
            $bc->destroy();
            $bc = null;
            $name = \restore_controller::get_tempdir_name(SITEID, (int)$USER->id);
            $path = make_backup_temp_directory($name);
            $this->assertNotFalse(get_file_packer('application/vnd.moodle.backup')->extract_to_pathname($mbz, $path));
            $files = glob($path . '/activities/mmogame_*/mmogame.xml');
            $this->assertCount(1, $files);
            $xml = file_get_contents($files[0]);
            $this->assertStringNotContainsString('<pin>', $xml);
            $this->assertStringNotContainsString('<participantpayload>', $xml);
            foreach (explode(',', $keys) as $key) {
                $this->assertStringNotContainsString($key, $xml);
            }
            foreach ($rows as $row) {
                $this->assertNotEmpty($row->attemptkey);
                $this->assertStringNotContainsString($row->attemptkey, $xml);
            }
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
            $this->assertSame('wordsearch', $copy->type);
            $this->assertSame('split', $copy->mode);
            $this->assertEquals(0, $copy->enabled);
            $this->assertEquals(1, $copy->numgame);
            $this->assertSame($source->selection, $copy->selection);
            $provider = new provider();
            $this->assertSame($provider->options($source, false), $provider->options($copy, false));
            $this->assertCount(1, settings::categories($copy->qbankparams));
            $bank = word_bank::load($source);
            $this->assertNotEmpty($bank);
            $this->assertCount(count($bank), word_bank::load($copy));
            $this->assertFalse($provider->has_activity_data((int)$copy->id));
            $this->assertFalse($DB->record_exists('mmogame_aa_users', ['mmogameid' => $copy->id]));
            $cm = get_coursemodule_from_instance('mmogame', $copy->id, 0, false, MUST_EXIST);
            [$empty, $userids, $questionids] = snapshot::capture((int)$copy->id, (int)$cm->id, true);
            $this->assertSame(settings::FORMAT, $empty->backupformat);
            $this->assertSame([], $userids);
            $this->assertSame([], $questionids);
            $this->assertEquals($rows, $DB->get_records(provider::TABLE, $scope, 'id ASC'));
            $this->assertEquals($actors, $DB->get_records('mmogame_aa_users', $scope, 'id ASC'));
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
     * Check settings portability and the approved full-context cleanup boundary.
     */
    public function test_lifecycle(): void {
        global $DB;
        $this->begin();
        [$record, $keys, $game] = $this->fixture();
        $settings = settings::project($game->get_rgame(), false);
        $this->assertSame('wordsearch', $settings->type);
        $this->assertSame(8, json_decode($settings->modeparams)->directions);
        $game->update_state(1);
        $this->call($keys, 'open');
        [$other, $otherkeys, $othergame] = $this->fixture();
        $othergame->update_state(1);
        $this->call($otherkeys, 'open');
        $provider = type_registry::get('wordsearch');
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $record->id]);
        activity_deletion::purge_context(\core\context\module::instance($record->cmid));
        $this->assertFalse($provider->has_activity_data($record->id));
        $this->assertTrue($provider->has_activity_data($other->id));
        $this->assertTrue(activity_deletion::delete((int)$other->id));
        $this->assertFalse($provider->has_activity_data($other->id));
    }

    /**
     * PIN admission and resumption use the existing parent GUID service.
     */
    public function test_guid(): void {
        global $CFG;
        $this->begin();
        $wwwroot = $CFG->wwwroot;
        try {
            $CFG->wwwroot = 'https://example.invalid';
            set_config('forcelogin', 0);
            [$record, $keys, $game] = $this->fixture(2, 'heuristic', false, 'guid');
            $game->update_state(1);
            $this->assertCount(2, $this->call($keys, 'open')['boards']);
        } finally {
            $CFG->wwwroot = $wwwroot;
        }
    }

    /**
     * A bad selection, skipped board or invalid hint must not alter any session.
     */
    public function test_invalid_commands_are_atomic(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture();
        $game->update_state(1);
        $opened = $this->call($keys, 'open');
        $board = $opened['boards'][0];
        $key = $board['key'];
        foreach (
            [
            ['select', '', 0, $key, 0, -1, 0],
            ['select', '', 0, $key, 0, 0, 12],
            ['select', '', 0, $key, 0, 0, 1],
            ['select', '', 0, $key, 0, 0, 100],
            ['reveal', '', 0, $key, 0, -1, -1, 4],
            ['next', '', 0, $key, 0],
            ['open', '1'],
            ] as $invalid
        ) {
            try {
                $this->call($keys, ...$invalid);
                $this->fail('Invalid command was accepted');
            } catch (\invalid_parameter_exception $e) {
                $this->assertSame($opened, $this->call($keys, 'open'));
            }
        }
        // Every word in the fixture has at least five letters. This is a legal miss.
        $miss = $this->call($keys, 'select', '', 0, $key, 0, 0, 2);
        $this->assertSame('miss', $miss['feedback']);
        $this->assertSame([0, 0], $miss['grades']);
        $this->assertSame(1, $miss['boards'][0]['revision']);
        $this->assertSame('stale', $this->call($keys, 'select', '', 0, $key, 0, 0, 2)['feedback']);
        $this->assertSame($opened['boards'][1], $this->call($keys, 'open')['boards'][1]);
    }

    /**
     * Only admitted options can be submitted or round-tripped through the parent.
     */
    public function test_options(): void {
        $provider = new provider();
        $this->assertSame(provider::DEFAULTS, $provider->options(new \stdClass()));
        $game = (object)['typewordsearch_words' => '6', 'typewordsearch_directions' => '2', 'typewordsearch_seats' => '8'];
        $provider->prepare($game);
        $this->assertSame(['words' => 6, 'directions' => 2, 'seats' => 8], $provider->options($game, false));
        $restored = (object)['modeparams' => $provider->portable_params($game)];
        $provider->set_defaults($restored);
        $this->assertSame(8, $restored->typewordsearch_seats);
        foreach (
            [
            '{"words":0}', '{"seats":10}', '{"seats":null}', '{"directions":4}', '{"extra":1}', '[]', '{', '{"words":true}',
            ] as $raw
        ) {
            $this->assertArrayHasKey('typemode', $provider->validate((object)['modeparams' => $raw]));
        }
        $this->assertArrayHasKey('selection', $provider->validate((object)['selection' => 'unknown']));
        $this->assertSame(array_keys(provider::MODES), array_keys($provider->modes()));
    }

    /**
     * A changed source retires the old grid. Replaying a previous board cannot score.
     */
    public function test_changed_source(): void {
        global $DB;
        $this->begin();
        [, $keys, $game] = $this->fixture(1);
        $game->update_state(1);
        $board = $this->call($keys, 'open')['boards'][0];
        // The Patras answer has another valid entry. Retire a unique word for this test.
        $index = array_search('Ορισμός 0', array_column($board['clues'], 'text'), true);
        $this->assertIsInt($index);
        $target = $this->solution($board, $index);
        $DB->set_field('question_versions', 'status', 'draft', ['questionid' => $target['version']]);
        $move = [$keys, 'select', '', 0, $board['key'], 0, $target['start'], $target['end']];
        $reply = $this->call(...$move);
        $this->assertSame('stale', $reply['feedback']);
        $this->assertNotSame($board['key'], $reply['boards'][0]['key']);
        $this->assertSame([0], $reply['grades']);
        $this->assertCount(3, $reply['boards'][0]['clues']);
        try {
            $this->call(...$move);
            $this->fail('Replayed an old board');
        } catch (\moodle_exception $e) {
            $this->assertSame('collaborationaccessdenied', $e->errorcode);
        }
        $this->assertSame($reply['boards'], $this->call($keys, 'open')['boards']);
    }

    /**
     * Submit a legal answer or a confirmed reveal from one board snapshot.
     * @param string $keys Ordered station keys.
     * @param array $board Seat board.
     * @param int $index Clue index.
     * @param bool $solve Whether to solve.
     */
    private function move(string $keys, array $board, int $index, bool $solve = true): array {
        $target = $this->solution($board, $index);
        return $this->call(
            $keys,
            $solve ? 'select' : 'reveal',
            '',
            $board['seat'],
            $board['key'],
            $board['revision'],
            $target['start'],
            $target['end'],
            $index
        );
    }

    /**
     * The final move of a round is the prerequisite for next.
     * @param string $keys Ordered credentials.
     * @param array $board A finished board.
     */
    private function advance(string $keys, array $board): array {
        return $this->call($keys, 'next', '', $board['seat'], $board['key'], $board['revision']);
    }

    /**
     * Create a complete and a partial board through the real endpoint, then disable play.
     *
     * @param string $selection Selection method.
     * @return array Activity record, source settings, session key, and player account ID.
     */
    private function played_private_wordsearch(string $selection): array {
        global $DB, $USER;
        $this->begin();
        [$record, $keys, $game] = $this->fixture(1, $selection, false, 'moodle', 'alone', true);
        $studentid = (int)$USER->id;
        $game->update_state(1);
        $state = $this->call($keys, 'open');
        foreach (array_keys($state['boards'][0]['clues']) as $index) {
            $state = $this->move($keys, $state['boards'][0], $index);
        }
        $this->assertSame([4], $state['grades']);
        $state = $this->advance($keys, $state['boards'][0]);
        $state = $this->move($keys, $state['boards'][0], 0);
        $state = $this->move($keys, $state['boards'][0], 1, false);
        $this->assertSame([5], $state['grades']);
        $this->assertFalse($state['boards'][0]['complete']);
        $this->setAdminUser();
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $record->id]);
        $source = $DB->get_record('mmogame', ['id' => $record->id], '*', MUST_EXIST);
        return [$record, $source, $keys, $studentid];
    }

    /**
     * Validate the native Moodle archive with the heuristic selection policy.
     */
    public function test_native_participant_backup_restore(): void {
        $this->native_private_wordsearch('heuristic');
    }

    /**
     * Validate the native Moodle archive with online IRT, preserving stored calibration.
     */
    public function test_native_online_irt_backup_restore(): void {
        $this->native_private_wordsearch('irt');
    }

    /**
     * Transport independent history through native backup and restore, not an identity-only map.
     *
     * @param string $selection Selection method.
     */
    private function native_private_wordsearch(string $selection): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        [$record, $source, $key, $studentid] = $this->played_private_wordsearch($selection);
        $scope = ['mmogameid' => $record->id];
        $before = array_values($DB->get_records(provider::TABLE, $scope, 'numattempt ASC'));
        $this->assertCount(2, $before);
        $sourceactor = $DB->get_record('mmogame_aa_users', $scope, '*', MUST_EXIST);
        $sourcegrade = $DB->get_record('mmogame_aa_grades', $scope, '*', MUST_EXIST);
        $sourceirt = $DB->get_records('mmogame_as_irt', $scope, 'queryid ASC');
        $target = $this->getDataGenerator()->create_course();
        $bc = $rc = $file = null;
        try {
            $bc = new \backup_controller(
                \backup::TYPE_1ACTIVITY,
                $record->cmid,
                \backup::FORMAT_MOODLE,
                \backup::INTERACTIVE_YES,
                \backup::MODE_GENERAL,
                (int)$USER->id
            );
            $bc->get_plan()->get_setting('users')->set_value(true);
            $bc->get_plan()->get_setting('filename')->set_value('wordsearch-users-' . bin2hex(random_bytes(6)) . '.mbz');
            $bc->finish_ui();
            $bc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $bc->get_status());
            $file = $bc->get_results()['backup_destination'];
            $mbz = make_request_directory() . '/wordsearch-users.mbz';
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
            $this->assertSame('wordsearch', $copy->type);
            $this->assertSame('alone', $copy->mode);
            $this->assertSame($selection, $copy->selection);
            $this->assertEquals(0, $copy->enabled);
            $this->assertSame((new provider())->options($source, false), (new provider())->options($copy, false));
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
            $bank = word_bank::load($copy);
            $originalbank = word_bank::load($source);
            $querymap = [];
            foreach ($before as $i => $row) {
                $restored = $after[$i];
                $this->assertEquals($actor->id, $restored->auserid);
                $this->assertNotSame($row->attemptkey, $restored->attemptkey);
                foreach (['numgame', 'numattempt', 'revision', 'mistakes', 'grade', 'timestart', 'timeanswer'] as $field) {
                    $this->assertEquals($row->$field, $restored->$field);
                }
                $old = json_decode($row->layout, true, 16, JSON_THROW_ON_ERROR);
                $new = json_decode($restored->layout, true, 16, JSON_THROW_ON_ERROR);
                $this->assertTrue(puzzle::valid($new, $bank));
                $this->assertSame($old['cells'], $new['cells']);
                $this->assertCount(count($old['targets']), $new['targets']);
                foreach ($old['targets'] as $index => $item) {
                    $mapped = $new['targets'][$index];
                    $this->assertSame($originalbank[$item['id']]['word'], $bank[$mapped['id']]['word']);
                    $querymap[$item['id']] = $mapped['id'];
                    foreach (['start', 'end', 'length', 'resolved', 'time'] as $field) {
                        $this->assertSame($item[$field], $mapped[$field]);
                    }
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
     * A manipulated board score must reject the whole restore, including common rows.
     */
    public function test_participant_restore_rollback(): void {
        global $DB;
        [$record, $source] = $this->played_private_wordsearch('heuristic');
        [$settings] = participant_backup::backup($record->id, $record->cmid);
        $data = participant_backup::prepare_restore($settings, true, $source->course);
        $this->assertCount(2, $data['typedata']['boards']);
        $target = $this->getDataGenerator()->create_module('mmogame', [
            'course' => $source->course, 'typemode' => 'wordsearch-alone', 'kinduser' => 'moodle', 'enabled' => 0,
            'pin' => 416372, 'selection' => 'heuristic', 'qbank' => 'moodlequestion', 'categoryid1' => $source->qbankparams,
        ]);
        $badboard = $badscore = $badlayout = $data;
        $badboard['typedata']['boards'][0]['grade'] = 99;
        $badscore['common']['mmogame_aa_grades'][0]['grade'] = 99;
        $layout = json_decode($badlayout['typedata']['boards'][0]['layout'], true, 16, JSON_THROW_ON_ERROR);
        $layout['targets'][0]['by'] = 1;
        $badlayout['typedata']['boards'][0]['layout'] = json_encode($layout, JSON_THROW_ON_ERROR);
        $cases = [
            'Invalid WordSearch board result' => $badboard,
            'WordSearch participant score does not match the boards' => $badscore,
            'Invalid participant record fields' => $badlayout,
        ];
        foreach ($cases as $message => $invalid) {
            try {
                participant_backup::restore($target->id, $target->cmid, $invalid, static fn(string $kind, int $id): int => $id);
                $this->fail('Manipulated WordSearch board was accepted');
            } catch (\LogicException $e) {
                $this->assertSame($message, $e->getMessage());
                $tables = [provider::TABLE, 'mmogame_aa_users', 'mmogame_aa_grades', 'mmogame_aa_stats', 'mmogame_aa_states'];
                foreach ($tables as $table) {
                    $this->assertFalse($DB->record_exists($table, ['mmogameid' => $target->id]));
                }
            }
        }
    }

    /**
     * Dedicated solo admission and round persistence with IRT.
     */
    public function test_alone(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture(1, 'irt', false, 'moodle', 'alone');
        $game->update_state(1);
        $this->assertFalse(type_registry::mode($game->get_rgame())->accepts_seats(2));
        $state = $this->call($keys, 'open');
        $this->assertCount(1, $state['boards']);
        foreach (range(0, 3) as $index) {
            $state = $this->move($keys, $state['boards'][0], $index);
        }
        $this->assertSame([4], $state['grades']);
        $this->assertSame($state['boards'], $this->call($keys, 'open')['boards']);
        $this->assertSame(2, $this->advance($keys, $state['boards'][0])['boards'][0]['number']);
    }

    /**
     * Complete a first challenge, continue independently and settle the old match exactly once.
     */
    public function test_async_duel(): void {
        global $CFG;
        $this->begin();
        $root = $CFG->wwwroot;
        try {
            $CFG->wwwroot = 'https://example.invalid';
            set_config('forcelogin', 0);
            [, $keys, $game] = $this->fixture(1, 'heuristic', false, 'guid', 'aduel');
            $game->update_state(1);
            $state = $this->call($keys, 'open');
            $original = $state['boards'][0];
            $this->assertSame('duelnew', $state['duel']['status']);
            foreach (range(0, 3) as $i) {
                $state = $this->move($keys, $state['boards'][0], $i, $i < 3);
            }
            $this->assertSame('duelwait', $state['duel']['status']);
            $next = $this->advance($keys, $state['boards'][0]);
            $this->assertSame('duelnew', $next['duel']['status']);
            $this->assertSame(2, $next['boards'][0]['number']);
            $rival = start_sessions::execute($game->get_id(), 'guid', 'f52e3e12-ddda-4c8c-82b5-aa335dc5a75d', 1, 4, 8, 145612);
            $key = $rival['sessionkeys'][0];
            $state = $this->call($key, 'open');
            $this->assertSame('duelplay', $state['duel']['status']);
            $this->assertSame($original['cells'], $state['boards'][0]['cells']);
            $this->assertSame($original['clues'], $state['boards'][0]['clues']);
            $this->assertSame(0, $state['boards'][0]['won']);
            $third = start_sessions::execute($game->get_id(), 'guid', 'aef60d14-bae7-4dad-8bef-1274949a2966', 1, 4, 8, 145612);
            $this->assertSame('duelnew', $this->call($third['sessionkeys'][0], 'open')['duel']['status']);
            foreach (range(0, 3) as $i) {
                $before = $state['boards'][0];
                $state = $this->move($key, $before, $i, $i >= 2);
            }
            $this->assertSame(1, $state['duel']['bonus']);
            $this->assertSame(5, $state['duel']['rival']);
            $this->assertSame([3], $state['grades']);
            $this->assertSame('stale', $this->move($key, $before, 3)['feedback']);
            $sync = $this->call($keys, 'sync');
            $this->assertSame([5], $sync['grades']);
            $this->assertSame(1, $sync['duel']['number']);
            $this->assertSame(2, $sync['duel']['bonus']);
            $this->assertSame([3], $this->call($key, 'open')['grades']);
        } finally {
            $CFG->wwwroot = $root;
        }
    }

    /**
     * No partial admissions, early restarts or cross-panel hints. Speed breaks a score tie.
     */
    public function test_race(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture(3, 'heuristic', false, 'moodle', 'splitrace');
        $game->update_state(1);
        try {
            $this->call(explode(',', $keys)[0], 'open');
            $this->fail('Partial roster accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('collaborationaccessdenied', $e->errorcode);
        }
        $state = $this->call($keys, 'open');
        $this->assertSame($state['boards'][0]['cells'], $state['boards'][2]['cells']);
        foreach ([2, 1, 0] as $i) {
            foreach (range(0, 3) as $j) {
                $state = $this->move($keys, $state['boards'][$i], $j, $i !== 2);
            }
            if ($i === 2) {
                $this->assertFalse($state['round']['done']);
                $this->assertArrayNotHasKey('word', $state['boards'][2]['clues'][0]);
                try {
                    $this->advance($keys, $state['boards'][2]);
                    $this->fail('An early restart was accepted');
                } catch (\invalid_parameter_exception $e) {
                    $this->assertSame($state['boards'], $this->call($keys, 'open')['boards']);
                }
            }
        }
        $this->assertTrue($state['round']['done']);
        $this->assertArrayHasKey('word', $state['boards'][2]['clues'][0]);
        $this->assertSame([4, 4, 0], $state['grades']);
        $this->assertSame([2, 1, 3], array_column($state['round']['groups'], 'place'));
        $this->assertSame([3, 2, 1], array_column($state['round']['groups'], 'finish'));
        $next = $this->advance($keys, $state['boards'][0]);
        $this->assertSame([2, 2, 2], array_column($next['boards'], 'number'));
        $this->assertSame($next['boards'][1]['cells'], $next['boards'][0]['cells']);
        $this->assertFalse($next['round']['done']);
    }

    /**
     * Assigned clues, source version changes and individual attribution on a shared grid.
     */
    public function test_cooperation(): void {
        global $DB;
        $this->begin();
        [, $keys, $game] = $this->fixture(2, 'irt', false, 'moodle', 'cooperative');
        $game->update_state(1);
        $state = $this->call($keys, 'open');
        $second = $state['boards'][1];
        $this->assertSame([0, 1, 0, 1], array_column($second['clues'], 'owner'));
        $this->assertSame('otherclue', $this->move($keys, $second, 0)['feedback']);
        $this->assertSame('otherclue', $this->move($keys, $second, 0, false)['feedback']);
        $state = $this->move($keys, $state['boards'][0], 0);
        $this->assertSame('stale', $this->move($keys, $second, 1)['feedback']);
        $this->assertSame($state['boards'][0]['clues'], $state['boards'][1]['clues']);
        foreach ([1, 2, 3] as $index) {
            $state = $this->move($keys, $state['boards'][$index % 2], $index, $index !== 1);
        }
        $this->assertSame([2, 1], $state['grades']);
        $this->assertSame(3, $state['round']['groups'][0]['won']);
        $new = $this->advance($keys, $state['boards'][1]);
        $this->assertSame(1, $new['boards'][0]['clues'][0]['owner']);
        $target = $this->solution($new['boards'][0]);
        $DB->set_field('question_versions', 'status', 'draft', ['questionid' => $target['version']]);
        $updated = $this->move($keys, $new['boards'][1], 0);
        $this->assertSame('stale', $updated['feedback']);
        $this->assertSame([3, 3], array_column($updated['boards'], 'number'));
        $this->assertSame([2, 1], $updated['grades']);
    }

    /**
     * Miss keeps the turn, confirmed reveal passes it, refresh preserves it.
     */
    public function test_relay(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture(3, 'heuristic', false, 'moodle', 'splitrelay');
        $game->update_state(1);
        $state = $this->call($keys, 'open');
        $this->assertSame('turnwait', $this->move($keys, $state['boards'][2], 2)['feedback']);
        $miss = $this->call($keys, 'select', '', 0, $state['boards'][0]['key'], 0, 0, 2);
        $this->assertSame('miss', $miss['feedback']);
        $this->assertSame(0, $miss['round']['groups'][0]['turn']);
        foreach (range(0, 3) as $index) {
            $seat = $index % 3;
            $state = $this->call($keys, 'open');
            $this->assertSame($seat, $state['round']['groups'][0]['turn']);
            $state = $this->move($keys, $state['boards'][$seat], $index, $index !== 1);
        }
        $this->assertSame([2, 0, 1], $state['grades']);
        $this->assertSame(1, $this->advance($keys, $state['boards'][0])['round']['groups'][0]['turn']);
    }

    /**
     * Odd-sized rosters split by seat parity. Team scoring counts each answer once.
     */
    public function test_team_race(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture(5, 'heuristic', false, 'moodle', 'splitteamrace');
        $game->update_state(1);
        $state = $this->call($keys, 'open');
        $teams = [[0, 2, 4], [1, 3]];
        $this->assertSame($teams, array_column($state['round']['groups'], 'members'));
        foreach ($teams as $team => $members) {
            foreach (range(0, 3) as $i) {
                $seat = $members[$i % count($members)];
                $state = $this->move($keys, $state['boards'][$seat], $i, $team === 1 || $i !== 2);
                $this->assertContains($state['feedback'], ['shown', 'correct']);
            }
            if ($team === 0) {
                $this->assertSame(0, $state['round']['groups'][1]['won']);
                $this->assertSame('', $state['boards'][1]['clues'][0]['status']);
            }
        }
        $this->assertSame([2, 2, 1, 2, 0], $state['grades']);
        $this->assertSame([3, 4], array_column($state['round']['groups'], 'won'));
        $this->assertSame([2, 1], array_column($state['round']['groups'], 'place'));
    }

    /**
     * Prevent silent reassignment of existing attempts to a different roster or mode.
     */
    public function test_fixed_roster(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture(3, 'heuristic', false, 'moodle', 'splitrace');
        $game->update_state(1);
        $this->call($keys, 'open');
        $original = clone $game->get_rgame();
        $provider = new provider();
        $this->assertSame([], $provider->validate($original));
        $original->typewordsearch_groupseats = 4;
        $this->assertSame('collaborationnewactivity', $provider->validate($original)['typemode']);
        $original->mode = 'split';
        $this->assertSame('collaborationnewactivity', $provider->validate($original)['typemode']);
        [, $keys, $game] = $this->fixture(8, 'heuristic', false, 'moodle', 'splitrelay');
        $game->update_state(1);
        $this->assertSame('shortbank', $this->call($keys, 'open')['feedback']);
    }

    /**
     * Withdrawing a duplicated answer must replace the clue, not remove the remaining valid word.
     */
    public function test_duplicate_replacement(): void {
        global $DB;
        $this->begin();
        [, $keys, $game] = $this->fixture(1);
        $game->update_state(1);
        $board = $this->call($keys, 'open')['boards'][0];
        $index = array_search('Ορισμός 1', array_column($board['clues'], 'text'), true);
        $this->assertIsInt($index);
        $target = $this->solution($board, $index);
        $DB->set_field('question_versions', 'status', 'draft', ['questionid' => $target['version']]);
        $reply = $this->move($keys, $board, $index);
        $this->assertSame('stale', $reply['feedback']);
        $this->assertSame([0], $reply['grades']);
        $this->assertCount(4, $reply['boards'][0]['clues']);
        $this->assertContains('Ορισμός 2', array_column($reply['boards'][0]['clues'], 'text'));
        $this->assertNotContains('Ορισμός 1', array_column($reply['boards'][0]['clues'], 'text'));
    }

    /**
     * Hidden defaults from other modes cannot override the selected role counts.
     */
    public function test_mode_settings(): void {
        $provider = new provider();
        $settings = (object)[
            'typewordsearch_words' => '1', 'typewordsearch_seats' => '3',
            'typewordsearch_groupseats' => '7', 'typewordsearch_teamseats' => '5',
        ];
        $expected = [
            'alone' => [1, 1], 'aduel' => [1, 1], 'split' => [3, 1],
            'splitrace' => [7, 1], 'cooperative' => [7, 7], 'splitrelay' => [7, 7], 'splitteamrace' => [5, 3],
        ];
        foreach ($expected as $mode => [$seats, $words]) {
            $activity = clone $settings;
            $activity->mode = $mode;
            $provider->prepare($activity);
            $options = $provider->options($activity, false);
            $this->assertSame($seats, $options['seats']);
            $this->assertSame($words, $options['words']);
            $restored = (object)['mode' => $mode, 'modeparams' => $provider->portable_params($activity)];
            $provider->set_defaults($restored);
            $this->assertSame($options, $provider->options($restored));
        }
        foreach (['aduel' => 2, 'splitteamrace' => 3, 'splitrace' => 1, 'unknown' => 1] as $mode => $seats) {
            $activity = (object)['mode' => $mode, 'modeparams' => json_encode(['seats' => $seats])];
            $this->assertArrayHasKey('typemode', $provider->validate($activity));
        }
    }

    /**
     * Teacher start cannot silently leave participants without a clue.
     */
    public function test_teacher_minimum(): void {
        global $DB;
        $this->begin();
        [$record, $keys] = $this->fixture(5, 'heuristic', false, 'moodle', 'cooperative');
        try {
            teacher::apply($record->cmid, 'state1', 1);
            $this->fail('A five-seat group was started with only four available words');
        } catch (\moodle_exception $e) {
            $this->assertSame('shortbank', $e->errorcode);
        }
        $this->assertSame(0, $this->call($keys, 'open')['state']);
        $this->assertFalse($DB->record_exists(provider::TABLE, ['mmogameid' => $record->id]));
        [$record, $keys] = $this->fixture(8, 'heuristic', false, 'moodle', 'splitteamrace');
        teacher::apply($record->cmid, 'state1', 1);
        $state = $this->call($keys, 'open');
        $this->assertCount(8, $state['boards']);
        $this->assertSame([0, 2, 4, 6], array_column($state['boards'][0]['clues'], 'owner'));
        $this->assertSame([1, 3, 5, 7], array_column($state['boards'][1]['clues'], 'owner'));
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
        [$record, $source, , $studentid] = $this->played_private_wordsearch($selection);
        $cmid = (int)$record->cmid;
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
        $board = $this->call($key, 'open')['boards'][0];
        $this->move($key, $board, 0);
        $this->setAdminUser();
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $source->id]);
        \mod_mmogame\private_type_privacy_scenario::check(
            $this,
            $source,
            $cmid,
            $studentid,
            (int)$pupil->id,
            provider::TABLE,
            'wordsearch_boards'
        );
    }

    /**
     * Nine independent grids accept a solution from the final seat.
     */
    public function test_split_nine_players(): void {
        global $DB;
        $this->begin();
        [, $keys, $game] = $this->fixture(9);
        $game->update_state(1);
        $avatars = array_keys($DB->get_records('mmogame_aa_avatars', [], 'id', 'id', 0, 9));
        $this->assertCount(9, $avatars);
        $boards = $this->call($keys, 'open', implode(',', $avatars))['boards'];
        $this->assertCount(9, array_unique(array_column($boards, 'key')));
        $board = $boards[8];
        $target = $this->solution($board);
        $hit = $this->call($keys, 'select', '', 8, $board['key'], 0, $target['end'], $target['start']);
        $this->assertSame('correct', $hit['feedback']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0, 1], $hit['grades']);
        $this->assertSame($boards[0], $this->call($keys, 'open')['boards'][0]);
    }
}
