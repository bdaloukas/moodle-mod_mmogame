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
 * Real Moodle privacy metadata, account scoping and export projection tests.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame;

use core\context\module;
use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\metadata\types\plugintype_link;
use core_privacy\local\metadata\types\subsystem_link;
use core_privacy\local\request\userlist;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\writer;
use mod_mmogame\privacy\provider;
use mod_mmogame\privacy\account_export;
use mod_mmogame\privacy\account_erasure;
use mod_mmogame\privacy\erasure_preflight;
use mmogametype_quiz\privacy\provider as quiz_provider;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(provider::class)]
#[CoversClass(quiz_provider::class)]
#[CoversClass(account_export::class)]
#[CoversClass(account_erasure::class)]
#[CoversClass(\mod_mmogame\privacy\solo_derived_erasure::class)]
#[CoversClass(erasure_preflight::class)]
#[CoversClass(\mod_mmogame\privacy\shared_erasure_review::class)]
#[CoversClass(\mod_mmogame\local\lifecycle\activity_deletion::class)]
/**
 * Tests using isolated real Moodle records and native privacy APIs.
 *
 * @covers \mod_mmogame\privacy\provider
 * @covers \mmogametype_quiz\privacy\provider
 * @covers \mod_mmogame\privacy\account_export
 * @covers \mod_mmogame\privacy\account_erasure
 * @covers \mod_mmogame\privacy\solo_derived_erasure
 * @covers \mod_mmogame\privacy\erasure_preflight
 * @covers \mod_mmogame\privacy\shared_erasure_review
 * @covers \mod_mmogame\local\lifecycle\activity_deletion
 */
final class privacy_integration_test extends \advanced_testcase {
    /**
     * Verify the complete bilingual metadata inventory through the real Moodle API.
     */
    public function test_metadata(): void {
        global $CFG;
        $inventory = json_decode(
            file_get_contents($CFG->dirroot . '/mod/mmogame/docs/privacy_inventory_stage2g5d1.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        )['tables'];
        $all = [];
        $links = $filelinks = 0;
        foreach (['mod_mmogame' => provider::class, 'mmogametype_quiz' => quiz_provider::class] as $component => $class) {
            $catalog = static function (string $lang) use ($CFG, $component): array {
                $string = [];
                $path = $component === 'mod_mmogame' ? "lang/$lang/mmogame.php" : "type/quiz/lang/$lang/mmogametype_quiz.php";
                require($CFG->dirroot . '/mod/mmogame/' . $path);
                return $string;
            };
            $en = $catalog('en');
            $el = $catalog('el');
            $c = new collection($component);
            $this->assertSame($c, $class::get_metadata($c));
            foreach ($c->get_collection() as $item) {
                $name = $item->get_name();
                $summary = $item->get_summary();
                $this->assertNotEmpty($en[$summary]);
                $this->assertNotEmpty($el[$summary]);
                $this->assertNotSame('[[' . $summary . ']]', get_string($summary, $component));
                if ($item instanceof subsystem_link) {
                    $this->assertSame('core_files', $name);
                    $this->assertSame('mod_mmogame', $component);
                    $filelinks++;
                    continue;
                }
                if ($item instanceof plugintype_link) {
                    $this->assertSame('mmogametype', $name);
                    $this->assertSame('mod_mmogame', $component);
                    $links++;
                    continue;
                }
                $this->assertInstanceOf(database_table::class, $item);
                $this->assertArrayHasKey($name, $inventory);
                $this->assertArrayNotHasKey($name, $all);
                $fields = $item->get_privacy_fields();
                $this->assertSame($inventory[$name]['fields'], array_keys($fields), $name);
                $this->assertSame($name === 'mmogame_quiz_attempts', $component === 'mmogametype_quiz');
                foreach ($fields as $field => $key) {
                    $this->assertNotEmpty($en[$key], $field);
                    $this->assertNotEmpty($el[$key], $field);
                    $this->assertNotSame($en[$key], $el[$key], $field);
                    $this->assertNotSame('[[' . $key . ']]', get_string($key, $component));
                }
                $all[$name] = $fields;
            }
        }
        $this->assertCount(21, $all);
        $this->assertSame(218, count($all, COUNT_RECURSIVE) - count($all));
        $this->assertSame(1, $links);
        $this->assertSame(1, $filelinks);
    }

    /**
     * Create a fresh disabled game with an empty private question category.
     *
     * @param string $mode Game mode identifier.
     */
    private function game(string $mode = 'alone'): \stdClass {
        global $DB;
        $data = $this->getDataGenerator();
        $course = $data->create_course();
        $category = $data->get_plugin_generator('mod_mmogame')->create_bank_category((int)$course->id);
        $game = $data->create_module('mmogame', [
            'course' => $course->id, 'qbank' => 'moodlequestion', 'categoryid1' => $category->id,
            'pin' => 123456, 'numgame' => 3, 'type' => 'quiz', 'mode' => $mode,
            'typemode' => 'quiz-' . $mode, 'kinduser' => 'moodle', 'selection' => 'heuristic', 'enabled' => 0,
        ]);
        return $DB->get_record('mmogame', ['id' => $game->id], '*', MUST_EXIST);
    }

    /**
     * Seed typed synthetic identities, with an optional historical attempt.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $uid User or identity identifier.
     * @param string $kind Participant identity kind.
     * @param string $marker Synthetic marker for test records.
     * @param int $slot Player slot number.
     */
    private function actor(int $gameid, int $uid, string $kind, string $marker = '', int $slot = 0): int {
        global $DB;
        $id = (int)$DB->insert_record('mmogame_aa_users', (object)[
            'mmogameid' => $gameid, 'kind' => $kind, 'instanceid' => $uid, 'splitnum' => $slot,
            'lastlogin' => 0, 'lastip' => '', 'sessionkey' => bin2hex(random_bytes(32)), 'sessionexpires' => 0, 'hashcompute' => '',
        ]);
        if ($marker !== '') {
            $DB->insert_record('mmogame_quiz_attempts', (object)[
                'mmogameid' => $gameid, 'auserid' => $id, 'numgame' => 1, 'numteam' => 0, 'numattempt' => 1,
                'queryid' => 1, 'useranswer' => $marker, 'iscorrect' => 1, 'timeclose' => 0, 'timeanswer' => 1,
                'grade' => 1, 'attemptkey' => bin2hex(random_bytes(32)),
            ]);
        }
        return $id;
    }

    /**
     * Get the module context of a newly generated activity.
     *
     * @param \stdClass $game Activity record.
     */
    private function context(\stdClass $game): module {
        return module::instance(get_coursemodule_from_instance('mmogame', $game->id, $game->course, false, MUST_EXIST)->id);
    }

    /**
     * Normalize native privacy API identifier lists.
     *
     * @param array $ids Identifiers to process.
     */
    private function ids(array $ids): array {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        return $ids;
    }

    /**
     * A numeric collision with a GUID must not be interpreted as a Moodle user.
     */
    public function test_account_discovery(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $a = $this->getDataGenerator()->create_user();
        $b = $this->getDataGenerator()->create_user();
        $c = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $other = $this->game();
        $this->actor((int)$game->id, (int)$a->id, 'moodle', 'A');
        $this->actor((int)$game->id, (int)$b->id, 'moodle');
        $this->actor((int)$game->id, (int)$c->id, 'guid', 'GUID collision');
        $this->actor((int)$other->id, (int)$a->id, 'moodle', 'Other game');
        $ctx = $this->context($game);
        $otherctx = $this->context($other);
        $list = new userlist($ctx, 'mod_mmogame');
        provider::get_users_in_context($list);
        $this->assertSame($this->ids([$a->id, $b->id]), $this->ids($list->get_userids()));
        $list = new userlist($ctx, 'mmogametype_quiz');
        quiz_provider::get_users_in_context($list);
        $this->assertSame([], $list->get_userids());
        provider::discover_users($list, true);
        $this->assertSame([(int)$a->id], $this->ids($list->get_userids()));
        $this->assertSame(
            $this->ids([$ctx->id, $otherctx->id]),
            $this->ids(provider::get_contexts_for_userid((int)$a->id)->get_contextids())
        );
        $this->assertSame([(int)$ctx->id], $this->ids(provider::get_contexts_for_userid((int)$b->id)->get_contextids()));
        $this->assertSame([], provider::get_contexts_for_userid((int)$c->id)->get_contextids());
        $this->assertSame([], provider::get_contexts_for_userid(0)->get_contextids());
        $list = new userlist(\core\context\course::instance($game->course), 'mod_mmogame');
        provider::get_users_in_context($list);
        $this->assertSame([], $list->get_userids());
    }

    /**
     * An IRT operator can have personal data without a game actor; never expose other pupils' results.
     */
    public function test_irt_operator_privacy_scope(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $CFG->maintenance_enabled = 1;
        $operator = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $legacy = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $foreign = $this->game();
        $ctx = $this->context($game);
        $foreignctx = $this->context($foreign);
        $time = 1700000000;
        $key = $DB->insert_record('mmogame_as_irt_key', (object)[
            'mmogameid' => $game->id, 'numgame' => 3, 'userid' => $operator->id,
            'timecomputed' => $time, 'filter' => 'Private filter marker',
        ]);
        $DB->insert_record('mmogame_as_irt_key', (object)[
            'mmogameid' => $foreign->id, 'numgame' => 5, 'userid' => $operator->id,
            'timecomputed' => $time + 1, 'filter' => 'Foreign filter marker',
        ]);
        $DB->insert_record('mmogame_as_irt_key', (object)[
            'mmogameid' => $game->id, 'numgame' => 7, 'userid' => $legacy->id,
            'timecomputed' => 0, 'filter' => 'Invalidated legacy filter',
        ]);
        $this->actor((int)$game->id, (int)$other->id, 'moodle', 'Other pupil answer');
        $this->assertSame(
            $this->ids([$ctx->id, $foreignctx->id]),
            $this->ids(provider::get_contexts_for_userid((int)$operator->id)->get_contextids())
        );
        $this->assertSame([], provider::get_contexts_for_userid((int)$legacy->id)->get_contextids());
        $list = new userlist($ctx, 'mod_mmogame');
        provider::get_users_in_context($list);
        $this->assertSame($this->ids([$operator->id, $other->id]), $this->ids($list->get_userids()));
        $list = new userlist($ctx, 'mmogametype_quiz');
        quiz_provider::get_users_in_context($list);
        $this->assertSame([], $list->get_userids());
        provider::discover_users($list, true);
        $this->assertSame([(int)$other->id], $this->ids($list->get_userids()));
        $out = account_export::collect($ctx, (int)$operator->id);
        $this->assertSame([], $out['actors']);
        $this->assertSame([['numgame' => 3, 'timecomputed' => $time]], $out['irt_computations']);
        $this->assertNull(account_export::collect($ctx, (int)$legacy->id));
        $this->assertArrayNotHasKey('irt_computations', account_export::collect($ctx, (int)$other->id));
        provider::export_user_data(new approved_contextlist($operator, 'mod_mmogame', [$ctx->id]));
        $path = [get_string('privacy:export:title', 'mod_mmogame')];
        $export = writer::with_context($ctx)->get_data($path);
        $this->assertEquals((object)$out, $export);
        $this->assertFalse(writer::with_context($foreignctx)->has_any_data());
        $json = json_encode($export, JSON_THROW_ON_ERROR);
        foreach (['Private filter marker', 'Foreign filter marker', 'Other pupil answer', 'Invalidated legacy filter'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertSame([], account_erasure::eligibility($ctx, (int)$operator->id));
        $this->assertContains('irt_operator_erasure_requires_review', account_erasure::eligibility($ctx, (int)$legacy->id));
        $DB->set_field('mmogame', 'enabled', 1, ['id' => $game->id]);
        try {
            provider::delete_data_for_user(new approved_contextlist($operator, 'mod_mmogame', [$ctx->id]));
            $this->fail('Enabled IRT activity must not be erased offline');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('mmogame_as_irt_key', ['id' => $key]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Approved operator-only erasure removes derived report snapshots, not learner attempts or other reports.
     * A legacy key or a cross-activity child must block the whole batch before deletion.
     */
    public function test_offline_irt_operator_erasure(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $CFG->maintenance_enabled = 1;
        $operator = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $pupil = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $foreign = $this->game();
        $ctx = $this->context($game);
        $foreignctx = $this->context($foreign);
        $actor = $this->actor((int)$game->id, (int)$pupil->id, 'moodle', 'Keep original answer');
        $foreignactor = $this->actor((int)$foreign->id, (int)$pupil->id, 'moodle', 'Keep foreign answer');
        $keydata = ['mmogameid' => $game->id, 'numgame' => 3, 'userid' => $operator->id,
            'timecomputed' => 1700000000, 'filter' => 'Private filter'];
        $key = $DB->insert_record('mmogame_as_irt_key', (object)$keydata);
        $otherkey = $DB->insert_record('mmogame_as_irt_key', (object)array_replace($keydata, ['userid' => $other->id]));
        $legacy = $DB->insert_record('mmogame_as_irt_key', (object)array_replace($keydata, [
            'mmogameid' => $foreign->id, 'timecomputed' => 0,
        ]));
        $foreignkey = $DB->insert_record('mmogame_as_irt_key', (object)array_replace($keydata, [
            'mmogameid' => $foreign->id, 'numgame' => 4,
        ]));
        $query = ['position' => 1, 'queryid' => 1, 'corrects' => 1, 'wrongs' => 0, 'nulls' => 0];
        $person = ['position' => 1, 'mmogameid' => $game->id, 'numgame' => 3, 'auserid' => $actor,
            'corrects' => 1, 'wrongs' => 0, 'nulls' => 0, 'queries' => 1];
        foreach ([$key, $otherkey] as $reportid) {
            $DB->insert_record('mmogame_as_irt_queries', (object)($query + ['keyid' => $reportid]));
            $DB->insert_record('mmogame_as_irt_ausers', (object)($person + ['keyid' => $reportid]));
        }
        $attempts = $DB->get_records('mmogame_quiz_attempts', [], 'id ASC');
        $approved = new approved_contextlist($operator, 'mod_mmogame', [$ctx->id, $foreignctx->id]);
        try {
            provider::delete_data_for_user($approved);
            $this->fail('Invalidated foreign report must block the approved batch');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('mmogame_as_irt_key', ['id' => $key]));
        $this->assertTrue($DB->record_exists('mmogame_as_irt_ausers', ['keyid' => $key]));
        $this->assertTrue($DB->record_exists('mmogame_as_irt_key', ['id' => $legacy]));
        $bad = $DB->insert_record('mmogame_as_irt_ausers', (object)array_replace($person, [
            'keyid' => $key, 'position' => 2, 'mmogameid' => $foreign->id, 'auserid' => $foreignactor,
        ]));
        $this->assertContains('cross_activity_or_orphan_reference', account_erasure::eligibility($ctx, (int)$operator->id));
        $list = new approved_userlist($ctx, 'mod_mmogame', [$operator->id]);
        try {
            provider::delete_data_for_users($list);
            $this->fail('Cross-activity report reference must block erasure');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('mmogame_as_irt_key', ['id' => $key]));
        $this->assertTrue($DB->record_exists('mmogame_as_irt_ausers', ['id' => $bad]));
        $DB->delete_records('mmogame_as_irt_ausers', ['id' => $bad]);
        provider::delete_data_for_users($list);
        provider::delete_data_for_user(new approved_contextlist($operator, 'mod_mmogame', [$ctx->id]));
        $this->assertFalse($DB->record_exists('mmogame_as_irt_key', ['id' => $key]));
        foreach (['mmogame_as_irt_queries', 'mmogame_as_irt_ausers'] as $table) {
            $this->assertFalse($DB->record_exists($table, ['keyid' => $key]));
            $this->assertTrue($DB->record_exists($table, ['keyid' => $otherkey]));
        }
        $this->assertTrue($DB->record_exists('mmogame_as_irt_key', ['id' => $otherkey]));
        $this->assertTrue($DB->record_exists('mmogame_as_irt_key', ['id' => $legacy]));
        foreach ([$actor, $foreignactor] as $id) {
            $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $id]));
            $this->assertTrue($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $id]));
        }
        $this->assertTrue($DB->record_exists('mmogame_as_irt_key', ['id' => $foreignkey]));
        $this->assertEquals($attempts, $DB->get_records('mmogame_quiz_attempts', [], 'id ASC'));
        $this->assertSame([(int)$foreignctx->id], $this->ids(
            provider::get_contexts_for_userid((int)$operator->id)->get_contextids()
        ));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Export only the approved account's records; hide learner content for shared screens.
     */
    public function test_account_export_projection(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $a = $this->getDataGenerator()->create_user();
        $b = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $other = $this->game();
        $shared = $this->game('split');
        $this->actor((int)$game->id, (int)$a->id, 'moodle', 'Own answer');
        $this->actor((int)$game->id, (int)$b->id, 'moodle', 'Partner answer');
        $this->actor((int)$other->id, (int)$a->id, 'moodle', 'Foreign answer');
        $this->actor((int)$shared->id, (int)$a->id, 'moodle', 'Shared answer', 0);
        $this->actor((int)$shared->id, (int)$a->id, 'moodle', 'Second slot', 1);
        $ctx = $this->context($game);
        $out = account_export::collect($ctx, (int)$a->id);
        $this->assertNotNull($out);
        $this->assertCount(1, $out['actors']);
        $actor = $out['actors'][0];
        $this->assertSame('account_linked_individual', $actor['attribution']);
        $this->assertCount(1, $actor['quiz_attempts']);
        $this->assertSame('Own answer', $actor['quiz_attempts'][0]['useranswer']);
        $json = json_encode($out, JSON_THROW_ON_ERROR);
        $secrets = ['Partner answer', 'Foreign answer', 'sessionkey', 'attemptkey'];
        foreach ([$game, $other, $shared] as $fixture) {
            $secrets = array_merge($secrets, array_values($DB->get_fieldset_select(
                'mmogame_aa_users',
                'sessionkey',
                'mmogameid = ?',
                [$fixture->id]
            )));
            $secrets = array_merge($secrets, array_values($DB->get_fieldset_select(
                'mmogame_quiz_attempts',
                'attemptkey',
                'mmogameid = ?',
                [$fixture->id]
            )));
        }
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $out = account_export::collect($this->context($shared), (int)$a->id);
        $this->assertCount(2, $out['actors']);
        $sharedjson = json_encode($out, JSON_THROW_ON_ERROR);
        foreach (array_merge($secrets, ['Shared answer', 'Second slot']) as $secret) {
            $this->assertStringNotContainsString($secret, $sharedjson);
        }
        foreach ($out['actors'] as $actor) {
            $this->assertSame('shared_or_ambiguous', $actor['attribution']);
            $this->assertSame(1, $actor['record_counts']['quiz_attempts']);
            $this->assertArrayNotHasKey('quiz_attempts', $actor);
            $this->assertArrayNotHasKey('grades', $actor);
        }
        $this->assertNull(account_export::collect($this->context($other), (int)$b->id));
        $this->assertNull(account_export::collect(\core\context\course::instance($game->course), (int)$a->id));
    }

    /**
     * Active whole-context erasure remains blocked without any partial deletion.
     */
    public function test_unsupported_context_erasure_is_blocked(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $CFG->maintenance_enabled = 0;
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $actor = $this->actor((int)$game->id, (int)$user->id, 'moodle', 'Retained answer');
        $DB->set_field('mmogame', 'enabled', 1, ['id' => $game->id]);
        $before = $DB->get_records('mmogame_quiz_attempts', ['mmogameid' => $game->id], 'id ASC');
        try {
            provider::delete_data_for_all_users_in_context($this->context($game));
            $this->fail('Whole-context erasure unexpectedly succeeded');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertEquals($before, $DB->get_records('mmogame_quiz_attempts', ['mmogameid' => $game->id], 'id ASC'));
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $actor]));
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $game->id]);
        $DB->set_field('mmogame', 'mode', 'arguegraph', ['id' => $game->id]);
        try {
            provider::delete_data_for_all_users_in_context($this->context($game));
            $this->fail('Collaborative context erasure unexpectedly succeeded');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $actor]));
        $DB->set_field('mmogame', 'mode', 'alone', ['id' => $game->id]);
        $this->assertContains('no_scoped_account_actor', account_erasure::eligibility($this->context($game), 0));
    }

    /**
     * Approved whole-context erasure retains settings and other activities without development flags.
     */
    public function test_approved_context_erasure_without_maintenance(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $CFG->maintenance_enabled = 0;
        $a = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $other = $this->game();
        $gid = (int)$game->id;
        $otherid = (int)$other->id;
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $gid]);
        $DB->set_field('mmogame', 'numgame', 3, ['id' => $gid]);
        $own = $this->actor($gid, (int)$a->id, 'moodle', 'Erase answer');
        $survivor = $this->actor($otherid, (int)$a->id, 'moodle', 'Retain answer');
        $context = $this->context($game);
        $othercontext = $this->context($other);
        $fs = get_file_storage();
        $record = ['contextid' => $context->id, 'component' => 'mod_mmogame', 'itemid' => 0,
            'filepath' => '/', 'filename' => 'history.json', 'filearea' => 'restoredhistory'];
        $fs->create_file_from_string($record, 'Synthetic archive');
        $fs->create_file_from_string(array_replace($record, ['contextid' => $othercontext->id]), 'Other archive');
        $fs->create_file_from_string(array_replace($record, ['filearea' => 'intro']), 'Intro content');
        $this->assertContains('portable_history_requires_review', account_erasure::eligibility($context, (int)$a->id));
        $before = $DB->get_record('mmogame', ['id' => $gid], '*', MUST_EXIST);
        $otherbefore = $DB->get_records('mmogame_quiz_attempts', ['mmogameid' => $otherid], 'id ASC');
        $shared = [];
        foreach (\mod_mmogame\local\lifecycle\activity_deletion::SHARED as $table) {
            $shared[$table] = $DB->get_records($table, null, 'id ASC');
        }
        // A foreign reference must prevent erasure rather than damage the surviving activity.
        $foreign = $DB->get_record('mmogame_quiz_attempts', ['mmogameid' => $otherid], '*', MUST_EXIST);
        unset($foreign->id);
        $foreign->auserid = $own;
        $foreign->attemptkey = bin2hex(random_bytes(32));
        $foreignid = $DB->insert_record('mmogame_quiz_attempts', $foreign);
        try {
            provider::delete_data_for_all_users_in_context($context);
            $this->fail('Cross-activity reference was not rejected');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $own]));
        $this->assertTrue($fs->file_exists($context->id, 'mod_mmogame', 'restoredhistory', 0, '/', 'history.json'));
        $this->assertFalse($DB->is_transaction_started());
        $DB->delete_records('mmogame_quiz_attempts', ['id' => $foreignid]);
        provider::delete_data_for_all_users_in_context($context);
        $this->assertFalse($DB->record_exists('mmogame_aa_users', ['id' => $own]));
        $this->assertFalse($DB->record_exists('mmogame_quiz_attempts', ['mmogameid' => $gid]));
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $survivor]));
        $this->assertEquals($before, $DB->get_record('mmogame', ['id' => $gid], '*', MUST_EXIST));
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $context->instanceid]));
        $this->assertEquals($otherbefore, $DB->get_records('mmogame_quiz_attempts', ['mmogameid' => $otherid], 'id ASC'));
        $this->assertFalse($fs->file_exists($context->id, 'mod_mmogame', 'restoredhistory', 0, '/', 'history.json'));
        $this->assertTrue($fs->file_exists($othercontext->id, 'mod_mmogame', 'restoredhistory', 0, '/', 'history.json'));
        $this->assertTrue($fs->file_exists($context->id, 'mod_mmogame', 'intro', 0, '/', 'history.json'));
        foreach ($shared as $table => $records) {
            $this->assertEquals($records, $DB->get_records($table, null, 'id ASC'));
        }
        provider::delete_data_for_all_users_in_context($context);
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Exercise the native PHPUnit privacy writer with an explicitly approved scope.
     */
    public function test_approved_export_writer(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $a = $this->getDataGenerator()->create_user();
        $b = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $other = $this->game();
        $own = $this->actor((int)$game->id, (int)$a->id, 'moodle', 'Approved answer');
        $this->actor((int)$game->id, (int)$b->id, 'moodle', 'Other account answer');
        $this->actor((int)$other->id, (int)$a->id, 'moodle', 'Unapproved context answer');
        $ctx = $this->context($game);
        $otherctx = $this->context($other);
        $path = [get_string('privacy:export:title', 'mod_mmogame')];
        $this->assertFalse(writer::with_context($ctx)->has_any_data());
        provider::export_user_data(new approved_contextlist($a, 'mod_mmogame', [$ctx->id]));
        $this->assertTrue(writer::with_context($ctx)->has_any_data());
        $data = writer::with_context($ctx)->get_data($path);
        $this->assertEquals((object)account_export::collect($ctx, (int)$a->id), $data);
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Approved answer', $json);
        foreach (
            ['Other account answer', 'Unapproved context answer', 'sessionkey', 'attemptkey',
                $DB->get_field('mmogame_aa_users', 'sessionkey', ['id' => $own], MUST_EXIST),
                $DB->get_field('mmogame_quiz_attempts', 'attemptkey', ['auserid' => $own], MUST_EXIST)] as $secret
        ) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertFalse(writer::with_context($otherctx)->has_any_data());
    }

    /**
     * Missing approved contexts must block export before the writer receives any data.
     */
    public function test_missing_approved_context_blocks_export(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $this->actor((int)$game->id, (int)$user->id, 'moodle', 'Approved answer');
        $ctx = $this->context($game);
        $missing = (int)$DB->get_field_sql('SELECT MAX(id) FROM {context}') + 100000;
        foreach ([[$ctx->id, $missing], [$missing, $ctx->id]] as $ids) {
            try {
                provider::export_user_data(new approved_contextlist($user, 'mod_mmogame', $ids));
                $this->fail('Missing approved context was silently ignored');
            } catch (\moodle_exception $e) {
                $this->assertSame('privacy:operationpending', $e->errorcode);
            }
            $this->assertFalse(writer::with_context($ctx)->has_any_data());
        }
    }

    /**
     * Export reuses the shared lock for its own activity, but never changes scope under a held lock.
     */
    public function test_export_activity_lock_scope(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $other = $this->game();
        $this->actor((int)$game->id, (int)$user->id, 'moodle', 'Own answer');
        $this->actor((int)$other->id, (int)$user->id, 'moodle', 'Other answer');
        $ctx = $this->context($game);
        $otherctx = $this->context($other);
        $access = \mod_mmogame\local\legacy_access::class;
        $access::with_game_lock((int)$game->id, function () use ($ctx, $otherctx, $user): void {
            $out = account_export::collect($ctx, (int)$user->id);
            $this->assertSame('Own answer', $out['actors'][0]['quiz_attempts'][0]['useranswer']);
            try {
                account_export::collect($otherctx, (int)$user->id);
                $this->fail('Export acquired a foreign nested activity lock');
            } catch (\LogicException $e) {
                $this->assertSame('Nested legacy operation changed activity', $e->getMessage());
            }
        });
        $out = account_export::collect($otherctx, (int)$user->id);
        $this->assertSame('Other answer', $out['actors'][0]['quiz_attempts'][0]['useranswer']);
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * The read-only plan counts current and foreign references without authorizing deletion.
     */
    public function test_erasure_preflight_account_scope(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $a = $this->getDataGenerator()->create_user();
        $b = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $other = $this->game();
        $own = $this->actor((int)$game->id, (int)$a->id, 'moodle', 'Private answer');
        $foreign = $this->actor((int)$other->id, (int)$a->id, 'moodle', 'Foreign answer');
        $DB->set_field('mmogame_quiz_attempts', 'auserid', $own, ['auserid' => $foreign]);
        $DB->set_field('mmogame', 'numgame', 1, ['id' => $game->id]);
        $DB->set_field('mmogame', 'enabled', 1, ['id' => $game->id]);
        $before = $DB->get_records('mmogame_quiz_attempts', [], 'id ASC');
        $ctx = $this->context($game);
        $p = erasure_preflight::inspect($ctx, 'account', (int)$a->id);
        $this->assertNotNull($p);
        $this->assertSame(1, $p['actor_count']);
        $this->assertSame(1, $p['outside_activity_actor_count']);
        $this->assertSame(1, $p['direct_counts']['mmogame_quiz_attempts']);
        $this->assertSame(1, $p['current_epoch_reference_count']);
        $this->assertSame(1, $p['foreign_or_orphan_reference_count']);
        $this->assertFalse($p['deletion_permitted']);
        foreach (
            ['deletion_not_authorized_by_preflight', 'current_epoch_references', 'activity_enabled',
                'cross_activity_or_orphan_reference'] as $blocker
        ) {
            $this->assertContains($blocker, $p['blockers']);
        }
        $this->assertNull(erasure_preflight::inspect($ctx, 'account', (int)$b->id));
        $this->assertNull(erasure_preflight::inspect($ctx, 'usercode', (int)$a->id));
        $this->assertNull(erasure_preflight::inspect($ctx, 'account', 0));
        $this->assertNull(erasure_preflight::inspect(\core\context\course::instance($game->course), 'account', (int)$a->id));
        $this->assertStringNotContainsString('Private answer', json_encode($p, JSON_THROW_ON_ERROR));
        $this->assertEquals($before, $DB->get_records('mmogame_quiz_attempts', [], 'id ASC'));
    }

    /**
     * GUID references remain distinct and cross-activity reuse blocks erasure.
     */
    public function test_erasure_preflight_guid_scope(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $guid = bin2hex(random_bytes(16));
        $uid = (int)$DB->insert_record('mmogame_aa_users_guid', ['guid' => $guid, 'lastlogin' => 0]);
        $game = $this->game();
        $other = $this->game();
        $this->actor((int)$game->id, $uid, 'guid', 'GUID answer');
        $this->actor((int)$other->id, $uid, 'guid', 'Other GUID answer');
        $ctx = $this->context($game);
        $p = erasure_preflight::inspect($ctx, 'guid', $uid);
        $this->assertNotNull($p);
        $this->assertSame(1, $p['actor_count']);
        $this->assertSame(1, $p['outside_activity_actor_count']);
        $this->assertFalse($p['deletion_permitted']);
        $this->assertContains('guid_referenced_outside_activity', $p['blockers']);
        $this->assertContains('verified_guid_request_and_revocation_policy_required', $p['blockers']);
        $this->assertContains('shared_or_unverified_attribution', $p['blockers']);
        $this->assertNotContains('missing_identity_row', $p['blockers']);
        $this->assertNull(erasure_preflight::inspect($ctx, 'account', $uid));
        $this->assertStringNotContainsString($guid, json_encode($p, JSON_THROW_ON_ERROR));
        $this->assertTrue($DB->record_exists('mmogame_aa_users_guid', ['id' => $uid]));
    }

    /**
     * Historical account eligibility does not carry over to active or shared records.
     */
    public function test_account_erasure_eligibility(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $a = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $own = $this->actor((int)$game->id, (int)$a->id, 'moodle', 'Historical answer');
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $game->id]);
        $DB->set_field('mmogame', 'numgame', 3, ['id' => $game->id]);
        $ctx = $this->context($game);
        $this->assertSame([], account_erasure::eligibility($ctx, (int)$a->id));
        $DB->set_field('mmogame_quiz_attempts', 'numgame', 3, ['auserid' => $own]);
        $this->assertContains('not_strictly_historical', account_erasure::eligibility($ctx, (int)$a->id));
        $DB->set_field('mmogame_quiz_attempts', 'numgame', 1, ['auserid' => $own]);
        $DB->set_field('mmogame', 'mode', 'split', ['id' => $game->id]);
        $this->assertContains('shared_or_unverified_attribution', account_erasure::eligibility($ctx, (int)$a->id));
        $this->assertTrue($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $own]));
    }

    /**
     * Approved lists must fail closed for an enabled activity, without deleting any data.
     */
    public function test_approved_erasure_disabled(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $CFG->maintenance_enabled = 0;
        $a = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $own = $this->actor((int)$game->id, (int)$a->id, 'moodle', 'Keep answer');
        $DB->set_field('mmogame', 'enabled', 1, ['id' => $game->id]);
        $ctx = $this->context($game);
        $before = $DB->get_records('mmogame_quiz_attempts', ['mmogameid' => $game->id], 'id ASC');
        $operations = [
            static fn() => provider::delete_data_for_user(new approved_contextlist($a, 'mod_mmogame', [$ctx->id])),
            static fn() => provider::delete_data_for_users(new approved_userlist($ctx, 'mod_mmogame', [$a->id])),
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('Approved erasure unexpectedly succeeded');
            } catch (\moodle_exception $e) {
                $this->assertSame('privacy:operationpending', $e->errorcode);
            }
            $this->assertEquals($before, $DB->get_records('mmogame_quiz_attempts', ['mmogameid' => $game->id], 'id ASC'));
            $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $own]));
        }
    }

    /**
     * Approved account erasure must preflight the whole batch and be safe to repeat offline.
     */
    public function test_offline_approved_batch_erasure(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $CFG->maintenance_enabled = 1;
        $a = $this->getDataGenerator()->create_user();
        $b = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $other = $this->game();
        $gid = (int)$game->id;
        $otherid = (int)$other->id;
        $own = $this->actor($gid, (int)$a->id, 'moodle', 'Approved A');
        $second = $this->actor($otherid, (int)$a->id, 'moodle', 'Approved B');
        $survivor = $this->actor($gid, (int)$b->id, 'moodle', 'Not approved');
        $ctx = $this->context($game);
        $otherctx = $this->context($other);
        $approved = new approved_contextlist($a, 'mod_mmogame', [$ctx->id, $otherctx->id]);
        $DB->set_field('mmogame', 'enabled', 1, ['id' => $otherid]);
        try {
            provider::delete_data_for_user($approved);
            $this->fail('A blocked scope must prevent the whole batch');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        foreach ([$own, $second, $survivor] as $actorid) {
            $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $actorid]));
            $this->assertTrue($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $actorid]));
        }
        $this->assertFalse($DB->is_transaction_started());
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $otherid]);
        provider::delete_data_for_user($approved);
        foreach ([$own, $second] as $actorid) {
            $this->assertFalse($DB->record_exists('mmogame_aa_users', ['id' => $actorid]));
            $this->assertFalse($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $actorid]));
        }
        provider::delete_data_for_user($approved);
        provider::delete_data_for_users(new approved_userlist($ctx, 'mod_mmogame', [$a->id]));
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $survivor]));
        $this->assertTrue($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $survivor]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Shared data review must not treat a partner's records as individually erasable.
     */
    public function test_shared_erasure_review(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $a = $this->getDataGenerator()->create_user();
        $b = $this->getDataGenerator()->create_user();
        $game = $this->game('aduel');
        $gid = (int)$game->id;
        $first = $this->actor($gid, (int)$a->id, 'moodle', 'Private first answer');
        $second = $this->actor($gid, (int)$b->id, 'moodle', 'Private partner answer');
        $DB->insert_record('mmogame_am_aduel_pairs', [
            'mmogameid' => $gid, 'numgame' => 1, 'auserid1' => $first, 'auserid2' => $second,
            'isclosed1' => 1, 'isclosed2' => 1,
        ]);
        $ctx = $this->context($game);
        $review = \mod_mmogame\privacy\shared_erasure_review::class;
        $before = $DB->get_records('mmogame_am_aduel_pairs', ['mmogameid' => $gid]);
        $out = $review::inspect($ctx, 'account', (int)$a->id);
        $this->assertNotNull($out);
        $this->assertFalse($out['deletion_permitted']);
        $this->assertSame('retain_pending_controller_review', $out['disposition']);
        $this->assertSame(1, $out['containers']['duel']['subject_linked']);
        $this->assertSame(1, $out['containers']['duel']['historical_terminal_label']);
        $this->assertContains('joint_records_require_review', $out['preflight_blockers']);
        $this->assertStringNotContainsString('Private partner answer', json_encode($out, JSON_THROW_ON_ERROR));
        $this->assertNull($review::inspect($ctx, 'invalid', (int)$a->id));
        $this->assertEquals($before, $DB->get_records('mmogame_am_aduel_pairs', ['mmogameid' => $gid]));
    }

    /**
     * Add an individual heuristic statistic with explicit ownership and counts.
     *
     * @param int $gameid Activity ID.
     * @param int $actorid Actor ID.
     * @param int $used Number of recorded responses.
     * @param int $correct Number of correct responses.
     * @return int Statistic ID.
     */
    private function heuristic_stat(int $gameid, int $actorid, int $used, int $correct): int {
        global $DB;
        return (int)$DB->insert_record('mmogame_aa_stats', (object)[
            'mmogameid' => $gameid, 'auserid' => $actorid, 'numgame' => 3, 'queryid' => 1,
            'numteam' => null, 'countused' => $used, 'countcorrect' => $correct,
            'nextattempt' => 0, 'randkey' => 1,
        ]);
    }

    /**
     * Two approved participants can share an aggregate; preserve the remaining participant and credentials of other games.
     */
    public function test_approved_current_solo_heuristic_erasure(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $CFG->maintenance_enabled = 0;
        $a = $this->getDataGenerator()->create_user();
        $b = $this->getDataGenerator()->create_user();
        $c = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $other = $this->game();
        $gid = (int)$game->id;
        $ctx = $this->context($game);
        $DB->set_field('mmogame', 'numgame', 3, ['id' => $gid]);
        $aa = $this->actor($gid, (int)$a->id, 'moodle', 'Erase A');
        $bb = $this->actor($gid, (int)$b->id, 'moodle', 'Erase B');
        $cc = $this->actor($gid, (int)$c->id, 'moodle', 'Keep C');
        $foreign = $this->actor((int)$other->id, (int)$a->id, 'moodle', 'Keep other game');
        $DB->set_field('mmogame_quiz_attempts', 'numgame', 3, ['mmogameid' => $gid]);
        $this->heuristic_stat($gid, $aa, 3, 2);
        $this->heuristic_stat($gid, $bb, 2, 1);
        $survivingstat = $this->heuristic_stat($gid, $cc, 4, 3);
        $aggregate = (int)$DB->insert_record('mmogame_as_heuristic', (object)[
            'mmogameid' => $gid, 'numgame' => 3, 'queryid' => 1,
            'countused' => 9, 'countcorrect' => 6, 'percent' => 1 / 3,
        ]);
        $state = ['mmogameid' => $gid, 'numgame' => 3];
        if (!$DB->record_exists('mmogame_aa_states', $state)) {
            $DB->insert_record('mmogame_aa_states', (object)($state + ['state' => 0, 'hashcompute' => '']));
        }
        $beforestate = $DB->get_record('mmogame_aa_states', $state, '*', MUST_EXIST);
        $beforestat = $DB->get_record('mmogame_aa_stats', ['id' => $survivingstat], '*', MUST_EXIST);
        $approved = new approved_userlist($ctx, 'mod_mmogame', [$a->id, $b->id]);
        $collection = new \core_privacy\local\request\userlist_collection($ctx);
        $collection->add_userlist($approved);
        $manager = new \core_privacy\manager();
        $manager->delete_data_for_users_in_context($collection);
        provider::delete_data_for_users($approved);
        foreach ([$aa, $bb] as $actorid) {
            foreach (['mmogame_quiz_attempts', 'mmogame_aa_stats', 'mmogame_aa_grades'] as $table) {
                $this->assertFalse($DB->record_exists($table, ['mmogameid' => $gid, 'auserid' => $actorid]));
            }
            $this->assertFalse($DB->record_exists('mmogame_aa_users', ['id' => $actorid]));
        }
        foreach ([$cc, $foreign] as $actorid) {
            $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $actorid]));
            $this->assertTrue($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $actorid]));
        }
        $after = $DB->get_record('mmogame_as_heuristic', ['id' => $aggregate], '*', MUST_EXIST);
        $this->assertSame(4, (int)$after->countused);
        $this->assertSame(3, (int)$after->countcorrect);
        $this->assertEqualsWithDelta(0.25, (float)$after->percent, 0.00001);
        $this->assertEquals($beforestate, $DB->get_record('mmogame_aa_states', $state, '*', MUST_EXIST));
        $this->assertEquals($beforestat, $DB->get_record('mmogame_aa_stats', ['id' => $survivingstat], '*', MUST_EXIST));
        $this->assertFalse($DB->is_transaction_started());
        // Independent legacy quiz approvals cannot delete the survivor's data.
        try {
            quiz_provider::delete_data_for_users(new approved_userlist($ctx, 'mmogametype_quiz', [$c->id]));
            $this->fail('Quiz-only approval must not erase the parent scope');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        quiz_provider::delete_data_for_users(new approved_userlist($ctx, 'mmogametype_quiz', [$a->id]));
        $this->assertTrue($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $cc]));
    }

    /**
     * Inconsistent derived counts or opaque state prevent every write in a multi-context approval.
     */
    public function test_approved_derived_mismatch_blocks_batch(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $CFG->maintenance_enabled = 0;
        $a = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $other = $this->game();
        $gid = (int)$game->id;
        $aa = $this->actor($gid, (int)$a->id, 'moodle', 'Keep until approved');
        $bb = $this->actor((int)$other->id, (int)$a->id, 'moodle', 'Keep until approved elsewhere');
        $this->heuristic_stat($gid, $aa, 2, 1);
        $aggregate = (int)$DB->insert_record('mmogame_as_heuristic', (object)[
            'mmogameid' => $gid, 'numgame' => 3, 'queryid' => 1,
            'countused' => 3, 'countcorrect' => 1, 'percent' => 2 / 3,
        ]);
        $approved = new approved_contextlist($a, 'mod_mmogame', [$this->context($game)->id, $this->context($other)->id]);
        $state = ['mmogameid' => $gid, 'numgame' => 3];
        if (!$DB->record_exists('mmogame_aa_states', $state)) {
            $DB->insert_record('mmogame_aa_states', (object)($state + ['state' => 0, 'hashcompute' => '']));
        }
        foreach (['counts', 'state'] as $case) {
            if ($case === 'state') {
                $DB->set_field('mmogame_as_heuristic', 'countused', 2, ['id' => $aggregate]);
                $DB->set_field('mmogame_aa_states', 'info', 'Opaque shared state', $state);
            }
            $before = $DB->get_record('mmogame_as_heuristic', ['id' => $aggregate], '*', MUST_EXIST);
            try {
                provider::delete_data_for_user($approved);
                $this->fail('Unverified derived data must block the full batch');
            } catch (\moodle_exception $e) {
                $this->assertSame('privacy:operationpending', $e->errorcode);
            }
            foreach ([$aa, $bb] as $actorid) {
                $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $actorid]));
                $this->assertTrue($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $actorid]));
            }
            $this->assertEquals($before, $DB->get_record('mmogame_as_heuristic', ['id' => $aggregate], '*', MUST_EXIST));
            $this->assertFalse($DB->is_transaction_started());
        }
        $DB->set_field('mmogame_aa_states', 'info', null, $state);
        provider::delete_data_for_user($approved);
        $after = $DB->get_record('mmogame_as_heuristic', ['id' => $aggregate], '*', MUST_EXIST);
        $this->assertSame(0, (int)$after->countused);
        $this->assertSame(0, (int)$after->countcorrect);
        $this->assertEquals(0, (float)$after->percent);
        $this->assertFalse($DB->record_exists('mmogame_aa_users', ['id' => $aa]));
        $this->assertFalse($DB->record_exists('mmogame_aa_users', ['id' => $bb]));
    }

    /**
     * Approved solo IRT erasure preserves calibration and all other participants' stored estimates.
     */
    public function test_approved_solo_irt_preserves_calibration(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $a = $this->getDataGenerator()->create_user();
        $b = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $gid = (int)$game->id;
        $scope = ['mmogameid' => $gid];
        $DB->set_field('mmogame', 'selection', 'irt', ['id' => $gid]);
        $aa = $this->actor($gid, (int)$a->id, 'moodle', 'Erase A');
        $bb = $this->actor($gid, (int)$b->id, 'moodle', 'Keep B');
        foreach ([$aa => 0.7, $bb => -0.2] as $actor => $theta) {
            $this->heuristic_stat($gid, $actor, 2, 1);
            $DB->insert_record('mmogame_aa_grades', (object)($scope + [
                'numgame' => 3, 'auserid' => $actor, 'timemodified' => 123, 'avatarid' => 0, 'nickname' => 'Player',
                'theta' => $theta, 'thetafull' => $theta + 0.1, 'grade' => 1,
            ]));
            $DB->set_field('mmogame_quiz_attempts', 'theta', $theta, $scope + ['auserid' => $actor]);
            $DB->set_field('mmogame_quiz_attempts', 'difficulty', -0.4, $scope + ['auserid' => $actor]);
        }
        foreach ([1, 3] as $period) {
            $DB->insert_record('mmogame_as_irt', (object)($scope + [
                'numgame' => $period, 'queryid' => 1, 'difficulty' => -0.4, 'difficultyfull' => 0.6,
                'timemodified' => 123, 'irtrank' => 1,
            ]));
        }
        $tables = ['mmogame_aa_grades', 'mmogame_aa_stats', 'mmogame_quiz_attempts'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = $DB->get_records($table, $scope + ['auserid' => $bb], 'id ASC');
        }
        $items = $DB->get_records('mmogame_as_irt', $scope, 'id ASC');
        $approval = new approved_contextlist($a, 'mod_mmogame', [$this->context($game)->id]);
        provider::delete_data_for_user($approval);
        provider::delete_data_for_user($approval);
        $this->assertFalse($DB->record_exists('mmogame_aa_users', ['id' => $aa]));
        foreach ($tables as $table) {
            $this->assertFalse($DB->record_exists($table, $scope + ['auserid' => $aa]));
            $this->assertEquals($before[$table], $DB->get_records($table, $scope + ['auserid' => $bb], 'id ASC'));
        }
        $this->assertEquals($items, $DB->get_records('mmogame_as_irt', $scope, 'id ASC'));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Preserve unrelated saved snapshots; refuse a person-linked or person-filtered historical matrix.
     */
    public function test_approved_irt_saved_report_boundary(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $a = $this->getDataGenerator()->create_user();
        $b = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $gid = (int)$game->id;
        $scope = ['mmogameid' => $gid];
        $DB->set_field('mmogame', 'selection', 'irt', ['id' => $gid]);
        $aa = $this->actor($gid, (int)$a->id, 'moodle', 'Erase A');
        $bb = $this->actor($gid, (int)$b->id, 'moodle', 'Keep B');
        $key = $DB->insert_record('mmogame_as_irt_key', (object)($scope + [
            'numgame' => 3, 'userid' => $b->id, 'timecomputed' => 123, 'filter' => '',
        ]));
        $person = $scope + ['keyid' => $key, 'numgame' => 3, 'position' => 0, 'theta' => 0.5,
            'corrects' => 1, 'wrongs' => 0, 'nulls' => 0, 'queries' => 1];
        $survivor = $DB->insert_record('mmogame_as_irt_ausers', (object)($person + ['auserid' => $bb]));
        $target = $DB->insert_record('mmogame_as_irt_ausers', (object)array_replace($person, [
            'auserid' => $aa, 'position' => 1,
        ]));
        $item = $DB->insert_record('mmogame_as_irt_queries', (object)[
            'keyid' => $key, 'position' => 0, 'queryid' => 1, 'b' => -0.3,
            'corrects' => 1, 'wrongs' => 0, 'nulls' => 0,
        ]);
        $approval = new approved_contextlist($a, 'mod_mmogame', [$this->context($game)->id]);
        foreach (['person', 'filter', 'matrix'] as $case) {
            if ($case === 'filter') {
                $DB->delete_records('mmogame_as_irt_ausers', ['id' => $target]);
                $DB->set_field('mmogame_as_irt_key', 'filter', 'a.auserid <> ' . $aa, ['id' => $key]);
            } else if ($case === 'matrix') {
                $DB->set_field('mmogame_as_irt_key', 'filter', '', ['id' => $key]);
                $DB->set_field('mmogame_as_irt_queries', 'corrects', 2, ['id' => $item]);
            }
            try {
                provider::delete_data_for_user($approval);
                $this->fail('A historical personal dependency was silently ignored');
            } catch (\moodle_exception $e) {
                $this->assertSame('privacy:operationpending', $e->errorcode);
            }
            $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $aa]));
        }
        $DB->set_field('mmogame_as_irt_key', 'filter', '', ['id' => $key]);
        $DB->set_field('mmogame_as_irt_queries', 'corrects', 1, ['id' => $item]);
        $beforekey = $DB->get_record('mmogame_as_irt_key', ['id' => $key], '*', MUST_EXIST);
        $beforeitem = $DB->get_record('mmogame_as_irt_queries', ['id' => $item], '*', MUST_EXIST);
        $beforeperson = $DB->get_record('mmogame_as_irt_ausers', ['id' => $survivor], '*', MUST_EXIST);
        provider::delete_data_for_user($approval);
        $this->assertFalse($DB->record_exists('mmogame_aa_users', ['id' => $aa]));
        $this->assertEquals($beforekey, $DB->get_record('mmogame_as_irt_key', ['id' => $key], '*', MUST_EXIST));
        $this->assertEquals($beforeitem, $DB->get_record('mmogame_as_irt_queries', ['id' => $item], '*', MUST_EXIST));
        $this->assertEquals($beforeperson, $DB->get_record('mmogame_as_irt_ausers', ['id' => $survivor], '*', MUST_EXIST));
    }

    /**
     * An approved user may be both a solo player and the operator of a validated report.
     * Never delete an independent operator's report as a side effect of a participant request.
     */
    public function test_approved_mixed_irt_operator_and_player(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $CFG->maintenance_enabled = 0;
        $operator = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $gid = (int)$game->id;
        $own = $this->actor($gid, (int)$operator->id, 'moodle', 'Erase own attempt');
        $survivor = $this->actor($gid, (int)$other->id, 'moodle', 'Keep other attempt');
        $data = ['mmogameid' => $gid, 'numgame' => 3, 'timecomputed' => 1700000000, 'filter' => ''];
        $key = $DB->insert_record('mmogame_as_irt_key', (object)($data + ['userid' => $operator->id]));
        $otherkey = $DB->insert_record('mmogame_as_irt_key', (object)($data + ['userid' => $other->id]));
        $person = ['position' => 1, 'mmogameid' => $gid, 'numgame' => 3, 'auserid' => $own,
            'corrects' => 1, 'wrongs' => 0, 'nulls' => 0, 'queries' => 1];
        $DB->insert_record('mmogame_as_irt_ausers', (object)($person + ['keyid' => $key]));
        $DB->insert_record('mmogame_as_irt_ausers', (object)($person + ['keyid' => $otherkey]));
        $approved = new approved_contextlist($operator, 'mod_mmogame', [$this->context($game)->id]);
        try {
            provider::delete_data_for_user($approved);
            $this->fail('Another operator report needs a separate resolution');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('mmogame_as_irt_key', ['id' => $key]));
        $this->assertTrue($DB->record_exists('mmogame_as_irt_key', ['id' => $otherkey]));
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $own]));
        // Resolve the independent report separately, not by widening the first user's approval.
        $DB->delete_records('mmogame_as_irt_ausers', ['keyid' => $otherkey]);
        $DB->delete_records('mmogame_as_irt_key', ['id' => $otherkey]);
        provider::delete_data_for_user($approved);
        provider::delete_data_for_user($approved);
        $this->assertFalse($DB->record_exists('mmogame_as_irt_key', ['id' => $key]));
        $this->assertFalse($DB->record_exists('mmogame_as_irt_ausers', ['keyid' => $key]));
        $this->assertFalse($DB->record_exists('mmogame_aa_users', ['id' => $own]));
        $this->assertFalse($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $own]));
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $survivor]));
        $this->assertTrue($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $survivor]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Current solo mode cannot expose historic team answers or invalidated/foreign IRT estimates.
     */
    public function test_export_historical_shared_and_irt_boundaries(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $a = $this->getDataGenerator()->create_user();
        $teacher = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $foreign = $this->game();
        $gid = (int)$game->id;
        $actor = $this->actor($gid, (int)$a->id, 'moodle', 'Historic team answer');
        $ctx = $this->context($game);
        $DB->set_field('mmogame_quiz_attempts', 'numteam', 2, ['auserid' => $actor]);
        $out = account_export::collect($ctx, (int)$a->id);
        $this->assertSame('shared_or_ambiguous', $out['actors'][0]['attribution']);
        $this->assertArrayNotHasKey('quiz_attempts', $out['actors'][0]);
        $this->assertStringNotContainsString('Historic team answer', json_encode($out, JSON_THROW_ON_ERROR));
        $DB->set_field('mmogame_quiz_attempts', 'numteam', 0, ['auserid' => $actor]);
        $data = ['mmogameid' => $gid, 'numgame' => 3, 'userid' => $teacher->id,
            'timecomputed' => 1700000000, 'filter' => ''];
        $valid = $DB->insert_record('mmogame_as_irt_key', (object)$data);
        $invalid = $DB->insert_record('mmogame_as_irt_key', (object)array_replace($data, ['numgame' => 2, 'timecomputed' => 0]));
        $foreignkey = $DB->insert_record('mmogame_as_irt_key', (object)array_replace($data, ['mmogameid' => $foreign->id]));
        $person = ['position' => 1, 'mmogameid' => $gid, 'numgame' => 3, 'auserid' => $actor,
            'corrects' => 1, 'wrongs' => 0, 'nulls' => 0, 'queries' => 1];
        $DB->insert_record('mmogame_as_irt_ausers', (object)($person + ['keyid' => $valid]));
        $DB->insert_record('mmogame_as_irt_ausers', (object)array_replace($person, ['keyid' => $invalid, 'numgame' => 2]));
        $DB->insert_record('mmogame_as_irt_ausers', (object)($person + ['keyid' => $foreignkey]));
        $out = account_export::collect($ctx, (int)$a->id);
        $this->assertCount(1, $out['actors'][0]['irt_estimates']);
        $this->assertSame(3, (int)$out['actors'][0]['irt_estimates'][0]['numgame']);
        $this->assertArrayNotHasKey('keyid', $out['actors'][0]['irt_estimates'][0]);
    }

    /**
     * An approved operator-only request works without the offline development flags.
     */
    public function test_approved_operator_erasure_without_maintenance(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $CFG->maintenance_enabled = 0;
        $a = $this->getDataGenerator()->create_user();
        $b = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $actor = $this->actor((int)$game->id, (int)$b->id, 'moodle', 'Keep pupil answer');
        $key = $DB->insert_record('mmogame_as_irt_key', (object)[
            'mmogameid' => $game->id, 'numgame' => 3, 'userid' => $a->id,
            'timecomputed' => 1700000000, 'filter' => 'Private operator filter',
        ]);
        $ctx = $this->context($game);
        provider::delete_data_for_user(new approved_contextlist($a, 'mod_mmogame', [$ctx->id]));
        $this->assertFalse($DB->record_exists('mmogame_as_irt_key', ['id' => $key]));
        $this->assertTrue($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $actor]));
        $this->assertEmpty(provider::get_contexts_for_userid((int)$a->id)->get_contextids());
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * The core Privacy Manager discovers the plugin and delegates exact account scopes.
     */
    public function test_core_privacy_manager_discovery(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $a = $this->getDataGenerator()->create_user();
        $b = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $other = $this->game();
        $this->actor((int)$game->id, (int)$a->id, 'moodle', 'Approved answer');
        $this->actor((int)$game->id, (int)$b->id, 'guid', 'Unrelated GUID');
        $this->actor((int)$other->id, (int)$a->id, 'moodle', 'Other activity');
        $manager = new class extends \core_privacy\manager {
            /**
             * Return a no-output progress tracer for the privacy test.
             *
             * @return \null_progress_trace Progress tracer.
             */
            protected static function get_log_tracer() {
                return new \null_progress_trace();
            }
        };
        $this->assertTrue($manager->component_is_compliant('mod_mmogame'));
        $ctx = $this->context($game);
        $otherctx = $this->context($other);
        $list = $manager->get_contexts_for_userid((int)$a->id)->get_contextlist_for_component('mod_mmogame');
        $this->assertNotNull($list);
        $this->assertSame($this->ids([$ctx->id, $otherctx->id]), $this->ids($list->get_contextids()));
        $userlists = $manager->get_users_in_context($ctx);
        $users = $userlists->get_userlist_for_component('mod_mmogame');
        $this->assertNotNull($users);
        $quizusers = $userlists->get_userlist_for_component('mmogametype_quiz');
        $this->assertEmpty($quizusers ? $quizusers->get_userids() : []);
        $this->assertTrue($manager->component_is_compliant('mmogametype_quiz'));
        $this->assertSame([(int)$a->id], $this->ids($users->get_userids()));
        $list = $manager->get_contexts_for_userid((int)$b->id)->get_contextlist_for_component('mod_mmogame');
        $this->assertEmpty($list ? $list->get_contextids() : []);
    }

    /**
     * Type-owned privacy references and eligibility are scoped to the actor and activity.
     */
    public function test_type_erasure_provider_scope(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $game = $this->game();
        $other = $this->game();
        $actor = $this->actor((int)$game->id, (int)$user->id, 'moodle', 'Own response');
        $foreign = $this->actor((int)$other->id, (int)$user->id, 'moodle', 'Foreign response');
        $provider = \mod_mmogame\local\type_registry::get($game->type);
        $this->assertInstanceOf(\mod_mmogame\local\type_erasure_provider::class, $provider);
        $scope = ['mmogameid' => (int)$game->id, 'auserid' => $actor];
        $counts = $provider->actor_reference_counts($scope, 1);
        $this->assertSame(1, $counts['counts']['mmogame_quiz_attempts']);
        $this->assertSame(1, $counts['current']);
        $this->assertSame(0, $counts['foreign']);
        $this->assertTrue($provider->permits_solo_erasure($game));
        $game->numgame = 1;
        $this->assertContains('not_strictly_historical', $provider->actor_erasure_blockers($game, $scope, false));
        $this->assertSame([], $provider->actor_erasure_blockers($game, $scope, true));
        $DB->set_field('mmogame_quiz_attempts', 'numteam', 2, ['auserid' => $actor]);
        $this->assertContains('legacy_team_or_code', $provider->actor_erasure_blockers($game, $scope, true));
        $this->assertTrue($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $foreign]));
        $game->mode = 'split';
        $this->assertFalse($provider->permits_solo_erasure($game));
        $this->assertTrue($provider->permits_context_erasure($game, false));
        $game->mode = 'arguegraph';
        $this->assertFalse($provider->permits_context_erasure($game, false));
        $this->assertTrue($provider->permits_context_erasure($game, true));
    }

    /**
     * A foreign type-owned dependency of an unapproved actor blocks the entire approved batch.
     */
    public function test_type_boundary_blocks_approved_batch(): void {
        global $DB, $CFG;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $CFG->maintenance_enabled = 0;
        $user = $this->getDataGenerator()->create_user();
        $survivor = $this->getDataGenerator()->create_user();
        $first = $this->game();
        $second = $this->game();
        $a = $this->actor((int)$first->id, (int)$user->id, 'moodle', 'First approved');
        $b = $this->actor((int)$second->id, (int)$user->id, 'moodle', 'Second approved');
        $c = $this->actor((int)$second->id, (int)$survivor->id, 'moodle', 'Not approved');
        $foreign = $DB->get_record('mmogame_quiz_attempts', ['auserid' => $c], '*', MUST_EXIST);
        $foreign->mmogameid = $first->id;
        $DB->update_record('mmogame_quiz_attempts', $foreign);
        $before = $DB->get_records('mmogame_quiz_attempts', [], 'id ASC');
        $approved = new approved_contextlist(
            $user,
            'mod_mmogame',
            [$this->context($first)->id, $this->context($second)->id]
        );
        try {
            provider::delete_data_for_user($approved);
            $this->fail('Cross-activity type data must block every approved deletion');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertEquals($before, $DB->get_records('mmogame_quiz_attempts', [], 'id ASC'));
        foreach ([$a, $b, $c] as $actorid) {
            $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $actorid]));
        }
        $DB->set_field('mmogame_quiz_attempts', 'mmogameid', $second->id, ['id' => $foreign->id]);
        provider::delete_data_for_user($approved);
        foreach ([$a, $b] as $actorid) {
            $this->assertFalse($DB->record_exists('mmogame_aa_users', ['id' => $actorid]));
            $this->assertFalse($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $actorid]));
        }
        $this->assertTrue($DB->record_exists('mmogame_aa_users', ['id' => $c]));
        $this->assertTrue($DB->record_exists('mmogame_quiz_attempts', ['auserid' => $c]));
        $this->assertFalse($DB->is_transaction_started());
    }
}
