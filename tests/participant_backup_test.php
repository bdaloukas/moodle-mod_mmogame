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
 * Participant backup and restore regression tests.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame;

use core\context\module;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use mod_mmogame\local\backup\participant_backup;
use mod_mmogame\local\backup\voting_backup;
use mod_mmogame\local\mode\mmogame_collaborative_store as Store;
use mod_mmogame\local\mode\mmogame_collaborative_catalog as Catalog;
use mod_mmogame\privacy\provider as Privacy;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
/**
 * Verify private participant history transport and rejection of unsupported data.
 *
 * @coversNothing
 */
final class participant_backup_test extends \advanced_testcase {
    /**
     * Use real transactions rather than the PHPUnit outer rollback transaction.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /**
     * Create a disabled activity with a real Moodle question bank and account.
     *
     * @param int $epoch Current game period.
     * @param bool $reverse Reverse the order of the two wrong answers.
     * @param string $selection Question selection algorithm.
     * @param string $mode Game mode.
     * @return array Activity, module, user, category, entry, question, answer IDs.
     */
    private function fixture(
        int $epoch = 3,
        bool $reverse = false,
        string $selection = 'heuristic',
        string $mode = 'alone'
    ): array {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $user = $generator->create_user();
        $generator->enrol_user($user->id, $course->id);
        $plugin = $generator->get_plugin_generator('mod_mmogame');
        $category = $plugin->create_bank_category((int)$course->id);
        $ids = $texts = [];
        $answers = $reverse ? ['Correct', 'Wrong B', 'Wrong A'] : ['Correct', 'Wrong A', 'Wrong B'];
        $question = $plugin->create_multichoice_question((int)$category->id, 'Transport', 'Choose one', $answers, $ids, $texts);
        $entry = (int)$DB->get_field('question_versions', 'questionbankentryid', ['questionid' => $question], MUST_EXIST);
        $game = $generator->create_module('mmogame', [
            'course' => $course->id, 'qbank' => 'moodlequestion', 'categoryid1' => $category->id,
            'pin' => 123456, 'numgame' => $epoch, 'type' => 'quiz', 'mode' => $mode,
            'typemode' => 'quiz-' . $mode, 'kinduser' => 'moodle', 'selection' => $selection, 'enabled' => 0,
        ]);
        $game = $DB->get_record('mmogame', ['id' => $game->id], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('mmogame', $game->id, $course->id, false, MUST_EXIST);
        return [$game, $cm, $user, (int)$category->id, $entry, $question, $ids];
    }

    /**
     * Generate distinct synthetic credentials for each activity, slot and period.
     *
     * @param int $gameid Activity ID.
     * @param int $slot Actor slot.
     * @param int $period Zero for a session key, otherwise the attempt period.
     * @return string Synthetic key.
     */
    private static function fixture_key(int $gameid, int $slot, int $period = 0): string {
        return hash('sha256', "participant-fixture:$gameid:$slot:$period");
    }

    /**
     * Populate two completed periods with independent data and sensitive transient values.
     *
     * @param array $fixture Source fixture.
     * @return int Source actor ID.
     */
    private function populate(array $fixture): int {
        global $DB;
        [$game, , $user, , $entry, , $answers] = $fixture;
        $actor = (int)$DB->insert_record('mmogame_aa_users', (object)[
            'mmogameid' => $game->id, 'kind' => 'moodle', 'instanceid' => $user->id, 'splitnum' => 0,
            'lastlogin' => 10, 'lastip' => '192.0.2.1', 'sessionkey' => self::fixture_key((int)$game->id, 0),
            'sessionexpires' => 9000, 'hashcompute' => 'privatecache',
        ]);
        foreach ([1, 3] as $period) {
            $scope = ['mmogameid' => $game->id, 'numgame' => $period];
            $DB->insert_record('mmogame_aa_grades', (object)($scope + [
                'auserid' => $actor, 'timemodified' => 10, 'avatarid' => 0, 'nickname' => 'Participant',
                'grade' => 1, 'numteam' => 0,
            ]));
            $DB->insert_record('mmogame_aa_stats', (object)($scope + [
                'auserid' => $actor, 'queryid' => $entry, 'numteam' => 0, 'countcorrect' => 1,
                'countused' => 1, 'serialcorrects' => 1, 'nextattempt' => 11, 'randkey' => 42,
            ]));
            $DB->insert_record('mmogame_as_heuristic', (object)($scope + [
                'queryid' => $entry, 'countcorrect' => 1, 'countused' => 1, 'percent' => 100,
            ]));
            $DB->insert_record('mmogame_aa_states', (object)($scope + [
                'state' => 0, 'statetime' => 10, 'hashcompute' => 'privatecache', 'countqueries' => 1,
            ]));
            $DB->insert_record('mmogame_quiz_attempts', (object)($scope + [
                'auserid' => $actor, 'numteam' => 0, 'numattempt' => 1, 'numqueryround' => 1,
                'queryid' => $entry, 'useranswerid' => $answers[0], 'iscorrect' => 1,
                'layout' => '2,1,3', 'timestart' => 10, 'timeclose' => 0, 'timeanswer' => 11,
                'grade' => 1, 'attemptkey' => self::fixture_key((int)$game->id, 0, $period),
            ]));
        }
        return $actor;
    }

    /**
     * Populate an online IRT activity without offline report keys or estimates.
     *
     * @param array $fixture Source fixture.
     * @return int Source actor ID.
     */
    private function populate_online_irt(array $fixture): int {
        global $DB;
        $actor = $this->populate($fixture);
        $scope = ['mmogameid' => $fixture[0]->id];
        $DB->delete_records('mmogame_as_heuristic', $scope);
        foreach ([1, 3] as $period) {
            $periodscope = $scope + ['numgame' => $period];
            $DB->set_field('mmogame_aa_grades', 'theta', $period / 10, $periodscope);
            $DB->set_field('mmogame_quiz_attempts', 'theta', $period / 10, $periodscope);
            $DB->set_field('mmogame_quiz_attempts', 'difficulty', -$period / 10, $periodscope);
            $DB->insert_record('mmogame_as_irt', (object)($periodscope + [
                'queryid' => $fixture[4], 'difficulty' => -$period / 10, 'timemodified' => 12,
            ]));
        }
        return $actor;
    }

    /**
     * Create a completed report owned by a non-playing Moodle account.
     *
     * @param array $fixture Source fixture.
     * @param int $actor Source actor ID.
     * @return array Operator and report ID.
     */
    private function populate_saved_irt(array $fixture, int $actor): array {
        global $DB;
        $operator = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($operator->id, $fixture[0]->course, 'editingteacher');
        $keyid = $DB->insert_record('mmogame_as_irt_key', (object)[
            'mmogameid' => $fixture[0]->id, 'numgame' => 3, 'userid' => $operator->id,
            'timecomputed' => 20, 'filter' => 'a.mmogameid = ' . $fixture[0]->id . ' AND a.auserid IN (' . $actor . ')',
        ]);
        $DB->insert_record('mmogame_as_irt_queries', (object)[
            'keyid' => $keyid, 'position' => 0, 'queryid' => $fixture[4], 'name' => 'Transport',
            'querytext' => 'Choose one', 'b' => -0.5, 'b_online' => -0.3, 'seb' => 0.25,
            'infit' => 1.0, 'std_infit' => 0.0, 'outfit' => 1.0, 'std_outfit' => 0.0,
            'corrects' => 1, 'wrongs' => 0, 'nulls' => 0, 'percent' => 100,
        ]);
        $DB->insert_record('mmogame_as_irt_ausers', (object)[
            'keyid' => $keyid, 'position' => 0, 'mmogameid' => $fixture[0]->id, 'numgame' => 3,
            'auserid' => $actor, 'theta' => 0.5, 'theta_online' => 0.3, 'corrects' => 1,
            'wrongs' => 0, 'nulls' => 0, 'queries' => 1, 'percent' => 100,
        ]);
        return [$operator, (int)$keyid];
    }

    /**
     * Extend the saved report with valid independently attributable historical person rows.
     *
     * @param array $fixture Source activity fixture.
     * @param int $keyid Existing saved report.
     * @param array $actors Additional existing actor IDs.
     * @param int $count Extra independent accounts to create.
     * @return array Additional Moodle users keyed by actor ID.
     */
    private function extend_saved_sample(array $fixture, int $keyid, array $actors, int $count): array {
        global $DB;
        $users = [];
        $gameid = (int)$fixture[0]->id;
        $position = 1;
        for ($i = 0; $i < $count; $i++) {
            $user = $this->getDataGenerator()->create_user();
            $actor = (int)$DB->insert_record('mmogame_aa_users', (object)[
                'mmogameid' => $gameid, 'kind' => 'moodle', 'instanceid' => $user->id, 'splitnum' => 0,
                'lastlogin' => 0, 'lastip' => '', 'sessionkey' => self::fixture_key($gameid, $i + 2),
                'sessionexpires' => 0, 'hashcompute' => '',
            ]);
            $users[$actor] = $user;
            $actors[] = $actor;
        }
        foreach ($actors as $actor) {
            $DB->insert_record('mmogame_as_irt_ausers', (object)[
                'keyid' => $keyid, 'position' => $position++, 'mmogameid' => $gameid, 'numgame' => 3,
                'auserid' => $actor, 'theta' => -0.5, 'theta_online' => -0.3, 'corrects' => 0,
                'wrongs' => 1, 'nulls' => 0, 'queries' => 1, 'percent' => 0,
            ]);
        }
        $DB->update_record('mmogame_as_irt_queries', (object)[
            'id' => $DB->get_field('mmogame_as_irt_queries', 'id', ['keyid' => $keyid], MUST_EXIST),
            'wrongs' => count($actors), 'percent' => 100 / (1 + count($actors)),
        ]);
        $DB->set_field('mmogame_as_irt_key', 'filter', '', ['id' => $keyid]);
        return $users;
    }

    /**
     * Full calibration is transported without recomputation, even without an offline report key.
     */
    public function test_full_irt_participant_roundtrip(): void {
        global $DB;
        $source = $this->fixture(3, false, 'irt');
        $this->populate_online_irt($source);
        $scope = ['mmogameid' => $source[0]->id, 'numgame' => 3];
        $DB->set_field('mmogame_as_irt', 'difficultyfull', 0.7, $scope);
        $DB->set_field('mmogame_as_irt', 'irtrank', 2, $scope);
        $DB->set_field('mmogame_aa_grades', 'thetafull', -0.8, $scope);
        $target = $this->fixture(1, true, 'irt');
        [$settings] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
        $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
        participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $data, $this->mapper($source, $target));
        $restored = ['mmogameid' => $target[0]->id, 'numgame' => 3];
        $this->assertEquals(0.7, $DB->get_field('mmogame_as_irt', 'difficultyfull', $restored));
        $this->assertEquals(2, $DB->get_field('mmogame_as_irt', 'irtrank', $restored));
        $this->assertEquals(-0.8, $DB->get_field('mmogame_aa_grades', 'thetafull', $restored));
    }

    /**
     * Approved solo and paired person erasure preserves every historical item value and all surviving person rows.
     * A redacted report roundtrips with native identity mapping and rejects an inconsistent redaction count.
     */
    public function test_redacted_saved_irt_participant_roundtrip(): void {
        global $DB;
        foreach (['alone', 'split', 'aduel'] as $mode) {
            $source = $this->fixture(4, false, 'irt', $mode);
            $existing = [];
            $users = [];
            if ($mode === 'alone') {
                $actor = $this->populate_online_irt($source);
            } else {
                [$actor, $other, $otheruser] = $this->independent_pair_accounts($source);
                $existing[] = $other;
                $users[$other] = $otheruser;
            }
            [$operator, $keyid] = $this->populate_saved_irt($source, $actor);
            $users += $this->extend_saved_sample($source, $keyid, $existing, 3 - count($existing));
            $keyscope = ['keyid' => $keyid];
            $items = $DB->get_records('mmogame_as_irt_queries', $keyscope, 'id ASC');
            $persons = $DB->get_records_select('mmogame_as_irt_ausers', 'keyid = ? AND auserid <> ?', [$keyid, $actor], 'id ASC');
            $context = module::instance($source[1]->id);
            $approval = new approved_contextlist($source[2], 'mod_mmogame', [$context->id]);
            Privacy::delete_data_for_user($approval);
            Privacy::delete_data_for_user($approval);
            $this->assertFalse($DB->record_exists('mmogame_aa_users', ['id' => $actor]));
            $this->assertEquals($items, $DB->get_records('mmogame_as_irt_queries', $keyscope, 'id ASC'));
            $this->assertEquals($persons, $DB->get_records('mmogame_as_irt_ausers', $keyscope, 'id ASC'));
            $this->assertEquals(1, $DB->get_field('mmogame_as_irt_key', 'removedpersons', ['id' => $keyid]));
            $target = $this->fixture(1, true, 'irt', $mode);
            $usermap = [];
            foreach (array_merge(array_values($users), [$operator]) as $user) {
                $usermap[(int)$user->id] = (int)$this->getDataGenerator()->create_user()->id;
            }
            [$settings, $annotations] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
            $this->assertNotContains((int)$source[2]->id, $annotations);
            $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
            $base = $this->mapper($source, $target);
            $mapper = static fn(string $kind, int $id): int => $kind === 'user' ? ($usermap[$id] ?? 0) : $base($kind, $id);
            $forged = $data;
            $forged['savedirt']['reports'][0]['key']['removedpersons'] = 2;
            try {
                participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $forged, $mapper);
                $this->fail('An inconsistent removed-person count was restored');
            } catch (\LogicException $e) {
                $this->assertSame('Inconsistent saved IRT item totals', $e->getMessage());
            }
            $this->assertFalse($DB->record_exists('mmogame_aa_users', ['mmogameid' => $target[0]->id]));
            participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $data, $mapper);
            $key = $DB->get_record('mmogame_as_irt_key', ['mmogameid' => $target[0]->id], '*', MUST_EXIST);
            $this->assertEquals(1, $key->removedpersons);
            $this->assertCount(3, $DB->get_records('mmogame_as_irt_ausers', ['keyid' => $key->id]));
            $item = $DB->get_record('mmogame_as_irt_queries', ['keyid' => $key->id], '*', MUST_EXIST);
            $this->assertEquals(-0.5, $item->b);
            $this->assertEquals(1, $item->corrects);
            $this->assertEquals(3, $item->wrongs);
            $this->assertFalse($DB->is_transaction_started());
        }
    }

    /**
     * A native snapshot must choose its format from the fresh, locked activity and reject a foreign module.
     */
    public function test_snapshot_dispatch_scope(): void {
        global $DB;
        $source = $this->fixture();
        [$game, $cm, $user, , $entry] = $source;
        [$other, $othercm] = $this->fixture();
        $gameid = (int)$game->id;
        $cmid = (int)$cm->id;
        $snapshot = \mod_mmogame\local\backup\snapshot::class;
        [$settings, $users, $questions] = $snapshot::capture($gameid, $cmid, true);
        $this->assertSame(1, $settings->backupformat);
        $this->assertSame([], $users);
        $this->assertSame([], $questions);
        \mod_mmogame\local\legacy_access::with_game_lock($gameid, function () use ($DB, $gameid, $cmid, $snapshot): void {
            $DB->set_field('mmogame', 'name', 'Updated under lock', ['id' => $gameid]);
            [$settings] = $snapshot::capture($gameid, $cmid, false);
            $this->assertSame('Updated under lock', $settings->name);
        });
        $this->populate($source);
        [$settings, $users, $questions] = $snapshot::capture($gameid, $cmid, true);
        $this->assertSame(participant_backup::FORMAT, $settings->backupformat);
        $this->assertSame([(int)$user->id], $users);
        $this->assertSame([$entry], $questions);
        $this->assertTrue(property_exists($settings, 'participantpayload'));
        try {
            $snapshot::capture($gameid, (int)$othercm->id, true);
            $this->fail('Foreign backup module accepted');
        } catch (\LogicException $e) {
            $this->assertSame('Invalid backup source', $e->getMessage());
        }
        $this->assertFalse($DB->is_transaction_started());
        $this->assertEquals($other->id, $snapshot::capture((int)$other->id, (int)$othercm->id, true)[0]->id);
    }

    /**
     * Combined approvals cannot bypass the reviewed minimum surviving sample size.
     */
    public function test_saved_irt_batch_redaction_boundary(): void {
        global $DB;
        $source = $this->fixture(3, false, 'irt');
        $actor = $this->populate_online_irt($source);
        [, $keyid] = $this->populate_saved_irt($source, $actor);
        $users = $this->extend_saved_sample($source, $keyid, [], 3);
        $other = reset($users);
        $context = module::instance($source[1]->id);
        $approval = new approved_userlist($context, 'mod_mmogame', [$source[2]->id, $other->id]);
        $before = $DB->get_records('mmogame_as_irt_ausers', ['keyid' => $keyid], 'id ASC');
        try {
            Privacy::delete_data_for_users($approval);
            $this->fail('Combined approvals bypassed the historical sample boundary');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertEquals($before, $DB->get_records('mmogame_as_irt_ausers', ['keyid' => $keyid], 'id ASC'));
        $this->assertEquals(0, $DB->get_field('mmogame_as_irt_key', 'removedpersons', ['id' => $keyid]));
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $actor]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Explicit native mapping substitute for unit-level restore tests with independent banks.
     *
     * @param array $source Source fixture.
     * @param array $target Destination fixture.
     * @return callable
     */
    private function mapper(array $source, array $target): callable {
        $maps = [
            'user' => [(int)$source[2]->id => (int)$target[2]->id],
            'question_category' => [$source[3] => $target[3]],
            'question_bank_entry' => [$source[4] => $target[4]],
            'question' => [$source[5] => $target[5]],
            'question_answer' => array_combine($source[6], [$target[6][0], $target[6][2], $target[6][1]]),
        ];
        return static fn(string $kind, int $id): int => $maps[$kind][$id] ?? 0;
    }

    /**
     * Test all common tables and type-specific rows, reference remapping and new credentials.
     */
    public function test_private_participants_roundtrip(): void {
        global $DB;
        $source = $this->fixture();
        $actor = $this->populate($source);
        $target = $this->fixture(1, true);
        [$settings, $users, $entries] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
        $this->assertSame(3, $settings->backupformat);
        $this->assertSame([(int)$source[2]->id], $users);
        $this->assertSame([$source[4]], $entries);
        $json = base64_decode($settings->participantpayload, true);
        foreach (['sessionkey', 'sessionexpires', 'attemptkey', '192.0.2.1', 'privatecache'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
        participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $data, $this->mapper($source, $target));
        $scope = ['mmogameid' => $target[0]->id];
        $restored = $DB->get_record('mmogame_aa_users', $scope, '*', MUST_EXIST);
        $this->assertNotEquals($actor, $restored->id);
        $this->assertEquals($target[2]->id, $restored->instanceid);
        $this->assertNotSame(self::fixture_key((int)$source[0]->id, 0), $restored->sessionkey);
        $this->assertEquals(0, $restored->sessionexpires);
        $this->assertSame('', $restored->lastip);
        $this->assertEquals(3, $DB->get_field('mmogame', 'numgame', ['id' => $target[0]->id]));
        $this->assertEquals(0, $DB->get_field('mmogame', 'enabled', ['id' => $target[0]->id]));
        foreach (['mmogame_aa_grades', 'mmogame_aa_stats', 'mmogame_as_heuristic', 'mmogame_aa_states'] as $table) {
            $this->assertEquals(2, $DB->count_records($table, $scope), $table);
        }
        $attempts = $DB->get_records('mmogame_quiz_attempts', $scope, 'numgame ASC');
        $this->assertCount(2, $attempts);
        foreach ($attempts as $attempt) {
            $this->assertEquals($restored->id, $attempt->auserid);
            $this->assertEquals($target[4], $attempt->queryid);
            $this->assertEquals($target[6][0], $attempt->useranswerid);
            $this->assertSame('3,1,2', $attempt->layout);
            $this->assertNotSame(self::fixture_key((int)$source[0]->id, 0, (int)$attempt->numgame), $attempt->attemptkey);
        }
        $this->assertEquals(2, $DB->count_records('mmogame_quiz_attempts', ['mmogameid' => $source[0]->id]));
        $this->assertSame(
            self::fixture_key((int)$source[0]->id, 0),
            $DB->get_field('mmogame_aa_users', 'sessionkey', ['id' => $actor])
        );
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Reject a late type-specific failure and roll back all earlier common inserts.
     */
    public function test_participant_restore_rollback(): void {
        global $DB;
        $source = $this->fixture();
        $this->populate($source);
        $target = $this->fixture(1, true);
        [$settings] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
        $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
        $data['typedata']['attempts'][1]['layout'] = '1,1,3';
        try {
            participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $data, $this->mapper($source, $target));
            $this->fail('Invalid layout was restored');
        } catch (\LogicException $e) {
            $this->assertSame('Invalid attempt layout', $e->getMessage());
        }
        $scope = ['mmogameid' => $target[0]->id];
        foreach (
            ['mmogame_aa_users', 'mmogame_aa_grades', 'mmogame_aa_stats', 'mmogame_as_heuristic',
                'mmogame_aa_states', 'mmogame_quiz_attempts'] as $table
        ) {
            $this->assertFalse($DB->record_exists($table, $scope), $table);
        }
        $this->assertEquals(1, $DB->get_field('mmogame', 'numgame', ['id' => $target[0]->id]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Refuse active, shared, unfinished and foreign-question participation instead of dropping rows.
     */
    public function test_reject_unsupported_participant_data(): void {
        global $DB;
        $source = $this->fixture();
        $actor = $this->populate($source);
        $gid = (int)$source[0]->id;
        $cmid = (int)$source[1]->id;
        $reject = function () use ($gid, $cmid): void {
            try {
                participant_backup::backup($gid, $cmid);
                $this->fail('Unsupported data were accepted');
            } catch (\LogicException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        };
        $DB->set_field('mmogame', 'enabled', 1, ['id' => $gid]);
        $reject();
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $gid]);
        $DB->set_field('mmogame_aa_users', 'splitnum', 1, ['id' => $actor]);
        $reject();
        $DB->set_field('mmogame_aa_users', 'splitnum', 0, ['id' => $actor]);
        $scope = ['mmogameid' => $gid, 'numgame' => 3];
        $DB->set_field('mmogame_quiz_attempts', 'timeanswer', 0, $scope);
        $reject();
        $DB->set_field('mmogame_quiz_attempts', 'timeanswer', 11, $scope);
        $other = $this->fixture();
        $DB->set_field('mmogame_quiz_attempts', 'useranswerid', $other[6][0], $scope);
        $reject();
        $DB->set_field('mmogame_quiz_attempts', 'useranswerid', $source[6][0], $scope);
        [$settings] = participant_backup::backup($gid, $cmid);
        $this->expectException(\LogicException::class);
        participant_backup::prepare_restore($settings, false, (int)$source[0]->course);
    }

    /**
     * Preserve online IRT parameters and history with remapped bank and participant references.
     */
    public function test_online_irt_participant_roundtrip(): void {
        global $DB;
        $source = $this->fixture(3, false, 'irt');
        $this->populate_online_irt($source);
        $target = $this->fixture(1, true, 'irt');
        [$settings, $users, $queries] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
        $this->assertSame([(int)$source[2]->id], $users);
        $this->assertSame([$source[4]], $queries);
        $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
        $this->assertCount(2, $data['common']['mmogame_as_irt']);
        $this->assertSame([], $data['common']['mmogame_as_heuristic']);
        participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $data, $this->mapper($source, $target));
        $scope = ['mmogameid' => $target[0]->id];
        $this->assertEquals(3, $DB->get_field('mmogame', 'numgame', ['id' => $target[0]->id]));
        $this->assertEquals(2, $DB->count_records('mmogame_as_irt', $scope));
        $this->assertEquals(0, $DB->count_records('mmogame_as_irt_key', $scope));
        $this->assertEquals(0, $DB->count_records('mmogame_as_heuristic', $scope));
        foreach ($DB->get_records('mmogame_as_irt', $scope) as $row) {
            $this->assertEquals($target[4], $row->queryid);
            $this->assertEqualsWithDelta(-$row->numgame / 10, (float)$row->difficulty, 0.000001);
        }
        foreach ($DB->get_records('mmogame_aa_grades', $scope) as $row) {
            $this->assertEqualsWithDelta($row->numgame / 10, (float)$row->theta, 0.000001);
        }
        foreach ($DB->get_records('mmogame_quiz_attempts', $scope) as $row) {
            $this->assertEqualsWithDelta($row->numgame / 10, (float)$row->theta, 0.000001);
            $this->assertEqualsWithDelta(-$row->numgame / 10, (float)$row->difficulty, 0.000001);
        }
    }

    /**
     * Reject duplicate estimates, invalid ranks, invalid report data and cross-algorithm archives.
     */
    public function test_online_irt_participant_rejections(): void {
        global $DB;
        $source = $this->fixture(3, false, 'irt');
        $this->populate_online_irt($source);
        $scope = ['mmogameid' => $source[0]->id, 'numgame' => 3];
        $backup = static fn(): array => participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
        $reject = function () use ($backup): void {
            try {
                $backup();
                $this->fail('Ambiguous IRT data were accepted');
            } catch (\LogicException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        };
        $record = $DB->get_record('mmogame_as_irt', $scope, '*', MUST_EXIST);
        unset($record->id);
        $duplicate = $DB->insert_record('mmogame_as_irt', $record);
        $reject();
        $DB->delete_records('mmogame_as_irt', ['id' => $duplicate]);
        $DB->set_field('mmogame_as_irt', 'irtrank', -1, $scope);
        $reject();
        $DB->set_field('mmogame_as_irt', 'irtrank', 0, $scope);
        $key = $DB->insert_record('mmogame_as_irt_key', (object)($scope + [
            'userid' => $source[2]->id, 'timecomputed' => 12, 'filter' => '{}',
        ]));
        $reject();
        $DB->delete_records('mmogame_as_irt_key', ['id' => $key]);
        [$settings] = $backup();
        $settings->selection = 'heuristic';
        $this->expectException(\LogicException::class);
        participant_backup::prepare_restore($settings, true, (int)$source[0]->course);
    }

    /**
     * Reject an invalid full estimate and roll back all earlier participant writes.
     */
    public function test_online_irt_restore_rollback(): void {
        global $DB;
        $source = $this->fixture(3, false, 'irt');
        $this->populate_online_irt($source);
        $target = $this->fixture(1, true, 'irt');
        [$settings] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
        $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
        $data['common']['mmogame_as_irt'][1]['difficultyfull'] = 'not-a-number';
        try {
            participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $data, $this->mapper($source, $target));
            $this->fail('Invalid full estimate was restored');
        } catch (\LogicException $e) {
            $this->assertSame('Invalid participant numeric field', $e->getMessage());
        }
        $scope = ['mmogameid' => $target[0]->id];
        $tables = ['mmogame_aa_users', 'mmogame_aa_grades', 'mmogame_aa_stats', 'mmogame_as_irt',
            'mmogame_as_heuristic', 'mmogame_aa_states', 'mmogame_quiz_attempts'];
        foreach ($tables as $table) {
            $this->assertFalse($DB->record_exists($table, $scope), $table);
        }
        $this->assertEquals(1, $DB->get_field('mmogame', 'numgame', ['id' => $target[0]->id]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Saved reports and portable filters map independent teacher, actor and question identities.
     */
    public function test_saved_irt_participant_roundtrip(): void {
        global $DB;
        $source = $this->fixture(3, false, 'irt');
        $actor = $this->populate_online_irt($source);
        [$operator, $keyid] = $this->populate_saved_irt($source, $actor);
        $target = $this->fixture(1, true, 'irt');
        $targetoperator = $this->getDataGenerator()->create_user();
        [$settings, $users] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
        $this->assertSame([(int)$source[2]->id, (int)$operator->id], $users);
        $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
        $base = $this->mapper($source, $target);
        $mapper = static fn(string $kind, int $id): int =>
            $kind === 'user' && $id === (int)$operator->id ? (int)$targetoperator->id : $base($kind, $id);
        participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $data, $mapper);
        $scope = ['mmogameid' => $target[0]->id];
        $restored = $DB->get_record('mmogame_aa_users', $scope, '*', MUST_EXIST);
        $key = $DB->get_record('mmogame_as_irt_key', $scope, '*', MUST_EXIST);
        $this->assertNotEquals($keyid, $key->id);
        $this->assertEquals($targetoperator->id, $key->userid);
        $this->assertSame('a.mmogameid = ' . $target[0]->id . ' AND a.auserid IN (' . $restored->id . ')', $key->filter);
        $item = $DB->get_record('mmogame_as_irt_queries', ['keyid' => $key->id], '*', MUST_EXIST);
        $person = $DB->get_record('mmogame_as_irt_ausers', ['keyid' => $key->id], '*', MUST_EXIST);
        $this->assertEquals($target[4], $item->queryid);
        $this->assertEquals(-0.5, $item->b);
        $this->assertEquals($restored->id, $person->auserid);
        $this->assertEquals(0.5, $person->theta);
        $this->assertEquals($target[0]->id, $person->mmogameid);
        $this->assertEquals($operator->id, $DB->get_field('mmogame_as_irt_key', 'userid', ['id' => $keyid]));
    }

    /**
     * Refuse uncomputed, nonportable and inconsistent reports before backup.
     */
    public function test_saved_irt_backup_rejections(): void {
        global $DB;
        $source = $this->fixture();
        $actor = $this->populate($source);
        [$operator, $keyid] = $this->populate_saved_irt($source, $actor);
        $scope = ['id' => $keyid];
        $backup = static fn(): array => participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
        $reject = function () use ($backup): void {
            try {
                $backup();
                $this->fail('Invalid saved IRT was accepted');
            } catch (\LogicException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        };
        foreach (['a.auserid > ' . $actor, 'a.mmogameid = ' . ($source[0]->id + 1), '{}'] as $filter) {
            $DB->set_field('mmogame_as_irt_key', 'filter', $filter, $scope);
            $reject();
        }
        $DB->set_field('mmogame_as_irt_key', 'filter', '', $scope);
        $DB->set_field('mmogame_as_irt_key', 'timecomputed', 0, $scope);
        $reject();
        $DB->set_field('mmogame_as_irt_key', 'timecomputed', 20, $scope);
        $DB->set_field('mmogame_as_irt_queries', 'corrects', 2, ['keyid' => $keyid]);
        $reject();
        $DB->set_field('mmogame_as_irt_queries', 'corrects', 1, ['keyid' => $keyid]);
        [$settings, $users] = $backup();
        $this->assertContains((int)$operator->id, $users);
        $this->assertSame(3, $settings->backupformat);
    }

    /**
     * A bad second report must roll back even the first report and participant records.
     */
    public function test_saved_irt_restore_rollback(): void {
        global $DB;
        $source = $this->fixture();
        $actor = $this->populate($source);
        [$operator] = $this->populate_saved_irt($source, $actor);
        $target = $this->fixture(1, true);
        [$settings] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
        $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
        $data['savedirt']['reports'][] = $data['savedirt']['reports'][0];
        $base = $this->mapper($source, $target);
        $mapper = static fn(string $kind, int $id): int =>
            $kind === 'user' && $id === (int)$operator->id ? $id : $base($kind, $id);
        $querycount = $DB->count_records('mmogame_as_irt_queries');
        try {
            participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $data, $mapper);
            $this->fail('Duplicate report was restored');
        } catch (\LogicException $e) {
            $this->assertSame('Duplicate restored IRT report owner and period', $e->getMessage());
        }
        $scope = ['mmogameid' => $target[0]->id];
        $tables = ['mmogame_aa_users', 'mmogame_aa_grades', 'mmogame_quiz_attempts',
            'mmogame_as_irt_key', 'mmogame_as_irt_ausers'];
        foreach ($tables as $table) {
            $this->assertFalse($DB->record_exists($table, $scope), $table);
        }
        $this->assertEquals($querycount, $DB->count_records('mmogame_as_irt_queries'));
        $this->assertEquals(1, $DB->get_field('mmogame', 'numgame', ['id' => $target[0]->id]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Create a real three-slot voting station, preserving all accepted events and profiles.
     *
     * @param array $fixture Source fixture.
     * @param bool $terminal Complete or close the round before backup.
     * @return int Round ID.
     */
    private function populate_voting(array $fixture, bool $terminal = true): int {
        global $DB;
        if (!defined('MMOGAME_COLLABORATION_DEV') || !MMOGAME_COLLABORATION_DEV) {
            $this->markTestSkipped('Collaboration development flag required.');
        }
        [$game, , $user] = $fixture;
        $gid = (int)$game->id;
        $epoch = (int)$game->numgame;
        $DB->set_field('mmogame', 'enabled', 1, ['id' => $gid]);
        $kind = $game->kinduser;
        if ($kind === 'guid' && (!defined('MMOGAME_COLLABORATION_GUID_DEV') || !MMOGAME_COLLABORATION_GUID_DEV)) {
            $this->markTestSkipped('Collaboration GUID development flag required.');
        }
        $credential = $kind === 'guid' ? bin2hex(random_bytes(32)) : '';
        $id = Store::start_browser_round($gid, $epoch, (int)$user->id, 3, $game->mode, $kind, $credential);
        $station = $kind === 'guid' ? Store::guid_instance($gid, $credential) : (int)$user->id;
        $row = $DB->get_record(Store::ROUNDS, ['id' => $id], '*', MUST_EXIST);
        $state = json_decode($row->roundstate, true, 32, JSON_THROW_ON_ERROR);
        $players = $state['players'];
        $right = $state['question']['correctid'];
        $wrong = array_values(array_diff($state['answers'], [$right]))[0];
        $catalog = Catalog::load();
        $this->assertGreaterThanOrEqual(3, count($catalog['avatars']));
        $this->assertNotEmpty($catalog['palettes']);
        $profiles = [];
        foreach ($players as $slot => $actor) {
            $profiles[] = ['nickname' => 'Player ' . $slot, 'avatar' => $catalog['avatars'][$slot]['id'],
                'palette' => $catalog['palettes'][0]['id']];
        }
        $before = Store::profiles($gid, $epoch, $id, $station, $players, null, '', $kind);
        $saved = Store::profiles($gid, $epoch, $id, $station, $players, $profiles, $before['token'], $kind);
        $this->assertSame($profiles, $saved['profiles']);
        Store::submit($gid, $epoch, $id, $players[0], $right, 0, 'original_vote_0');
        if ($terminal) {
            Store::submit($gid, $epoch, $id, $players[1], $right, 1, 'original_vote_1');
            $last = Store::submit($gid, $epoch, $id, $players[2], $wrong, 2, 'original_vote_2');
            if ($game->mode === 'unanimity') {
                $this->assertSame('discussion', $last['state']['phase']);
                Store::close_unresolved($gid, $epoch, $id, 3, 'original_close');
            } else {
                $this->assertSame('agreed', $last['state']['phase']);
                // No-op accepted request is also part of the stored audit trail.
                Store::submit($gid, $epoch, $id, $players[0], $right, 3, 'original_noop');
            }
        }
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $gid]);
        return $id;
    }

    /**
     * Verify the restored group, answer order, votes, audit events and fresh keys.
     *
     * @param array $source Source fixture.
     * @param \stdClass $target Destination activity.
     * @param int $userid Mapped account.
     * @param int|null $entryid Mapped question entry, if known.
     */
    private function assert_voting_restore(array $source, \stdClass $target, int $userid, ?int $entryid = null): void {
        global $DB;
        $scope = ['mmogameid' => $target->id];
        $sourceid = (int)$source[0]->id;
        $actors = $DB->get_records('mmogame_aa_users', $scope, 'splitnum ASC');
        $this->assertCount(3, $actors);
        $this->assertEquals([0, 1, 2], array_values(array_column($actors, 'splitnum')));
        foreach ($actors as $actor) {
            $this->assertEquals($userid, $actor->instanceid);
            $this->assertEquals(0, $actor->sessionexpires);
            $this->assertFalse($DB->record_exists('mmogame_aa_users', ['mmogameid' => $sourceid, 'id' => $actor->id]));
        }
        $round = $DB->get_record(Store::ROUNDS, $scope, '*', MUST_EXIST);
        $this->assertSame(Store::station_key('moodle', $userid), $round->groupkey);
        if ($entryid !== null) {
            $this->assertEquals($entryid, $round->queryid);
        }
        $state = json_decode($round->roundstate, true, 32, JSON_THROW_ON_ERROR);
        $players = array_map('intval', array_keys($actors));
        $this->assertSame($players, $state['players']);
        $right = $state['question']['correctid'];
        $this->assertSame($right, $state['initial'][$players[0]]);
        $this->assertSame($right, $state['initial'][$players[1]]);
        $this->assertNotSame($right, $state['initial'][$players[2]]);
        $this->assertSame('Correct', $DB->get_field('question_answers', 'answer', ['id' => $right]));
        $this->assertSame($target->mode === 'majority' ? $right : null, $state['result']);
        $this->assertSame($target->mode === 'majority' ? 'agreed' : 'closed', $state['phase']);
        $members = $DB->get_records(Store::MEMBERS, ['roundid' => $round->id], 'slotnum ASC');
        $this->assertEquals($players, array_values(array_column($members, 'auserid')));
        $events = $DB->get_records(Store::EVENTS, ['roundid' => $round->id], 'id ASC');
        $this->assertCount(4, $events);
        $replay = [];
        foreach ($events as $event) {
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $event->requestkey);
            $values = (array)$event;
            unset($values['id'], $values['roundid'], $values['requestkey']);
            $replay[] = $values;
        }
        $this->assertSame($state, voting_backup::replay($state, $replay, $target->mode));
        $profiles = $DB->get_records(Store::PROFILES, $scope, 'id ASC');
        $this->assertCount(3, $profiles);
        $this->assertSame(['Player 0', 'Player 1', 'Player 2'], array_values(array_column($profiles, 'nickname')));
        $this->assertEquals(3, $DB->get_field('mmogame', 'numgame', ['id' => $target->id]));
        $this->assertEquals(0, $DB->get_field('mmogame', 'enabled', ['id' => $target->id]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Exercise both fixed-group rules with different account, question, answer and actor mappings.
     */
    public function test_voting_participant_roundtrip(): void {
        global $DB;
        if (!defined('MMOGAME_COLLABORATION_DEV') || !MMOGAME_COLLABORATION_DEV) {
            $this->markTestSkipped('Collaboration development flag required.');
        }
        foreach (['majority', 'unanimity'] as $mode) {
            $source = $this->fixture(3, false, 'heuristic', $mode);
            $this->populate_voting($source);
            $target = $this->fixture(1, true, 'heuristic', $mode);
            [$settings, $users, $queries] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
            $this->assertSame([(int)$source[2]->id], $users);
            $this->assertSame([$source[4]], $queries);
            $this->assertStringNotContainsString('original_vote', base64_decode($settings->participantpayload, true));
            $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
            participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $data, $this->mapper($source, $target));
            $this->assert_voting_restore($source, $target[0], (int)$target[2]->id, $target[4]);
            $this->assertEquals(3, $DB->count_records('mmogame_aa_users', ['mmogameid' => $source[0]->id]));
        }
    }

    /**
     * Create another independent Moodle-account station in the same activity.
     *
     * @param array $source Existing voting fixture.
     * @param bool $terminal Complete or close the round.
     * @return array Account and round ID.
     */
    private function second_voting_station(array $source, bool $terminal = true): array {
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $source[0]->course);
        $source[2] = $user;
        return [$user, $this->populate_voting($source, $terminal)];
    }

    /**
     * A shared station cannot be erased by approving a single account.
     */
    public function test_individual_voting_station_erasure_blocked(): void {
        global $DB, $CFG;
        $CFG->maintenance_enabled = 0;
        foreach (['majority', 'unanimity'] as $mode) {
            $source = $this->fixture(3, false, 'heuristic', $mode);
            $roundid = $this->populate_voting($source);
            [, $otherround] = $this->second_voting_station($source);
            $context = module::instance($source[1]->id);
            $scope = ['mmogameid' => $source[0]->id];
            $actors = $DB->get_records('mmogame_aa_users', $scope, 'id ASC');
            $rounds = $DB->get_records(Store::ROUNDS, $scope, 'id ASC');
            $profiles = $DB->get_records(Store::PROFILES, $scope, 'id ASC');
            $approved = new approved_contextlist($source[2], 'mod_mmogame', [$context->id]);
            try {
                Privacy::delete_data_for_user($approved);
                $this->fail('Shared station was erased using one account approval');
            } catch (\moodle_exception $e) {
                $this->assertSame('privacy:operationpending', $e->errorcode);
            }
            $this->assertEquals($actors, $DB->get_records('mmogame_aa_users', $scope, 'id ASC'));
            $this->assertEquals($rounds, $DB->get_records(Store::ROUNDS, $scope, 'id ASC'));
            $this->assertEquals($profiles, $DB->get_records(Store::PROFILES, $scope, 'id ASC'));
            $this->assertTrue($DB->record_exists(Store::EVENTS, ['roundid' => $roundid]));
            $this->assertTrue($DB->record_exists(Store::EVENTS, ['roundid' => $otherround]));
            $this->assertFalse($DB->is_transaction_started());
        }
    }

    /**
     * Insert unused registration rows with no learner profile, answer or round.
     *
     * @param array $source Voting activity fixture.
     * @param int $slots Number of synthetic registration slots.
     * @return \stdClass Registered account.
     */
    private function unused_voting_station(array $source, int $slots = 2): \stdClass {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $source[0]->course);
        $gid = (int)$source[0]->id;
        for ($slot = 0; $slot < $slots; $slot++) {
            $DB->insert_record('mmogame_aa_users', [
                'mmogameid' => $gid, 'kind' => 'moodle', 'instanceid' => $user->id, 'splitnum' => $slot,
                'lastlogin' => 10, 'lastip' => '192.0.2.2', 'sessionkey' => hash('sha256', "unused:$gid:$user->id:$slot"),
                'sessionexpires' => 0, 'hashcompute' => '',
            ]);
        }
        return $user;
    }

    /**
     * Approved removal of unused registrations preserves every populated station and Moodle account.
     */
    public function test_approved_unused_voting_station_erasure(): void {
        global $DB;
        foreach (['majority', 'unanimity'] as $mode) {
            $source = $this->fixture(3, false, 'heuristic', $mode);
            $roundid = $this->populate_voting($source);
            $unused = $this->unused_voting_station($source);
            $context = module::instance($source[1]->id);
            $scope = ['mmogameid' => $source[0]->id];
            $target = $scope + ['kind' => 'moodle', 'instanceid' => $unused->id];
            $survivors = $DB->get_records('mmogame_aa_users', $scope + ['instanceid' => $source[2]->id], 'id ASC');
            $round = $DB->get_record(Store::ROUNDS, ['id' => $roundid], '*', MUST_EXIST);
            $events = $DB->get_records(Store::EVENTS, ['roundid' => $roundid], 'id ASC');
            $profiles = $DB->get_records(Store::PROFILES, $scope, 'id ASC');
            $this->assertEquals(2, $DB->count_records('mmogame_aa_users', $target));
            $approval = new approved_contextlist($unused, 'mod_mmogame', [$context->id]);
            Privacy::delete_data_for_user($approval);
            Privacy::delete_data_for_user($approval);
            $this->assertFalse($DB->record_exists('mmogame_aa_users', $target));
            $this->assertTrue($DB->record_exists('user', ['id' => $unused->id]));
            $this->assertEquals($survivors, $DB->get_records('mmogame_aa_users', $scope, 'id ASC'));
            $this->assertEquals($round, $DB->get_record(Store::ROUNDS, ['id' => $roundid], '*', MUST_EXIST));
            $this->assertEquals($events, $DB->get_records(Store::EVENTS, ['roundid' => $roundid], 'id ASC'));
            $this->assertEquals($profiles, $DB->get_records(Store::PROFILES, $scope, 'id ASC'));
            $this->assertFalse($DB->is_transaction_started());
        }
    }

    /**
     * A populated station blocks the whole batch before removal of any unused registrations.
     */
    public function test_unused_voting_station_batch_blocked(): void {
        global $DB;
        $source = $this->fixture(3, false, 'heuristic', 'majority');
        $roundid = $this->populate_voting($source);
        $unused = $this->unused_voting_station($source);
        $context = module::instance($source[1]->id);
        $scope = ['mmogameid' => $source[0]->id];
        $before = $DB->get_records('mmogame_aa_users', $scope, 'id ASC');
        foreach ([[$unused->id, $source[2]->id], [$source[2]->id, $unused->id]] as $ids) {
            $approval = new approved_userlist($context, 'mod_mmogame', $ids);
            try {
                Privacy::delete_data_for_users($approval);
                $this->fail('A populated voting station did not block the batch');
            } catch (\moodle_exception $e) {
                $this->assertSame('privacy:operationpending', $e->errorcode);
            }
            $this->assertEquals($before, $DB->get_records('mmogame_aa_users', $scope, 'id ASC'));
            $this->assertTrue($DB->record_exists(Store::EVENTS, ['roundid' => $roundid]));
            $this->assertFalse($DB->is_transaction_started());
        }
    }

    /**
     * Even a round-less registration cannot be erased when it carries a pupil profile.
     */
    public function test_unused_voting_station_profile_blocked(): void {
        global $DB;
        $source = $this->fixture(3, false, 'heuristic', 'unanimity');
        $this->populate_voting($source);
        $unused = $this->unused_voting_station($source);
        $context = module::instance($source[1]->id);
        $scope = ['mmogameid' => $source[0]->id];
        $actor = $DB->get_record('mmogame_aa_users', $scope + ['instanceid' => $unused->id, 'splitnum' => 0], '*', MUST_EXIST);
        $catalog = Catalog::load();
        $profile = $DB->insert_record(Store::PROFILES, $scope + [
            'numgame' => $source[0]->numgame, 'auserid' => $actor->id, 'nickname' => 'Synthetic',
            'avatar' => $catalog['avatars'][0]['id'], 'palette' => $catalog['palettes'][0]['id'],
        ]);
        $approval = new approved_contextlist($unused, 'mod_mmogame', [$context->id]);
        try {
            Privacy::delete_data_for_user($approval);
            $this->fail('Voting profile was ignored');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists(Store::PROFILES, ['id' => $profile]));
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $actor->id]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * A nonterminal station prevents even whole-context erasure.
     */
    public function test_approved_voting_nonterminal_context_blocked(): void {
        global $DB, $CFG;
        $CFG->maintenance_enabled = 0;
        $source = $this->fixture(3, false, 'heuristic', 'majority');
        $roundid = $this->populate_voting($source);
        [, $otherround] = $this->second_voting_station($source, false);
        $context = module::instance($source[1]->id);
        $before = $DB->get_records(Store::ROUNDS, ['mmogameid' => $source[0]->id], 'id ASC');
        try {
            Privacy::delete_data_for_all_users_in_context($context);
            $this->fail('Nonterminal voting erasure unexpectedly succeeded');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertEquals($before, $DB->get_records(Store::ROUNDS, ['mmogameid' => $source[0]->id], 'id ASC'));
        $this->assertTrue($DB->record_exists(Store::EVENTS, ['roundid' => $roundid]));
        $this->assertTrue($DB->record_exists(Store::EVENTS, ['roundid' => $otherround]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * A round with a mismatched account key is never erased speculatively.
     */
    public function test_approved_voting_station_mismatch(): void {
        global $DB, $CFG;
        $CFG->maintenance_enabled = 0;
        $source = $this->fixture(3, false, 'heuristic', 'majority');
        $roundid = $this->populate_voting($source);
        $context = module::instance($source[1]->id);
        $DB->set_field(Store::ROUNDS, 'groupkey', 'station_u99999999', ['id' => $roundid]);
        try {
            Privacy::delete_data_for_all_users_in_context($context);
            $this->fail('Mismatched voting station was erased');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists(Store::ROUNDS, ['id' => $roundid]));
        $this->assertTrue($DB->record_exists(Store::MEMBERS, ['roundid' => $roundid]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Whole-context approval erases both stations but preserves another activity and the settings.
     */
    public function test_approved_voting_context_erasure(): void {
        global $DB, $CFG;
        $CFG->maintenance_enabled = 0;
        foreach (['majority', 'unanimity'] as $mode) {
            $source = $this->fixture(3, false, 'heuristic', $mode);
            $roundid = $this->populate_voting($source);
            [, $second] = $this->second_voting_station($source);
            $other = $this->fixture(3, false, 'heuristic', 'majority');
            $survivor = $this->populate_voting($other);
            $context = module::instance($source[1]->id);
            $scope = ['mmogameid' => $source[0]->id];
            $before = $DB->get_record('mmogame', ['id' => $source[0]->id], '*', MUST_EXIST);
            $otherbefore = $DB->get_record(Store::ROUNDS, ['id' => $survivor], '*', MUST_EXIST);
            Privacy::delete_data_for_all_users_in_context($context);
            Privacy::delete_data_for_all_users_in_context($context);
            foreach ([Store::ROUNDS, Store::PROFILES, 'mmogame_aa_users'] as $table) {
                $this->assertFalse($DB->record_exists($table, $scope));
            }
            foreach ([$roundid, $second] as $id) {
                $this->assertFalse($DB->record_exists(Store::MEMBERS, ['roundid' => $id]));
                $this->assertFalse($DB->record_exists(Store::EVENTS, ['roundid' => $id]));
            }
            $this->assertEquals($otherbefore, $DB->get_record(Store::ROUNDS, ['id' => $survivor], '*', MUST_EXIST));
            $this->assertEquals($before, $DB->get_record('mmogame', ['id' => $source[0]->id], '*', MUST_EXIST));
            $this->assertFalse($DB->is_transaction_started());
        }
    }

    /**
     * Use the real GUID station path in a dedicated test activity.
     *
     * @param string $mode Voting mode.
     * @return array Activity fixture.
     */
    private function guid_voting_fixture(string $mode): array {
        global $DB;
        $fixture = $this->fixture(3, false, 'heuristic', $mode);
        $DB->set_field('mmogame', 'kinduser', 'guid', ['id' => $fixture[0]->id]);
        $fixture[0]->kinduser = 'guid';
        return $fixture;
    }

    /**
     * A GUID voting activity permits settings-only backup but never silently loses participant data.
     */
    public function test_guid_voting_snapshot_boundary(): void {
        global $DB;
        $source = $this->guid_voting_fixture('majority');
        $this->populate_voting($source);
        $gameid = (int)$source[0]->id;
        $cmid = (int)$source[1]->id;
        $scope = ['mmogameid' => $gameid];
        $before = $DB->get_records('mmogame_aa_users', $scope, 'id ASC');
        $rounds = $DB->get_records(Store::ROUNDS, $scope, 'id ASC');
        $snapshot = \mod_mmogame\local\backup\snapshot::class;
        [$settings, $users, $queries] = $snapshot::capture($gameid, $cmid, false);
        $this->assertEquals(1, $settings->backupformat);
        $this->assertSame([], $users);
        $this->assertSame([], $queries);
        $this->assertFalse(participant_backup::supports($source[0]));
        try {
            $snapshot::capture($gameid, $cmid, true);
            $this->fail('GUID voting data were silently omitted from userinfo backup');
        } catch (\moodle_exception $e) {
            $this->assertContains($e->errorcode, ['mmogameuserinfobackupunsupported', 'mmogamehistorybackupunsupported']);
        }
        $this->assertEquals($before, $DB->get_records('mmogame_aa_users', $scope, 'id ASC'));
        $this->assertEquals($rounds, $DB->get_records(Store::ROUNDS, $scope, 'id ASC'));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Whole-context approval removes GUID voting data without touching global identities or foreign rounds.
     */
    public function test_approved_guid_voting_context_erasure(): void {
        global $DB, $CFG;
        $CFG->maintenance_enabled = 0;
        $other = $this->guid_voting_fixture('majority');
        $survivor = $this->populate_voting($other);
        $otherbefore = $DB->get_record(Store::ROUNDS, ['id' => $survivor], '*', MUST_EXIST);
        foreach (['majority', 'unanimity'] as $mode) {
            $source = $this->guid_voting_fixture($mode);
            $roundid = $this->populate_voting($source);
            $context = module::instance($source[1]->id);
            $scope = ['mmogameid' => $source[0]->id];
            $globalbefore = $DB->get_records('mmogame_aa_users_guid', [], 'id ASC');
            $settingsbefore = $DB->get_record('mmogame', ['id' => $source[0]->id], '*', MUST_EXIST);
            Privacy::delete_data_for_all_users_in_context($context);
            Privacy::delete_data_for_all_users_in_context($context);
            foreach ([Store::ROUNDS, Store::PROFILES, 'mmogame_aa_users'] as $table) {
                $this->assertFalse($DB->record_exists($table, $scope));
            }
            $this->assertFalse($DB->record_exists(Store::MEMBERS, ['roundid' => $roundid]));
            $this->assertFalse($DB->record_exists(Store::EVENTS, ['roundid' => $roundid]));
            $this->assertEquals($globalbefore, $DB->get_records('mmogame_aa_users_guid', [], 'id ASC'));
            $this->assertEquals($settingsbefore, $DB->get_record('mmogame', ['id' => $source[0]->id], '*', MUST_EXIST));
            $this->assertEquals($otherbefore, $DB->get_record(Store::ROUNDS, ['id' => $survivor], '*', MUST_EXIST));
            $this->assertFalse($DB->is_transaction_started());
        }
    }

    /**
     * Unfinished or misattributed GUID rounds must not be erased through the approved context callback.
     */
    public function test_guid_voting_context_erasure_rejections(): void {
        global $DB, $CFG;
        $CFG->maintenance_enabled = 0;
        foreach (['unfinished', 'mixed', 'stationkey', 'credential'] as $case) {
            $source = $this->guid_voting_fixture('majority');
            $roundid = $this->populate_voting($source, $case !== 'unfinished');
            $scope = ['mmogameid' => $source[0]->id];
            $actors = $DB->get_records('mmogame_aa_users', $scope, 'id ASC');
            $first = reset($actors);
            if ($case === 'mixed') {
                $DB->set_field('mmogame_aa_users', 'kind', 'moodle', ['id' => $first->id]);
            } else if ($case === 'stationkey') {
                $key = Store::station_key('moodle', (int)$first->instanceid);
                $DB->set_field(Store::ROUNDS, 'groupkey', $key, ['id' => $roundid]);
            } else if ($case === 'credential') {
                $DB->set_field('mmogame_aa_users_guid', 'guid', bin2hex(random_bytes(16)), ['id' => $first->instanceid]);
            }
            $before = $DB->get_records('mmogame_aa_users', $scope, 'id ASC');
            $context = module::instance($source[1]->id);
            try {
                Privacy::delete_data_for_all_users_in_context($context);
                $this->fail('Invalid GUID voting history was erased: ' . $case);
            } catch (\moodle_exception $e) {
                $this->assertSame('privacy:operationpending', $e->errorcode);
            }
            $this->assertEquals($before, $DB->get_records('mmogame_aa_users', $scope, 'id ASC'));
            $this->assertTrue($DB->record_exists(Store::ROUNDS, ['id' => $roundid]));
            $this->assertFalse($DB->is_transaction_started());
        }
    }

    /**
     * A missing approved context prevents partial deletion of another valid approved context.
     */
    public function test_missing_approved_context_rejected(): void {
        global $DB;
        $source = $this->fixture();
        $actor = $this->populate($source);
        $context = module::instance($source[1]->id);
        $missing = (int)$DB->get_field_sql('SELECT MAX(id) FROM {context}') + 100000;
        $scope = ['mmogameid' => $source[0]->id];
        $before = $DB->get_records('mmogame_quiz_attempts', $scope, 'id ASC');
        foreach ([[$context->id, $missing], [$missing, $context->id], [$missing]] as $ids) {
            $approval = new approved_contextlist($source[2], 'mod_mmogame', $ids);
            try {
                Privacy::delete_data_for_user($approval);
                $this->fail('Missing approved context was silently ignored');
            } catch (\moodle_exception $e) {
                $this->assertSame('privacy:operationpending', $e->errorcode);
            }
            $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $actor]));
            $this->assertEquals($before, $DB->get_records('mmogame_quiz_attempts', $scope, 'id ASC'));
            $this->assertFalse($DB->is_transaction_started());
        }
    }

    /**
     * Refuse a nonterminal voting round, even when the activity is disabled.
     */
    public function test_voting_unfinished_backup_rejected(): void {
        if (!defined('MMOGAME_COLLABORATION_DEV') || !MMOGAME_COLLABORATION_DEV) {
            $this->markTestSkipped('Collaboration development flag required.');
        }
        $source = $this->fixture(3, false, 'heuristic', 'majority');
        $this->populate_voting($source, false);
        $this->expectException(\LogicException::class);
        participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
    }

    /**
     * Reject inconsistent ballots, station IDs, profiles and question text with full rollback.
     */
    public function test_voting_restore_rollback(): void {
        global $DB;
        if (!defined('MMOGAME_COLLABORATION_DEV') || !MMOGAME_COLLABORATION_DEV) {
            $this->markTestSkipped('Collaboration development flag required.');
        }
        $source = $this->fixture(3, false, 'heuristic', 'unanimity');
        $this->populate_voting($source);
        $target = $this->fixture(1, true, 'heuristic', 'unanimity');
        [$settings] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
        $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
        $mutations = [
            static function (&$d) {
                $d['voting']['rounds'][0]['events'][1]['revision'] = 999;
            },
            static function (&$d) {
                $d['voting']['rounds'][0]['state']['question']['options'][0]['text'] = 'Changed';
            },
            static function (&$d) {
                $d['voting']['rounds'][0]['groupkey'] = 'station_u99999';
            },
            static function (&$d) {
                array_pop($d['voting']['profiles']);
            },
            static function (&$d) {
                $d['actors'][1]['splitnum'] = $d['actors'][0]['splitnum'];
            },
        ];
        foreach ($mutations as $mutation) {
            $bad = $data;
            $mutation($bad);
            try {
                participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $bad, $this->mapper($source, $target));
                $this->fail('Invalid voting archive accepted');
            } catch (\LogicException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
            $scope = ['mmogameid' => $target[0]->id];
            foreach (['mmogame_aa_users', Store::ROUNDS, Store::PROFILES] as $table) {
                $this->assertFalse($DB->record_exists($table, $scope));
            }
            $this->assertEquals(1, $DB->get_field('mmogame', 'numgame', ['id' => $target[0]->id]));
            $this->assertFalse($DB->is_transaction_started());
        }
    }

    /**
     * Create closed legacy pairs in two periods, including distinct slots on one account.
     *
     * @param array $fixture Source fixture.
     */
    private function populate_paired(array $fixture): void {
        global $DB;
        $game = $fixture[0];
        $actor = $game->selection === 'irt' ? $this->populate_online_irt($fixture) : $this->populate($fixture);
        $scope = ['mmogameid' => $game->id];
        $other = $DB->get_record('mmogame_aa_users', ['id' => $actor], '*', MUST_EXIST);
        unset($other->id);
        $other->splitnum = 1;
        $other->sessionkey = self::fixture_key((int)$game->id, 1);
        $second = (int)$DB->insert_record('mmogame_aa_users', $other);
        foreach ([1, 3] as $period) {
            $periodscope = $scope + ['numgame' => $period];
            $duel = $game->mode === 'aduel';
            $pair = (object)($periodscope + [
                'auserid1' => $actor, 'auserid2' => $duel ? $second : null,
                'timestart1' => 10, 'timestart2' => $duel ? 12 : 0,
                'isclosed1' => 1, 'isclosed2' => $duel ? 1 : 0, 'rankvalue1' => 0.25,
            ]);
            $pairid = (int)$DB->insert_record('mmogame_am_aduel_pairs', $pair);
            $secondpair = $pairid;
            if (!$duel) {
                $pair->auserid1 = $second;
                $secondpair = (int)$DB->insert_record('mmogame_am_aduel_pairs', $pair);
            }
            $DB->set_field('mmogame_quiz_attempts', 'numteam', $pairid, $periodscope);
            if (!$duel) {
                $DB->set_field('mmogame_quiz_attempts', 'layout', null, $periodscope);
                $DB->set_field('mmogame_quiz_attempts', 'numqueryround', 0, $periodscope);
            }
            foreach (['mmogame_aa_grades', 'mmogame_aa_stats', 'mmogame_quiz_attempts'] as $table) {
                $record = $DB->get_record($table, $periodscope + ['auserid' => $actor], '*', MUST_EXIST);
                unset($record->id);
                $record->auserid = $second;
                if ($table === 'mmogame_quiz_attempts') {
                    $record->numteam = $secondpair;
                    $record->attemptkey = self::fixture_key((int)$game->id, 1, $period);
                }
                $DB->insert_record($table, $record);
            }
            if ($game->selection === 'heuristic') {
                $DB->set_field('mmogame_as_heuristic', 'countused', 2, $periodscope);
                $DB->set_field('mmogame_as_heuristic', 'countcorrect', 2, $periodscope);
            }
        }
    }

    /**
     * Populate two independently attributable accounts rather than two slots of one account.
     *
     * @param array $fixture Source fixture.
     * @return array First actor, second actor, second Moodle user.
     */
    private function independent_pair_accounts(array $fixture): array {
        global $DB;
        $this->populate_paired($fixture);
        $actors = array_values($DB->get_records('mmogame_aa_users', ['mmogameid' => $fixture[0]->id], 'splitnum ASC'));
        $seconduser = $this->getDataGenerator()->create_user();
        $DB->update_record('mmogame_aa_users', (object)[
            'id' => $actors[1]->id, 'instanceid' => $seconduser->id, 'splitnum' => 0,
        ]);
        return [(int)$actors[0]->id, (int)$actors[1]->id, $seconduser];
    }

    /**
     * QuizSplit erases only an approved account's groups, attempts and attributable statistics.
     */
    public function test_approved_split_individual_erasure(): void {
        global $DB, $CFG;
        $CFG->maintenance_enabled = 0;
        $source = $this->fixture(3, false, 'heuristic', 'split');
        [$first, $second] = $this->independent_pair_accounts($source);
        $context = module::instance($source[1]->id);
        $scope = ['mmogameid' => $source[0]->id];
        $keep = $scope + ['auserid' => $second];
        $tables = ['mmogame_aa_grades', 'mmogame_aa_stats', 'mmogame_quiz_attempts'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = $DB->get_records($table, $keep, 'id ASC');
        }
        $survivingpairs = $DB->get_records('mmogame_am_aduel_pairs', $scope + ['auserid1' => $second], 'id ASC');
        $actorbefore = $DB->get_record('mmogame_aa_users', ['id' => $second], '*', MUST_EXIST);
        $approval = new approved_contextlist($source[2], 'mod_mmogame', [$context->id]);
        Privacy::delete_data_for_user($approval);
        Privacy::delete_data_for_user($approval);
        foreach ($tables as $table) {
            $this->assertFalse($DB->record_exists($table, $scope + ['auserid' => $first]));
            $this->assertEquals($before[$table], $DB->get_records($table, $keep, 'id ASC'));
        }
        $this->assertFalse($DB->record_exists('mmogame_aa_users', ['id' => $first]));
        $this->assertEquals($actorbefore, $DB->get_record('mmogame_aa_users', ['id' => $second], '*', MUST_EXIST));
        $this->assertEquals($survivingpairs, $DB->get_records('mmogame_am_aduel_pairs', $scope, 'id ASC'));
        foreach ($DB->get_records('mmogame_as_heuristic', $scope) as $row) {
            $this->assertEquals(1, $row->countused);
            $this->assertEquals(1, $row->countcorrect);
            $this->assertEquals(0, $row->percent);
        }
        $this->assertTrue($DB->record_exists('user', ['id' => $source[2]->id]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Aduel needs approval for every participant in each affected duel.
     */
    public function test_approved_duel_joint_erasure(): void {
        global $DB, $CFG;
        $CFG->maintenance_enabled = 0;
        $source = $this->fixture(3, false, 'heuristic', 'aduel');
        [$first, $second, $seconduser] = $this->independent_pair_accounts($source);
        $context = module::instance($source[1]->id);
        $scope = ['mmogameid' => $source[0]->id];
        $before = $DB->get_records('mmogame_am_aduel_pairs', $scope, 'id ASC');
        try {
            Privacy::delete_data_for_user(new approved_contextlist($source[2], 'mod_mmogame', [$context->id]));
            $this->fail('A duel was erased without both approvals');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertEquals($before, $DB->get_records('mmogame_am_aduel_pairs', $scope, 'id ASC'));
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $first]));
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $second]));
        $approval = new approved_userlist($context, 'mod_mmogame', [$source[2]->id, $seconduser->id]);
        Privacy::delete_data_for_users($approval);
        Privacy::delete_data_for_users($approval);
        foreach (
            ['mmogame_am_aduel_pairs', 'mmogame_aa_users', 'mmogame_aa_grades',
                'mmogame_aa_stats', 'mmogame_quiz_attempts'] as $table
        ) {
            $this->assertFalse($DB->record_exists($table, $scope));
        }
        foreach ($DB->get_records('mmogame_as_heuristic', $scope) as $row) {
            $this->assertEquals(0, $row->countused);
            $this->assertEquals(0, $row->countcorrect);
        }
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Either side of a historical duel can be erased while the other side remains intact.
     */
    public function test_approved_historical_duel_erasure(): void {
        global $DB;
        foreach ([1, 2] as $side) {
            $source = $this->fixture(4, false, 'heuristic', 'aduel');
            [$first, $second, $seconduser] = $this->independent_pair_accounts($source);
            $context = module::instance($source[1]->id);
            $scope = ['mmogameid' => $source[0]->id];
            $erased = $side === 1 ? $first : $second;
            $survivor = $side === 1 ? $second : $first;
            $user = $side === 1 ? $source[2] : $seconduser;
            $keepuser = $side === 1 ? $seconduser : $source[2];
            $keep = $scope + ['auserid' => $survivor];
            $tables = ['mmogame_aa_grades', 'mmogame_aa_stats', 'mmogame_quiz_attempts'];
            $before = [];
            foreach ($tables as $table) {
                $before[$table] = $DB->get_records($table, $keep, 'id ASC');
            }
            $DB->set_field('mmogame_am_aduel_pairs', 'tools1', 1, $scope);
            $DB->set_field('mmogame_am_aduel_pairs', 'tools2', 2, $scope);
            $DB->set_field('mmogame_am_aduel_pairs', 'timeclose', 123, $scope);
            $original = $DB->get_records('mmogame_am_aduel_pairs', $scope, 'id ASC');
            $approval = new approved_contextlist($user, 'mod_mmogame', [$context->id]);
            Privacy::delete_data_for_user($approval);
            Privacy::delete_data_for_user($approval);
            $this->assertFalse($DB->record_exists('mmogame_aa_users', ['id' => $erased]));
            $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $survivor]));
            foreach ($tables as $table) {
                $this->assertFalse($DB->record_exists($table, $scope + ['auserid' => $erased]));
                $this->assertEquals($before[$table], $DB->get_records($table, $keep, 'id ASC'));
            }
            $pairs = $DB->get_records('mmogame_am_aduel_pairs', $scope, 'id ASC');
            $this->assertSame(array_keys($original), array_keys($pairs));
            foreach ($pairs as $id => $pair) {
                $this->assertEquals($survivor, $pair->auserid1);
                $this->assertNull($pair->auserid2);
                $this->assertEquals($original[$id]->numgame, $pair->numgame);
                $this->assertEquals($side === 1 ? 12 : 10, $pair->timestart1);
                $this->assertEquals($side === 1 ? 2 : 1, $pair->tools1);
                foreach (['timestart2', 'timeclose', 'timelimit', 'tools2', 'rankvalue1'] as $field) {
                    $this->assertEquals(0, $pair->$field);
                }
                $this->assertEquals(1, $pair->isclosed1);
                $this->assertEquals(1, $pair->isclosed2);
            }
            foreach ($DB->get_records('mmogame_as_heuristic', $scope) as $row) {
                $this->assertEquals(1, $row->countused);
                $this->assertEquals(1, $row->countcorrect);
            }
            // A later independent approval can also erase the remaining single-survivor history.
            Privacy::delete_data_for_user(new approved_contextlist($keepuser, 'mod_mmogame', [$context->id]));
            $this->assertFalse($DB->record_exists('mmogame_am_aduel_pairs', $scope));
            $this->assertFalse($DB->record_exists('mmogame_aa_users', $scope));
            $this->assertFalse($DB->is_transaction_started());
        }
    }

    /**
     * Detached terminal history roundtrips without reintroducing an opponent or their data.
     */
    public function test_detached_duel_roundtrip(): void {
        global $DB;
        $source = $this->fixture(4, false, 'heuristic', 'aduel');
        [, , $seconduser] = $this->independent_pair_accounts($source);
        $context = module::instance($source[1]->id);
        Privacy::delete_data_for_user(new approved_contextlist($source[2], 'mod_mmogame', [$context->id]));
        $source[2] = $seconduser;
        $target = $this->fixture(1, true, 'heuristic', 'aduel');
        [$settings, $users] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
        $this->assertSame([(int)$seconduser->id], $users);
        $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
        participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $data, $this->mapper($source, $target));
        $scope = ['mmogameid' => $target[0]->id];
        $actor = $DB->get_record('mmogame_aa_users', $scope, '*', MUST_EXIST);
        $this->assertEquals($target[2]->id, $actor->instanceid);
        $pairs = $DB->get_records('mmogame_am_aduel_pairs', $scope, 'id ASC');
        $this->assertCount(2, $pairs);
        foreach ($pairs as $pair) {
            $this->assertEquals($actor->id, $pair->auserid1);
            $this->assertNull($pair->auserid2);
            $this->assertEquals(1, $pair->isclosed2);
        }
        $attempts = $DB->get_records('mmogame_quiz_attempts', $scope);
        $this->assertCount(2, $attempts);
        foreach ($attempts as $attempt) {
            $this->assertEquals($actor->id, $attempt->auserid);
            $this->assertArrayHasKey($attempt->numteam, $pairs);
            $this->assertEquals($attempt->numgame, $pairs[$attempt->numteam]->numgame);
        }
        $this->assertEquals(4, $DB->get_field('mmogame', 'numgame', ['id' => $target[0]->id]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Reject a forged detached pair containing opponent metadata or an active-period marker.
     */
    public function test_detached_duel_restore_rollback(): void {
        global $DB;
        $source = $this->fixture(4, false, 'heuristic', 'aduel');
        [, , $seconduser] = $this->independent_pair_accounts($source);
        $context = module::instance($source[1]->id);
        Privacy::delete_data_for_user(new approved_contextlist($source[2], 'mod_mmogame', [$context->id]));
        $source[2] = $seconduser;
        $target = $this->fixture(1, true, 'heuristic', 'aduel');
        [$settings] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
        $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
        $scope = ['mmogameid' => $target[0]->id];
        $mutations = ['timestart2' => 999, 'tools2' => 1, 'isclosed2' => 0, 'numgame' => 4, 'rankvalue1' => 0.3];
        foreach ($mutations as $field => $value) {
            $bad = $data;
            $bad['pairs'][1][$field] = $value;
            try {
                participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $bad, $this->mapper($source, $target));
                $this->fail('Invalid detached pair was accepted');
            } catch (\LogicException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
            foreach (['mmogame_am_aduel_pairs', 'mmogame_aa_users', 'mmogame_quiz_attempts'] as $table) {
                $this->assertFalse($DB->record_exists($table, $scope));
            }
            $this->assertEquals(1, $DB->get_field('mmogame', 'numgame', ['id' => $target[0]->id]));
            $this->assertFalse($DB->is_transaction_started());
        }
    }

    /**
     * Teacher controls and activity settings cannot reopen detached history or change its identity protocol.
     */
    public function test_detached_duel_history_controls(): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/mod/mmogame/lib.php');
        $source = $this->fixture(4, false, 'heuristic', 'aduel');
        $this->independent_pair_accounts($source);
        $context = module::instance($source[1]->id);
        Privacy::delete_data_for_user(new approved_contextlist($source[2], 'mod_mmogame', [$context->id]));
        $gid = (int)$source[0]->id;
        try {
            \mmogametype_quiz\local\legacy_teacher::apply((int)$source[1]->id, ['prevnumgame']);
            $this->fail('Teacher reopened detached history');
        } catch (\moodle_exception $e) {
            $this->assertSame('mmogamedetachedhistorylocked', $e->errorcode);
        }
        foreach (['numgame' => 3, 'selection' => 'irt', 'kinduser' => 'guid', 'mode' => 'alone'] as $field => $value) {
            try {
                mmogame_update_instance((object)['instance' => $gid, $field => $value]);
                $this->fail('Settings changed detached history configuration');
            } catch (\moodle_exception $e) {
                $this->assertSame('mmogamedetachedhistorylocked', $e->errorcode);
            }
        }
        $this->assertEquals(4, $DB->get_field('mmogame', 'numgame', ['id' => $gid]));
        \mmogametype_quiz\local\legacy_teacher::apply((int)$source[1]->id, ['nextnumgame']);
        $this->assertEquals(5, $DB->get_field('mmogame', 'numgame', ['id' => $gid]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Multiple slots sharing an account do not establish independently approved ownership.
     */
    public function test_approved_paired_shared_account_blocked(): void {
        global $DB;
        $source = $this->fixture(3, false, 'heuristic', 'split');
        $this->populate_paired($source);
        $context = module::instance($source[1]->id);
        $scope = ['mmogameid' => $source[0]->id];
        $before = $DB->get_records('mmogame_quiz_attempts', $scope, 'id ASC');
        try {
            Privacy::delete_data_for_user(new approved_contextlist($source[2], 'mod_mmogame', [$context->id]));
            $this->fail('Shared account ownership was assumed');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertEquals($before, $DB->get_records('mmogame_quiz_attempts', $scope, 'id ASC'));
        $this->assertEquals(2, $DB->count_records('mmogame_aa_users', $scope));
    }

    /**
     * Nonterminal pair data remain ineligible with either selection algorithm.
     */
    public function test_approved_paired_unsupported_history_blocked(): void {
        global $DB;
        foreach (['heuristic', 'irt'] as $selection) {
            $source = $this->fixture(3, false, $selection, 'split');
            [$first] = $this->independent_pair_accounts($source);
            $context = module::instance($source[1]->id);
            $scope = ['mmogameid' => $source[0]->id];
            $DB->set_field('mmogame_am_aduel_pairs', 'isclosed1', 0, $scope + ['auserid1' => $first]);
            $before = $DB->get_records('mmogame_am_aduel_pairs', $scope, 'id ASC');
            try {
                Privacy::delete_data_for_user(new approved_contextlist($source[2], 'mod_mmogame', [$context->id]));
                $this->fail('Unsupported pair history was erased');
            } catch (\moodle_exception $e) {
                $this->assertSame('privacy:operationpending', $e->errorcode);
            }
            $this->assertEquals($before, $DB->get_records('mmogame_am_aduel_pairs', $scope, 'id ASC'));
            $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $first]));
            $this->assertFalse($DB->is_transaction_started());
        }
    }

    /**
     * IRT split groups and historical duels retain the surviving records and original item calibration.
     */
    public function test_approved_paired_irt_preserves_calibration(): void {
        global $DB;
        foreach (['split', 'aduel'] as $mode) {
            $source = $this->fixture(4, false, 'irt', $mode);
            [$first, $second, $seconduser] = $this->independent_pair_accounts($source);
            $context = module::instance($source[1]->id);
            $scope = ['mmogameid' => $source[0]->id];
            $keep = $scope + ['auserid' => $second];
            $tables = ['mmogame_aa_grades', 'mmogame_aa_stats', 'mmogame_quiz_attempts'];
            $before = [];
            foreach ($tables as $table) {
                $before[$table] = $DB->get_records($table, $keep, 'id ASC');
            }
            $items = $DB->get_records('mmogame_as_irt', $scope, 'id ASC');
            $approval = new approved_contextlist($source[2], 'mod_mmogame', [$context->id]);
            Privacy::delete_data_for_user($approval);
            Privacy::delete_data_for_user($approval);
            $this->assertFalse($DB->record_exists('mmogame_aa_users', ['id' => $first]));
            foreach ($tables as $table) {
                $this->assertFalse($DB->record_exists($table, $scope + ['auserid' => $first]));
                $this->assertEquals($before[$table], $DB->get_records($table, $keep, 'id ASC'));
            }
            $this->assertEquals($items, $DB->get_records('mmogame_as_irt', $scope, 'id ASC'));
            foreach ($DB->get_records('mmogame_am_aduel_pairs', $scope) as $pair) {
                $this->assertEquals($second, $pair->auserid1);
                $this->assertNull($pair->auserid2);
            }
            $source[2] = $seconduser;
            $target = $this->fixture(1, true, 'irt', $mode);
            [$settings, $users] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
            $this->assertSame([(int)$seconduser->id], $users);
            $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
            participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $data, $this->mapper($source, $target));
            $restored = $DB->get_records('mmogame_as_irt', ['mmogameid' => $target[0]->id], 'numgame ASC');
            $this->assertCount(2, $restored);
            foreach ($restored as $row) {
                $this->assertEqualsWithDelta(-$row->numgame / 10, (float)$row->difficulty, 0.000001);
            }
            $this->assertFalse($DB->is_transaction_started());
        }
    }

    /**
     * A current IRT duel cannot be detached with a single approval, even with valid calibration.
     */
    public function test_approved_current_irt_duel_requires_both_accounts(): void {
        global $DB;
        $source = $this->fixture(3, false, 'irt', 'aduel');
        [$first, $second, $seconduser] = $this->independent_pair_accounts($source);
        $context = module::instance($source[1]->id);
        $scope = ['mmogameid' => $source[0]->id];
        $items = $DB->get_records('mmogame_as_irt', $scope, 'id ASC');
        try {
            Privacy::delete_data_for_user(new approved_contextlist($source[2], 'mod_mmogame', [$context->id]));
            $this->fail('A current IRT duel was detached without both approvals');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $first]));
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $second]));
        Privacy::delete_data_for_users(new approved_userlist($context, 'mod_mmogame', [$source[2]->id, $seconduser->id]));
        $this->assertFalse($DB->record_exists('mmogame_am_aduel_pairs', $scope));
        $this->assertFalse($DB->record_exists('mmogame_aa_users', $scope));
        $this->assertEquals($items, $DB->get_records('mmogame_as_irt', $scope, 'id ASC'));
    }

    /**
     * A foreign attempt referring to a target pair must block deletion of the pair.
     */
    public function test_approved_paired_foreign_reference_blocked(): void {
        global $DB;
        $source = $this->fixture(3, false, 'heuristic', 'split');
        [$first] = $this->independent_pair_accounts($source);
        $other = $this->fixture();
        $foreign = $this->populate($other);
        $scope = ['mmogameid' => $source[0]->id];
        $pairs = $DB->get_records('mmogame_am_aduel_pairs', $scope + ['auserid1' => $first], 'id ASC');
        $pairid = (int)reset($pairs)->id;
        $DB->set_field('mmogame_quiz_attempts', 'numteam', $pairid, ['auserid' => $foreign]);
        $context = module::instance($source[1]->id);
        try {
            Privacy::delete_data_for_user(new approved_contextlist($source[2], 'mod_mmogame', [$context->id]));
            $this->fail('Foreign pair reference was ignored');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('mmogame_am_aduel_pairs', ['id' => $pairid]));
        $this->assertTrue($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $foreign, 'numteam' => $pairid]));
    }

    /**
     * Validate all approved contexts before deleting any pair or aggregate.
     */
    public function test_approved_paired_batch_rollback(): void {
        global $DB;
        $first = $this->fixture(3, false, 'heuristic', 'split');
        [$actor] = $this->independent_pair_accounts($first);
        $second = $this->fixture(3, false, 'heuristic', 'split');
        [$otheractor] = $this->independent_pair_accounts($second);
        $DB->set_field('mmogame_aa_users', 'instanceid', $first[2]->id, ['id' => $otheractor]);
        $scope = ['mmogameid' => $second[0]->id];
        $DB->set_field('mmogame_as_heuristic', 'countused', 99, $scope);
        $original = $DB->get_records('mmogame_am_aduel_pairs', ['mmogameid' => $first[0]->id], 'id ASC');
        $contexts = [module::instance($first[1]->id)->id, module::instance($second[1]->id)->id];
        try {
            Privacy::delete_data_for_user(new approved_contextlist($first[2], 'mod_mmogame', $contexts));
            $this->fail('A partial paired batch was accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertEquals($original, $DB->get_records('mmogame_am_aduel_pairs', ['mmogameid' => $first[0]->id], 'id ASC'));
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $actor]));
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $otheractor]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Verify fresh pair, slot and attempt references after direct or native restore.
     *
     * @param array $source Source fixture.
     * @param \stdClass $game Destination activity.
     * @param int $userid Mapped Moodle account.
     */
    private function assert_paired_restore(array $source, \stdClass $game, int $userid): void {
        global $DB;
        $scope = ['mmogameid' => $game->id];
        $actors = $DB->get_records('mmogame_aa_users', $scope, 'splitnum ASC');
        $this->assertCount(2, $actors);
        $this->assertSame([0, 1], array_map(static fn($row) => (int)$row->splitnum, array_values($actors)));
        foreach ($actors as $actor) {
            $this->assertEquals($userid, $actor->instanceid);
            $this->assertNotContains($actor->sessionkey, [
                self::fixture_key((int)$source[0]->id, 0),
                self::fixture_key((int)$source[0]->id, 1),
            ]);
            $this->assertEquals(0, $actor->sessionexpires);
        }
        $pairs = $DB->get_records('mmogame_am_aduel_pairs', $scope);
        $this->assertCount($game->mode === 'aduel' ? 2 : 4, $pairs);
        $oldpairs = $DB->get_records('mmogame_am_aduel_pairs', ['mmogameid' => $source[0]->id]);
        $attempts = $DB->get_records('mmogame_quiz_attempts', $scope);
        $this->assertCount(4, $attempts);
        foreach ($attempts as $attempt) {
            $this->assertArrayHasKey($attempt->numteam, $pairs);
            $this->assertArrayNotHasKey($attempt->numteam, $oldpairs);
            $pair = $pairs[$attempt->numteam];
            $this->assertEquals($attempt->numgame, $pair->numgame);
            $this->assertContains((int)$attempt->auserid, [(int)$pair->auserid1, (int)$pair->auserid2]);
            $this->assertArrayHasKey($attempt->auserid, $actors);
            $this->assertSame('Correct', $DB->get_field('question_answers', 'answer', ['id' => $attempt->useranswerid]));
            $this->assertNotContains($attempt->attemptkey, [
                self::fixture_key((int)$source[0]->id, 0, (int)$attempt->numgame),
                self::fixture_key((int)$source[0]->id, 1, (int)$attempt->numgame),
            ]);
            $this->assertNotEmpty($attempt->layout);
        }
        $this->assertCount(4, $DB->get_records('mmogame_aa_stats', $scope));
        $this->assertCount(4, $DB->get_records('mmogame_aa_grades', $scope));
        $this->assertCount($game->selection === 'irt' ? 2 : 0, $DB->get_records('mmogame_as_irt', $scope));
    }

    /**
     * Preserve Aduel pair membership and QuizSplit natural layouts across changed question IDs.
     */
    public function test_paired_participant_roundtrip(): void {
        global $DB;
        foreach ([['aduel', 'heuristic'], ['aduel', 'irt'], ['split', 'heuristic'], ['split', 'irt']] as [$mode, $selection]) {
            $source = $this->fixture(3, false, $selection, $mode);
            $target = $this->fixture(1, true, $selection, $mode);
            $this->populate_paired($source);
            [$settings, $users] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
            $this->assertSame([(int)$source[2]->id], $users);
            $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
            participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $data, $this->mapper($source, $target));
            $this->assert_paired_restore($source, $target[0], (int)$target[2]->id);
            $attempts = $DB->get_records('mmogame_quiz_attempts', ['mmogameid' => $target[0]->id]);
            foreach ($attempts as $attempt) {
                $this->assertSame($mode === 'split' ? '1,3,2' : '3,1,2', $attempt->layout);
            }
        }
    }

    /**
     * Refuse incomplete or unmatched groups rather than dropping their historical rows.
     */
    public function test_paired_unfinished_backup_rejected(): void {
        global $DB;
        foreach (['aduel', 'split'] as $mode) {
            $source = $this->fixture(3, false, 'heuristic', $mode);
            $this->populate_paired($source);
            $scope = ['mmogameid' => $source[0]->id, 'numgame' => 3];
            $DB->set_field('mmogame_am_aduel_pairs', 'isclosed1', 0, $scope);
            try {
                participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
                $this->fail('Unfinished pair accepted');
            } catch (\LogicException $e) {
                $this->assertSame('Unfinished participant pair', $e->getMessage());
            }
        }
    }

    /**
     * Reject inconsistent pair references and roll back all earlier records.
     */
    public function test_paired_restore_rollback(): void {
        global $DB;
        $source = $this->fixture(3, false, 'heuristic', 'aduel');
        $target = $this->fixture(1, true, 'heuristic', 'aduel');
        $this->populate_paired($source);
        [$settings] = participant_backup::backup((int)$source[0]->id, (int)$source[1]->id);
        $data = participant_backup::prepare_restore($settings, true, (int)$target[0]->course);
        $mutations = [
            static function (&$bad) {
                $bad['pairs'][1]['auserid2'] = $bad['pairs'][1]['auserid1'];
            },
            static function (&$bad) {
                $bad['typedata']['attempts'][0]['numteam'] = $bad['pairs'][1]['id'];
            },
            static function (&$bad) {
                array_pop($bad['typedata']['attempts']);
            },
            static function (&$bad) {
                $bad['typedata']['attempts'][3]['numqueryround'] = 99;
            },
        ];
        foreach ($mutations as $mutation) {
            $bad = $data;
            $mutation($bad);
            try {
                participant_backup::restore((int)$target[0]->id, (int)$target[1]->id, $bad, $this->mapper($source, $target));
                $this->fail('Invalid pair archive accepted');
            } catch (\LogicException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
            $scope = ['mmogameid' => $target[0]->id];
            foreach (['mmogame_aa_users', 'mmogame_am_aduel_pairs', 'mmogame_quiz_attempts', 'mmogame_aa_stats'] as $table) {
                $this->assertFalse($DB->record_exists($table, $scope));
            }
            $this->assertEquals(1, $DB->get_field('mmogame', 'numgame', ['id' => $target[0]->id]));
            $this->assertFalse($DB->is_transaction_started());
        }
    }

    /**
     * Exercise the real Moodle controllers for completed Aduel pairs.
     */
    public function test_native_aduel_backup_restore(): void {
        $this->native_roundtrip('heuristic', false, 'aduel');
    }

    /**
     * Exercise the real Moodle controllers for IRT QuizSplit groups.
     */
    public function test_native_split_backup_restore(): void {
        $this->native_roundtrip('irt', false, 'split');
    }

    /**
     * Exercise native Moodle backup and restore for fixed-station voting history.
     */
    public function test_native_voting_backup_restore(): void {
        $this->native_roundtrip('heuristic', false, 'majority');
    }

    /**
     * Native backup must annotate a report owner who has never played the game.
     */
    public function test_native_saved_irt_backup_restore(): void {
        $this->native_roundtrip('heuristic', true);
    }

    /**
     * Exercise the real Moodle backup/restore controller and question/user annotations.
     */
    public function test_native_participant_backup_restore(): void {
        $this->native_roundtrip('heuristic');
    }

    /**
     * Exercise the native Moodle controllers with online IRT estimates.
     */
    public function test_native_online_irt_backup_restore(): void {
        $this->native_roundtrip('irt');
    }

    /**
     * Run a native roundtrip for the selected algorithm.
     *
     * @param string $selection Question selection algorithm.
     * @param bool $saved Include a report owned by a separate teacher.
     * @param string $mode Game mode.
     */
    private function native_roundtrip(string $selection, bool $saved = false, string $mode = 'alone'): void {
        global $DB, $CFG, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $voting = in_array($mode, ['majority', 'unanimity'], true);
        $paired = in_array($mode, ['aduel', 'split'], true);
        if ($voting && (!defined('MMOGAME_COLLABORATION_DEV') || !MMOGAME_COLLABORATION_DEV)) {
            $this->markTestSkipped('Collaboration development flag required.');
        }
        $source = $this->fixture(3, false, $selection, $mode);
        if ($voting) {
            $this->populate_voting($source);
        } else if ($paired) {
            $this->populate_paired($source);
        } else if ($selection === 'irt') {
            $actor = $this->populate_online_irt($source);
        } else {
            $actor = $this->populate($source);
        }
        if ($saved) {
            [$operator] = $this->populate_saved_irt($source, $actor);
        }
        $target = $this->getDataGenerator()->create_course();
        $bc = $rc = $file = null;
        try {
            $bc = new \backup_controller(
                \backup::TYPE_1ACTIVITY,
                $source[1]->id,
                \backup::FORMAT_MOODLE,
                \backup::INTERACTIVE_YES,
                \backup::MODE_GENERAL,
                (int)$USER->id
            );
            $bc->get_plan()->get_setting('users')->set_value(true);
            $bc->get_plan()->get_setting('filename')->set_value('olg-participants-' . bin2hex(random_bytes(8)) . '.mbz');
            $bc->finish_ui();
            $bc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $bc->get_status());
            $file = $bc->get_results()['backup_destination'] ?? null;
            $this->assertInstanceOf(\stored_file::class, $file);
            $mbz = make_request_directory() . '/olg-participants.mbz';
            $this->assertTrue($file->copy_content_to($mbz));
            $bc->destroy();
            $bc = null;
            $backupdir = \restore_controller::get_tempdir_name(SITEID, (int)$USER->id);
            $path = make_backup_temp_directory($backupdir);
            $this->assertNotFalse(get_file_packer('application/vnd.moodle.backup')->extract_to_pathname($mbz, $path));
            $xmls = glob($path . '/activities/mmogame_*/mmogame.xml');
            $this->assertCount(1, $xmls);
            $xml = simplexml_load_file($xmls[0], 'SimpleXMLElement', LIBXML_NONET);
            $this->assertNotFalse($xml);
            $this->assertSame('3', (string)$xml->mmogame->backupformat);
            $this->assertSame((string)$source[2]->id, (string)$xml->mmogame->participantusers->participantuser->userid);
            $this->assertSame((string)$source[4], (string)$xml->mmogame->participantquestions->participantquestion->entryid);
            if ($saved) {
                $annotated = [];
                foreach ($xml->mmogame->participantusers->participantuser as $user) {
                    $annotated[] = (int)$user->userid;
                }
                $this->assertContains((int)$operator->id, $annotated);
            }
            $rc = new \restore_controller(
                $backupdir,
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
            $rc->destroy();
            $rc = null;
            $game = $DB->get_record('mmogame', ['course' => $target->id], '*', MUST_EXIST);
            $this->assertEquals(3, $game->numgame);
            $this->assertEquals(0, $game->enabled);
            $this->assertSame($selection, $game->selection);
            if ($voting) {
                $this->assert_voting_restore($source, $game, (int)$source[2]->id);
                return;
            }
            if ($paired) {
                $this->assert_paired_restore($source, $game, (int)$source[2]->id);
                return;
            }
            $estimates = $DB->get_records('mmogame_as_irt', ['mmogameid' => $game->id]);
            $this->assertCount($selection === 'irt' ? 2 : 0, $estimates);
            foreach ($estimates as $estimate) {
                $this->assertEqualsWithDelta(-$estimate->numgame / 10, (float)$estimate->difficulty, 0.000001);
                $this->assertTrue($DB->record_exists('question_bank_entries', ['id' => $estimate->queryid]));
            }
            $restored = $DB->get_record('mmogame_aa_users', ['mmogameid' => $game->id], '*', MUST_EXIST);
            $this->assertEquals($source[2]->id, $restored->instanceid);
            if ($saved) {
                $key = $DB->get_record('mmogame_as_irt_key', ['mmogameid' => $game->id], '*', MUST_EXIST);
                $this->assertEquals($operator->id, $key->userid);
                $this->assertSame('a.mmogameid = ' . $game->id . ' AND a.auserid IN (' . $restored->id . ')', $key->filter);
                $person = $DB->get_record('mmogame_as_irt_ausers', ['keyid' => $key->id], '*', MUST_EXIST);
                $this->assertEquals($restored->id, $person->auserid);
            }
            $attempts = $DB->get_records('mmogame_quiz_attempts', ['mmogameid' => $game->id]);
            $this->assertCount(2, $attempts);
            foreach ($attempts as $attempt) {
                $this->assertEquals($restored->id, $attempt->auserid);
                $this->assertTrue($DB->record_exists('question_bank_entries', ['id' => $attempt->queryid]));
                $this->assertSame('Correct', $DB->get_field('question_answers', 'answer', ['id' => $attempt->useranswerid]));
                $this->assertNotSame(self::fixture_key((int)$source[0]->id, 0, (int)$attempt->numgame), $attempt->attemptkey);
            }
        } finally {
            if ($rc !== null) {
                $rc->destroy();
            }
            if ($bc !== null) {
                $bc->destroy();
            }
            if ($file instanceof \stored_file) {
                $file->delete();
            }
        }
    }
}
