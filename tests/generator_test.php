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
 * Integration tests for MMOGame test data generation.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame;

use core\context\module;
use mod_mmogame\local\qbank\question_pool_access;
use mod_mmogame\local\mode\mmogame_collaborative_bank;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
/**
 * Verify the generator against the Moodle question bank and module APIs.
 *
 * @coversNothing
 */
final class generator_test extends \advanced_testcase {
    /**
     * Each category belongs to a question bank in the requested course.
     */
    public function test_create_bank_category(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $data = $this->getDataGenerator();
        $generator = $data->get_plugin_generator('mod_mmogame');
        $first = $data->create_course();
        $second = $data->create_course();
        $category1 = $generator->create_bank_category((int)$first->id);
        $category2 = $generator->create_bank_category((int)$second->id);
        $this->assertNotEquals($category1->id, $category2->id);
        $this->assertNotEquals($category1->contextid, $category2->contextid);
        foreach ([[$first, $category1], [$second, $category2]] as [$course, $category]) {
            $stored = $DB->get_record('question_categories', ['id' => $category->id], '*', MUST_EXIST);
            $context = \core\context::instance_by_id($stored->contextid);
            if (question_pool_access::uses_activity_banks()) {
                $this->assertInstanceOf(module::class, $context);
                $cm = get_coursemodule_from_id('qbank', $context->instanceid, $course->id, false, MUST_EXIST);
                $this->assertEquals($course->id, $cm->course);
            } else {
                $this->assertInstanceOf(\core\context\course::class, $context);
                $this->assertEquals($course->id, $context->instanceid);
            }
            $this->assertEquals($category->contextid, $stored->contextid);
        }
    }

    /**
     * Check seven answers, answer ordering, single-choice grading and bank version.
     */
    public function test_create_multichoice_question(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $data = $this->getDataGenerator();
        $generator = $data->get_plugin_generator('mod_mmogame');
        $course = $data->create_course();
        $category = $generator->create_bank_category((int)$course->id);
        $answers = ['ONE', 'TWO', 'THREE', 'FOUR', 'FIVE', 'SIX', 'SEVEN'];
        $ids = $texts = [];
        $id = $generator->create_multichoice_question((int)$category->id, 'Numbers', 'Choose one.', $answers, $ids, $texts);
        $this->assertSame($answers, $texts);
        $this->assertCount(7, $ids);
        $this->assertCount(7, array_unique($ids));
        $question = $DB->get_record('question', ['id' => $id], '*', MUST_EXIST);
        $this->assertSame('multichoice', $question->qtype);
        $this->assertSame('Numbers', $question->name);
        $this->assertSame('Choose one.', $question->questiontext);
        $version = $DB->get_record('question_versions', ['questionid' => $id], '*', MUST_EXIST);
        $this->assertSame('ready', $version->status);
        $this->assertEquals(1, $version->version);
        $entry = $DB->get_record('question_bank_entries', ['id' => $version->questionbankentryid], '*', MUST_EXIST);
        $this->assertEquals($category->id, $entry->questioncategoryid);
        $options = $DB->get_record('qtype_multichoice_options', ['questionid' => $id], '*', MUST_EXIST);
        $this->assertEquals(1, $options->single);
        $this->assertEquals(1, $options->shuffleanswers);
        $this->assertSame('abc', $options->answernumbering);
        $records = $DB->get_records('question_answers', ['question' => $id], 'id ASC');
        $this->assertCount(7, $records);
        foreach ($ids as $index => $answerid) {
            $this->assertArrayHasKey($answerid, $records);
            $this->assertSame($answers[$index], $records[$answerid]->answer);
            $this->assertEquals($index === 0 ? 1.0 : 0.0, (float)$records[$answerid]->fraction);
        }
    }

    /**
     * Short and long answer lists must not inherit answers or hints from the core template.
     */
    public function test_exact_answer_counts(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $data = $this->getDataGenerator();
        $generator = $data->get_plugin_generator('mod_mmogame');
        $course = $data->create_course();
        $category = $generator->create_bank_category((int)$course->id);
        foreach (range(2, 9) as $count) {
            $answers = array_map(static fn($n) => 'Choice ' . $n, range(1, $count));
            $ids = $texts = [];
            $id = $generator->create_multichoice_question(
                (int)$category->id,
                'Question ' . $count,
                'Choose one.',
                $answers,
                $ids,
                $texts
            );
            $this->assertSame($answers, $texts);
            $this->assertCount($count, $ids);
            $this->assertCount($count, array_unique($ids));
            $records = $DB->get_records('question_answers', ['question' => $id], 'id ASC');
            $this->assertCount($count, $records);
            foreach ($ids as $index => $answerid) {
                $this->assertArrayHasKey($answerid, $records);
                $this->assertSame($answers[$index], $records[$answerid]->answer);
                $this->assertEquals($index === 0 ? 1.0 : 0.0, (float)$records[$answerid]->fraction);
            }
            $this->assertFalse($DB->record_exists('question_hints', ['questionid' => $id]));
        }
    }

    /**
     * Generated questions are selected by the real collaborative question bank.
     */
    public function test_activity_bank_integration(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $data = $this->getDataGenerator();
        $generator = $data->get_plugin_generator('mod_mmogame');
        $course = $data->create_course();
        $category = $generator->create_bank_category((int)$course->id);
        $other = $generator->create_bank_category((int)$course->id);
        $ids = $texts = [];
        $id = $generator->create_multichoice_question((int)$category->id, 'Included', 'Included?', ['Yes', 'No'], $ids, $texts);
        $otherids = $othertexts = [];
        $generator->create_multichoice_question((int)$other->id, 'Excluded', 'Excluded?', ['Yes', 'No'], $otherids, $othertexts);
        $game = $data->create_module('mmogame', [
            'course' => $course->id,
            'qbank' => 'moodlequestion',
            'categoryid1' => $category->id,
            'pin' => 123456,
            'numgame' => 1,
            'type' => 'quiz',
            'mode' => 'alone',
            'typemode' => 'quiz-alone',
            'kinduser' => 'moodle',
            'selection' => 'heuristic',
            'enabled' => 1,
        ]);
        $record = $DB->get_record('mmogame', ['id' => $game->id], '*', MUST_EXIST);
        $this->assertSame((string)$category->id, $record->qbankparams);
        $version = $DB->get_record('question_versions', ['questionid' => $id], '*', MUST_EXIST);
        $candidates = mmogame_collaborative_bank::candidates($record);
        $this->assertCount(1, $candidates);
        $this->assertArrayHasKey($version->questionbankentryid, $candidates);
        $snapshot = mmogame_collaborative_bank::next($record, []);
        $this->assertNotNull($snapshot);
        $this->assertSame((int)$version->questionbankentryid, $snapshot['entryid']);
        $this->assertSame($id, $snapshot['questionid']);
        $this->assertSame($ids[0], $snapshot['correctid']);
        $this->assertCount(2, $snapshot['options']);
        $this->assertEqualsCanonicalizing($ids, array_column($snapshot['options'], 'id'));
        $this->assertEqualsCanonicalizing(['Yes', 'No'], array_column($snapshot['options'], 'text'));
        $this->assertNull(mmogame_collaborative_bank::next($record, [(int)$version->questionbankentryid]));
    }

    /**
     * The Behat entity generator creates valid and isolated game banks.
     */
    public function test_browser_game_fixture(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $data = $this->getDataGenerator();
        $course = $data->create_course(['shortname' => 'Browser fixtures']);
        $generator = $data->get_plugin_generator('mod_mmogame');
        $categories = [];
        foreach (['alone', 'split', 'aduel', 'arguegraph', 'majority', 'unanimity'] as $mode) {
            $game = $generator->create_browser_game((object)[
                'course' => $course->shortname, 'name' => 'Browser ' . $mode, 'mode' => $mode,
            ]);
            $record = $DB->get_record('mmogame', ['id' => $game->id], '*', MUST_EXIST);
            $this->assertSame($mode, $record->mode);
            $this->assertSame('Browser ' . $mode, $record->name);
            $this->assertSame($mode === 'arguegraph' ? 'guid' : 'moodle', $record->kinduser);
            $this->assertEquals($course->id, $record->course);
            $this->assertEquals(1, $record->enabled);
            $this->assertCount(2, mmogame_collaborative_bank::candidates($record));
            $categories[] = $record->qbankparams;
        }
        $this->assertCount(6, array_unique($categories));
    }

    /**
     * The activity settings callback must reject question categories outside the operator's authority.
     */
    public function test_question_pool_configuration_access(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/mmogame/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $data = $this->getDataGenerator();
        $generator = $data->get_plugin_generator('mod_mmogame');
        $first = $data->create_course();
        $second = $data->create_course();
        $allowed = $generator->create_bank_category((int)$first->id);
        $foreign = $generator->create_bank_category((int)$second->id);
        $user = $data->create_user();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $data->enrol_user($user->id, $first->id, $roleid);
        $capabilities = ['moodle/question:viewall', 'moodle/question:useall'];
        if (question_pool_access::uses_activity_banks()) {
            $capabilities[] = 'mod/qbank:view';
        }
        foreach ($capabilities as $capability) {
            assign_capability($capability, CAP_ALLOW, $roleid, $allowed->contextid, true);
        }
        $this->setUser($user);
        $record = (object)['categoryid1' => $allowed->id, 'categoryid2' => $allowed->id];
        mmogame_before_add_or_update_question($record);
        $this->assertSame((string)$allowed->id, $record->qbankparams);
        $record = (object)['categoryid1' => $foreign->id];
        try {
            mmogame_before_add_or_update_question($record);
            $this->fail('An inaccessible question bank must not be configurable');
        } catch (\moodle_exception $e) {
            $this->assertSame('mmogamequestionbankaccessdenied', $e->errorcode);
        }
        $this->assertFalse(property_exists($record, 'qbankparams'));
        $this->setAdminUser();
        mmogame_before_add_or_update_question($record);
        $this->assertSame((string)$foreign->id, $record->qbankparams);
    }

    /**
     * Discover only usable local banks while rejecting a private activity context.
     */
    public function test_course_bank_discovery(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $data = $this->getDataGenerator();
        $generator = $data->get_plugin_generator('mod_mmogame');
        $course = $data->create_course();
        $other = $data->create_course();
        $category = $generator->create_bank_category((int)$course->id);
        $foreign = $generator->create_bank_category((int)$other->id);
        $page = $data->create_module('page', ['course' => $course->id]);
        $private = module::instance($page->cmid);
        $this->assertFalse(question_pool_access::can_use_bank($private));
        $ids = question_pool_access::course_bank_context_ids((int)$course->id);
        $this->assertContains((int)$category->contextid, $ids);
        $this->assertNotContains((int)$foreign->contextid, $ids);
        $this->assertNotContains((int)$private->id, $ids);

        $student = $data->create_user();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $data->enrol_user($student->id, $course->id, $roleid);
        $this->setUser($student);
        $this->assertFalse(question_pool_access::can_use_category((int)$category->id));
        $this->assertNotContains((int)$category->contextid, question_pool_access::course_bank_context_ids((int)$course->id));
    }

    /**
     * Legacy backup must not export questions belonging only to an unselected ancestor.
     */
    public function test_legacy_backup_scope(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $data = $this->getDataGenerator();
        $generator = $data->get_plugin_generator('mod_mmogame');
        $course = $data->create_course();
        $parent = $generator->create_bank_category((int)$course->id);
        $qgenerator = $data->get_plugin_generator('core_question');
        $child = $qgenerator->create_question_category(['contextid' => $parent->contextid, 'parent' => $parent->id]);
        $pool = [(int)$child->id];
        $ancestry = [(int)$parent->id];
        $this->assertTrue(question_pool_access::legacy_backup_safe($pool, $ancestry));
        $ids = $texts = [];
        $generator->create_multichoice_question((int)$parent->id, 'Unselected', 'Unselected?', ['Yes', 'No'], $ids, $texts);
        $this->assertFalse(question_pool_access::legacy_backup_safe($pool, $ancestry));
        $this->assertTrue(question_pool_access::legacy_backup_safe(array_merge($pool, $ancestry), $ancestry));
    }

    /**
     * UUID generation uses secure random bytes and preserves both supported formats.
     */
    public function test_uuid_format(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/mmogame/lib.php');
        $pattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';
        $first = mmogame_guidv4();
        $second = mmogame_guidv4(false);
        $this->assertMatchesRegularExpression($pattern, $first);
        $this->assertSame('{', $second[0]);
        $this->assertSame('}', substr($second, -1));
        $this->assertMatchesRegularExpression($pattern, substr($second, 1, -1));
        $this->assertNotSame($first, substr($second, 1, -1));
    }


    /**
     * Malformed cross-bank links and cycles cannot expand a configured question pool.
     */
    public function test_question_pool_descendant_boundary(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $data = $this->getDataGenerator();
        $generator = $data->get_plugin_generator('mod_mmogame');
        $course = $data->create_course();
        $root = $generator->create_bank_category((int)$course->id);
        $othercourse = $data->create_course();
        $foreign = $generator->create_bank_category((int)$othercourse->id);
        $qgenerator = $data->get_plugin_generator('core_question');
        $child = $qgenerator->create_question_category(['contextid' => $root->contextid, 'parent' => $root->id]);
        $DB->set_field('question_categories', 'parent', $root->id, ['id' => $foreign->id]);
        $DB->set_field('question_categories', 'parent', $child->id, ['id' => $root->id]);
        $ids = \mod_mmogame\local\qbank\question_pool_access::descendant_ids([(int)$root->id]);
        $this->assertEqualsCanonicalizing([(int)$root->id, (int)$child->id], $ids);
        $this->assertNotContains((int)$foreign->id, $ids);
        $this->assertSame([], \mod_mmogame\local\qbank\question_pool_access::descendant_ids([0]));
    }
}
