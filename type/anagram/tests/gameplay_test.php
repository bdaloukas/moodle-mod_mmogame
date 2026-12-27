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

namespace mmogametype_anagram;

use core_external\external_api;
use mmogametype_anagram\external\get_attempt;
use mmogametype_anagram\external\get_attempts_split;
use mmogametype_anagram\external\set_answer;
use mmogametype_anagram\external\send_answers_split;
use mmogametype_anagram\external\send_moves_coop;
use mmogametype_anagram\local\mmogametype_anagram;
use mmogametype_anagram\local\puzzle;
use mmogametype_anagram\local\legacy_teacher;
use mod_mmogame\external\start_sessions;
use mod_mmogame\local\backup\settings;
use mod_mmogame\local\backup\participant_backup;
use mod_mmogame\local\type_registry;
use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\mmogame;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
/**
 * Anagram regression tests against Moodle's database and external return schemas.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @coversNothing
 */
final class gameplay_test extends \advanced_testcase {
    /**
     * Create a game, an optional set of short answers and a multi-player station.
     *
     * @param array $words Targets, one per question.
     * @param int $count Number of slots.
     * @param string $selection Selection method.
     * @param string $mode Anagram game mode.
     * @param bool $student Admit an enrolled student for native backup tests.
     * @return array
     */
    private function fixture(
        array $words = ['μήλο'],
        int $count = 2,
        string $selection = 'heuristic',
        string $mode = 'split',
        bool $student = false
    ): array {
        global $USER;
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $data = $this->getDataGenerator();
        $course = $data->create_course();
        $generator = $data->get_plugin_generator('mod_mmogame');
        $category = $generator->create_bank_category((int)$course->id);
        $questions = $data->get_plugin_generator('core_question');
        foreach ($words as $index => $word) {
            $questions->create_question('shortanswer', 'frogtoad', [
                'category' => $category->id,
                'name' => 'Anagram ' . $index,
                'questiontext' => ['text' => '<p>Clue &amp; text</p>', 'format' => FORMAT_HTML],
                'answer' => [$word, 'partial', '*'],
                'fraction' => [1.0, 0.5, 0.0],
            ]);
        }
        $ids = $texts = [];
        $generator->create_multichoice_question($category->id, 'Ignored', 'Choose.', ['A', 'B'], $ids, $texts);
        $activity = $data->create_module('mmogame', [
            'course' => $course->id,
            'qbank' => 'moodlequestion',
            'categoryid1' => $category->id,
            'pin' => 135790,
            'numgame' => 1,
            'typemode' => 'anagram-' . $mode,
            'kinduser' => 'moodle',
            'selection' => $selection,
            'enabled' => 1,
        ]);
        $game = mmogame::create(new mmogame_database_moodle(), $activity->id);
        $this->assertInstanceOf(mmogametype_anagram::class, $game);
        $this->assertSame($mode, $game->get_mode());
        if ($student) {
            $user = $data->create_user();
            $data->enrol_user($user->id, $course->id, 'student');
            $this->setUser($user);
        }
        $sessions = start_sessions::execute($game->get_id(), 'moodle', (string)$USER->id, $count, 2, 4);
        $this->assertCount($count, $sessions['sessionkeys']);
        return [$game, $sessions['sessionkeys'], $activity, $sessions];
    }

    /**
     * Call the real endpoint and apply Moodle's return type checks.
     *
     * @param array $keys Player keys.
     * @param array $actions Moves in this batch.
     * @return array
     */
    private function boards(array $keys, array $actions = []): array {
        $result = $actions ? send_answers_split::execute($keys, $actions) : get_attempts_split::execute($keys);
        return external_api::clean_returnvalue(get_attempts_split::execute_returns(), $result);
    }

    /**
     * Build a legal tile permutation, retaining repeated letters.
     *
     * @param array $board First puzzle.
     * @param int $slot Submitted slot.
     * @param string $target Text to assemble or an empty string to skip.
     * @return array
     */
    private function move(array $board, int $slot = 0, string $target = 'μήλο'): array {
        $pool = $board['letters'];
        $order = [];
        foreach (puzzle::letters($target) as $letter) {
            $index = array_search($letter, $pool, true);
            $this->assertNotFalse($index);
            $order[] = $index;
            unset($pool[$index]);
        }
        return ['slot' => $slot, 'attemptkey' => $board['attemptkey'], 'order' => $order, 'skip' => $target === ''];
    }

    /**
     * Unicode graphemes, identical tiles and non-literal responses.
     */
    public function test_letters(): void {
        $this->assertSame(['μ', 'ή', 'λ', 'ο'], puzzle::letters("μη\u{0301}λο"));
        $this->assertSame('άλλα', puzzle::assemble(['λ', 'α', 'ά', 'λ'], [2, 0, 3, 1]));
        $this->assertSame('κόσμοσ', puzzle::fold('Κόσμος'));
        foreach (['', '*', 'f*', 'a', 'AAAA', '<img>', '1234', str_repeat('αβ', 51)] as $word) {
            $this->assertSame([], puzzle::letters($word));
        }
    }

    /**
     * No eligible question, even with multiple choice present.
     */
    public function test_empty_bank(): void {
        [$game, $keys] = $this->fixture([]);
        $game->update_state(1);
        $result = $this->boards($keys);
        $this->assertSame(0, $result['countqueries']);
        $this->assertSame([], $result['players'][0]['attempts']);
    }

    /**
     * Eight boards, up to four entries each and deterministic resume.
     */
    public function test_resume(): void {
        [$game, $keys, , $sessions] = $this->fixture(['άλλα', 'Θάλασσα', 'banana', 'New York', 'book'], 8);
        $game->update_state(1);
        $result = get_attempts_split::execute($keys, array_slice($sessions['avatarids'], 0, 8));
        $this->assertSame(5, $result['countqueries']);
        $this->assertCount(8, $result['players']);
        $attempts = [];
        foreach ($result['players'] as $player) {
            $this->assertCount(4, $player['attempts']);
            foreach ($player['attempts'] as $board) {
                $attempts[] = $board['attemptkey'];
                $this->assertSame('Clue & text', $board['definition']);
                $this->assertArrayNotHasKey('solution', $board);
            }
        }
        $this->assertCount(32, array_unique($attempts));
        $this->assertEquals($result, $this->boards($keys));
    }

    /**
     * A wrong answer restarts only its own word. A later successful answer awards exactly one point.
     */
    public function test_retry_and_skip(): void {
        global $DB;
        [$game, $keys] = $this->fixture();
        $game->update_state(1);
        $before = $this->boards($keys)['players'];
        $board = $before[0]['attempts'][0];
        $this->assertNotSame('μήλο', implode('', $board['letters']));
        $after = $this->boards($keys, [$this->move($board, 0, 'λομή')])['players'];
        $this->assertSame('retry', $after[0]['result']);
        $this->assertSame('', $after[0]['solution']);
        $this->assertSame(0, $after[0]['grade']);
        $this->assertNotSame($board['attemptkey'], $after[0]['attempts'][0]['attemptkey']);
        $this->assertSame($before[1], $after[1]);
        $after = $this->boards($keys, [
            $this->move($after[0]['attempts'][0]),
            $this->move($after[1]['attempts'][0], 1, ''),
        ])['players'];
        $this->assertSame(['correct', 'skipped'], array_column($after, 'result'));
        $this->assertSame([1, 0], array_column($after, 'grade'));
        $this->assertSame([1, 0], array_column($after, 'mastered'));
        $this->assertSame([1, 2], array_column($after, 'rank'));
        $this->assertSame('μήλο', $after[1]['solution']);
        $this->assertEquals(3, $DB->count_records_select('mmogame_anagram_attempts', 'timeanswer > 0'));
    }

    /**
     * Finish a full round with duplicates, a space and accents. Only the first pending word may be played.
     */
    public function test_full_round(): void {
        $targets = ['μήλο', 'άλλα', 'New York', 'book'];
        [$game, $keys] = $this->fixture($targets, 1);
        $game->update_state(1);
        $player = $this->boards($keys)['players'][0];
        $initial = array_column($player['attempts'], 'attemptkey');
        $this->assertCount(4, $initial);
        $remaining = $targets;
        for ($position = 0; $position < 4; $position++) {
            $board = $player['attempts'][0];
            $this->assertSame($initial[$position], $board['attemptkey']);
            $letters = $board['letters'];
            sort($letters);
            $matches = array_filter($remaining, static function (string $word) use ($letters): bool {
                $expected = puzzle::letters($word);
                sort($expected);
                return $letters === $expected;
            });
            $this->assertCount(1, $matches);
            $answer = reset($matches);
            $remaining = array_diff($remaining, $matches);
            $player = $this->boards($keys, [$this->move($board, 0, $answer)])['players'][0];
            $this->assertSame('correct', $player['result']);
            $this->assertSame($answer, $player['solution']);
            $this->assertSame($position + 1, $player['grade']);
            $this->assertSame($position + 1, $player['mastered']);
        }
        $this->assertCount(4, $player['attempts']);
        $this->assertSame([], array_intersect($initial, array_column($player['attempts'], 'attemptkey')));
    }

    /**
     * Replaying a word increases points only. A skip resets mastery until the next correct answer.
     */
    public function test_repeat_mastery(): void {
        [$game, $keys] = $this->fixture(['μήλο'], 1);
        $game->update_state(1);
        $player = $this->boards($keys)['players'][0];
        foreach ([['μήλο', 1, 1], ['μήλο', 2, 1], ['', 2, 0], ['μήλο', 3, 1]] as [$answer, $points, $mastered]) {
            $action = $this->move($player['attempts'][0], 0, $answer);
            $player = $this->boards($keys, [$action])['players'][0];
            $this->assertSame($points, $player['grade']);
            $this->assertSame($mastered, $player['mastered']);
        }
    }

    /**
     * Reject a duplicate delivery, repeated tile index or a key belonging to another player.
     */
    public function test_atomic_submissions(): void {
        global $DB;
        [$game, $keys] = $this->fixture();
        $game->update_state(1);
        $players = $this->boards($keys)['players'];
        $first = $this->move($players[0]['attempts'][0]);
        $other = $this->move($players[1]['attempts'][0], 1);
        $bad = $other;
        $bad['order'] = [0, 0, 2, 3];
        $foreign = $first;
        $foreign['slot'] = 1;
        foreach ([[$first, $bad], [$foreign], [$first, $first]] as $batch) {
            try {
                $this->boards($keys, $batch);
                $this->fail('Invalid batch accepted');
            } catch (\invalid_parameter_exception $e) {
                $this->assertFalse($DB->record_exists_select('mmogame_anagram_attempts', 'timeanswer > 0'));
            }
        }
        $this->boards($keys, [$first]);
        try {
            $this->boards($keys, [$first]);
            $this->fail('Attempt accepted twice');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame(1, $this->boards($keys)['players'][0]['grade']);
        }
    }

    /**
     * Waiting, playing, results, period changes and IRT reinitialisation.
     */
    public function test_teacher_controls(): void {
        [$game, $keys, $activity] = $this->fixture(['book'], 1, 'irt');
        $this->assertSame(0, $this->boards($keys)['state']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $first = $this->boards($keys)['players'][0]['attempts'][0];
        $move = $this->move($first, 0, 'book');
        $this->assertSame(1, $this->boards($keys, [$move])['players'][0]['grade']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $this->assertSame(2, $this->boards($keys)['state']);
        $this->assertSame([], $this->boards($keys)['players'][0]['attempts']);
        legacy_teacher::apply($activity->cmid, ['nextnumgame']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $fresh = $this->boards($keys);
        $this->assertSame(2, $fresh['numgame']);
        $this->assertSame(0, $fresh['players'][0]['grade']);
        $this->assertCount(1, $fresh['players'][0]['attempts']);
        $this->expectException(\invalid_parameter_exception::class);
        $this->boards($keys, [$move]);
    }

    /**
     * A station cannot repeat a slot or mix games.
     */
    public function test_session_boundaries(): void {
        [$game, $keys] = $this->fixture();
        $game->update_state(1);
        foreach ([[$keys[0], $keys[0]], [$keys[0], str_repeat('0', 64)]] as $invalid) {
            try {
                $this->boards($invalid);
                $this->fail('Invalid station accepted');
            } catch (\moodle_exception $e) {
                $this->assertSame('collaborationaccessdenied', $e->errorcode);
            }
        }
        $this->expectException(\moodle_exception::class);
        \mmogametype_quiz\external\get_attempts_split::execute($keys[0]);
    }

    /**
     * The parent account export must keep individual pupil answers private on a shared screen.
     */
    public function test_shared_export(): void {
        global $USER;
        [$game, $keys, $activity] = $this->fixture();
        $game->update_state(1);
        $players = $this->boards($keys)['players'];
        $this->boards($keys, [$this->move($players[0]['attempts'][0])]);
        $context = \core\context\module::instance($activity->cmid);
        $export = \mod_mmogame\privacy\account_export::collect($context, (int)$USER->id);
        $this->assertCount(2, $export['actors']);
        foreach ($export['actors'] as $actor) {
            $this->assertSame('shared_or_ambiguous', $actor['attribution']);
            $this->assertArrayNotHasKey('anagram_attempts', $actor);
            $this->assertArrayNotHasKey('grades', $actor);
        }
        $json = json_encode($export, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach (array_merge($keys, ['μήλο', $players[0]['attempts'][0]['attemptkey']]) as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $metadata = new \core_privacy\local\metadata\collection('mmogametype_anagram');
        $this->assertSame($metadata, \mmogametype_anagram\privacy\provider::get_metadata($metadata));
        $this->assertCount(2, $metadata->get_collection());
    }

    /**
     * Backup maps categories and drops credentials. Deletion covers the shared rows.
     */
    public function test_lifecycle(): void {
        global $DB;
        [$game, $keys] = $this->fixture();
        $game->update_state(1);
        $this->boards($keys);
        $backup = settings::project($game->get_rgame(), false);
        $restored = settings::restore($backup, 999, static fn(int $id): int => $id + 1);
        $this->assertSame('anagram', $restored->type);
        $this->assertSame('split', $restored->mode);
        $this->assertSame(0, $restored->enabled);
        $this->assertSame((int)$backup->qbankparams + 1, (int)$restored->qbankparams);
        $this->assertTrue(mmogame_delete_instance($game->get_id()));
        foreach (['mmogame_anagram_attempts', 'mmogame_aa_grades', 'mmogame_aa_users', 'mmogame_am_aduel_pairs'] as $table) {
            $this->assertFalse($DB->record_exists($table, ['mmogameid' => $game->get_id()]));
        }
    }

    /**
     * Load one board or submit a permutation and check the external schema.
     *
     * @param string $key Current player's key.
     * @param array $move Optional submission.
     * @param bool $begin Explicitly begin a round.
     * @return array
     */
    private function single(string $key, array $move = [], bool $begin = true): array {
        if ($move) {
            $data = set_answer::execute($key, $move['attemptkey'], $move['order'], $move['skip']);
        } else {
            $data = get_attempt::execute($key, 0, $begin);
        }
        $data = external_api::clean_returnvalue(get_attempt::execute_returns(), $data);
        $this->assertCount(1, $data['players']);
        $this->assertLessThanOrEqual(1, count($data['players'][0]['attempts']));
        return $data['players'][0];
    }

    /**
     * Open the same activity under a second, enrolled account.
     *
     * @param object $activity Moodle activity.
     * @return string
     */
    private function opponent(object $activity): string {
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $activity->course, 'student');
        $this->setUser($student);
        return start_sessions::execute($activity->id, 'moodle', (string)$student->id, 1, 2, 4)['sessionkeys'][0];
    }

    /**
     * Solo practice resumes, permits a retry and never creates duel rows.
     */
    public function test_alone(): void {
        global $DB, $USER;
        [$game, [$key], $activity] = $this->fixture(['μήλο'], 1, 'irt', 'alone');
        $this->assertSame([], $this->single($key)['attempts']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $one = $this->single($key);
        $this->assertSame($one, $this->single($key));
        $this->assertArrayNotHasKey('duel', $one);
        $retry = $this->single($key, $this->move($one['attempts'][0], 0, 'λομή'));
        $this->assertSame('retry', $retry['result']);
        $this->assertSame('', $retry['solution']);
        $win = $this->single($key, $this->move($retry['attempts'][0]));
        $this->assertSame(1, $win['grade']);
        $this->assertSame(1, $win['mastered']);
        $this->assertSame(0, $DB->count_records('mmogame_am_aduel_pairs', ['mmogameid' => $game->get_id()]));
        $context = \core\context\module::instance($activity->cmid);
        $export = \mod_mmogame\privacy\account_export::collect($context, (int)$USER->id);
        $this->assertSame('account_linked_individual', $export['actors'][0]['attribution']);
        $this->assertCount(3, $export['actors'][0]['anagram_attempts']);
        $this->assertStringNotContainsString($key, json_encode($export, JSON_THROW_ON_ERROR));
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $this->assertSame(2, get_attempt::execute($key)['state']);
        $this->assertSame([], $this->single($key)['attempts']);
    }

    /**
     * The second account replays the same boards, one at a time, and both scores are updated.
     */
    public function test_duel_replay(): void {
        global $DB;
        [$game, [$key], $activity] = $this->fixture(array_fill(0, 4, 'μήλο'), 1, 'heuristic', 'aduel');
        $game->update_state(1);
        $me = $this->single($key);
        $saved = [];
        foreach (['μήλο', 'λομή', 'μήλο', ''] as $i => $answer) {
            $board = $me['attempts'][0];
            $saved[] = $board;
            $this->assertSame($i, $me['duel']['done']);
            $this->assertSame(4, $me['duel']['total']);
            $this->assertSame(-1, $me['duel']['other']);
            $me = $this->single($key, $this->move($board, 0, $answer));
            $this->assertSame('μήλο', $me['solution']);
            if ($i === 1) {
                $this->assertSame('wrong', $me['result']);
            }
        }
        $this->assertSame([], $me['attempts']);
        $this->assertSame(2, $me['grade']);
        $this->assertSame(4, $this->single($key, [], false)['duel']['done']);
        $this->assertSame(1, $DB->count_records('mmogame_am_aduel_pairs'));
        $second = $this->opponent($activity);
        $them = $this->single($second);
        $this->assertSame(0, $them['duel']['other']);
        $this->assertNotEmpty($them['duel']['avatar']);
        foreach (['λομή', 'μήλο', 'μήλο', ''] as $i => $answer) {
            $board = $them['attempts'][0];
            $this->assertSame($saved[$i]['letters'], $board['letters']);
            $this->assertNotSame($saved[$i]['attemptkey'], $board['attemptkey']);
            $this->assertSame($board, $this->single($second)['attempts'][0]);
            $them = $this->single($second, $this->move($board, 0, $answer));
            $this->assertSame([2, 2, 3, 3][$i], $them['duel']['other']);
            if ($i === 1) {
                $this->assertSame('bonus', $them['result']);
            }
        }
        $this->assertSame([], $them['attempts']);
        $this->assertSame(3, $them['grade']);
        $this->assertSame(3, $them['duel']['mine']);
        $pair = $DB->get_record('mmogame_am_aduel_pairs', ['mmogameid' => $game->get_id()], '*', MUST_EXIST);
        $this->assertNotEquals($pair->auserid1, $pair->auserid2);
        $this->assertGreaterThan(0, $pair->timeclose);
        $this->assertEquals(1, $pair->isclosed2);
        $this->setAdminUser();
        $mine = $this->single($key, [], false);
        $this->assertSame(3, $mine['grade']);
        $this->assertSame(3, $mine['duel']['mine']);
        $this->assertSame(3, $mine['duel']['other']);
        $this->assertSame($mine['duel'], $this->single($key)['recent']);
        $this->assertTrue(mmogame_delete_instance($game->get_id()));
        $this->assertEquals(0, $DB->count_records('mmogame_am_aduel_pairs'));
    }

    /**
     * A player cannot match themselves, send the same answer twice or race a new period.
     */
    public function test_duel_isolation(): void {
        global $DB;
        [$game, [$key], $activity] = $this->fixture(['μήλο'], 1, 'irt', 'aduel');
        $game->update_state(1);
        $first = $this->single($key);
        $move = $this->move($first['attempts'][0]);
        $this->single($key, $move);
        $next = $this->single($key);
        $this->assertSame(-1, $next['duel']['other']);
        $this->assertSame(2, $DB->count_records('mmogame_am_aduel_pairs'));
        try {
            $this->single($key, $move);
            $this->fail('A consumed move was accepted');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame(1, $this->single($key)['grade']);
        }
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $this->assertSame(2, get_attempt::execute($key)['state']);
        legacy_teacher::apply($activity->cmid, ['nextnumgame']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $fresh = $this->single($key);
        $this->assertSame(0, $fresh['grade']);
        $this->assertSame(-1, $fresh['duel']['other']);
        $this->assertArrayNotHasKey('recent', $fresh);
        $this->expectException(\invalid_parameter_exception::class);
        $this->single($key, $this->move($next['attempts'][0]));
    }

    /**
     * A single missed word awards the challenger one bonus. A second delivery cannot repeat it.
     */
    public function test_duel_bonus_once(): void {
        global $DB;
        [$game, [$key], $activity] = $this->fixture(['μήλο'], 1, 'irt', 'aduel');
        $game->update_state(1);
        $board = $this->single($key)['attempts'][0];
        $this->single($key, $this->move($board));
        $second = $this->opponent($activity);
        $theirboard = $this->single($second)['attempts'][0];
        $skip = $this->move($theirboard, 0, '');
        $score = $this->single($second, $skip);
        $this->assertSame(2, $score['duel']['other']);
        $this->assertSame(0, $score['grade']);
        $this->assertSame([], $score['attempts']);
        try {
            $this->single($second, $skip);
            $this->fail('A replay was graded twice');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame(1, $DB->count_records('mmogame_am_aduel_pairs'));
        }
        $this->setAdminUser();
        $result = $this->single($key, [], false);
        $this->assertSame(2, $result['grade']);
        $this->assertSame(1, $result['mastered']);
        $this->assertSame(0, $result['duel']['other']);
    }

    /**
     * A withdrawn bank entry cannot be substituted into a recorded challenge.
     */
    public function test_withdrawn_challenge(): void {
        global $DB;
        [$game, [$key], $activity] = $this->fixture(['μήλο', 'μήλο'], 1, 'heuristic', 'aduel');
        $game->update_state(1);
        $player = $this->single($key);
        for ($i = 0; $i < 2; $i++) {
            $player = $this->single($key, $this->move($player['attempts'][0]));
        }
        $first = $DB->get_record('mmogame_anagram_attempts', ['mmogameid' => $game->get_id(), 'numqueryround' => 1]);
        $DB->set_field('question_versions', 'status', 'draft', ['questionbankentryid' => $first->queryid]);
        $second = $this->opponent($activity);
        $theirround = $this->single($second);
        $this->assertSame(1, $theirround['duel']['total']);
        $this->assertSame(-1, $theirround['duel']['other']);
        $this->assertArrayNotHasKey('recent', $theirround);
        $this->assertSame(2, $DB->count_records('mmogame_am_aduel_pairs'));
        $this->assertSame(2, $DB->count_records('mmogame_anagram_attempts', ['numteam' => $first->numteam]));
        $this->assertSame(0, $DB->count_records_select('mmogame_am_aduel_pairs', 'timeclose > 0'));
    }

    /**
     * A single-player mode must not issue extra seats or accept a split request.
     */
    public function test_individual_boundaries(): void {
        global $USER;
        [$game, [$key], $activity] = $this->fixture(['μήλο'], 1, 'heuristic', 'alone');
        $game->update_state(1);
        $bad = start_sessions::execute($game->get_id(), 'moodle', (string)$USER->id, 2, 2, 4);
        $this->assertSame('invalid_split_count', $bad['errorcode']);
        try {
            $this->boards([$key]);
            $this->fail('Shared endpoint accepted a personal session');
        } catch (\moodle_exception $e) {
            $this->assertSame('collaborationaccessdenied', $e->errorcode);
        }
        $this->expectException(\moodle_exception::class);
        mmogame_update_instance((object)['instance' => $activity->id, 'type' => 'anagram', 'mode' => 'aduel']);
    }

    /**
     * The single player endpoint cannot take ownership of a split slot.
     */
    public function test_split_boundaries(): void {
        [, [$key]] = $this->fixture();
        $this->expectException(\moodle_exception::class);
        $this->single($key);
    }

    /**
     * All slots resume one layout, get one move and see feedback at the same time.
     */
    public function test_race_resume_and_advance(): void {
        global $DB;
        [$game, $keys] = $this->fixture(['μήλο'], 4, 'heuristic', 'splitrace');
        $game->update_state(1);
        $start = $this->boards($keys);
        $tiles = $start['players'][0]['attempts'][0]['letters'];
        $moves = [];
        foreach (['λομή', 'μήλο', 'μήλο', ''] as $pos => $word) {
            $this->assertCount(1, $start['players'][$pos]['attempts']);
            $board = $start['players'][$pos]['attempts'][0];
            $this->assertSame($tiles, $board['letters']);
            $moves[] = $this->move($board, $pos, $word);
        }
        $this->assertCount(4, array_unique(array_column($moves, 'attemptkey')));
        $first = $this->boards($keys, [$moves[0]]);
        $this->assertSame('racelocked', $first['players'][0]['result']);
        $partial = $this->boards($keys, [$moves[2]]);
        $this->assertSame($partial, $this->boards($keys));
        $this->assertSame(2, $partial['race']['done']);
        $this->assertSame('', $partial['race']['solution']);
        $this->assertSame('', $partial['race']['token']);
        $this->assertSame([], $partial['players'][2]['attempts']);
        $this->assertSame($start['players'][1], $partial['players'][1]);
        $this->assertSame([0, 0, 0, 0], array_column($partial['players'], 'grade'));
        $this->assertSame([0, 0, 0, 0], array_column($partial['players'], 'mastered'));
        $this->assertSame(['', '', '', ''], array_column($partial['players'], 'solution'));
        $end = $this->boards($keys, [$moves[1], $moves[3]]);
        $this->assertSame('μήλο', $end['race']['solution']);
        $this->assertNotEmpty($end['race']['token']);
        $this->assertSame([0, 1, 2, 0], array_column($end['players'], 'grade'));
        $this->assertSame([0, 1, 1, 0], array_column($end['players'], 'mastered'));
        $this->assertSame(['racewrong', 'correct', 'racefirst', 'raceskip'], array_column($end['players'], 'result'));
        $this->assertSame($end, $this->boards($keys));
        $this->assertSame(4, $DB->count_records('mmogame_anagram_attempts'));
        $next = get_attempts_split::execute($keys, [], $end['race']['token']);
        $this->assertSame(2, $next['race']['number']);
        $this->assertSame(0, $next['race']['done']);
        $this->assertSame([0, 1, 2, 0], array_column($next['players'], 'grade'));
        $this->assertSame(8, $DB->count_records('mmogame_anagram_attempts'));
        $this->assertSame(0, $DB->count_records('mmogame_am_aduel_pairs'));
        $this->expectException(\invalid_parameter_exception::class);
        get_attempts_split::execute($keys, [], $end['race']['token']);
    }

    /**
     * Simultaneous correct submissions share the bonus even in reverse order.
     */
    public function test_race_tied_batch_and_period(): void {
        [$game, $keys, $activity] = $this->fixture(['άλλα'], 8, 'irt', 'splitrace');
        $this->assertSame(0, $this->boards($keys)['state']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $start = $this->boards($keys);
        $moves = [];
        foreach ($start['players'] as $pos => $player) {
            $moves[] = $this->move($player['attempts'][0], $pos, 'άλλα');
        }
        $this->boards($keys, [$moves[7], $moves[4]]);
        legacy_teacher::apply($activity->cmid, ['prevstate']);
        $paused = $this->boards($keys, [$moves[0]]);
        $this->assertArrayNotHasKey('race', $paused);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $this->assertSame(2, $this->boards($keys)['race']['done']);
        $end = $this->boards($keys, array_diff_key($moves, array_flip([4, 7])));
        $this->assertSame([1, 1, 1, 1, 2, 1, 1, 2], array_column($end['players'], 'grade'));
        $this->assertSame('racetie', $end['players'][4]['result']);
        $this->assertSame('racetie', $end['players'][7]['result']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $this->assertSame(2, $this->boards($keys)['state']);
        legacy_teacher::apply($activity->cmid, ['nextnumgame']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $other = $this->boards($keys);
        $this->assertSame(2, $other['numgame']);
        $this->assertSame(0, $other['players'][7]['grade']);
        $this->assertSame(1, $other['race']['number']);
        $this->expectException(\invalid_parameter_exception::class);
        $this->boards($keys, [$moves[0]]);
    }

    /**
     * Neither a smaller group nor a duplicate or invalid submission may end a word early.
     */
    public function test_race_roster_and_invalid_actions(): void {
        global $USER;
        [$game, $keys] = $this->fixture(['μήλο'], 3, 'heuristic', 'splitrace');
        $game->update_state(1);
        try {
            start_sessions::execute($game->get_id(), 'moodle', (string)$USER->id, 1, 2, 4);
            $this->fail('Single seat admitted to a race');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame('invalidparameter', $e->errorcode);
        }
        $bad = start_sessions::execute($game->get_id(), 'moodle', (string)$USER->id, 9, 2, 4);
        $this->assertSame('invalid_split_count', $bad['errorcode']);
        $start = $this->boards($keys);
        $first = $this->move($start['players'][0]['attempts'][0], 0, '');
        $second = $this->move($start['players'][1]['attempts'][0], 1, '');
        $last = $this->move($start['players'][2]['attempts'][0], 2, 'λομή');
        $partial = $this->boards($keys, [$first]);
        $short = array_slice($keys, 0, 2);
        $this->assertSame(3, $this->boards($short)['required']);
        $invalid = $last;
        $invalid['order'] = [0, 1, 2, 2];
        foreach (
            [
                fn() => $this->boards($short, [$second]),
                fn() => $this->boards(array_reverse($keys)),
                fn() => $this->boards($keys, [$first]),
                fn() => $this->boards($keys, [$second, $invalid]),
                fn() => get_attempts_split::execute($keys, [], 'premature'),
            ] as $call
        ) {
            try {
                $call();
                $this->fail('Invalid move or premature advance accepted');
            } catch (\invalid_parameter_exception $e) {
                $this->assertSame($partial, $this->boards($keys));
            }
        }
        $end = $this->boards($keys, [$second, $last]);
        $this->assertSame([0, 0, 0], array_column($end['players'], 'grade'));
        $this->assertSame(2, $this->boards($short)['race']['number']);
        $this->assertSame(2, $this->boards($keys)['required']);
    }

    /**
     * A withdrawn puzzle cannot be scored and all players see the same replacement.
     */
    public function test_race_withdrawn_question(): void {
        global $DB;
        [$game, $keys] = $this->fixture(['μήλο', 'μήλο'], 2, 'heuristic', 'splitrace');
        $game->update_state(1);
        $first = $this->boards($keys)['players'][0]['attempts'][0];
        $this->boards($keys, [$this->move($first)]);
        $attempt = $DB->get_record('mmogame_anagram_attempts', ['attemptkey' => $first['attemptkey']]);
        $DB->set_field('question_versions', 'status', 'draft', ['questionbankentryid' => $attempt->queryid]);
        $replacement = $this->boards($keys);
        $this->assertSame(1, $replacement['countqueries']);
        $this->assertSame(0, $replacement['race']['done']);
        $this->assertSame(0, $replacement['players'][0]['grade']);
        $this->assertNotSame($first['attemptkey'], $replacement['players'][0]['attempts'][0]['attemptkey']);
        $this->assertSame(2, $DB->count_records('mmogame_anagram_attempts'));
    }

    /**
     * Game, period and word number may coincide. Different stations must remain independent.
     */
    public function test_race_station_isolation(): void {
        global $DB;
        [$game, $keys, $activity] = $this->fixture(['μήλο'], 2, 'heuristic', 'splitrace');
        $game->update_state(1);
        $start = $this->boards($keys);
        $one = $this->move($start['players'][0]['attempts'][0]);
        $two = $this->move($start['players'][1]['attempts'][0], 1, '');
        $this->boards($keys, [$one]);
        $finish = $this->boards($keys, [$two]);
        $this->assertSame([2, 0], array_column($finish['players'], 'grade'));
        $this->assertSame([1, 2], array_column($finish['players'], 'rank'));

        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $activity->course, 'student');
        $this->setUser($student);
        $other = start_sessions::execute($activity->id, 'moodle', (string)$student->id, 2, 2, 4)['sessionkeys'];
        $fresh = $this->boards($other);
        $this->assertSame(0, $fresh['race']['done']);
        $this->assertSame([1, 1], array_column($fresh['players'], 'rank'));
        $this->assertSame([0, 0], array_column($fresh['players'], 'grade'));
        $first = $this->move($fresh['players'][0]['attempts'][0]);
        $second = $this->move($fresh['players'][1]['attempts'][0], 1);
        $done = $this->boards($other, [$first, $second]);
        $this->assertSame([2, 2], array_column($done['players'], 'grade'));
        try {
            get_attempts_split::execute($other, [], $finish['race']['token']);
            $this->fail('A token from another station was accepted');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame($done, $this->boards($other));
        }
        $this->setAdminUser();
        $this->assertSame($finish, $this->boards($keys));
        $backup = settings::project($game->get_rgame(), false);
        $restored = settings::restore($backup, 999, static fn(int $id): int => $id + 1);
        $this->assertSame('splitrace', $restored->mode);
        $this->assertTrue(mmogame_delete_instance($game->get_id()));
        $this->assertFalse($DB->record_exists('mmogame_anagram_attempts', ['mmogameid' => $game->get_id()]));
    }

    /**
     * Empty sources, repeat avoidance and changing group sizes over successive words.
     */
    public function test_race_shared_draws(): void {
        global $DB;
        [$game, $keys] = $this->fixture(['άλλα', 'μήλο'], 3, 'irt', 'splitrace');
        $game->update_state(1);
        $lastword = '';
        foreach ([3, 2, 3, 2] as $i => $count) {
            $slots = array_slice($keys, 0, $count);
            $result = $this->boards($slots);
            $this->assertSame($i + 1, $result['race']['number']);
            $moves = [];
            foreach ($result['players'] as $pos => $player) {
                $board = $player['attempts'][0];
                $this->assertSame($result['players'][0]['attempts'][0]['letters'], $board['letters']);
                $moves[] = $this->move($board, $pos, '');
            }
            $end = $this->boards($slots, $moves);
            $this->assertNotSame($lastword, $end['race']['solution']);
            $lastword = $end['race']['solution'];
        }
        $ids = array_unique($DB->get_fieldset_select('mmogame_anagram_attempts', 'queryid', 'mmogameid = ?', [$game->get_id()]));
        foreach ($ids as $id) {
            $DB->set_field('question_versions', 'status', 'draft', ['questionbankentryid' => $id]);
        }
        $empty = $this->boards($keys);
        $this->assertSame(0, $empty['countqueries']);
        $this->assertArrayNotHasKey('race', $empty);
        $this->assertSame([], $empty['players'][0]['attempts']);
    }

    /**
     * The parent sees Anagram modes with their real question and identity policies.
     */
    public function test_platform_provider(): void {
        $provider = type_registry::get('anagram');
        $expected = ['alone', 'aduel', 'split', 'splitrace', 'splitcoop', 'splitrelay', 'unanimity',
            'majority', 'splitteamrace'];
        $this->assertSame($expected, array_keys($provider->modes()));
        foreach ($provider->modes() as $name => $definition) {
            $registered = type_registry::mode((object)['type' => 'anagram', 'mode' => $name]);
            $this->assertSame($definition->gameclass, $registered->gameclass);
            $this->assertSame($definition->amdmodule, $registered->amdmodule);
            $this->assertSame(['shortanswer'], $definition->qtypes);
            $this->assertSame(['moodlequestion'], $definition->sources);
            $this->assertSame(['moodle', 'guid'], $definition->identities);
            $shared = !in_array($name, ['alone', 'aduel'], true);
            $this->assertSame($shared, $definition->accepts_seats(8));
            $this->assertTrue(is_subclass_of($definition->gameclass, mmogame::class));
            $this->assertSame('mmogametype_anagram/mmogametypeanagram' . $name, $definition->amdmodule);
            $this->assertFalse($definition->include_descendants((object)['subcategories' => 0]));
            $this->assertTrue($definition->include_descendants((object)['subcategories' => 1]));
            $game = (object)['type' => 'anagram', 'mode' => $name, 'qbank' => 'moodlequestion',
                'selection' => 'irt', 'kinduser' => 'moodle'];
            $individual = !in_array($name, ['splitcoop', 'splitrelay', 'unanimity', 'majority', 'splitteamrace'], true);
            $this->assertSame($individual, $provider->supports_irt($game));
            $this->assertSame($name === 'alone', participant_backup::supports($game));
            $this->assertSame($name === 'alone', $provider->permits_individual_projection($game));
            $this->assertSame($name === 'alone', $provider->permits_solo_erasure($game));
        }
        $this->expectException(\LogicException::class);
        $provider->portable_params((object)['mode' => 'split', 'modeparams' => '{"sessionkey":"test"}']);
    }

    /**
     * Omit unfinished races from the IRT input and preserve per-activity and per-period filtering.
     */
    public function test_irt_provider(): void {
        [$game, $keys, $activity] = $this->fixture(['μήλο'], 2, 'irt', 'splitrace');
        $game->update_state(1);
        $provider = type_registry::get('anagram');
        $context = \core\context\module::instance($activity->cmid);
        $boards = $this->boards($keys);
        $this->boards($keys, [$this->move($boards['players'][0]['attempts'][0])]);
        $provider->read_irt($game, $context, $responses, $questions, $users, '', []);
        $this->assertSame([], $responses);
        $this->boards($keys, [$this->move($boards['players'][1]['attempts'][0], 1, '')]);
        $provider->read_irt($game, $context, $responses, $questions, $users, '', []);
        $this->assertSame([[1], [0]], $responses);
        $this->assertCount(1, $questions);
        $this->assertCount(2, $users);
        $provider->read_irt($game, $context, $responses, $questions, $users, 'a.numgame = ?', [2]);
        $this->assertSame([], $responses);
    }

    /**
     * Re-run the upgrade copier on a mixed store. Cross-type data must block premature deletion.
     */
    public function test_attempt_migration(): void {
        global $DB;
        [$game, $keys, $activity] = $this->fixture(['μήλο'], 1, 'heuristic', 'alone');
        $game->update_state(1);
        $player = $this->single($keys[0]);
        $this->single($keys[0], $this->move($player['attempts'][0]));
        $scope = ['mmogameid' => $game->get_id()];
        $previous = $DB->get_records('mmogame_anagram_attempts', $scope, 'id');
        foreach ($previous as $attempt) {
            $DB->insert_record('mmogame_quiz_attempts', $attempt);
        }
        $DB->delete_records('mmogame_anagram_attempts', $scope);
        $quiz = $this->getDataGenerator()->create_module('mmogame', [
            'course' => $activity->course, 'typemode' => 'quiz-alone', 'kinduser' => 'moodle', 'pin' => 413261,
            'selection' => 'heuristic', 'enabled' => 1,
            'qbank' => 'moodlequestion', 'categoryid1' => $game->get_rgame()->qbankparams,
        ]);
        $actor = mmogame::get_auser_from_db(new mmogame_database_moodle(), $quiz->id, 'moodle', 2, true, 0);
        $foreign = clone reset($previous);
        $foreign->mmogameid = $quiz->id;
        $foreign->auserid = $actor->id;
        $foreign->layout = '1,2,3';
        $foreign->attemptkey = mmogame::createkey();
        $id = $DB->insert_record('mmogame_quiz_attempts', $foreign);
        try {
            type_registry::assert_data_boundary($game->get_rgame());
            $this->fail('Legacy Quiz rows not detected');
        } catch (\LogicException $e) {
            $this->assertSame(2, $DB->count_records('mmogame_quiz_attempts', $scope));
        }
        \mmogametype_anagram\local\legacy_attempts::migrate();
        \mmogametype_anagram\local\legacy_attempts::migrate();
        type_registry::assert_data_boundary($game->get_rgame());
        $now = $DB->get_records('mmogame_anagram_attempts', $scope, 'id');
        $this->assertCount(2, $now);
        foreach (['layout', 'attemptkey', 'useranswer', 'grade', 'auserid', 'numattempt'] as $name) {
            $this->assertSame(array_column($previous, $name), array_column($now, $name));
        }
        $this->assertSame(0, $DB->count_records('mmogame_quiz_attempts', $scope));
        $this->assertTrue(mmogame_delete_instance($game->get_id()));
        $this->assertSame('1,2,3', $DB->get_field('mmogame_quiz_attempts', 'layout', ['id' => $id]));
    }

    /**
     * Play once as an enrolled pupil and freeze the activity for format 3.
     *
     * @param string $selection Selection method.
     * @return array
     */
    private function played_alone(string $selection): array {
        global $DB, $USER;
        [$game, $keys, $activity] = $this->fixture(['μήλο'], 1, $selection, 'alone', true);
        $studentid = (int)$USER->id;
        $game->update_state(1);
        $first = $this->single($keys[0]);
        $second = $this->single($keys[0], $this->move($first['attempts'][0], 0, 'λομή'));
        $third = $this->single($keys[0], $this->move($second['attempts'][0]));
        $this->assertSame(1, $third['grade']);
        $this->setAdminUser();
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $activity->id]);
        return [$game, $activity, $studentid, $third['attempts'][0]];
    }

    /**
     * A modified archived answer must fail and roll back all writes.
     */
    public function test_participant_restore_rollback(): void {
        global $DB;
        [$source, $activity] = $this->played_alone('heuristic');
        [$settings] = participant_backup::backup($activity->id, $activity->cmid);
        $data = participant_backup::prepare_restore($settings, true, $activity->course);
        $this->assertCount(3, $data['typedata']['attempts']);
        $this->assertStringNotContainsString('attemptkey', base64_decode($settings->participantpayload));
        $data['typedata']['attempts'][0]['useranswer'] = 'μήλο';
        $target = $this->getDataGenerator()->create_module('mmogame', [
            'course' => $activity->course, 'typemode' => 'anagram-alone', 'kinduser' => 'moodle', 'enabled' => 0,
            'pin' => 416372, 'selection' => 'heuristic', 'qbank' => 'moodlequestion',
            'categoryid1' => $source->get_rgame()->qbankparams,
        ]);
        try {
            participant_backup::restore($target->id, $target->cmid, $data, static fn(string $kind, int $id): int => $id);
            $this->fail('Changed answer accepted');
        } catch (\LogicException $e) {
            $this->assertSame('Unexpected Anagram result', $e->getMessage());
            foreach (['mmogame_aa_users', 'mmogame_aa_grades', 'mmogame_anagram_attempts', 'mmogame_aa_states'] as $table) {
                $this->assertFalse($DB->record_exists($table, ['mmogameid' => $target->id]));
            }
        }
    }

    /**
     * Exercise Moodle backup and restore with normal selection.
     */
    public function test_native_participant_backup_restore(): void {
        $this->native_roundtrip('heuristic');
    }

    /**
     * Exercise Moodle backup and restore with online IRT.
     */
    public function test_native_online_irt_backup_restore(): void {
        $this->native_roundtrip('irt');
    }

    /**
     * Run a native roundtrip for the selected algorithm.
     *
     * @param string $selection Question selection algorithm.
     */
    private function native_roundtrip(string $selection): void {
        global $DB, $CFG, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        [$source, $activity, $studentid, $pending] = $this->played_alone($selection);
        $target = $this->getDataGenerator()->create_course();
        $bc = $rc = $file = null;
        try {
            $bc = new \backup_controller(
                \backup::TYPE_1ACTIVITY,
                $activity->cmid,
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
            $this->assertSame((string)$studentid, (string)$xml->mmogame->participantusers->participantuser->userid);
            $entryid = $DB->get_field('mmogame_anagram_attempts', 'queryid', ['attemptkey' => $pending['attemptkey']]);
            $this->assertSame((string)$entryid, (string)$xml->mmogame->participantquestions->participantquestion->entryid);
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
            $this->assertSame('anagram', $game->type);
            $this->assertSame('alone', $game->mode);
            $this->assertEquals(0, $game->enabled);
            $this->assertSame($selection, $game->selection);
            $scope = ['mmogameid' => $game->id];
            $this->assertEquals($selection === 'irt' ? 1 : 0, $DB->count_records('mmogame_as_irt', $scope));
            $actor = $DB->get_record('mmogame_aa_users', $scope, '*', MUST_EXIST);
            $this->assertEquals($studentid, $actor->instanceid);
            $this->assertEquals(0, $actor->sessionexpires);
            $this->assertEquals(1, $DB->get_field('mmogame_aa_grades', 'grade', $scope));
            $rows = array_values($DB->get_records('mmogame_anagram_attempts', $scope, 'id ASC'));
            $this->assertCount(3, $rows);
            $this->assertSame(['λομή', 'μήλο', null], array_column($rows, 'useranswer'));
            $this->assertSame($pending['letters'], json_decode($rows[2]->layout)->letters);
            $this->assertNotSame($pending['attemptkey'], $rows[2]->attemptkey);
            foreach ($rows as $row) {
                $this->assertEquals($actor->id, $row->auserid);
                $this->assertTrue($DB->record_exists('question_versions', [
                    'questionbankentryid' => $row->queryid, 'questionid' => json_decode($row->layout)->version,
                ]));
            }
            $this->assertFalse($DB->record_exists('mmogame_quiz_attempts', $scope));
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

    /**
     * The common privacy preflight and approved context erasure use the Anagram store.
     */
    public function test_private_scope_cleanup(): void {
        global $DB;
        [$game, $activity, $studentid] = $this->played_alone('heuristic');
        $context = \core\context\module::instance($activity->cmid);
        $scope = ['mmogameid' => $game->get_id()];
        $preflight = \mod_mmogame\privacy\erasure_preflight::inspect($context, 'account', $studentid);
        $this->assertSame(3, $preflight['direct_counts']['mmogame_anagram_attempts']);
        $this->assertSame(0, $preflight['foreign_or_orphan_reference_count']);
        $this->assertFalse($preflight['deletion_permitted']);
        \mod_mmogame\privacy\provider::delete_data_for_all_users_in_context($context);
        foreach (['mmogame_anagram_attempts', 'mmogame_aa_grades', 'mmogame_aa_users', 'mmogame_aa_stats'] as $table) {
            $this->assertFalse($DB->record_exists($table, $scope));
        }
        $this->assertTrue($DB->record_exists('mmogame', ['id' => $activity->id]));
    }

    /**
     * A partial race may only back up settings. The parent cannot export a pupil's answer from one seat.
     */
    public function test_race_participant_boundaries(): void {
        global $DB, $USER;
        [$game, $keys, $activity] = $this->fixture(['μήλο'], 2, 'heuristic', 'splitrace');
        $game->update_state(1);
        $players = $this->boards($keys)['players'];
        $this->boards($keys, [$this->move($players[0]['attempts'][0])]);
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $activity->id]);
        $context = \core\context\module::instance($activity->cmid);
        $export = \mod_mmogame\privacy\account_export::collect($context, (int)$USER->id);
        foreach ($export['actors'] as $actor) {
            $this->assertSame('shared_or_ambiguous', $actor['attribution']);
            $this->assertSame(1, $actor['record_counts']['anagram_attempts']);
            $this->assertArrayNotHasKey('anagram_attempts', $actor);
        }
        $this->assertSame('splitrace', settings::project($game->get_rgame(), false)->mode);
        $this->expectException(\LogicException::class);
        participant_backup::backup($activity->id, $activity->cmid);
    }

    /**
     * One malformed legacy row must leave the entire source batch untouched.
     */
    public function test_atomic_migration(): void {
        global $DB;
        [$game, $keys] = $this->fixture(['μήλο'], 2, 'heuristic', 'splitrace');
        $game->update_state(1);
        $this->boards($keys);
        $scope = ['mmogameid' => $game->get_id()];
        $old = array_values($DB->get_records('mmogame_anagram_attempts', $scope, 'id'));
        $old[1]->layout = '1,2,3';
        foreach ($old as $row) {
            $DB->insert_record('mmogame_quiz_attempts', $row);
        }
        $DB->delete_records('mmogame_anagram_attempts', $scope);
        try {
            \mmogametype_anagram\local\legacy_attempts::migrate();
            $this->fail('Invalid legacy layout migrated');
        } catch (\LogicException $e) {
            $this->assertSame(2, $DB->count_records('mmogame_quiz_attempts', $scope));
            $this->assertFalse($DB->record_exists('mmogame_anagram_attempts', $scope));
        }
    }

    /**
     * Create an action from a visible, seat-specific rack.
     *
     * @param array $data Current response.
     * @param int $seat Acting seat.
     * @param string $action Action name.
     * @param int $tile Station tile if picking.
     * @return array
     */
    private function event_for(array $data, int $seat, string $action, int $tile = -1): array {
        return [
            'slot' => $seat,
            'attemptkey' => $data['players'][$seat]['attempts'][0]['attemptkey'],
            'action' => $action,
            'tile' => $tile,
        ];
    }

    /**
     * Send a batch through both request and response validation.
     *
     * @param array $keys Session keys.
     * @param array $data Last response.
     * @param array $actions Ordered input.
     * @return array
     */
    private function cooperate(array $keys, array $data, array $actions): array {
        $revision = $data['teamrace']['revision'] ?? $data['coop']['revision'];
        $raw = send_moves_coop::execute($keys, $revision, $actions);
        return external_api::clean_returnvalue(send_moves_coop::execute_returns(), $raw);
    }

    /**
     * Match each occurrence in a known word to a unique tile across all seats.
     *
     * @param array $data Word response.
     * @param string $target Expected answer.
     * @param int|null $side One team in a race or all players in Split Coop.
     * @return array
     */
    private function cooperative_solution(array $data, string $target, ?int $side = null): array {
        $available = [];
        foreach ($data['players'] as $seat => $player) {
            if ($side !== null && $seat % 2 !== $side) {
                continue;
            }
            $rack = $player['attempts'][0];
            $this->assertNotEmpty(preg_grep('/\p{L}/u', $rack['letters']));
            foreach ($rack['tileids'] as $i => $tile) {
                $available[$rack['letters'][$i]][] = $this->event_for($data, $seat, 'pick', $tile);
            }
        }
        $events = [];
        foreach (puzzle::letters($target) as $letter) {
            $events[] = array_shift($available[$letter]);
        }
        $this->assertCount(count($events), array_unique(array_column($events, 'tile')));
        return $events;
    }

    /**
     * A partial mistake must survive a refresh, a retry must not disclose a solution or inflate the score.
     */
    public function test_cooperative_word(): void {
        global $DB;
        [$game, $keys] = $this->fixture(['ΘΑΛΑΣΣΑ'], 2, 'irt', 'splitcoop');
        $game->update_state(1);
        $data = $this->boards($keys);
        $this->assertSame(0, $data['teamscore']);
        $this->assertSame([4, 3], array_map(static fn($p) => count($p['attempts'][0]['letters']), $data['players']));
        $events = $this->cooperative_solution($data, 'ΘΑΛΑΣΣΑ');
        $wrong = $this->cooperate($keys, $data, array_reverse($events));
        $this->assertSame(1, $wrong['coop']['mistakes']);
        $this->assertSame('', $wrong['coop']['solution']);
        $this->assertSame('', $wrong['coop']['token']);
        $this->assertSame([], $wrong['coop']['order']);
        $partial = $this->cooperate($keys, $wrong, array_slice($events, 0, 3));
        $this->assertSame($partial, $this->boards($keys));
        $this->assertSame(10, $partial['coop']['revision']);
        $done = $this->cooperate($keys, $partial, array_slice($events, 3));
        $this->assertSame('ΘΑΛΑΣΣΑ', $done['coop']['solution']);
        $this->assertFalse($done['coop']['skipped']);
        $this->assertSame(1, $done['teamscore']);
        $this->assertSame([0, 0], array_column($done['players'], 'grade'));
        $this->assertSame($done, $this->boards($keys));
        $this->assertSame(0, $DB->count_records('mmogame_aa_stats', ['mmogameid' => $game->get_id()]));
        foreach ($DB->get_records('mmogame_anagram_attempts') as $row) {
            $this->assertNull($row->theta);
            $this->assertNull($row->grade);
            $this->assertNull($row->iscorrect);
        }
        $next = get_attempts_split::execute($keys, [], $done['coop']['token']);
        $this->assertSame(1, $next['teamscore']);
        $this->assertSame(2, $next['coop']['number']);
        $this->assertCount(3, $next['players'][0]['attempts'][0]['letters']);
        $this->expectException(\invalid_parameter_exception::class);
        get_attempts_split::execute($keys, [], $done['coop']['token']);
    }

    /**
     * Reject another player's tile, duplicate picks, stale writes and invalid actions atomically.
     */
    public function test_cooperative_ownership(): void {
        [$game, $keys] = $this->fixture(['μήλο'], 2, 'heuristic', 'splitcoop');
        $game->update_state(1);
        $data = $this->boards($keys);
        $one = $this->event_for($data, 0, 'pick', 0);
        $two = $this->event_for($data, 1, 'pick', 1);
        $badkey = $two;
        $badkey['attemptkey'] = $one['attemptkey'];
        $cases = [
            [$this->event_for($data, 1, 'pick', 0)],
            [$one, $one],
            [$one, $badkey],
            [$one, $this->event_for($data, 1, 'undo')],
            [$this->event_for($data, 0, 'pick', 10)],
            [$this->event_for($data, 0, 'vote'), $this->event_for($data, 0, 'vote')],
            [$this->event_for($data, 1, 'pass')],
        ];
        foreach ($cases as $invalid) {
            try {
                $this->cooperate($keys, $data, $invalid);
                $this->fail('Invalid action accepted');
            } catch (\invalid_parameter_exception $e) {
                $this->assertSame($data, $this->boards($keys));
            }
        }
        $partial = $this->cooperate($keys, $data, [$one, $two, $this->event_for($data, 0, 'undo')]);
        $this->assertSame([1], $partial['coop']['order']);
        try {
            $this->cooperate($keys, $data, [$one]);
            $this->fail('Stale action accepted');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame($partial, $this->boards($keys));
        }
        $this->expectException(\moodle_exception::class);
        $this->boards($keys, [$this->move($data['players'][0]['attempts'][0], 0, '')]);
    }

    /**
     * A pass needs all seats. Voting is reversible, and a new pick invalidates previous votes.
     */
    public function test_cooperative_votes(): void {
        [$game, $keys] = $this->fixture(['μήλο', 'άλλα'], 3, 'heuristic', 'splitcoop');
        $game->update_state(1);
        $data = $this->boards($keys);
        $votes = [];
        foreach ($keys as $seat => $key) {
            $votes[] = $this->event_for($data, $seat, 'vote');
        }
        $voted = $this->cooperate($keys, $data, [$votes[0], $votes[2]]);
        $this->assertSame([0, 2], $voted['coop']['votes']);
        $this->assertSame('', $voted['coop']['solution']);
        $this->assertSame($voted, $this->boards($keys));
        $again = $this->cooperate($keys, $voted, [$this->event_for($data, 0, 'unvote')]);
        $this->assertSame([2], $again['coop']['votes']);
        $edited = $this->cooperate($keys, $again, [$this->event_for($data, 0, 'pick', 0)]);
        $this->assertSame([], $edited['coop']['votes']);
        $end = $this->cooperate($keys, $edited, $votes);
        $this->assertTrue($end['coop']['skipped']);
        $this->assertSame(0, $end['teamscore']);
        $this->assertContains($end['coop']['solution'], ['μήλο', 'άλλα']);
        $next = get_attempts_split::execute($keys, [], $end['coop']['token']);
        $other = $end['coop']['solution'] === 'μήλο' ? 'άλλα' : 'μήλο';
        $this->assertCount(4, $this->cooperative_solution($next, $other));
        $this->expectException(\invalid_parameter_exception::class);
        $this->cooperate($keys, $next, $votes);
    }

    /**
     * Count actual Unicode letters for eight seats. A shorter rack request cannot erase an open word.
     */
    public function test_cooperative_roster(): void {
        [$game, $keys] = $this->fixture(['ΑΒ ΓΔ ΕΖ Η', 'ΑΒ ΓΔ ΕΖ ΗΘ'], 8, 'heuristic', 'splitcoop');
        $game->update_state(1);
        $data = $this->boards($keys);
        $this->assertSame(1, $data['countqueries']);
        $events = $this->cooperative_solution($data, 'ΑΒ ΓΔ ΕΖ ΗΘ');
        $first = $this->cooperate($keys, $data, [array_shift($events)]);
        $this->assertSame(8, $this->boards(array_slice($keys, 0, 3))['required']);
        $this->assertSame($first, $this->boards($keys));
        $end = $this->cooperate($keys, $first, $events);
        $this->assertSame(1, $end['teamscore']);
        $this->assertSame(2, $this->boards(array_slice($keys, 0, 3))['countqueries']);
        $this->expectException(\invalid_parameter_exception::class);
        $this->boards(array_reverse($keys));
    }

    /**
     * Changing the requested size must not delete an otherwise valid word.
     */
    public function test_cooperative_short_bank(): void {
        [$game, $keys] = $this->fixture(['Α Β'], 3, 'heuristic', 'splitcoop');
        $game->update_state(1);
        $this->assertArrayNotHasKey('coop', $this->boards($keys));
        $pair = array_slice($keys, 0, 2);
        $open = $this->boards($pair);
        $this->assertSame(2, $this->boards($keys)['required']);
        $this->assertSame($open, $this->boards($pair));
        $this->expectException(\invalid_parameter_exception::class);
        $this->boards([$keys[0]]);
    }

    /**
     * Keep unfinished answers on pause and isolate each period and its team score.
     */
    public function test_cooperative_periods(): void {
        [$game, $keys, $activity] = $this->fixture(['ποδήλατο'], 3, 'heuristic', 'splitcoop');
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $start = $this->boards($keys);
        $events = $this->cooperative_solution($start, 'ποδήλατο');
        $partial = $this->cooperate($keys, $start, [array_shift($events)]);
        legacy_teacher::apply($activity->cmid, ['prevstate']);
        $paused = $this->cooperate($keys, $partial, $events);
        $this->assertArrayNotHasKey('coop', $paused);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $this->assertSame($partial, $this->boards($keys));
        $this->assertSame(1, $this->cooperate($keys, $partial, $events)['teamscore']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $this->assertSame(1, $this->boards($keys)['teamscore']);
        legacy_teacher::apply($activity->cmid, ['nextnumgame']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $fresh = $this->boards($keys);
        $this->assertSame(0, $fresh['teamscore']);
        $this->assertSame(1, $fresh['coop']['number']);
        $this->expectException(\invalid_parameter_exception::class);
        $this->cooperate($keys, $fresh, $events);
    }

    /**
     * Cooperative input and results cannot cross stations or appear in an individual backup.
     */
    public function test_cooperative_isolation(): void {
        global $DB, $USER;
        [$game, $keys, $activity] = $this->fixture(['μήλο'], 2, 'heuristic', 'splitcoop');
        $game->update_state(1);
        $start = $this->boards($keys);
        $events = $this->cooperative_solution($start, 'μήλο');
        $this->assertSame(1, $this->cooperate($keys, $start, $events)['teamscore']);
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $activity->course, 'student');
        $this->setUser($student);
        $other = start_sessions::execute($activity->id, 'moodle', (string)$student->id, 2, 2, 4)['sessionkeys'];
        $fresh = $this->boards($other);
        $this->assertSame(0, $fresh['teamscore']);
        try {
            $this->cooperate($other, $fresh, $events);
            $this->fail('Accepted moves from another station');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame($fresh, $this->boards($other));
        }
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $activity->id]);
        $context = \core\context\module::instance($activity->cmid);
        $export = \mod_mmogame\privacy\account_export::collect($context, (int)$USER->id);
        foreach ($export['actors'] as $actor) {
            $this->assertSame('shared_or_ambiguous', $actor['attribution']);
            $this->assertArrayNotHasKey('anagram_attempts', $actor);
        }
        $this->setAdminUser();
        $this->assertSame('splitcoop', settings::project($game->get_rgame(), false)->mode);
        $this->expectException(\LogicException::class);
        participant_backup::backup($activity->id, $activity->cmid);
    }

    /**
     * Every action rechecks the bank version. Only uncompleted words are retired.
     */
    public function test_cooperative_withdrawal(): void {
        global $DB;
        [$game, $keys] = $this->fixture(['μήλο', 'μήλο', 'Α'], 2, 'heuristic', 'splitcoop');
        $game->update_state(1);
        $start = $this->boards($keys);
        $this->assertSame(2, $start['countqueries']);
        $events = $this->cooperative_solution($start, 'μήλο');
        $first = array_shift($events);
        $partial = $this->cooperate($keys, $start, [$first]);
        $this->assertSame(2, $partial['countqueries']);
        $table = 'mmogame_anagram_attempts';
        $id = $DB->get_field($table, 'queryid', ['attemptkey' => $first['attemptkey']], MUST_EXIST);
        $DB->set_field('question_versions', 'status', 'draft', ['questionbankentryid' => $id]);
        try {
            $this->cooperate($keys, $partial, $events);
            $this->fail('A withdrawn question was graded');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame(0, $DB->count_records_select($table, 'timeanswer > 0'));
        }
        $replacement = $this->boards($keys);
        $this->assertSame(1, $replacement['countqueries']);
        $this->assertSame([], $replacement['coop']['order']);
        $this->assertSame(2, $DB->count_records($table));
        $new = $this->cooperative_solution($replacement, 'μήλο');
        $this->assertSame(1, $this->cooperate($keys, $replacement, $new)['teamscore']);
        $id = $DB->get_field($table, 'queryid', ['attemptkey' => $new[0]['attemptkey']], MUST_EXIST);
        $DB->set_field('question_versions', 'status', 'draft', ['questionbankentryid' => $id]);
        $empty = $this->boards($keys);
        $this->assertArrayNotHasKey('coop', $empty);
        $this->assertSame(1, $empty['teamscore']);
        $this->assertSame(2, $DB->count_records($table));
    }

    /**
     * A cooperative write must not be interpreted as a complete answer on a competitive station.
     */
    public function test_cooperative_endpoint_boundary(): void {
        [$game, $keys] = $this->fixture(['μήλο'], 2, 'heuristic', 'splitrace');
        $game->update_state(1);
        $race = $this->boards($keys);
        try {
            send_moves_coop::execute($keys, 0, [$this->event_for($race, 0, 'vote')]);
            $this->fail('A cooperative input was accepted by Split Race');
        } catch (\moodle_exception $e) {
            $this->assertSame('collaborationaccessdenied', $e->errorcode);
        }
        $this->assertSame($race, $this->boards($keys));
    }

    /**
     * Restoring a two-seat default is safe. A one-seat setting cannot open a cooperative puzzle.
     */
    public function test_cooperative_layout(): void {
        $provider = type_registry::get('anagram');
        $game = (object)['mode' => 'splitcoop', 'modeparams' => '{"splitx":2,"splity":1}'];
        $this->assertSame($game->modeparams, $provider->portable_params($game));
        $this->expectException(\LogicException::class);
        $game->modeparams = '{"splitx":1,"splity":1}';
        $provider->portable_params($game);
    }

    /**
     * Exactly one attempt key and rack may be active at any time before the team finishes.
     *
     * @param array $data Cleaned station response.
     * @param int $seat Expected active seat.
     * @param int $turns Completed turns.
     * @return array Playable rack.
     */
    private function relay_rack(array $data, int $seat, int $turns): array {
        $this->assertSame($seat, $data['relay']['seat']);
        $this->assertSame($turns, $data['relay']['done']);
        $this->assertSame('', $data['relay']['solution']);
        $this->assertSame('', $data['relay']['token']);
        foreach ($data['players'] as $i => $player) {
            $this->assertCount($i === $seat ? 1 : 0, $player['attempts']);
            $this->assertSame('', $player['solution']);
        }
        return $data['players'][$seat]['attempts'][0];
    }

    /**
     * Wrong answers and passes hand over the same word. A late solve starts the next word at the next seat.
     */
    public function test_relay_handover_and_score(): void {
        global $DB;
        [$game, $keys] = $this->fixture(['άλλα'], 4, 'irt', 'splitrelay');
        $game->update_state(1);
        $start = $this->boards($keys);
        $this->assertSame(0, $start['teamscore']);
        $first = $this->relay_rack($start, 0, 0);
        $wrong = $this->boards($keys, [$this->move($first, 0, 'αλλά')]);
        $this->assertSame('missed', $wrong['relay']['last']);
        $second = $this->relay_rack($wrong, 1, 1);
        $this->assertSame($first['letters'], $second['letters']);
        $this->assertNotSame($first['attemptkey'], $second['attemptkey']);
        $passed = $this->boards($keys, [$this->move($second, 1, '')]);
        $this->assertSame('passed', $passed['relay']['last']);
        $this->assertSame($passed, $this->boards($keys));
        $third = $this->relay_rack($passed, 2, 2);
        $done = $this->boards($keys, [$this->move($third, 2, 'άλλα')]);
        $this->assertSame('correct', $done['relay']['last']);
        $this->assertSame('άλλα', $done['relay']['solution']);
        $this->assertSame(1, $done['teamscore']);
        $this->assertSame([0, 0, 0, 0], array_column($done['players'], 'grade'));
        $this->assertSame([[], [], [], []], array_column($done['players'], 'attempts'));
        $this->assertSame($done, $this->boards($keys));
        $this->assertSame(0, $DB->count_records('mmogame_aa_stats', ['mmogameid' => $game->get_id()]));
        foreach ($DB->get_records('mmogame_anagram_attempts') as $row) {
            $this->assertNull($row->iscorrect);
            $this->assertNull($row->theta);
            $this->assertNull($row->grade);
            $this->assertNull($row->useranswer);
            $this->assertGreaterThan(0, (int)$row->timeanswer);
        }
        $next = get_attempts_split::execute($keys, [], $done['relay']['token']);
        $this->assertSame(2, $next['relay']['number']);
        $fourth = $this->relay_rack($next, 3, 0);
        $end = $this->boards($keys, [$this->move($fourth, 3, 'άλλα')]);
        $this->assertSame(2, $end['teamscore']);
        $this->assertSame(0, $end['relay']['seat']);
        $this->expectException(\invalid_parameter_exception::class);
        get_attempts_split::execute($keys, [], $done['relay']['token']);
    }

    /**
     * Eight players can pass a two-letter word around the entire table without early disclosure.
     */
    public function test_relay_last_turn(): void {
        [$game, $keys] = $this->fixture(['ΑΒ'], 8, 'heuristic', 'splitrelay');
        $game->update_state(1);
        $data = $this->boards($keys);
        for ($i = 0; $i < 8; $i++) {
            $rack = $this->relay_rack($data, $i, $i);
            $data = $this->boards($keys, [$this->move($rack, $i, $i % 2 ? 'ΒΑ' : '')]);
        }
        $this->assertSame(8, $data['relay']['done']);
        $this->assertSame(0, $data['relay']['seat']);
        $this->assertSame(0, $data['teamscore']);
        $this->assertSame('ΑΒ', $data['relay']['solution']);
        $next = get_attempts_split::execute($keys, [], $data['relay']['token']);
        for ($i = 0; $i < 8; $i++) {
            $rack = $this->relay_rack($next, $i, $i);
            $next = $this->boards($keys, [$this->move($rack, $i, $i === 7 ? 'ΑΒ' : '')]);
        }
        $this->assertSame(1, $next['teamscore']);
        $this->assertSame('correct', $next['relay']['last']);
        $this->assertSame(0, $next['relay']['seat']);
    }

    /**
     * A stale key, a false slot or two simultaneous players must never consume the next turn.
     */
    public function test_relay_reject_invalid_actions(): void {
        global $DB;
        [$game, $keys] = $this->fixture(['μήλο'], 2, 'heuristic', 'splitrelay');
        $game->update_state(1);
        $data = $this->boards($keys);
        $rack = $this->relay_rack($data, 0, 0);
        $first = $this->move($rack, 0);
        $other = $this->move($rack, 1);
        $rows = array_values($DB->get_records('mmogame_anagram_attempts', null, 'id'));
        $other['attemptkey'] = $rows[1]->attemptkey;
        $bad = $first;
        $bad['order'][0] = $bad['order'][1];
        $fakepass = $first;
        $fakepass['skip'] = true;
        foreach ([[$other], [$first, $other], [$bad], [$fakepass]] as $batch) {
            try {
                $this->boards($keys, $batch);
                $this->fail('Invalid relay batch accepted');
            } catch (\invalid_parameter_exception $e) {
                $this->assertSame($data, $this->boards($keys));
            }
        }
        $handed = $this->boards($keys, [$this->move($rack, 0, '')]);
        $this->relay_rack($handed, 1, 1);
        try {
            $this->boards($keys, [$first]);
            $this->fail('Expired turn replayed');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame($handed, $this->boards($keys));
        }
        $done = $this->boards($keys, [$other]);
        $this->assertSame(1, $done['teamscore']);
        try {
            $this->boards($keys, [$other]);
            $this->fail('Second point awarded');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame($done, $this->boards($keys));
        }
        $next = get_attempts_split::execute($keys, [], $done['relay']['token']);
        $this->assertSame(0, $next['relay']['seat']);
        $this->expectException(\invalid_parameter_exception::class);
        $this->boards($keys, [$first]);
    }

    /**
     * Pause, resume, results and a new period are independent of turn advancement.
     */
    public function test_relay_periods_and_roster(): void {
        [$game, $keys, $activity] = $this->fixture(['μήλο'], 3, 'heuristic', 'splitrelay');
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $rack = $this->relay_rack($this->boards($keys), 0, 0);
        $b = $this->boards($keys, [$this->move($rack, 0, '')]);
        $move = $this->move($this->relay_rack($b, 1, 1), 1);
        $pair = array_slice($keys, 0, 2);
        $this->assertSame(3, $this->boards($pair)['required']);
        legacy_teacher::apply($activity->cmid, ['prevstate']);
        $this->assertArrayNotHasKey('relay', $this->boards($keys, [$move]));
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $this->assertSame($b, $this->boards($keys));
        $this->assertSame(1, $this->boards($keys, [$move])['teamscore']);
        $short = $this->boards($pair);
        $this->relay_rack($short, 0, 0);
        $this->assertSame(2, $short['relay']['number']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $this->assertSame(1, $this->boards($pair)['teamscore']);
        legacy_teacher::apply($activity->cmid, ['nextnumgame']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $fresh = $this->boards($keys);
        $this->assertSame(0, $fresh['teamscore']);
        $this->assertSame(1, $fresh['relay']['number']);
        $this->relay_rack($fresh, 0, 0);
        $this->expectException(\invalid_parameter_exception::class);
        $this->boards([$keys[0]]);
    }

    /**
     * A second station cannot reuse any attempt key or score. Backup transfers only activity settings.
     */
    public function test_relay_station_boundaries(): void {
        global $DB, $USER;
        [$game, $keys, $activity] = $this->fixture(['μήλο'], 2, 'heuristic', 'splitrelay');
        $game->update_state(1);
        $start = $this->boards($keys);
        $first = $this->move($this->relay_rack($start, 0, 0));
        $done = $this->boards($keys, [$first]);
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $activity->course, 'student');
        $this->setUser($student);
        $other = start_sessions::execute($activity->id, 'moodle', (string)$student->id, 2, 2, 4)['sessionkeys'];
        $fresh = $this->boards($other);
        $this->assertSame(0, $fresh['teamscore']);
        try {
            $this->boards($other, [$first]);
            $this->fail('Another station used a foreign key');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame($fresh, $this->boards($other));
        }
        try {
            get_attempts_split::execute($other, [], $done['relay']['token']);
            $this->fail('Another station advanced the word');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame($fresh, $this->boards($other));
        }
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $activity->id]);
        $context = \core\context\module::instance($activity->cmid);
        $export = \mod_mmogame\privacy\account_export::collect($context, (int)$USER->id);
        foreach ($export['actors'] as $actor) {
            $this->assertSame('shared_or_ambiguous', $actor['attribution']);
            $this->assertArrayNotHasKey('anagram_attempts', $actor);
        }
        $this->setAdminUser();
        $this->assertSame('splitrelay', settings::project($game->get_rgame(), false)->mode);
        $this->expectException(\LogicException::class);
        participant_backup::backup($activity->id, $activity->cmid);
    }

    /**
     * Retire withdrawn questions, preserving the active seat while issuing a fresh key.
     */
    public function test_relay_withdrawal(): void {
        global $DB;
        [$game, $keys] = $this->fixture(['μήλο', 'μήλο'], 2, 'heuristic', 'splitrelay');
        $game->update_state(1);
        $rack = $this->relay_rack($this->boards($keys), 0, 0);
        $turn = $this->boards($keys, [$this->move($rack, 0, '')]);
        $other = $this->relay_rack($turn, 1, 1);
        $query = $DB->get_field('mmogame_anagram_attempts', 'queryid', ['attemptkey' => $other['attemptkey']], MUST_EXIST);
        $DB->set_field('question_versions', 'status', 'draft', ['questionbankentryid' => $query]);
        try {
            $this->boards($keys, [$this->move($other, 1)]);
            $this->fail('A withdrawn word was graded');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame(0, $DB->count_records_select('mmogame_anagram_attempts', 'timeanswer > 0'));
        }
        $fresh = $this->boards($keys);
        $this->assertSame(1, $fresh['countqueries']);
        $this->assertNotSame($other['attemptkey'], $this->relay_rack($fresh, 1, 0)['attemptkey']);
        $scope = ['mmogameid' => $game->get_id(), 'numgame' => 1];
        $remaining = $DB->get_field('mmogame_anagram_attempts', 'queryid', $scope, IGNORE_MULTIPLE);
        $DB->set_field('question_versions', 'status', 'draft', ['questionbankentryid' => $remaining]);
        $none = $this->boards($keys);
        $this->assertArrayNotHasKey('relay', $none);
        $this->assertSame(0, $none['teamscore']);
    }

    /**
     * A full-credit alternative should be shown exactly as assembled, without disclosing any other answers.
     */
    public function test_relay_alternative(): void {
        global $DB;
        [$game, $keys] = $this->fixture(['άλλα'], 2, 'heuristic', 'splitrelay');
        $game->update_state(1);
        $first = $this->relay_rack($this->boards($keys), 0, 0);
        $scope = ['attemptkey' => $first['attemptkey']];
        $layout = $DB->get_field('mmogame_anagram_attempts', 'layout', $scope, MUST_EXIST);
        $question = json_decode($layout)->version;
        $partial = $DB->get_record('question_answers', ['question' => $question, 'fraction' => 0.5], '*', MUST_EXIST);
        $DB->update_record('question_answers', ['id' => $partial->id, 'answer' => 'αλλά', 'fraction' => 1.0]);
        $passed = $this->boards($keys, [$this->move($first, 0, '')]);
        $second = $this->relay_rack($passed, 1, 1);
        $done = $this->boards($keys, [$this->move($second, 1, 'αλλά')]);
        $this->assertSame('αλλά', $done['relay']['solution']);
        $this->assertSame(1, $done['teamscore']);
        $this->assertSame($done, $this->boards($keys));
    }

    /**
     * The per-tile cooperative endpoint may never modify a relay puzzle.
     */
    public function test_relay_endpoint_boundary(): void {
        [$game, $keys] = $this->fixture(['μήλο'], 2, 'heuristic', 'splitrelay');
        $game->update_state(1);
        $initial = $this->boards($keys);
        try {
            send_moves_coop::execute($keys, 0, [$this->event_for($initial, 0, 'pick', 0)]);
            $this->fail('Split Coop operation accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('collaborationaccessdenied', $e->errorcode);
        }
        try {
            $this->single($keys[0]);
            $this->fail('Individual endpoint accepted a shared game');
        } catch (\moodle_exception $e) {
            $this->assertSame('collaborationaccessdenied', $e->errorcode);
        }
        $this->assertSame($initial, $this->boards($keys));
        $provider = type_registry::get('anagram');
        $settings = (object)['mode' => 'splitrelay', 'modeparams' => '{"splitx":4,"splity":2}'];
        $this->assertSame($settings->modeparams, $provider->portable_params($settings));
        $this->expectException(\LogicException::class);
        $settings->modeparams = '{"splitx":1,"splity":1}';
        $provider->portable_params($settings);
    }

    /**
     * Prepare one independent proposal for each listed seat.
     *
     * @param array $data Current station response.
     * @param array $targets Desired words keyed by seat, empty string for a pass.
     * @return array
     */
    private function proposals(array $data, array $targets): array {
        $votes = [];
        foreach ($targets as $seat => $target) {
            $votes[] = $this->move($data['players'][$seat]['attempts'][0], $seat, $target);
        }
        return $votes;
    }

    /**
     * Keep votes sealed until all seats respond. Even a strong majority cannot close a ballot.
     */
    public function test_unanimity_discussion_and_resolution(): void {
        global $DB;
        [$game, $keys] = $this->fixture(['άλλα'], 3, 'irt', 'unanimity');
        $game->update_state(1);
        $start = $this->boards($keys);
        $this->assertSame(1, $start['unanimity']['round']);
        $this->assertSame(0, $start['unanimity']['done']);
        $votes = $this->proposals($start, ['άλλα', 'άλλα', 'αλλά']);
        $waiting = $this->boards($keys, array_slice($votes, 0, 2));
        $this->assertSame(2, $waiting['unanimity']['done']);
        $this->assertSame([], $waiting['unanimity']['proposals']);
        $this->assertSame('', $waiting['unanimity']['answer']);
        $this->assertSame('', $waiting['unanimity']['solution']);
        $this->assertSame(['voted', 'voted', ''], array_column($waiting['players'], 'result'));
        $this->assertSame([], $waiting['players'][0]['attempts']);
        $this->assertSame($start['players'][2], $waiting['players'][2]);
        $this->assertSame($waiting, $this->boards($keys));
        $review = $this->boards($keys, [$votes[2]]);
        $vote = $review['unanimity'];
        $this->assertSame(2, $vote['round']);
        $this->assertSame(0, $vote['done']);
        $this->assertSame(0, $review['teamscore']);
        $this->assertSame('', $vote['token']);
        $this->assertSame('', $vote['result']);
        $this->assertSame('', $vote['solution']);
        $this->assertSame(['άλλα', 'άλλα', 'αλλά'], array_column($vote['proposals'], 'word'));
        $this->assertSame(array_column($votes, 'order'), array_column($vote['proposals'], 'order'));
        foreach ($review['players'] as $seat => $player) {
            $board = $player['attempts'][0];
            $this->assertSame($start['players'][0]['attempts'][0]['letters'], $board['letters']);
            $this->assertNotSame($votes[$seat]['attemptkey'], $board['attemptkey']);
        }
        $this->assertSame(3, $DB->count_records('mmogame_anagram_attempts', ['timeanswer' => 0]));
        $this->assertSame($review, $this->boards($keys));
        $new = $this->proposals($review, ['άλλα', 'άλλα', 'άλλα']);
        // Swap the two lambdas. These are different tile permutations of the same Greek word.
        $order = $new[2]['order'];
        $new[2]['order'] = [$order[0], $order[2], $order[1], $order[3]];
        $end = $this->boards($keys, array_reverse($new));
        $this->assertSame('correct', $end['unanimity']['result']);
        $this->assertSame('άλλα', $end['unanimity']['solution']);
        $this->assertSame(1, $end['teamscore']);
        $this->assertSame([0, 0, 0], array_column($end['players'], 'grade'));
        $this->assertSame([[], [], []], array_column($end['players'], 'attempts'));
        $this->assertSame($end, $this->boards($keys));
        $this->assertSame(0, $DB->count_records('mmogame_aa_stats', ['mmogameid' => $game->get_id()]));
        foreach ($DB->get_records('mmogame_anagram_attempts') as $row) {
            $this->assertNull($row->iscorrect);
            $this->assertNull($row->theta);
            $this->assertNull($row->grade);
            $this->assertNull($row->useranswer);
            $this->assertGreaterThan(0, (int)$row->timeanswer);
            $this->assertSame([], json_decode($row->layout)->previous);
            $layout = json_decode($row->layout);
            // Only seat zero stores the final choice. Other layouts contain the initial empty slots.
            $this->assertSame($layout->result === 'correct' ? [] : [null, null, null], $layout->votes);
        }
        $next = get_attempts_split::execute($keys, [], $end['unanimity']['token']);
        $this->assertSame(2, $next['unanimity']['number']);
        $this->assertSame(1, $next['unanimity']['round']);
        $this->assertSame([], $next['unanimity']['proposals']);
        $this->assertSame(1, $next['teamscore']);
        $this->expectException(\invalid_parameter_exception::class);
        get_attempts_split::execute($keys, [], $end['unanimity']['token']);
    }

    /**
     * A pass is a vote, not an abstention. A wrong consensus and an agreed pass both earn zero.
     */
    public function test_unanimity_eight_players_and_pass(): void {
        [$game, $keys] = $this->fixture(['ΑΒ'], 8, 'heuristic', 'unanimity');
        $game->update_state(1);
        $start = $this->boards($keys);
        $targets = array_fill(0, 8, '');
        $targets[7] = 'ΑΒ';
        $review = $this->boards($keys, $this->proposals($start, $targets));
        $this->assertSame(2, $review['unanimity']['round']);
        $this->assertSame($targets, array_column($review['unanimity']['proposals'], 'word'));
        $this->assertSame('', $review['unanimity']['solution']);
        $again = $this->boards($keys, $this->proposals($review, array_reverse($targets)));
        $this->assertSame(3, $again['unanimity']['round']);
        $this->assertSame(array_reverse($targets), array_column($again['unanimity']['proposals'], 'word'));
        $passed = $this->boards($keys, $this->proposals($again, array_fill(0, 8, '')));
        $this->assertSame(0, $passed['teamscore']);
        $this->assertSame('skipped', $passed['unanimity']['result']);
        $this->assertSame('', $passed['unanimity']['answer']);
        $this->assertSame('ΑΒ', $passed['unanimity']['solution']);
        $next = get_attempts_split::execute($keys, [], $passed['unanimity']['token']);
        $wrong = $this->boards($keys, $this->proposals($next, array_fill(0, 8, 'ΒΑ')));
        $this->assertSame(0, $wrong['teamscore']);
        $this->assertSame('wrong', $wrong['unanimity']['result']);
        $this->assertSame('ΒΑ', $wrong['unanimity']['answer']);
        $this->assertSame('ΑΒ', $wrong['unanimity']['solution']);
        $this->assertSame($wrong, $this->boards($keys));
    }

    /**
     * Invalid, repeated and out-of-round moves cannot affect the ballot or the following word.
     *
     * @param string $mode Voting rule under test.
     */
    private function check_voting_atomicity_and_replay(string $mode): void {
        [$game, $keys] = $this->fixture(['μήλο'], 2, 'heuristic', $mode);
        $game->update_state(1);
        $start = $this->boards($keys);
        [$one, $two] = $this->proposals($start, ['μήλο', '']);
        $batches = [
            [$one, $one],
            [$one, ['order' => [0]] + $two],
            [$one, ['order' => [0, 1, 2, 2], 'skip' => false] + $two],
            [$one, ['attemptkey' => $one['attemptkey']] + $two],
        ];
        foreach ($batches as $invalid) {
            try {
                $this->boards($keys, $invalid);
                $this->fail('Invalid batch accepted');
            } catch (\invalid_parameter_exception $e) {
                $this->assertSame($start, $this->boards($keys));
            }
        }
        $waiting = $this->boards($keys, [$one]);
        try {
            $this->boards($keys, [$one]);
            $this->fail('Voted twice in the same ballot');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame($waiting, $this->boards($keys));
        }
        $review = $this->boards($keys, [$two]);
        $fresh = $this->proposals($review, ['μήλο', 'μήλο']);
        try {
            $this->boards($keys, [$fresh[0], $two]);
            $this->fail('Replayed an old vote after a disagreement');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame($review, $this->boards($keys));
        }
        $end = $this->boards($keys, $fresh);
        try {
            $this->boards($keys, $fresh);
            $this->fail('Voted again after closure');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame(1, $end['teamscore']);
            $this->assertSame($end, $this->boards($keys));
        }
    }

    /**
     * Preserve exact case when required. Otherwise the two Greek lowercase sigmas are equivalent.
     *
     * @param string $mode Voting rule under test.
     */
    private function check_voting_case_policy(string $mode): void {
        global $DB;
        [$game, $keys] = $this->fixture(['σος'], 2, 'heuristic', $mode);
        $game->update_state(1);
        $start = $this->boards($keys);
        $scope = ['attemptkey' => $start['players'][0]['attempts'][0]['attemptkey']];
        $layout = $DB->get_field('mmogame_anagram_attempts', 'layout', $scope, MUST_EXIST);
        $question = ['questionid' => json_decode($layout)->version];
        $DB->set_field('qtype_shortanswer_options', 'usecase', 1, $question);
        $review = $this->boards($keys, $this->proposals($start, ['σος', 'ςοσ']));
        $this->assertSame(2, $review[$mode]['round']);
        $DB->set_field('qtype_shortanswer_options', 'usecase', 0, $question);
        $end = $this->boards($keys, $this->proposals($review, ['σος', 'ςοσ']));
        $this->assertSame('correct', $end[$mode]['result']);
        $this->assertSame(1, $end['teamscore']);
    }

    /**
     * Different accepted words still require discussion. Display the exact alternative that won.
     *
     * @param string $mode Voting rule under test.
     */
    private function check_voting_alternatives(string $mode): void {
        global $DB;
        [$game, $keys] = $this->fixture(['άλλα'], 2, 'heuristic', $mode);
        $game->update_state(1);
        $start = $this->boards($keys);
        $scope = ['attemptkey' => $start['players'][0]['attempts'][0]['attemptkey']];
        $layout = $DB->get_field('mmogame_anagram_attempts', 'layout', $scope, MUST_EXIST);
        $question = json_decode($layout)->version;
        $partial = $DB->get_record('question_answers', ['question' => $question, 'fraction' => 0.5], '*', MUST_EXIST);
        $DB->update_record('question_answers', ['id' => $partial->id, 'answer' => 'αλλά', 'fraction' => 1.0]);
        $review = $this->boards($keys, $this->proposals($start, ['άλλα', 'αλλά']));
        $this->assertSame(2, $review[$mode]['round']);
        $this->assertSame('', $review[$mode]['solution']);
        $end = $this->boards($keys, $this->proposals($review, ['αλλά', 'αλλά']));
        $this->assertSame('αλλά', $end[$mode]['solution']);
        $this->assertSame('αλλά', $end[$mode]['answer']);
        $this->assertSame(1, $end['teamscore']);
    }

    /**
     * Pause, resume and period changes preserve only the correct station state.
     *
     * @param string $mode Voting rule under test.
     */
    private function check_voting_periods_and_roster(string $mode): void {
        [$game, $keys, $activity] = $this->fixture(['μήλο'], 3, 'heuristic', $mode);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $start = $this->boards($keys);
        $partial = $this->boards($keys, $this->proposals($start, [1 => 'μήλο']));
        $pair = array_slice($keys, 0, 2);
        $this->assertSame(3, $this->boards($pair)['required']);
        $rest = $this->proposals($partial, [0 => 'μήλο', 2 => 'μήλο']);
        legacy_teacher::apply($activity->cmid, ['prevstate']);
        $this->assertArrayNotHasKey($mode, $this->boards($keys, $rest));
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $this->assertSame($partial, $this->boards($keys));
        $this->assertSame(1, $this->boards($keys, $rest)['teamscore']);
        $this->assertSame(2, $this->boards($pair)[$mode]['number']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $result = $this->boards($pair);
        $this->assertSame(1, $result['teamscore']);
        $this->assertArrayNotHasKey($mode, $result);
        legacy_teacher::apply($activity->cmid, ['nextnumgame']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $fresh = $this->boards($keys);
        $this->assertSame(0, $fresh['teamscore']);
        $this->assertSame(1, $fresh[$mode]['number']);
        $this->assertSame(0, $fresh[$mode]['done']);
        $this->expectException(\invalid_parameter_exception::class);
        $this->boards([$keys[0]]);
    }

    /**
     * A proposal belongs to one station. Settings are portable, individual votes and scores are not.
     *
     * @param string $mode Voting rule under test.
     */
    private function check_voting_station_boundaries(string $mode): void {
        global $DB, $USER;
        [$game, $keys, $activity] = $this->fixture(['μήλο'], 2, 'heuristic', $mode);
        $game->update_state(1);
        $start = $this->boards($keys);
        $votes = $this->proposals($start, ['μήλο', 'μήλο']);
        $end = $this->boards($keys, $votes);
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $activity->course, 'student');
        $this->setUser($student);
        $other = start_sessions::execute($activity->id, 'moodle', (string)$USER->id, 2, 2, 4)['sessionkeys'];
        $fresh = $this->boards($other);
        $this->assertSame(0, $fresh['teamscore']);
        try {
            $this->boards($other, $votes);
            $this->fail('Another station accepted a foreign vote');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame($fresh, $this->boards($other));
        }
        try {
            get_attempts_split::execute($other, [], $end[$mode]['token']);
            $this->fail('Another station advanced the word');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame($fresh, $this->boards($other));
        }
        try {
            send_moves_coop::execute($other, 0, [$this->event_for($fresh, 0, 'pick', 0)]);
            $this->fail('Split Coop operation accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('collaborationaccessdenied', $e->errorcode);
        }
        $this->boards($other, $this->proposals($fresh, ['μήλο']));
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $activity->id]);
        $context = \core\context\module::instance($activity->cmid);
        $export = \mod_mmogame\privacy\account_export::collect($context, (int)$USER->id);
        $this->assertCount(2, $export['actors']);
        foreach ($export['actors'] as $actor) {
            $this->assertSame('shared_or_ambiguous', $actor['attribution']);
            $this->assertArrayNotHasKey('anagram_attempts', $actor);
        }
        $this->setAdminUser();
        $this->assertSame($mode, settings::project($game->get_rgame(), false)->mode);
        $provider = type_registry::get('anagram');
        $this->assertFalse($provider->permits_context_erasure($game->get_rgame(), true));
        $settings = (object)['mode' => $mode, 'modeparams' => '{"splitx":4,"splity":2}'];
        $this->assertSame($settings->modeparams, $provider->portable_params($settings));
        $this->expectException(\LogicException::class);
        participant_backup::backup($activity->id, $activity->cmid);
    }

    /**
     * Withdrawing a word during voting cannot expose its answer or score a stale proposal.
     *
     * @param string $mode Voting rule under test.
     */
    private function check_voting_withdrawal(string $mode): void {
        global $DB;
        [$game, $keys] = $this->fixture(['μήλο'], 2, 'heuristic', $mode);
        $game->update_state(1);
        $start = $this->boards($keys);
        [$one, $two] = $this->proposals($start, ['μήλο', 'μήλο']);
        $this->boards($keys, [$one]);
        $scope = ['attemptkey' => $one['attemptkey']];
        $query = $DB->get_field('mmogame_anagram_attempts', 'queryid', $scope, MUST_EXIST);
        $DB->set_field('question_versions', 'status', 'draft', ['questionbankentryid' => $query]);
        try {
            $this->boards($keys, [$two]);
            $this->fail('A withdrawn word was graded');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame(0, $DB->count_records_select('mmogame_anagram_attempts', 'timeanswer > 0'));
        }
        $empty = $this->boards($keys);
        $this->assertArrayNotHasKey($mode, $empty);
        $this->assertSame(0, $empty['countqueries']);
        $this->assertSame(0, $empty['teamscore']);
        $this->assertSame(0, $DB->count_records('mmogame_anagram_attempts', ['mmogameid' => $game->get_id()]));
    }

    /**
     * A winning bloc must still wait for every seat. The first seat can be in the minority.
     *
     * @param int $size Number of players.
     * @param int $threshold Matching proposals needed.
     */
    private function check_majority_threshold(int $size, int $threshold): void {
        global $DB;
        [$game, $keys] = $this->fixture(['άλλα'], $size, 'irt', 'majority');
        $game->update_state(1);
        $start = $this->boards($keys);
        $this->assertArrayNotHasKey('unanimity', $start);
        $this->assertSame($threshold, $start['majority']['threshold']);
        $this->assertSame(0, $start['majority']['support']);
        $words = array_merge(array_fill(0, $size - $threshold, ''), array_fill(0, $threshold, 'άλλα'));
        $votes = $this->proposals($start, $words);
        // Reorder repeated letters in the last seat. The group must agree on the word, not the tile IDs.
        $order = $votes[$size - 1]['order'];
        $votes[$size - 1]['order'] = [$order[0], $order[2], $order[1], $order[3]];
        $final = array_shift($votes);
        $partial = $this->boards($keys, array_reverse($votes));
        $this->assertSame($size - 1, $partial['majority']['done']);
        $this->assertSame(0, $partial['teamscore']);
        $this->assertSame(0, $partial['majority']['support']);
        $this->assertSame([], $partial['majority']['proposals']);
        foreach (['solution', 'answer', 'result', 'token'] as $field) {
            $this->assertSame('', $partial['majority'][$field]);
        }
        $this->assertSame($partial, $this->boards($keys));
        $end = $this->boards($keys, [$final]);
        $this->assertSame($threshold, $end['majority']['support']);
        $this->assertSame('correct', $end['majority']['result']);
        $this->assertSame('άλλα', $end['majority']['answer']);
        $this->assertSame('άλλα', $end['majority']['solution']);
        $this->assertSame(1, $end['teamscore']);
        $this->assertSame($end, $this->boards($keys));
        $this->assertSame(array_fill(0, $size, 0), array_column($end['players'], 'grade'));
        $scope = ['mmogameid' => $game->get_id()];
        $this->assertSame(0, $DB->count_records('mmogame_aa_stats', $scope));
        $this->assertSame($size, $DB->count_records('mmogame_anagram_attempts', $scope));
        foreach ($DB->get_records('mmogame_anagram_attempts', $scope) as $row) {
            $this->assertGreaterThan(0, (int)$row->timeanswer);
            $this->assertNull($row->iscorrect);
            $this->assertNull($row->grade);
            $this->assertNull($row->useranswer);
            $this->assertNull($row->theta);
        }
    }

    /**
     * Half the seats, even as the unique largest bloc, cannot decide the team answer.
     */
    public function test_majority_plurality_and_tie(): void {
        global $DB;
        [$game, $keys] = $this->fixture(['άλλα'], 4, 'heuristic', 'majority');
        $game->update_state(1);
        $start = $this->boards($keys);
        $proposals = ['άλλα', 'άλλα', 'αλλά', ''];
        $first = $this->proposals($start, $proposals);
        $review = $this->boards($keys, $first);
        $this->assertSame(2, $review['majority']['round']);
        $this->assertSame($proposals, array_column($review['majority']['proposals'], 'word'));
        $this->assertSame('', $review['majority']['solution']);
        $this->assertSame(0, $review['majority']['support']);
        $this->assertSame(0, $review['teamscore']);
        $second = $this->proposals($review, ['άλλα', 'άλλα', 'αλλά', 'αλλά']);
        $tie = $this->boards($keys, $second);
        $this->assertSame(3, $tie['majority']['round']);
        $this->assertSame(0, $tie['majority']['done']);
        $this->assertSame('', $tie['majority']['token']);
        $this->assertSame('', $tie['majority']['solution']);
        $this->assertSame(4, $DB->count_records('mmogame_anagram_attempts', ['timeanswer' => 0]));
        $this->assertSame($tie, $this->boards($keys));
        $new = $this->proposals($tie, ['αλλά', 'άλλα', 'άλλα', 'άλλα']);
        try {
            $this->boards($keys, [$new[0], $second[1]]);
            $this->fail('A tie allowed reuse of a stale vote');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame($tie, $this->boards($keys));
        }
        $end = $this->boards($keys, $new);
        $this->assertSame('correct', $end['majority']['result']);
        $this->assertSame(3, $end['majority']['support']);
        $this->assertSame(1, $end['teamscore']);
        $this->assertSame([], $end['majority']['proposals']);
        $layout = $DB->get_field('mmogame_anagram_attempts', 'layout', ['attemptkey' => $new[0]['attemptkey']], MUST_EXIST);
        $this->assertSame([], json_decode($layout)->votes);
        $this->assertSame([], json_decode($layout)->previous);
        $next = get_attempts_split::execute($keys, [], $end['majority']['token']);
        $this->assertSame(2, $next['majority']['number']);
        $this->assertSame(1, $next['majority']['round']);
        $this->assertSame(0, $next['majority']['support']);
        $this->assertSame(1, $next['teamscore']);
        $this->expectException(\invalid_parameter_exception::class);
        get_attempts_split::execute($keys, [], $end['majority']['token']);
    }

    /**
     * A minority cannot override the winning word, even if it has the right answer.
     */
    public function test_majority_wrong_word_and_pass(): void {
        [$game, $keys] = $this->fixture(['άλλα'], 5, 'heuristic', 'majority');
        $game->update_state(1);
        $start = $this->boards($keys);
        $moves = $this->proposals($start, ['άλλα', 'αλλά', 'αλλά', '', 'αλλά']);
        $wrong = $this->boards($keys, $moves);
        $this->assertSame('wrong', $wrong['majority']['result']);
        $this->assertSame('αλλά', $wrong['majority']['answer']);
        $this->assertSame('άλλα', $wrong['majority']['solution']);
        $this->assertSame(3, $wrong['majority']['support']);
        $this->assertSame(0, $wrong['teamscore']);
        $next = get_attempts_split::execute($keys, [], $wrong['majority']['token']);
        $pass = $this->boards($keys, $this->proposals($next, ['άλλα', '', '', '', '']));
        $this->assertSame('skipped', $pass['majority']['result']);
        $this->assertSame('', $pass['majority']['answer']);
        $this->assertSame('άλλα', $pass['majority']['solution']);
        $this->assertSame(4, $pass['majority']['support']);
        $this->assertSame(0, $pass['teamscore']);
        $this->assertSame($pass, $this->boards($keys));
    }

    /**
     * Both sides get the same shuffled tiles. An early submission must not expose the solution.
     *
     * @param int $count Number of seats.
     */
    private function check_team_race_deal_and_points(int $count): void {
        global $DB;
        [$game, $keys] = $this->fixture(['ΘΑ ΛΑΣΣΑ'], $count, 'irt', 'splitteamrace');
        $game->update_state(1);
        $start = $this->boards($keys);
        $this->assertSame([0, 0], $start['teamscores']);
        $this->assertArrayNotHasKey('coop', $start);
        $this->assertSame(0, $start['teamrace']['revision']);
        $racks = [[], []];
        foreach ($start['teamrace']['teams'] as $side => $team) {
            $this->assertSame(range($side, $count - 1, 2), $team['seats']);
            foreach ($team['seats'] as $seat) {
                $rack = $start['players'][$seat]['attempts'][0];
                foreach ($rack['tileids'] as $i => $id) {
                    $this->assertArrayNotHasKey($id, $racks[$side]);
                    $racks[$side][$id] = $rack['letters'][$i];
                }
            }
            ksort($racks[$side]);
            $this->assertSame(range(0, 7), array_keys($racks[$side]));
        }
        $this->assertSame($racks[0], $racks[1]);
        $a = $this->cooperative_solution($start, 'ΘΑ ΛΑΣΣΑ', 0);
        $b = $this->cooperative_solution($start, 'ΘΑ ΛΑΣΣΑ', 1);
        $partial = $this->cooperate($keys, $start, $b);
        $this->assertSame($partial, $this->boards($keys));
        $this->assertSame([false, true], array_column($partial['teamrace']['teams'], 'finished'));
        $this->assertSame([0, 0], $partial['teamscores']);
        $this->assertSame('', $partial['teamrace']['token']);
        $this->assertSame('', $partial['teamrace']['solution']);
        foreach ($partial['teamrace']['teams'] as $team) {
            $this->assertSame('', $team['answer']);
            $this->assertSame('', $team['result']);
            $this->assertSame([], $team['order']);
        }
        foreach ($partial['players'] as $seat => $player) {
            $this->assertCount(1 - $seat % 2, $player['attempts']);
        }
        $end = $this->cooperate($keys, $partial, $a);
        $this->assertSame(['correct', 'racefirst'], array_column($end['teamrace']['teams'], 'result'));
        $this->assertSame([1, 2], $end['teamscores']);
        $this->assertSame(1, $end['teamscore']);
        $this->assertSame('ΘΑ ΛΑΣΣΑ', $end['teamrace']['solution']);
        $this->assertSame($end, $this->boards($keys));
        $this->assertSame(array_fill(0, $count, 0), array_column($end['players'], 'grade'));
        $scope = ['mmogameid' => $game->get_id()];
        $this->assertSame(0, $DB->count_records('mmogame_aa_stats', $scope));
        $this->assertSame($count, $DB->count_records('mmogame_anagram_attempts', $scope));
        foreach ($DB->get_records('mmogame_anagram_attempts', $scope) as $row) {
            $this->assertGreaterThan(0, (int)$row->timeanswer);
            $this->assertNull($row->iscorrect);
            $this->assertNull($row->grade);
            $this->assertNull($row->theta);
            $this->assertNull($row->difficulty);
        }
    }

    /**
     * A shared finish within the same request is a tie. A faster wrong team cannot take the bonus.
     */
    public function test_team_race_tie_and_miss(): void {
        [$game, $keys] = $this->fixture(['άλλα'], 4, 'heuristic', 'splitteamrace');
        $game->update_state(1);
        $start = $this->boards($keys);
        $a = $this->cooperative_solution($start, 'άλλα', 0);
        $b = $this->cooperative_solution($start, 'άλλα', 1);
        $end = $this->cooperate($keys, $start, array_merge($b, $a));
        $this->assertSame(['racetie', 'racetie'], array_column($end['teamrace']['teams'], 'result'));
        $this->assertSame([2, 2], $end['teamscores']);
        $next = get_attempts_split::execute($keys, [], $end['teamrace']['token']);
        $this->assertSame([2, 2], $next['teamscores']);
        $this->assertSame(2, $next['teamrace']['number']);
        $this->assertSame(0, $next['teamrace']['revision']);
        $wrong = $this->cooperative_solution($next, 'αλλά', 1);
        $partial = $this->cooperate($keys, $next, $wrong);
        $this->assertSame('', $partial['teamrace']['teams'][1]['answer']);
        $win = $this->cooperative_solution($next, 'άλλα', 0);
        $resolved = $this->cooperate($keys, $partial, $win);
        $this->assertSame([4, 2], $resolved['teamscores']);
        $this->assertSame(['racefirst', 'racewrong'], array_column($resolved['teamrace']['teams'], 'result'));
        $this->assertSame(['άλλα', 'αλλά'], array_column($resolved['teamrace']['teams'], 'answer'));
        $this->expectException(\invalid_parameter_exception::class);
        get_attempts_split::execute($keys, [], $end['teamrace']['token']);
    }

    /**
     * Undo and pass voting are local to one team. The extra seat on A must also vote.
     */
    public function test_team_race_pass_and_undo(): void {
        [$game, $keys] = $this->fixture(['μήλο'], 5, 'heuristic', 'splitteamrace');
        $game->update_state(1);
        $start = $this->boards($keys);
        $vote = fn($seat) => $this->event_for($start, $seat, 'vote');
        $a = $this->cooperative_solution($start, 'μήλο', 0);
        $b = $this->cooperative_solution($start, 'μήλο', 1);
        $first = $this->cooperate($keys, $start, [$a[0], $b[0], $vote(0), $vote(1), $vote(2)]);
        $this->assertSame([[0, 2], [1]], array_column($first['teamrace']['teams'], 'votes'));
        $undo = $this->event_for($first, $a[0]['slot'], 'undo');
        $again = $this->cooperate($keys, $first, [$undo, $this->event_for($first, 1, 'unvote')]);
        $this->assertSame([[], []], array_column($again['teamrace']['teams'], 'votes'));
        $this->assertSame([[], [$b[0]['tile']]], array_column($again['teamrace']['teams'], 'order'));
        $locked = $this->cooperate($keys, $again, [$vote(0), $vote(2), $vote(4)]);
        $this->assertSame([true, false], array_column($locked['teamrace']['teams'], 'finished'));
        $this->assertSame([], $locked['teamrace']['teams'][0]['votes']);
        $end = $this->cooperate($keys, $locked, array_slice($b, 1));
        $this->assertSame([0, 2], $end['teamscores']);
        $this->assertSame(['raceskip', 'racefirst'], array_column($end['teamrace']['teams'], 'result'));
        $next = get_attempts_split::execute($keys, [], $end['teamrace']['token']);
        $votes = array_map(fn($i) => $this->event_for($next, $i, 'vote'), range(0, 4));
        $pass = $this->cooperate($keys, $next, $votes);
        $this->assertSame([0, 2], $pass['teamscores']);
        $this->assertSame(1, $pass['teamscore']);
        $this->assertSame(['raceskip', 'raceskip'], array_column($pass['teamrace']['teams'], 'result'));
    }

    /**
     * A rejected action must roll back both sides, including a provisional finish.
     */
    public function test_team_race_atomicity(): void {
        [$game, $keys] = $this->fixture(['μήλο'], 4, 'heuristic', 'splitteamrace');
        $game->update_state(1);
        $start = $this->boards($keys);
        $a = $this->cooperative_solution($start, 'μήλο', 0);
        $b = $this->cooperative_solution($start, 'μήλο', 1);
        $stolen = $this->event_for($start, ($b[0]['slot'] + 2) % 4, 'pick', $b[0]['tile']);
        foreach ([[$a[0], $a[0]], [$a[0], $stolen], array_merge($a, [$a[1]]), [$b[1], $stolen]] as $batch) {
            try {
                $this->cooperate($keys, $start, $batch);
                $this->fail('Invalid batch accepted');
            } catch (\invalid_parameter_exception $e) {
                $this->assertSame($start, $this->boards($keys));
            }
        }
        $locked = $this->cooperate($keys, $start, $a);
        foreach ([$start, $locked] as $snapshot) {
            try {
                $this->cooperate($keys, $snapshot, [$b[0], $a[0]]);
                $this->fail('Stale or repeated finish');
            } catch (\invalid_parameter_exception $e) {
                $this->assertSame($locked, $this->boards($keys));
            }
        }
        $this->assertSame([2, 1], $this->cooperate($keys, $locked, $b)['teamscores']);
    }

    /**
     * Check the largest team's letter minimum, a changed roster and boundaries between periods.
     */
    public function test_team_race_periods(): void {
        [$game, $keys, $activity] = $this->fixture(['ΑΒ Γ'], 8, 'heuristic', 'splitteamrace');
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $this->assertArrayNotHasKey('teamrace', $this->boards($keys));
        $six = array_slice($keys, 0, 6);
        $start = $this->boards($six);
        $a = $this->cooperative_solution($start, 'ΑΒ Γ', 0);
        $b = $this->cooperative_solution($start, 'ΑΒ Γ', 1);
        $partial = $this->cooperate($six, $start, $a);
        $this->assertSame(6, $this->boards($keys)['required']);
        legacy_teacher::apply($activity->cmid, ['prevstate']);
        $paused = $this->cooperate($six, $partial, $b);
        $this->assertSame([0, 0], $paused['teamscores']);
        $this->assertArrayNotHasKey('teamrace', $paused);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $this->assertSame($partial, $this->boards($six));
        $end = $this->cooperate($six, $partial, $b);
        $this->assertSame([2, 1], $end['teamscores']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $this->assertSame([2, 1], $this->boards($six)['teamscores']);
        legacy_teacher::apply($activity->cmid, ['nextnumgame']);
        legacy_teacher::apply($activity->cmid, ['nextstate']);
        $fresh = $this->boards($six);
        $this->assertSame([0, 0], $fresh['teamscores']);
        $this->assertSame(1, $fresh['teamrace']['number']);
        $this->expectException(\invalid_parameter_exception::class);
        $this->cooperate($six, $fresh, $a);
    }

    /**
     * No undersized station can start, be restored or submit a complete word directly.
     */
    public function test_team_race_limits(): void {
        global $USER;
        [$game, $keys] = $this->fixture(['μήλο'], 4, 'heuristic', 'splitteamrace');
        $provider = type_registry::get('anagram');
        $record = (object)['mode' => 'splitteamrace', 'modeparams' => '{"splitx":2,"splity":2}'];
        $this->assertSame($record->modeparams, $provider->portable_params($record));
        $record->modeparams = '{"splitx":3,"splity":1}';
        try {
            $provider->portable_params($record);
            $this->fail('Invalid roster restored');
        } catch (\LogicException $e) {
            $this->assertSame('Invalid Anagram layout options', $e->getMessage());
        }
        try {
            start_sessions::execute($game->get_id(), 'moodle', (string)$USER->id, 3, 2, 4);
            $this->fail('Accepted three players');
        } catch (\invalid_parameter_exception $e) {
            $game->update_state(1);
        }
        $start = $this->boards($keys);
        try {
            $this->boards(array_slice($keys, 0, 3));
            $this->fail('Allowed an incomplete station');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame($start, $this->boards($keys));
        }
        $this->expectException(\moodle_exception::class);
        $this->boards($keys, [$this->move($start['players'][0]['attempts'][0], 0, '')]);
    }

    /**
     * Do not give the second station points, active attempts or access to the first station.
     */
    public function test_team_race_station_isolation(): void {
        global $DB;
        [$game, $keys, $activity] = $this->fixture(['γάτα'], 4, 'heuristic', 'splitteamrace');
        $game->update_state(1);
        $start = $this->boards($keys);
        $a = $this->cooperative_solution($start, 'γάτα', 0);
        $b = $this->cooperative_solution($start, 'γάτα', 1);
        $this->assertSame([2, 2], $this->cooperate($keys, $start, array_merge($a, $b))['teamscores']);
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $activity->course, 'student');
        $this->setUser($student);
        $other = start_sessions::execute($activity->id, 'moodle', (string)$student->id, 4, 2, 4)['sessionkeys'];
        $fresh = $this->boards($other);
        $this->assertSame([0, 0], $fresh['teamscores']);
        try {
            $this->cooperate($other, $fresh, $a);
            $this->fail('Accepted someone else’s race moves');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame($fresh, $this->boards($other));
        }
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $activity->id]);
        $context = \core\context\module::instance($activity->cmid);
        $export = \mod_mmogame\privacy\account_export::collect($context, (int)$student->id);
        foreach ($export['actors'] as $actor) {
            $this->assertSame('shared_or_ambiguous', $actor['attribution']);
            $this->assertArrayNotHasKey('anagram_attempts', $actor);
        }
        $this->setAdminUser();
        $this->assertSame('splitteamrace', settings::project($game->get_rgame(), false)->mode);
        $this->expectException(\LogicException::class);
        participant_backup::backup($activity->id, $activity->cmid);
    }

    /**
     * Preserve settled points if a question is withdrawn after one side finishes.
     */
    public function test_team_race_withdrawal(): void {
        global $DB;
        [$game, $keys] = $this->fixture(['άλλα', 'άλλα'], 4, 'heuristic', 'splitteamrace');
        $game->update_state(1);
        $start = $this->boards($keys);
        $a = $this->cooperative_solution($start, 'άλλα', 0);
        $b = $this->cooperative_solution($start, 'άλλα', 1);
        $end = $this->cooperate($keys, $start, array_merge($a, $b));
        $next = get_attempts_split::execute($keys, [], $end['teamrace']['token']);
        $left = $this->cooperative_solution($next, 'άλλα', 0);
        $right = $this->cooperative_solution($next, 'άλλα', 1);
        $partial = $this->cooperate($keys, $next, $left);
        $table = 'mmogame_anagram_attempts';
        $id = $DB->get_field($table, 'queryid', ['attemptkey' => $left[0]['attemptkey']], MUST_EXIST);
        $DB->set_field('question_versions', 'status', 'draft', ['questionbankentryid' => $id]);
        try {
            $this->cooperate($keys, $partial, $right);
            $this->fail('Withdrawn word was graded');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame(4, $DB->count_records_select($table, 'timeanswer > 0'));
        }
        $replacement = $this->boards($keys);
        $this->assertSame([2, 2], $replacement['teamscores']);
        $this->assertSame(0, $replacement['teamrace']['revision']);
        $this->assertSame(1, $replacement['countqueries']);
        $this->assertSame([false, false], array_column($replacement['teamrace']['teams'], 'finished'));
        $this->assertSame(8, $DB->count_records($table));
    }

    /**
     * Nine independent seats open and grade the final seat without changing the others.
     */
    public function test_split_nine_players(): void {
        global $USER;
        [$game, $keys] = $this->fixture(['μήλο'], 9);
        $game->update_state(1);
        $opened = $this->boards($keys);
        $this->assertCount(9, $opened['players']);
        $move = $this->move($opened['players'][8]['attempts'][0], 8);
        $result = $this->boards($keys, [$move]);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0, 1], array_column($result['players'], 'grade'));
        $this->assertSame($opened['players'][0]['attempts'], $result['players'][0]['attempts']);
        $bad = start_sessions::execute($game->get_id(), 'moodle', (string)$USER->id, 10, 2, 4);
        $this->assertSame('invalid_split_count', $bad['errorcode']);
    }

    /**
     * Exercise voting atomicity and replay: unanimity.
     */
    public function test_voting_atomicity_and_replay_unanimity(): void {
        $this->check_voting_atomicity_and_replay('unanimity');
    }

    /**
     * Exercise voting atomicity and replay: majority.
     */
    public function test_voting_atomicity_and_replay_majority(): void {
        $this->check_voting_atomicity_and_replay('majority');
    }

    /**
     * Exercise voting case policy: unanimity.
     */
    public function test_voting_case_policy_unanimity(): void {
        $this->check_voting_case_policy('unanimity');
    }

    /**
     * Exercise voting case policy: majority.
     */
    public function test_voting_case_policy_majority(): void {
        $this->check_voting_case_policy('majority');
    }

    /**
     * Exercise voting alternatives: unanimity.
     */
    public function test_voting_alternatives_unanimity(): void {
        $this->check_voting_alternatives('unanimity');
    }

    /**
     * Exercise voting alternatives: majority.
     */
    public function test_voting_alternatives_majority(): void {
        $this->check_voting_alternatives('majority');
    }

    /**
     * Exercise voting periods and roster: unanimity.
     */
    public function test_voting_periods_and_roster_unanimity(): void {
        $this->check_voting_periods_and_roster('unanimity');
    }

    /**
     * Exercise voting periods and roster: majority.
     */
    public function test_voting_periods_and_roster_majority(): void {
        $this->check_voting_periods_and_roster('majority');
    }

    /**
     * Exercise voting station boundaries: unanimity.
     */
    public function test_voting_station_boundaries_unanimity(): void {
        $this->check_voting_station_boundaries('unanimity');
    }

    /**
     * Exercise voting station boundaries: majority.
     */
    public function test_voting_station_boundaries_majority(): void {
        $this->check_voting_station_boundaries('majority');
    }

    /**
     * Exercise voting withdrawal: unanimity.
     */
    public function test_voting_withdrawal_unanimity(): void {
        $this->check_voting_withdrawal('unanimity');
    }

    /**
     * Exercise voting withdrawal: majority.
     */
    public function test_voting_withdrawal_majority(): void {
        $this->check_voting_withdrawal('majority');
    }

    /**
     * Exercise majority threshold: 2, 2.
     */
    public function test_majority_threshold_2_2(): void {
        $this->check_majority_threshold(2, 2);
    }

    /**
     * Exercise majority threshold: 3, 2.
     */
    public function test_majority_threshold_3_2(): void {
        $this->check_majority_threshold(3, 2);
    }

    /**
     * Exercise majority threshold: 4, 3.
     */
    public function test_majority_threshold_4_3(): void {
        $this->check_majority_threshold(4, 3);
    }

    /**
     * Exercise majority threshold: 5, 3.
     */
    public function test_majority_threshold_5_3(): void {
        $this->check_majority_threshold(5, 3);
    }

    /**
     * Exercise majority threshold: 6, 4.
     */
    public function test_majority_threshold_6_4(): void {
        $this->check_majority_threshold(6, 4);
    }

    /**
     * Exercise majority threshold: 7, 4.
     */
    public function test_majority_threshold_7_4(): void {
        $this->check_majority_threshold(7, 4);
    }

    /**
     * Exercise majority threshold: 8, 5.
     */
    public function test_majority_threshold_8_5(): void {
        $this->check_majority_threshold(8, 5);
    }

    /**
     * Exercise team race deal and points: 4.
     */
    public function test_team_race_deal_and_points_4(): void {
        $this->check_team_race_deal_and_points(4);
    }

    /**
     * Exercise team race deal and points: 5.
     */
    public function test_team_race_deal_and_points_5(): void {
        $this->check_team_race_deal_and_points(5);
    }

    /**
     * Exercise team race deal and points: 6.
     */
    public function test_team_race_deal_and_points_6(): void {
        $this->check_team_race_deal_and_points(6);
    }

    /**
     * Exercise team race deal and points: 7.
     */
    public function test_team_race_deal_and_points_7(): void {
        $this->check_team_race_deal_and_points(7);
    }

    /**
     * Exercise team race deal and points: 8.
     */
    public function test_team_race_deal_and_points_8(): void {
        $this->check_team_race_deal_and_points(8);
    }
}
