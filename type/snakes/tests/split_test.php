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

namespace mmogametype_snakes;

use mmogametype_snakes\external\play;
use mmogametype_snakes\local\mmogametype_snakes_split;
use mmogametype_snakes\local\provider;
use mmogametype_snakes\local\board;
use mmogametype_snakes\local\round_rules;
use mmogametype_snakes\local\teacher;
use mmogametype_snakes\local\question_bank;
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
 * Snakes Split tests using Moodle question versions, admission, scoring and cleanup.
 *
 * @package mmogametype_snakes
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @coversNothing
 */
final class split_test extends \advanced_testcase {
    /**
     * Build a course with editable, real Moodle questions.
     * @param int $seats Number of seats.
     * @param string $selection Selector.
     * @param bool $empty Suppress questions.
     * @param string $kind Identity mechanism.
     * @param string $mode Ruleset.
     * @param bool $student Create an enrolled player for native backup.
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
            foreach (range(1, 4) as $i) {
                $ids = $texts = [];
                $generator->create_multichoice_question(
                    (int)$category->id,
                    'Question ' . $i,
                    'Πόσο κάνει ' . $i . ' + 1;',
                    ['Yes ' . $i, 'No ' . $i, 'Other ' . $i],
                    $ids,
                    $texts
                );
            }
        }
        $record = $data->create_module('mmogame', [
            'course' => $course->id, 'qbank' => 'moodlequestion', 'categoryid1' => $category->id,
            'pin' => 145612, 'numgame' => 1, 'type' => 'snakes', 'mode' => $mode, 'typesnakes_seats' => $seats,
            'typemode' => 'snakes-' . $mode, 'selection' => $selection, 'enabled' => 1,
            'kinduser' => $kind, 'typesnakes_limit' => 10, 'groupmode' => 0,
        ]);
        $game = mmogame::create(new mmogame_database_moodle(), (int)$record->id);
        $this->assertInstanceOf(mmogametype_snakes_split::class, $game);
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
     * Exercise both correct and wrong choices without looking inside the game database.
     * @param string $keys Credentials.
     * @param array $row Public board.
     * @param bool $correct Intentionally correct or wrong.
     */
    private function answer(string $keys, array $row, bool $correct = true): array {
        foreach ($row['choices'] as $i => $option) {
            if (str_starts_with($option, 'Yes') === $correct) {
                return $this->call($keys, 'answer', '', $row['seat'], $row['key'], $row['revision'], $i);
            }
        }
        throw new \LogicException('Missing test option');
    }

    /**
     * Continue a reviewed question or completed round.
     * @param string $keys Credentials.
     * @param array $row Public board.
     */
    private function advance(string $keys, array $row): array {
        return $this->call($keys, 'next', '', $row['seat'], $row['key'], $row['revision']);
    }

    /**
     * Compare both old board layouts with the PHP movement convention of mod_game.
     */
    public function test_maps(): void {
        foreach ([1, 2, 3, 4] as $art) {
            $map = board::describe(['board' => $art] + provider::DEFAULTS);
            $this->assertSame($art % 2 ? 64 : 36, $map['end']);
            $this->assertCount($art % 2 ? 4 : 3, $map['snakes']);
            foreach ($map['snakes'] as $head => $tail) {
                $this->assertSame($head, board::move($map, 1, $head - 1, 1, true)['to']);
                $this->assertSame($tail, board::move($map, 1, $head, 6, false)['to']);
                $this->assertSame($tail, board::move($map, 2, $head - 1, 1, true)['to']);
                $this->assertSame($head, board::move($map, 2, $head, 6, false)['to']);
            }
            foreach ($map['ladders'] as $base => $top) {
                $this->assertSame($top, board::move($map, 1, $base - 1, 1, true)['to']);
                $this->assertSame($top, board::move($map, 2, $base - 1, 1, true)['to']);
            }
            $this->assertSame($map['end'], board::move($map, 1, $map['end'] - 1, 6, true)['to']);
        }
    }

    /**
     * The old shorthand also works on a non-square custom board. Reject ambiguous maps.
     */
    public function test_custom(): void {
        $p = new provider();
        $config = (object)[
            'mode' => 'alone', 'typesnakes_board' => '0', 'typesnakes_cols' => '7',
            'typesnakes_rows' => '4', 'typesnakes_links' => ' l2-9, s5-18 ', 'typesnakes_insets' => '2,3,4,5',
        ];
        $p->prepare($config);
        $config = (object)['mode' => 'alone', 'modeparams' => $p->portable_params($config)];
        $p->set_defaults($config);
        $this->assertSame('L2-9,S5-18', $config->typesnakes_links);
        $map = board::describe($p->options($config, false));
        $this->assertSame(28, $map['end']);
        $this->assertSame(5, $map['snakes'][18]);
        $this->assertSame(9, $map['ladders'][2]);
        foreach (['L2-29', 'S4-28', 'L2-9,S9-18', 'L3-3', 'S8-2', 'L1-2', 'L2-3,', 'S0-8', '<svg>'] as $bad) {
            $config->typesnakes_links = $bad;
            $this->assertNotEmpty($p->validate($config), $bad);
        }
        $bytes = file_get_contents(__DIR__ . '/../pix/fidaki4.jpg');
        $picture = board::encode($bytes);
        $this->assertLessThan(59000, strlen($picture));
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring(base64_decode($picture))[2]);
        $options = json_decode($config->modeparams, true);
        $options['picture'] = $picture;
        $this->assertSame([2, 3, 4, 5], board::describe($options)['insets']);
        $this->expectException(\LogicException::class);
        board::encode('not a picture');
    }

    /**
     * Server rolls and card order survive reloads. Stale submissions cannot award points twice.
     */
    public function test_alone(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture(1, 'heuristic', false, 'moodle', 'alone');
        $this->assertSame(0, $this->call($keys, 'open')['state']);
        $game->update_state(1);
        $row = $this->call($keys, 'open')['boards'][0];
        $this->assertSame(1, $row['square']);
        $this->assertSame($row, $this->call($keys, 'open')['boards'][0]);
        foreach (['deck', 'seed', 'solution', 'correct', 'answer', 'move'] as $key) {
            $this->assertArrayNotHasKey($key, $row);
        }
        $state = $this->answer($keys, $row);
        $this->assertSame([1], $state['grades']);
        $this->assertSame('stale', $this->answer($keys, $row)['feedback']);
        $review = $state['boards'][0];
        $this->assertTrue($review['answer']['correct']);
        $this->assertSame($row['die'] + 1, $review['move']['land']);
        $this->assertSame($review, $this->call($keys, 'open')['boards'][0]);
        $next = $this->advance($keys, $review)['boards'][0];
        $this->assertSame(2, $next['step']);
        $this->assertNotSame($row['question'], $next['question']);
        $this->assertFalse($next['review']);
        $wrong = $this->answer($keys, $next, false);
        $this->assertSame([1], $wrong['grades']);
        $this->assertSame(1, $wrong['boards'][0]['mistakes']);
    }

    /**
     * All eight split boards are independently addressable.
     */
    public function test_split(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture(8);
        $game->update_state(1);
        $rows = $this->call($keys, 'open')['boards'];
        $this->assertCount(8, $rows);
        $state = $this->answer($keys, $rows[7]);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 1], $state['grades']);
        $this->assertSame($rows[0], $this->call($keys, 'open')['boards'][0]);
    }

    /**
     * Synchronised race conceals responses and grades until all choices are final.
     */
    public function test_race(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture(2, 'heuristic', false, 'moodle', 'splitrace');
        $game->update_state(1);
        $rows = $this->call($keys, 'open')['boards'];
        $this->assertSame($rows[0]['choices'], $rows[1]['choices']);
        $this->assertSame($rows[0]['die'], $rows[1]['die']);
        $state = $this->answer($keys, $rows[0]);
        $this->assertTrue($state['boards'][0]['locked']);
        $this->assertArrayNotHasKey('answer', $state['boards'][0]);
        $this->assertSame([0, 0], $state['grades']);
        $this->assertSame('stale', $this->answer($keys, $state['boards'][0], false)['feedback']);
        $review = $this->answer($keys, $rows[1], false);
        $this->assertSame([1, 0], $review['grades']);
        $this->assertSame(1, $review['boards'][1]['square']);
        $this->assertTrue($review['boards'][0]['review']);
        $this->assertGreaterThan(1, $review['boards'][0]['square']);
        $this->assertSame([2, 2], array_column($this->advance($keys, $review['boards'][1])['boards'], 'step'));
    }

    /**
     * Snakes reveals only the selected explanation after a joint review barrier.
     */
    public function test_specific_feedback_race(): void {
        global $DB;
        $this->begin();
        [$record, $keys, $game] = $this->fixture(2, 'heuristic', false, 'moodle', 'splitrace');
        $DB->set_field('mmogame', 'specificfeedback', 1, ['id' => $record->id]);
        foreach (question_bank::load($game->get_rgame()) as $item) {
            foreach ($item['choiceids'] as $i => $id) {
                $DB->set_field('question_answers', 'feedback', 'Reason for ' . $item['choices'][$i], ['id' => $id]);
            }
        }
        $game->update_state(1);
        $rows = $this->call($keys, 'open')['boards'];
        $this->assertStringNotContainsString('Reason for ', json_encode($rows));
        $locked = $this->answer($keys, $rows[0], false);
        $this->assertStringNotContainsString('Reason for ', json_encode($locked));
        $review = $this->answer($keys, $rows[1], true)['boards'];
        $choice = $review[0]['choices'][$review[0]['answer']['choice']];
        $this->assertSame('Reason for ' . $choice, $review[0]['answer']['specificfeedback']);
        $this->assertArrayNotHasKey('specificfeedback', $review[1]['answer']);
        $new = $this->advance($keys, $review[0]);
        $this->assertStringNotContainsString('Reason for ', json_encode($new));
    }

    /**
     * Shared pawn moves only on a strict majority. Individual grades remain distinct.
     */
    public function test_cooperation(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture(3, 'heuristic', false, 'moodle', 'cooperative');
        $game->update_state(1);
        $rows = $this->call($keys, 'open')['boards'];
        $this->answer($keys, $rows[2]);
        $this->answer($keys, $rows[0]);
        $state = $this->answer($keys, $rows[1], false);
        $this->assertSame([1, 0, 1], $state['grades']);
        $this->assertCount(1, array_unique(array_column($state['boards'], 'square')));
        $this->assertGreaterThan(1, $state['boards'][1]['square']);
    }

    /**
     * An error still passes the baton, and no other seat can move it out of turn.
     */
    public function test_relay(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture(3, 'irt', false, 'moodle', 'splitrelay');
        $game->update_state(1);
        $rows = $this->call($keys, 'open')['boards'];
        $this->assertSame('turnwait', $this->answer($keys, $rows[1])['feedback']);
        $state = $this->answer($keys, $rows[0], false);
        $rows = $this->advance($keys, $state['boards'][0])['boards'];
        $this->assertSame([false, true, false], array_column($rows, 'active'));
        $this->assertSame([0, 1, 0], $this->answer($keys, $rows[1])['grades']);
    }

    /**
     * Each side has its own rotation, including unequal teams.
     */
    public function test_teams(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture(5, 'heuristic', false, 'moodle', 'splitteamrace');
        $game->update_state(1);
        $rows = $this->call($keys, 'open')['boards'];
        $this->assertSame([true, true, false, false, false], array_column($rows, 'active'));
        $this->answer($keys, $rows[0]);
        $state = $this->answer($keys, $rows[1], false);
        $this->assertSame([1, 0, 0, 0, 0], $state['grades']);
        $this->assertSame($state['boards'][0]['square'], $state['boards'][4]['square']);
        $rows = $this->advance($keys, $state['boards'][0])['boards'];
        $this->assertSame([false, false, true, true, false], array_column($rows, 'active'));
        $this->assertSame(1, $rows[3]['square']);
    }

    /**
     * No blank board, invalid ranges, or attempts on an empty bank.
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
            $this->call($keys, 'answer', '', 0, $opened['boards'][1]['key'], 0, 0);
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
            $bc->get_plan()->get_setting('filename')->set_value('snakes-' . bin2hex(random_bytes(6)) . '.mbz');
            $bc->finish_ui();
            $bc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $bc->get_status());
            $file = $bc->get_results()['backup_destination'];
            $mbz = make_request_directory() . '/snakes.mbz';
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
            $this->assertSame('snakes', $copy->type);
            $this->assertSame('split', $copy->mode);
            $this->assertEquals(0, $copy->enabled);
            $this->assertEquals(1, $copy->numgame);
            $this->assertSame($source->selection, $copy->selection);
            $provider = new provider();
            $this->assertSame($provider->options($source, false), $provider->options($copy, false));
            $this->assertCount(1, settings::categories($copy->qbankparams));
            $bank = question_bank::load($source);
            $this->assertNotEmpty($bank);
            $this->assertCount(count($bank), question_bank::load($copy));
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
        $this->assertSame('snakes', $settings->type);
        $this->assertSame(4, json_decode($settings->modeparams)->board);
        $game->update_state(1);
        $this->call($keys, 'open');
        [$other, $otherkeys, $othergame] = $this->fixture();
        $othergame->update_state(1);
        $this->call($otherkeys, 'open');
        $provider = type_registry::get('snakes');
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $record->id]);
        activity_deletion::purge_context(\core\context\module::instance($record->cmid));
        $this->assertFalse($provider->has_activity_data($record->id));
        $this->assertTrue($provider->has_activity_data($other->id));
        $this->assertTrue(activity_deletion::delete((int)$other->id));
        $this->assertFalse($provider->has_activity_data($other->id));
    }

    /**
     * Hidden defaults from other modes cannot override the selected role counts.
     */
    public function test_mode_settings(): void {
        $provider = new provider();
        $settings = (object)[
            'typesnakes_placement' => '1', 'typesnakes_seats' => '3',
            'typesnakes_groupseats' => '7', 'typesnakes_teamseats' => '5',
        ];
        $expected = [
            'alone' => [1, 1], 'aduel' => [1, 1], 'split' => [3, 1],
            'splitrace' => [7, 1], 'cooperative' => [7, 7], 'splitrelay' => [7, 7], 'splitteamrace' => [5, 3],
        ];
        foreach ($expected as $mode => [$seats]) {
            $activity = clone $settings;
            $activity->mode = $mode;
            $provider->prepare($activity);
            $options = $provider->options($activity, false);
            $this->assertSame($seats, $options['seats']);
            $this->assertSame(1, $options['placement']);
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
     * Asynchronous opponents use the same deck, options and dice exactly once.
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
            $this->assertSame('duelnew', $state['duel']['status']);
            $round = [];
            for ($i = 1; $i <= 10; $i++) {
                $row = $state['boards'][0];
                $round[$i] = [$row['question'], $row['choices'], $row['die']];
                $state = $this->answer($keys, $row, false);
                if ($i < 10) {
                    $state = $this->advance($keys, $state['boards'][0]);
                }
            }
            $this->assertSame('duelwait', $state['duel']['status']);
            $next = $this->advance($keys, $state['boards'][0]);
            $this->assertSame('duelnew', $next['duel']['status']);
            $this->assertSame(2, $next['boards'][0]['number']);
            $rival = start_sessions::execute($game->get_id(), 'guid', 'f52e3e12-ddda-4c8c-82b5-aa335dc5a75d', 1, 4, 8, 145612);
            $key = $rival['sessionkeys'][0];
            $state = $this->call($key, 'open');
            $this->assertSame('duelplay', $state['duel']['status']);
            $third = start_sessions::execute($game->get_id(), 'guid', 'aef60d14-bae7-4dad-8bef-1274949a2966', 1, 4, 8, 145612);
            $this->assertSame('duelnew', $this->call($third['sessionkeys'][0], 'open')['duel']['status']);
            for ($i = 1; $i <= 10; $i++) {
                $row = $state['boards'][0];
                $this->assertSame($round[$i], [$row['question'], $row['choices'], $row['die']]);
                $state = $this->answer($key, $row, $i === 10);
                if ($i < 10) {
                    $state = $this->advance($key, $state['boards'][0]);
                }
            }
            $this->assertSame('won', $state['duel']['outcome']);
            $this->assertSame(1, $state['duel']['rival']['square']);
            $this->assertSame([1], $state['grades']);
            $this->assertSame('stale', $this->answer($key, $row)['feedback']);
            $sync = $this->call($keys, 'sync');
            $this->assertSame('lost', $sync['duel']['outcome']);
            $this->assertSame(1, $sync['duel']['number']);
            $this->assertSame([0], $sync['grades']);
        } finally {
            $CFG->wwwroot = $root;
        }
    }

    /**
     * A tied race reaches the turn limit, keeps both winners and starts a fresh game.
     */
    public function test_race_limit(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture(2, 'heuristic', false, 'moodle', 'splitrace');
        $game->update_state(1);
        $rows = $this->call($keys, 'open')['boards'];
        for ($i = 1; $i <= 10; $i++) {
            $this->assertSame([$i, $i], array_column($rows, 'step'));
            $paused = $this->answer($keys, $rows[1], false);
            $this->assertSame('waiting', $paused['feedback']);
            $this->assertSame($paused['boards'], $this->call($keys, 'open')['boards']);
            $review = $this->answer($keys, $rows[0], false)['boards'];
            $this->assertSame([$i === 10, $i === 10], array_column($review, 'complete'));
            $rows = $this->advance($keys, $review[0])['boards'];
        }
        $this->assertSame([1, 1], array_column($review, 'place'));
        $this->assertSame([2, 2], array_column($rows, 'number'));
        $this->assertSame([1, 1], array_column($rows, 'step'));
        $this->assertSame([0, 0], array_column($rows, 'mistakes'));
    }

    /**
     * Old periods retain their board, points and IRT statistics across teacher actions.
     */
    public function test_teacher_and_periods(): void {
        global $DB;
        $this->begin();
        [$record, $keys, $game] = $this->fixture(2, 'irt');
        $game->update_state(1);
        $row = $this->call($keys, 'open')['boards'][0];
        teacher::apply($record->cmid, 'state2', 1);
        $this->assertSame([], $this->answer($keys, $row)['boards']);
        teacher::apply($record->cmid, 'nextperiod', 1);
        $this->assertSame(0, $this->call($keys, 'sync')['state']);
        teacher::apply($record->cmid, 'state1', 2);
        $other = $this->call($keys, 'open');
        $this->assertSame(2, $other['period']);
        $this->assertNotSame($row['key'], $other['boards'][0]['key']);
        $this->assertSame(4, $DB->count_records('mmogame_as_irt', ['mmogameid' => $record->id, 'numgame' => 2]));
        teacher::apply($record->cmid, 'previousperiod', 2);
        teacher::apply($record->cmid, 'state1', 1);
        $this->assertSame([1, 0], $this->answer($keys, $row)['grades']);
        $this->assertSame([1, 0], $this->call($keys, 'sync')['grades']);
    }

    /**
     * Changing the bank invalidates the old plan and does not award a point for the stale answer.
     */
    public function test_retired_question(): void {
        global $DB;
        $this->begin();
        [, $keys, $game] = $this->fixture(1, 'heuristic', false, 'moodle', 'alone');
        $game->update_state(1);
        $row = $this->call($keys, 'open')['boards'][0];
        foreach (question_bank::load($game->get_rgame()) as $item) {
            if ($item['prompt'] === $row['question']) {
                $DB->set_field('question_versions', 'status', 'hidden', ['questionid' => $item['version']]);
            }
        }
        $state = $this->answer($keys, $row);
        $this->assertSame('stale', $state['feedback']);
        $this->assertSame([0], $state['grades']);
        $this->assertNotSame($row['key'], $state['boards'][0]['key']);
        $this->assertNotSame($row['question'], $state['boards'][0]['question']);
    }

    /**
     * Import a GIFT file into a fresh category and load it through the game's normal selector.
     * @param \stdClass $course Test course.
     * @param string $file Path.
     */
    private function import_gift(\stdClass $course, string $file): array {
        global $CFG;
        require_once($CFG->libdir . '/questionlib.php');
        require_once($CFG->dirroot . '/question/format.php');
        require_once($CFG->dirroot . '/question/format/gift/format.php');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_mmogame');
        $category = $generator->create_bank_category((int)$course->id);
        $gift = new \qformat_gift();
        $gift->setCategory($category);
        $gift->setCourse($course);
        $gift->setFilename($file);
        $gift->setRealfilename(basename($file));
        $gift->setMatchgrades('error');
        $gift->set_display_progress(false);
        $this->assertTrue($gift->importpreprocess());
        $this->assertTrue($gift->importprocess());
        $this->assertTrue($gift->importpostprocess());
        return question_bank::load((object)[
            'type' => 'snakes', 'mode' => 'alone', 'qbank' => 'moodlequestion', 'qbankparams' => (string)$category->id,
        ]);
    }

    /**
     * Import and grade the shipped bilingual examples, including alternatives and shuffled choices.
     */
    public function test_gift_banks(): void {
        $this->begin();
        $course = $this->getDataGenerator()->create_course();
        foreach (['el', 'en'] as $lang) {
            $pool = $this->import_gift($course, __DIR__ . '/../docs/snakes_demo_' . $lang . '.txt');
            $types = array_count_values(array_column($pool, 'type'));
            $this->assertSame(8, $types['multichoice']);
            $this->assertSame(2, $types['truefalse']);
            $this->assertSame(2, $types['shortanswer']);
            foreach ($pool as $item) {
                if ($item['type'] === 'shortanswer') {
                    foreach ($item['solutions'] as $answer) {
                        $this->assertTrue(question_bank::check($item, [], ['choice' => -1, 'response' => $answer]));
                    }
                    $this->assertFalse(question_bank::check($item, [], ['choice' => -1, 'response' => 'incorrect']));
                } else {
                    $order = array_reverse(array_keys($item['choices']));
                    foreach ($order as $choice => $id) {
                        $correct = question_bank::check($item, $order, ['choice' => $choice, 'response' => '']);
                        $this->assertSame($item['correct'] === $id, $correct);
                    }
                }
            }
        }
    }

    /**
     * Export only approved plain definitions from an authorised course, round-trip through Moodle GIFT.
     */
    public function test_glossary(): void {
        $this->begin();
        $data = $this->getDataGenerator();
        $course = $data->create_course();
        $other = $data->create_course();
        $module = $data->create_module('glossary', ['course' => $course->id]);
        $generator = $data->get_plugin_generator('mod_glossary');
        $generator->create_content($module, ['concept' => 'Πάτρα', 'definition' => '<p>Πόλη {2} #1</p>', 'approved' => 1]);
        $generator->create_content($module, ['concept' => 'Pending', 'definition' => 'Hidden', 'approved' => 0]);
        $generator->create_content($module, ['concept' => 'Skip*', 'definition' => 'Wildcard', 'approved' => 1]);
        $text = \mmogametype_snakes\local\glossary::gift($course->id, $module->cmid);
        $file = make_request_directory() . '/sample.txt';
        file_put_contents($file, $text);
        $pool = $this->import_gift($course, $file);
        $this->assertCount(1, $pool);
        $item = reset($pool);
        $this->assertSame('Πόλη {2} #1', $item['prompt']);
        $this->assertSame(['Πάτρα'], $item['solutions']);
        $this->expectException(\moodle_exception::class);
        \mmogametype_snakes\local\glossary::gift($other->id, $module->cmid);
    }

    /**
     * Preserve the outcome of free text answers without storing the typed string in board state.
     */
    public function test_typed_response(): void {
        global $DB;
        $this->begin();
        [$record, $keys, $game] = $this->fixture(1, 'heuristic', true, 'moodle', 'alone');
        $this->getDataGenerator()->get_plugin_generator('core_question')->create_question('shortanswer', 'frogtoad', [
            'category' => (int)$game->get_rgame()->qbankparams, 'name' => 'City',
            'questiontext' => ['text' => 'Capital of Achaia', 'format' => FORMAT_HTML],
            'answer' => ['Πάτρα', 'partial', '*'],
        ]);
        $DB->set_field('mmogame', 'specificfeedback', 1, ['id' => $record->id]);
        $wildcards = 0;
        foreach (question_bank::load($game->get_rgame()) as $item) {
            $answers = $DB->get_records('question_answers', ['question' => $item['version']]);
            foreach ($answers as $answer) {
                if ($answer->answer !== '*') {
                    continue;
                }
                $DB->set_field('question_answers', 'feedback', 'Try again with the capital of Achaia.', ['id' => $answer->id]);
                $DB->set_field('question_answers', 'feedbackformat', FORMAT_PLAIN, ['id' => $answer->id]);
                $wildcards++;
            }
        }
        $this->assertSame(1, $wildcards);
        $game->update_state(1);
        $row = $this->call($keys, 'open')['boards'][0];
        $this->assertSame([], $row['choices']);
        $state = $this->call($keys, 'answer', '', 0, $row['key'], $row['revision'], -1, 'Πάτρα');
        $this->assertSame([1], $state['grades']);
        $this->assertSame('Πάτρα', $state['boards'][0]['solution']);
        $row = $this->advance($keys, $state['boards'][0])['boards'][0];
        $state = $this->call($keys, 'answer', '', 0, $row['key'], $row['revision'], -1, 'TypedExample');
        $this->assertSame([1], $state['grades']);
        $this->assertFalse($state['boards'][0]['answer']['correct']);
        $this->assertSame('Try again with the capital of Achaia.', $state['boards'][0]['answer']['specificfeedback']);
        $this->assertArrayNotHasKey('matchedanswer', $state['boards'][0]['answer']);
        $layout = $DB->get_field(provider::TABLE, 'layout', ['mmogameid' => $record->id], MUST_EXIST);
        $this->assertStringNotContainsString('TypedExample', $layout);
    }

    /**
     * Optional legacy finish requires passing, including when a ladder leads to the last square.
     */
    public function test_pass_last_square(): void {
        $map = board::describe(['board' => 0, 'cols' => 3, 'rows' => 3, 'links' => 'L3-9', 'picture' => '',
            'insets' => '0,0,0,0', 'goalrule' => 2]);
        $this->assertFalse(board::move($map, 1, 1, 2, true)['finished']);
        $this->assertFalse(board::move($map, 1, 7, 2, true)['finished']);
        $this->assertFalse(board::move($map, 1, 9, 3, false)['finished']);
        $this->assertTrue(board::move($map, 1, 7, 3, true)['finished']);
        $this->assertTrue(board::move($map, 1, 9, 1, true)['finished']);
        $map['goalrule'] = 1;
        $this->assertTrue(board::move($map, 1, 7, 2, true)['finished']);
        $this->assertTrue(board::move($map, 1, 1, 2, true)['finished']);
        $mine = ['square' => 9, 'steps' => 5, 'score' => 3, 'move' => ['finished' => true]];
        $rival = ['square' => 9, 'steps' => 5, 'score' => 4, 'move' => ['finished' => false]];
        $this->assertSame([1, 2], round_rules::places([$mine, $rival]));
    }

    /**
     * The static game has an embedded board and question data, no attempt identifiers or session tokens.
     */
    public function test_offline(): void {
        $this->begin();
        [$record, $keys, $game] = $this->fixture(1, 'heuristic', false, 'moodle', 'alone');
        $game->update_state(1);
        $row = $this->call($keys, 'open')['boards'][0];
        $html = \mmogametype_snakes\local\offline::html($record->cmid);
        $this->assertStringNotContainsString($keys, $html);
        $this->assertStringNotContainsString($row['key'], $html);
        $this->assertStringNotContainsString('<script src=', $html);
        $this->assertSame(1, preg_match('~id="practice">(.+?)</script>~s', $html, $matches));
        $data = json_decode($matches[1], true, 16, JSON_THROW_ON_ERROR);
        $this->assertCount(4, $data['cards']);
        $this->assertNotEmpty($data['picture']);
        foreach (['version', 'id', 'category'] as $name) {
            $this->assertArrayNotHasKey($name, $data['cards'][0]);
        }
        $this->assertSame([2, 25, 'ladder', false], $data['moves'][1][1]);
        $this->assertSame([23, 4, 'snake', false], $data['moves'][23][0]);
        $this->assertSame([36, 36, 'move', true], $data['moves'][35][1]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $record->course, 'student');
        $this->setUser($student);
        $this->expectException(\required_capability_exception::class);
        \mmogametype_snakes\local\offline::html($record->cmid);
    }

    /**
     * A snake penalty in mod_game mode must act on the old square with no point on a mistake.
     * A winner stops the race only once both responses have arrived.
     */
    public function test_snake_and_finish_through_api(): void {
        global $DB;
        $this->begin();
        [, $keys, $game] = $this->fixture(2, 'heuristic', false, 'moodle', 'splitrace');
        $game->update_state(1);
        $initial = $this->call($keys, 'open')['boards'];
        $DB->set_field(provider::TABLE, 'square', 23, ['attemptkey' => $initial[0]['key']]);
        $DB->set_field(provider::TABLE, 'square', 35, ['attemptkey' => $initial[1]['key']]);
        $rows = $this->call($keys, 'open')['boards'];
        $this->assertSame([23, 35], array_column($rows, 'square'));
        $waiting = $this->answer($keys, $rows[1], true);
        $this->assertSame([false, false], array_column($waiting['boards'], 'complete'));
        $this->assertSame([23, 35], array_column($waiting['boards'], 'square'));
        $final = $this->answer($keys, $rows[0], false);
        $this->assertSame([0, 1], $final['grades']);
        $this->assertSame([true, true], array_column($final['boards'], 'complete'));
        $this->assertSame([4, 36], array_column($final['boards'], 'square'));
        $this->assertSame('snake', $final['boards'][0]['move']['event']);
        $this->assertSame([2, 1], array_column($final['boards'], 'place'));
        $again = $this->advance($keys, $final['boards'][1]);
        $this->assertSame([1, 1], array_column($again['boards'], 'square'));
        $this->assertSame([0, 1], $again['grades']);
        $this->assertSame([0, 0], array_column($again['boards'], 'score'));
    }

    /**
     * A malformed answer or a premature request for another die leaves the first turn intact.
     */
    public function test_invalid_submissions(): void {
        $this->begin();
        [, $keys, $game] = $this->fixture(1, 'heuristic', false, 'moodle', 'alone');
        $game->update_state(1);
        $row = $this->call($keys, 'open')['boards'][0];
        foreach ([['answer', 7, ''], ['answer', 1, 'two'], ['answer', -1, ' '], ['next', -1, '']] as [$op, $choice, $text]) {
            try {
                $this->call($keys, $op, '', 0, $row['key'], $row['revision'], $choice, $text);
                $this->fail('Invalid action was accepted');
            } catch (\invalid_parameter_exception $e) {
                $this->assertSame($row, $this->call($keys, 'open')['boards'][0]);
            }
        }
        $this->assertSame([0], $this->call($keys, 'sync')['grades']);
    }

    /**
     * Play two responses on one private board, leaving the last review visible.
     *
     * @param string $selection Selection policy.
     * @return array
     */
    private function played_private_snakes(string $selection): array {
        global $DB, $USER;
        $this->begin();
        [$record, $keys, $game] = $this->fixture(1, $selection, false, 'moodle', 'alone', true);
        $studentid = (int)$USER->id;
        $this->setAdminUser();
        $game->update_state(1);
        $this->setUser($studentid);
        $row = $this->call($keys, 'open')['boards'][0];
        $row = $this->answer($keys, $row)['boards'][0];
        $row = $this->advance($keys, $row)['boards'][0];
        $this->answer($keys, $row, false);
        $this->setAdminUser();
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $record->id]);
        return [$DB->get_record('mmogame', ['id' => $record->id], '*', MUST_EXIST), (int)$record->cmid, $keys, $studentid];
    }

    /**
     * Validate the native Moodle archive with the heuristic selection policy.
     */
    public function test_native_participant_backup_restore(): void {
        $this->native_private_snakes('heuristic');
    }

    /**
     * Validate the native Moodle archive with online IRT, preserving stored calibration.
     */
    public function test_native_online_irt_backup_restore(): void {
        $this->native_private_snakes('irt');
    }

    /**
     * Transport independent history through native backup and restore, not an identity-only map.
     *
     * @param string $selection Selection method.
     */
    private function native_private_snakes(string $selection): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        [$source, $cmid, $key, $studentid] = $this->played_private_snakes($selection);
        $scope = ['mmogameid' => $source->id];
        $before = array_values($DB->get_records(provider::TABLE, $scope, 'numattempt ASC'));
        $this->assertCount(1, $before);
        $this->assertEquals(1, $before[0]->grade);
        $this->assertEquals(2, $before[0]->steps);
        $this->assertEquals(0, $before[0]->timeanswer);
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
            $bc->get_plan()->get_setting('filename')->set_value('snakes-users-' . bin2hex(random_bytes(6)) . '.mbz');
            $bc->finish_ui();
            $bc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $bc->get_status());
            $file = $bc->get_results()['backup_destination'];
            $mbz = make_request_directory() . '/snakes-users.mbz';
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
            $this->assertSame('snakes', $copy->type);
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
            $after = array_values($DB->get_records(provider::TABLE, $destination, 'numattempt ASC'));
            $this->assertCount(1, $after);
            $querymap = [];
            $bank = question_bank::load($copy);
            $originalbank = question_bank::load($source);
            foreach ($before as $i => $row) {
                $restored = $after[$i];
                $this->assertEquals($actor->id, $restored->auserid);
                $this->assertEquals($restored->id, $restored->roundid);
                $this->assertNotSame($row->attemptkey, $restored->attemptkey);
                foreach (
                    ['numgame', 'numattempt', 'revision', 'grade', 'mistakes', 'square',
                        'steps', 'timestart', 'timeanswer'] as $field
                ) {
                    $this->assertEquals($row->$field, $restored->$field);
                }
                $old = json_decode($row->layout, true, 16, JSON_THROW_ON_ERROR);
                $new = json_decode($restored->layout, true, 16, JSON_THROW_ON_ERROR);
                foreach ($old['plan']['deck'] as $index => $card) {
                    $mapped = $new['plan']['deck'][$index];
                    $this->assertSame($originalbank[$card['id']]['prompt'], $bank[$mapped['id']]['prompt']);
                    $this->assertSame($bank[$mapped['id']]['version'], $mapped['version']);
                    $querymap[$card['id']] = $mapped['id'];
                }
                $this->assertSame($old['plan']['seed'], $new['plan']['seed']);
                unset($old['plan'], $new['plan']);
                $this->assertSame($old, $new);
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
     * Refuse damaged review and deck metadata without leaving any restored rows.
     */
    public function test_participant_restore_rollback(): void {
        global $DB;
        [$source, $cmid] = $this->played_private_snakes('heuristic');
        [$settings] = participant_backup::backup($source->id, $cmid);
        $data = participant_backup::prepare_restore($settings, true, $source->course);
        $target = $this->getDataGenerator()->create_module('mmogame', [
            'course' => $source->course, 'typemode' => 'snakes-alone', 'kinduser' => 'moodle', 'enabled' => 0,
            'pin' => 416372, 'selection' => 'heuristic', 'qbank' => 'moodlequestion', 'categoryid1' => $source->qbankparams,
            'typesnakes_limit' => 10, 'typesnakes_seats' => 1,
        ]);
        $badscore = $badmove = $badversion = $badlink = $data;
        $badscore['typedata']['boards'][0]['grade'] = 99;
        $layout = json_decode($badmove['typedata']['boards'][0]['layout'], true, 16, JSON_THROW_ON_ERROR);
        $layout['move']['to'] = 0;
        $badmove['typedata']['boards'][0]['layout'] = json_encode($layout, JSON_THROW_ON_ERROR);
        $layout = json_decode($badversion['typedata']['boards'][0]['layout'], true, 16, JSON_THROW_ON_ERROR);
        $layout['plan']['deck'][0]['version'] = $layout['plan']['deck'][1]['version'];
        $badversion['typedata']['boards'][0]['layout'] = json_encode($layout, JSON_THROW_ON_ERROR);
        $badlink['typedata']['boards'][0]['roundid'] = 1;
        foreach ([$badscore, $badmove, $badversion, $badlink] as $invalid) {
            try {
                participant_backup::restore($target->id, $target->cmid, $invalid, static fn(string $kind, int $id): int => $id);
                $this->fail('Manipulated Snakes board was accepted');
            } catch (\LogicException $e) {
                $this->assertNotEmpty($e->getMessage());
                foreach (
                    [provider::TABLE, 'mmogame_aa_users', 'mmogame_aa_grades', 'mmogame_aa_stats',
                        'mmogame_aa_states', 'mmogame_as_heuristic'] as $table
                ) {
                    $this->assertFalse($DB->record_exists($table, ['mmogameid' => $target->id]));
                }
            }
        }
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
        [$source, $cmid, , $studentid] = $this->played_private_snakes($selection);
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
        $this->answer($key, $board);
        $this->setAdminUser();
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $source->id]);
        \mod_mmogame\private_type_privacy_scenario::check(
            $this,
            $source,
            $cmid,
            $studentid,
            (int)$pupil->id,
            provider::TABLE,
            'snakes_boards'
        );
    }

    /**
     * Nine independent boards accept an answer from the final seat.
     */
    public function test_split_nine_players(): void {
        global $DB;
        $this->begin();
        [, $keys, $game] = $this->fixture(9);
        $game->update_state(1);
        $avatars = array_keys($DB->get_records('mmogame_aa_avatars', [], 'id', 'id', 0, 9));
        $this->assertCount(9, $avatars);
        $rows = $this->call($keys, 'open', implode(',', $avatars))['boards'];
        $this->assertCount(9, $rows);
        $state = $this->answer($keys, $rows[8]);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0, 1], $state['grades']);
        $this->assertSame($rows[0], $this->call($keys, 'open')['boards'][0]);
    }
}
