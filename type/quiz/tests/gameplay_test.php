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
 * Integration tests for the existing Alone, ADuel and Split quiz modes.
 *
 * @package mmogametype_quiz
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mmogametype_quiz;

use mmogametype_quiz\external\get_attempt;
use mmogametype_quiz\external\get_attempts_split;
use mmogametype_quiz\external\get_highscore;
use mmogametype_quiz\external\send_answers_split;
use mmogametype_quiz\external\set_answer;
use mod_mmogame\external\start_session;
use mod_mmogame\external\start_sessions;
use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\irt\mmogame_irt_1pl;
use mod_mmogame\local\irt\report_filter;
use mod_mmogame\local\mmogame;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
/**
 * Exercises real game and external API implementations in the test database.
 *
 * @coversNothing
 */
final class gameplay_test extends \advanced_testcase {
    /**
     * An empty question bank produces no attempt for either selection algorithm.
     */
    public function test_alone_empty_bank(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        foreach (['heuristic', 'irt'] as $selection) {
            [$game] = $this->create_game('alone', $selection, false);
            $key = $this->start_one($game);
            $game->update_state(1);
            $result = $this->decode(get_attempt::execute($key));
            $this->assertEquals(1, $result['state']);
            $this->assertSame('', $result['attemptkey']);
            $this->assertSame([], $game->get_qbank()->get_queries_ids());
            $this->assertFalse($DB->record_exists('mmogame_quiz_attempts', ['mmogameid' => $game->get_id()]));
        }
    }

    /**
     * The selected wrong answer is the sole source of specific feedback, and opt-in is per activity.
     */
    public function test_specific_feedback_individual(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        foreach (['alone', 'aduel'] as $mode) {
            foreach ([false, true] as $enabled) {
                [$game, $ids] = $this->create_game($mode, 'heuristic', true, $enabled);
                $this->assertSame((int)$enabled, (int)$game->get_rgame()->specificfeedback);
                $DB->set_field(
                    'question_answers',
                    'feedback',
                    '<p>Εξήγηση Α &amp; Β</p><script>hidden</script>',
                    ['id' => $ids[1]]
                );
                $DB->set_field('question_answers', 'feedbackformat', FORMAT_HTML, ['id' => $ids[1]]);
                $DB->set_field('question_answers', 'feedback', 'Different distractor', ['id' => $ids[2]]);
                $DB->set_field('question_answers', 'feedback', 'Correct feedback', ['id' => $ids[0]]);
                $key = $this->start_one($game);
                $game->update_state(1);
                $opened = $this->decode(get_attempt::execute($key));
                $this->assertStringNotContainsString('Εξήγηση', json_encode($opened, JSON_UNESCAPED_UNICODE));
                $result = $this->decode(set_answer::execute($key, $opened['attemptkey'], (string)$ids[1], ''));
                $this->assertSame(0, $result['iscorrect']);
                if ($enabled) {
                    $this->assertSame('Εξήγηση Α & Β', $result['specificfeedback']);
                } else {
                    $this->assertArrayNotHasKey('specificfeedback', $result);
                }
                foreach ([$ids[0], $ids[3]] as $id) {
                    $attempt = $this->request_attempt($key, $ids);
                    $result = $this->decode(set_answer::execute($key, $attempt, (string)$id, ''));
                    $this->assertArrayNotHasKey('specificfeedback', $result);
                }
                $this->assertSame('', \mod_mmogame\local\qbank\specific_feedback::for_answer(0, $ids[1]));
            }
        }
    }

    /**
     * Save an enabled Split seat immediately without revealing future feedback or scoring a retry twice.
     */
    public function test_specific_feedback_split(): void {
        global $DB, $USER;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        [$game, $ids] = $this->create_game('split', 'heuristic', true, true);
        $DB->set_field('question_answers', 'feedback', 'Only selected explanation', ['id' => $ids[1]]);
        $DB->set_field('question_answers', 'feedback', 'Other explanation', ['id' => $ids[2]]);
        $keys = start_sessions::execute($game->get_id(), 'moodle', (string)$USER->id, 2, 10, 10)['sessionkeys'];
        $game->update_state(1);
        $opened = get_attempts_split::execute(implode(',', $keys));
        $this->assertTrue($opened['feedbackenabled']);
        $this->assertStringNotContainsString('Only selected explanation', json_encode($opened));
        $attempt = explode(',', $opened['attemptkeys'][0])[0];
        $args = [$keys[0], $attempt, (string)$ids[1], (string)(time() - 3), (string)time(), $keys[0], '0', true];
        $result = send_answers_split::execute(...$args);
        $this->assertTrue($result['feedbacksaved']);
        $this->assertSame('Only selected explanation', $result['specificfeedback']);
        $this->assertSame([], $result['attemptkeys']);
        $saved = $DB->get_record('mmogame_quiz_attempts', ['attemptkey' => $attempt], '*', MUST_EXIST);
        $this->assertSame($ids[1], (int)$saved->useranswerid);
        $this->assertSame(0, (int)$saved->iscorrect);
        $before = $DB->get_records('mmogame_aa_grades', ['mmogameid' => $game->get_id()]);
        $this->assertSame('Only selected explanation', send_answers_split::execute(...$args)['specificfeedback']);
        $this->assertEquals($before, $DB->get_records('mmogame_aa_grades', ['mmogameid' => $game->get_id()]));
        $args[2] = (string)$ids[2];
        $this->expectException(\invalid_parameter_exception::class);
        send_answers_split::execute(...$args);
    }

    /**
     * Collaborative review cannot expose a distractor explanation while ballots are still private.
     */
    public function test_specific_feedback_collaborative(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        [$game, $ids] = $this->create_game('alone', 'heuristic', true, true);
        $questionid = (int)$DB->get_field('question_answers', 'question', ['id' => $ids[0]], MUST_EXIST);
        $DB->set_field('question_answers', 'feedback', 'A different historical figure', ['id' => $ids[1]]);
        $answers = $DB->get_records('question_answers', ['question' => $questionid], 'id ASC');
        $question = \mod_mmogame\local\mode\mmogame_collaborative_question::snapshot(1, $questionid, 'Who?', $answers);
        $round = \mod_mmogame\local\mode\mmogame_collaborative_round::class;
        $project = \mod_mmogame\local\mode\mmogame_collaborative_question::class;
        foreach (['majority', 'unanimity'] as $mode) {
            $state = $round::create([1, 2], $ids, $mode);
            $state['question'] = $question;
            $state = $round::submit($state, 1, $ids[1]);
            $this->assertStringNotContainsString('A different historical figure', json_encode($project::project($state, true)));
            $state = $round::submit($state, 2, $ids[1]);
            $this->assertSame($round::AGREED, $state['phase']);
            $this->assertArrayNotHasKey('initialfeedback', $project::project($state, false)['slotscores'][0]);
            $this->assertSame('A different historical figure', $project::project($state, true)['slotscores'][0]['initialfeedback']);
        }
    }

    /**
     * Test Alone using heuristic question selection.
     */
    public function test_alone_heuristic(): void {
        $this->exercise_alone('heuristic');
    }

    /**
     * Test Alone using IRT question selection.
     */
    public function test_alone_irt(): void {
        $this->exercise_alone('irt');
    }

    /**
     * Correct and incorrect answers, 50:50, highscore and reset in ADuel.
     */
    public function test_aduel(): void {
        global $CFG, $DB;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        [$game, $ids, $entryid] = $this->create_game('aduel', 'heuristic');
        $key = $this->start_one($game);
        $game->update_state(1);
        foreach ([1, 0] as $correct) {
            $attempt = $this->request_attempt($key, $ids);
            $answerid = $ids[$correct ? 0 : 1];
            $result = $this->decode(set_answer::execute($key, $attempt, (string)$answerid, ''));
            $this->assertSame($correct, $result['iscorrect']);
            $this->assert_saved_answer($game, $key, $attempt, $entryid, $answerid, $correct);
        }
        $result = $this->decode(get_attempt::execute($key, null, null, null, 'tool1'));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $result['attemptkey']);
        $this->assertCount(2, $result['answerids']);
        $this->assertContains($ids[0], array_map('intval', $result['answerids']));
        $attempt = $DB->get_record('mmogame_quiz_attempts', ['attemptkey' => $result['attemptkey']], '*', MUST_EXIST);
        $this->assertNotSame(0, (int)$attempt->tools & \mmogametype_quiz\local\MMOGAME_QUIZ_TOOL_5050);
        $ranking = $this->decode(get_highscore::execute($key, 3));
        $this->assertSame(1, $ranking['count']);
        $this->assertCount(1, json_decode($ranking['results'], true, 512, JSON_THROW_ON_ERROR));
        require_once($CFG->dirroot . '/mod/mmogame/type/quiz/lib.php');
        // Orphan cleanup must delete both missing and null activity IDs, but preserve other games.
        [$other, $otherids] = $this->create_game('aduel', 'heuristic');
        $otherkey = $this->start_one($other);
        $other->update_state(1);
        $otherattempt = $this->request_attempt($otherkey, $otherids);
        $this->decode(set_answer::execute($otherkey, $otherattempt, (string)$otherids[0], ''));
        $missingid = 1 + (int)$DB->get_field_sql('SELECT MAX(id) FROM {mmogame}');
        $orphans = [];
        $preserved = [];
        foreach (['mmogame_quiz_attempts', 'mmogame_aa_grades'] as $table) {
            $rows = $DB->get_records($table, ['mmogameid' => $other->get_id()]);
            $this->assertNotEmpty($rows);
            $preserved[$table] = $rows;
            $fixture = clone reset($rows);
            unset($fixture->id);
            foreach ([null, $missingid] as $orphanid) {
                $fixture->mmogameid = $orphanid;
                $orphans[$table][] = $DB->insert_record($table, $fixture);
            }
        }
        $reset = (object)['reset_mmogame_all' => 1, 'reset_mmogame_deleted_course' => 1];
        mmogametype_quiz_reset_userdata($reset, (string)$game->get_id());
        $this->assertFalse($DB->record_exists('mmogame_quiz_attempts', ['mmogameid' => $game->get_id()]));
        $this->assertFalse($DB->record_exists('mmogame_aa_grades', ['mmogameid' => $game->get_id()]));
        foreach ($orphans as $table => $rowids) {
            foreach ($rowids as $rowid) {
                $this->assertFalse($DB->record_exists($table, ['id' => $rowid]));
            }
            $this->assertEquals($preserved[$table], $DB->get_records($table, ['mmogameid' => $other->get_id()]));
        }
    }

    /**
     * Invalid and foreign ADuel attempts cannot update another activity's answers.
     */
    public function test_aduel_rejects_invalid_attempt(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        [$game, $ids, $entryid] = $this->create_game('aduel', 'heuristic');
        [$other, $otherids] = $this->create_game('aduel', 'heuristic');
        $key = $this->start_one($game);
        $otherkey = $this->start_one($other);
        $game->update_state(1);
        $other->update_state(1);
        $attempt = $this->request_attempt($key, $ids);
        $foreign = $this->request_attempt($otherkey, $otherids);
        foreach ([str_repeat('0', 64), $foreign] as $invalid) {
            $result = json_decode(set_answer::execute($key, $invalid, (string)$ids[0], ''), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('invalid_attempt', $result['errorcode']);
            foreach ([$attempt, $foreign] as $unchanged) {
                $record = $DB->get_record('mmogame_quiz_attempts', ['attemptkey' => $unchanged], '*', MUST_EXIST);
                $this->assertEquals(0, $record->timeanswer);
            }
        }
        $result = $this->decode(set_answer::execute($key, $attempt, (string)$ids[0], ''));
        $this->assertSame(1, $result['iscorrect']);
        $this->assert_saved_answer($game, $key, $attempt, $entryid, $ids[0], 1);
    }

    /**
     * Exercise two Split sessions on one device.
     */
    public function test_split_two_players(): void {
        $this->exercise_split(2, 2);
    }

    /**
     * Retain the eight-session and ten-cycle legacy stress scenario.
     */
    public function test_split_eight_players(): void {
        $this->exercise_split(8, 10);
    }

    /**
     * The filter accepts zero and IN lists, and rejects SQL outside the restricted grammar.
     */
    public function test_irt_report_filter(): void {
        $params = [];
        $this->assertSame('a.numgame = ? AND a.auserid IN (?,?)', report_filter::compile(
            'a.numgame = 0 AND a.auserid IN (1, 2)',
            $params
        ));
        $this->assertSame([0, 1, 2], $params);
        $this->assertSame('( a.mmogameid = ? OR a.numgame <> ? )', report_filter::compile(
            '(a.mmogameid = 5 OR a.numgame != 3)',
            $params
        ));
        $this->assertSame([5, 3], $params);
        $this->expectException(\moodle_exception::class);
        report_filter::compile('a.numgame = 1 OR 1 = 1', $params);
    }

    /**
     * Read and save an activity-scoped analysis with two persons and no cross-activity data.
     */
    public function test_irt_report_scope_and_storage(): void {
        global $DB, $USER;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        require_once(__DIR__ . '/../lib.php');
        [$game, , $entryid] = $this->create_game('alone', 'heuristic');
        [$other, , $otherentry] = $this->create_game('alone', 'heuristic');
        $otheruser = $this->getDataGenerator()->create_user();
        $db = $game->get_db();
        $first = mmogame::get_auser_from_db($db, $game->get_id(), 'moodle', (int)$USER->id, true, 0);
        $second = mmogame::get_auser_from_db($db, $game->get_id(), 'moodle', (int)$otheruser->id, true, 0);
        $foreign = mmogame::get_auser_from_db($db, $other->get_id(), 'moodle', (int)$USER->id, true, 0);
        $fixtures = [
            [$game, $first, $entryid, 1, $game->get_numgame()],
            [$game, $second, $entryid, 0, $game->get_numgame()],
            [$other, $foreign, $otherentry, 1, $other->get_numgame()],
            [$game, $first, $entryid, 0, $game->get_numgame() + 1],
        ];
        foreach ($fixtures as $row) {
            [$activity, $actor, $queryid, $correct, $period] = $row;
            $DB->insert_record('mmogame_quiz_attempts', [
                'mmogameid' => $activity->get_id(), 'numgame' => $period,
                'auserid' => $actor->id, 'queryid' => $queryid, 'numattempt' => 1, 'timeclose' => 0,
                'timeanswer' => time(), 'iscorrect' => $correct, 'attemptkey' => mmogame::createkey(),
            ]);
        }
        $cm = get_coursemodule_from_instance('mmogame', $game->get_id(), 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $params = [];
        $filter = report_filter::compile('a.mmogameid = ' . $other->get_id(), $params);
        $responses = $queries = $users = [];
        mmogametype_quiz_irt_read($game, $context, $responses, $queries, $users, $filter, $params);
        $this->assertSame([], $responses);
        $filter = report_filter::compile('a.numgame = ' . ($game->get_numgame() + 1), $params);
        mmogametype_quiz_irt_read($game, $context, $responses, $queries, $users, $filter, $params);
        $this->assertSame([], $responses);
        mmogametype_quiz_irt_read($game, $context, $responses, $queries, $users);
        $this->assertSame([[1], [0]], $responses);
        $this->assertCount(1, $queries);
        $this->assertCount(2, $users);
        $this->assertEquals($entryid, reset($queries)->queryid);
        $savedfilter = '';
        $this->assertSame(0, mmogame_irt_1pl::keyid($game, $savedfilter, (int)$USER->id, false));
        $keyid = mmogame_irt_1pl::keyid($game, $savedfilter, (int)$USER->id);
        $irtq = $irtu = [];
        mmogame_irt_1pl::compute($responses, count($queries), $irtq, $irtu);
        $this->assertSame(1, $irtq[0]->corrects);
        $this->assertSame(1, $irtq[0]->wrongs);
        mmogame_irt_1pl::save($db, $keyid, '', $irtq, $irtu, $queries, $users);
        $this->assertSame(2, $DB->count_records('mmogame_as_irt_ausers', ['keyid' => $keyid]));
        $this->assertSame(1, $DB->count_records('mmogame_as_irt_queries', ['keyid' => $keyid]));
        $this->assertEquals($keyid, mmogame_irt_1pl::keyid($game, $savedfilter, (int)$USER->id, false));
        $this->assertSame(0, mmogame_irt_1pl::keyid($other, $savedfilter, (int)$USER->id, false));
        $this->assertFalse($DB->record_exists('mmogame_as_irt_ausers', ['auserid' => $foreign->id]));
        // Recompute replaces previous derived rows, rather than appending duplicates.
        mmogame_irt_1pl::save($db, $keyid, '', $irtq, $irtu, $queries, $users);
        $this->assertSame(2, $DB->count_records('mmogame_as_irt_ausers', ['keyid' => $keyid]));
    }

    /**
     * Create an isolated activity and optionally one seven-choice question.
     *
     * @param string $mode Game mode identifier.
     * @param string $selection Question selection strategy or configuration.
     * @param bool $withquestion Whether to create an eligible question.
     * @param bool $feedback Enable specific feedback for the activity.
     */
    private function create_game(string $mode, string $selection, bool $withquestion = true, bool $feedback = false): array {
        global $DB;
        $data = $this->getDataGenerator();
        $course = $data->create_course();
        $generator = $data->get_plugin_generator('mod_mmogame');
        $category = $generator->create_bank_category((int)$course->id);
        $ids = $texts = [];
        $entryid = 0;
        if ($withquestion) {
            $questionid = $generator->create_multichoice_question(
                (int)$category->id,
                'Numbers',
                'Choose one.',
                ['ONE', 'TWO', 'THREE', 'FOUR', 'FIVE', 'SIX', 'SEVEN'],
                $ids,
                $texts
            );
            $version = $DB->get_record('question_versions', ['questionid' => $questionid], '*', MUST_EXIST);
            $entryid = (int)$version->questionbankentryid;
            $this->assertCount(7, $ids);
        }
        $activity = $data->create_module('mmogame', [
            'course' => $course->id,
            'qbank' => 'moodlequestion',
            'categoryid1' => $category->id,
            'pin' => 123456,
            'numgame' => 1,
            'type' => 'quiz',
            'mode' => $mode,
            'typemode' => 'quiz-' . $mode,
            'kinduser' => 'moodle',
            'selection' => $selection,
            'enabled' => 1,
            'specificfeedback' => (int)$feedback,
        ]);
        $record = $DB->get_record('mmogame', ['id' => $activity->id], '*', MUST_EXIST);
        $this->assertSame((string)$category->id, $record->qbankparams);
        $this->assertSame($mode, $record->mode);
        $this->assertSame($selection, $record->selection);
        $game = mmogame::create(new mmogame_database_moodle(), (int)$activity->id);
        $this->assertInstanceOf(mmogame::class, $game);
        return [$game, $ids, $entryid];
    }

    /**
     * Create a Moodle-authenticated single session.
     *
     * @param mmogame $game Activity record.
     */
    private function start_one(mmogame $game): string {
        global $USER;
        $result = start_session::execute($game->get_id(), 'moodle', (string)$USER->id, 10, 10);
        $this->assertArrayNotHasKey('errorcode', $result);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $result['sessionkey']);
        return $result['sessionkey'];
    }

    /**
     * Decode a web-service response without accepting an error response as a pass.
     *
     * @param string $json JSON-encoded payload.
     */
    private function decode(string $json): array {
        $result = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('errorcode', $result, $json);
        return $result;
    }

    /**
     * Request a question and check its actual answer inventory.
     *
     * @param string $key Lookup or request key.
     * @param array $ids Identifiers to process.
     */
    private function request_attempt(string $key, array $ids): string {
        $result = $this->decode(get_attempt::execute($key));
        $this->assertEquals(1, $result['state']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $result['attemptkey']);
        $this->assertEqualsCanonicalizing($ids, array_map('intval', $result['answerids']));
        return $result['attemptkey'];
    }

    /**
     * Verify a submitted answer against its persisted session and bank entry.
     *
     * @param mmogame $game Activity record.
     * @param string $key Lookup or request key.
     * @param string $attemptkey Attempt access key.
     * @param int $entryid Question or response entry identifier.
     * @param int $answerid Answer identifier.
     * @param int $correct Correct answer information.
     */
    private function assert_saved_answer(
        mmogame $game,
        string $key,
        string $attemptkey,
        int $entryid,
        int $answerid,
        int $correct
    ): void {
        global $DB;
        $user = $DB->get_record('mmogame_aa_users', ['sessionkey' => $key], '*', MUST_EXIST);
        $attempt = $DB->get_record('mmogame_quiz_attempts', ['attemptkey' => $attemptkey], '*', MUST_EXIST);
        $this->assertEquals($game->get_id(), $attempt->mmogameid);
        $this->assertEquals($user->id, $attempt->auserid);
        $this->assertEquals($entryid, $attempt->queryid);
        $this->assertEquals($answerid, $attempt->useranswerid);
        $this->assertEquals($correct, $attempt->iscorrect);
        $this->assertGreaterThan(0, (int)$attempt->timeanswer);
    }

    /**
     * Test correct and wrong answers and persistence for an Alone selection mode.
     *
     * @param string $selection Question selection strategy or configuration.
     */
    private function exercise_alone(string $selection): void {
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        [$game, $ids, $entryid] = $this->create_game('alone', $selection);
        $key = $this->start_one($game);
        $waiting = $this->decode(get_attempt::execute($key));
        $this->assertSame('', $waiting['attemptkey']);
        $game->update_state(1);
        $first = $this->request_attempt($key, $ids);
        $correct = $this->decode(set_answer::execute($key, $first, (string)$ids[0], ''));
        $this->assertSame(1, $correct['iscorrect']);
        $this->assertGreaterThan(0, $correct['attempt']);
        $this->assert_saved_answer($game, $key, $first, $entryid, $ids[0], 1);
        // The legacy test also submits a changed answer to the same attempt.
        $wrong = $this->decode(set_answer::execute($key, $first, (string)$ids[1], ''));
        $this->assertSame(0, $wrong['iscorrect']);
        $this->assert_saved_answer($game, $key, $first, $entryid, $ids[1], 0);
        $second = $this->request_attempt($key, $ids);
        $this->assertNotSame($first, $second);
        $wrong = $this->decode(set_answer::execute($key, $second, (string)$ids[1], ''));
        $this->assertSame(0, $wrong['iscorrect']);
        $this->assert_saved_answer($game, $key, $second, $entryid, $ids[1], 0);
    }

    /**
     * Test waiting state, distinct players and repeated answer batches in Split.
     *
     * @param int $players Player count or player data, as required by the operation.
     * @param int $rounds Collaborative rounds.
     */
    private function exercise_split(int $players, int $rounds): void {
        global $USER;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        [$game, $ids, $entryid] = $this->create_game('split', 'heuristic');
        $result = start_sessions::execute($game->get_id(), 'moodle', (string)$USER->id, $players, 10, 10);
        $this->assertArrayNotHasKey('errorcode', $result);
        $keys = $result['sessionkeys'];
        $this->assertCount($players, $keys);
        $this->assertCount($players, array_unique($keys));
        if ($players === 9) {
            $bad = start_sessions::execute($game->get_id(), 'moodle', (string)$USER->id, 10, 2, 4);
            $this->assertSame('invalid_split_count', $bad['errorcode']);
        }
        $waiting = get_attempts_split::execute(implode(',', $keys));
        $this->assertArrayNotHasKey('errorcode', $waiting);
        $this->assertEquals(0, $waiting['state']);
        $this->assertSame([], $waiting['attemptkeys']);
        $game->update_state(1);
        for ($round = 0; $round < $rounds; $round++) {
            $result = get_attempts_split::execute(implode(',', $keys));
            $this->assertArrayNotHasKey('errorcode', $result);
            $this->assertEquals(1, $result['state']);
            $this->assertCount($players, $result['attemptkeys']);
            $usedkeys = $attempts = $answers = $starts = $ends = $tools = [];
            $positions = range(0, min(2, $players - 1));
            if ($players === 9) {
                $positions[] = 8;
            }
            foreach ($positions as $pos) {
                $usedkeys[] = $keys[$pos];
                $attempts[] = explode(',', $result['attemptkeys'][$pos])[0];
                $answers[] = $ids[$pos === 0 ? 1 : 0];
                $starts[] = time() - 3;
                $ends[] = time();
                $tools[] = 0;
            }
            $this->assertCount(count($attempts), array_unique($attempts));
            foreach ($attempts as $attempt) {
                $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $attempt);
            }
            $result = send_answers_split::execute(
                implode(',', $usedkeys),
                implode(',', $attempts),
                implode(',', $answers),
                implode(',', $starts),
                implode(',', $ends),
                $keys[0],
                implode(',', $tools)
            );
            $this->assertArrayNotHasKey('errorcode', $result);
            $this->assertNotEmpty($result['attemptkeys']);
            $this->assertSameSize($result['attemptkeys'], $result['attemptqueryids']);
            $this->assertSameSize($result['attemptkeys'], $result['numattempts']);
            $this->assertSameSize($result['attemptkeys'], $result['islastcorrect']);
            foreach ($attempts as $pos => $attempt) {
                $this->assert_saved_answer($game, $usedkeys[$pos], $attempt, $entryid, $answers[$pos], $pos === 0 ? 0 : 1);
            }
        }
    }

    /**
     * The ninth Quiz seat admits, opens and submits its own answers.
     */
    public function test_split_nine_players(): void {
        $this->exercise_split(9, 2);
    }
}
