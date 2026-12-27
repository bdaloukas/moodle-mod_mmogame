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

/**
 * Tests for the installed Crossword Split mode.
 *
 * @package mmogametype_crossword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mmogametype_crossword;

use core_external\external_api;
use mmogametype_crossword\external\get_attempts_split as open;
use mmogametype_crossword\external\send_answers_split as submit;
use mmogametype_crossword\local\grid;
use mmogametype_crossword\local\provider;
use mmogametype_crossword\local\teacher;
use mmogametype_crossword\local\word_bank;
use mod_mmogame\external\start_sessions;
use mod_mmogame\local\backup\participant_backup;
use mod_mmogame\local\backup\settings;
use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\mmogame;
use mod_mmogame\local\type_registry;

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * Test native question creation and the same locked services used by Moodle AJAX.
 *
 * @coversNothing
 */
final class gameplay_test extends \advanced_testcase {
    /** @var array Greek fixtures indexed by clue. */
    private const WORDS = ['Αχαΐα' => 'Πάτρα', 'Αττική' => 'Αθήνα', 'Κρήτη' => 'Χανιά', 'Θεσσαλία' => 'Λάρισα',
        'Ήπειρος' => 'Άρτα', 'Κυκλάδες' => 'Νάξος', 'Δωδεκάνησα' => 'Ρόδος', 'Ιόνιο' => 'Ιθάκη'];

    /**
     * Build a real enabled activity with a Moodle question bank.
     *
     * @param string $selection Selection policy.
     * @param array $words Example bank.
     * @param string $mode Game mode.
     * @param int $seats Configured seat count.
     * @return array
     */
    private function fixture(
        string $selection = 'heuristic',
        array $words = self::WORDS,
        string $mode = 'split',
        int $seats = 2
    ): array {
        global $DB;
        $data = $this->getDataGenerator();
        $course = $data->create_course();
        $category = $data->get_plugin_generator('mod_mmogame')->create_bank_category((int)$course->id);
        $questions = $data->get_plugin_generator('core_question');
        foreach ($words as $clue => $word) {
            $questions->create_question('shortanswer', 'frogtoad', [
                'category' => $category->id, 'name' => $clue,
                'questiontext' => ['text' => '<p>' . $clue . '</p>', 'format' => FORMAT_HTML],
                'answer' => [$word, 'other', '*'], 'fraction' => [1.0, 0.5, 0.0],
            ]);
        }
        $activity = $data->create_module('mmogame', [
            'course' => $course->id, 'qbank' => 'moodlequestion', 'categoryid1' => $category->id,
            'pin' => 123456, 'numgame' => 1, 'type' => 'crossword', 'mode' => $mode,
            'typemode' => 'crossword-' . $mode, 'kinduser' => 'moodle', 'selection' => $selection, 'enabled' => 1,
            'typecrossword_seats' => $seats, 'typecrossword_words' => 4,
        ]);
        $record = $DB->get_record('mmogame', ['id' => $activity->id], '*', MUST_EXIST);
        $game = mmogame::create(new mmogame_database_moodle(), (int)$record->id);
        return [$game, $record, (int)$activity->cmid];
    }

    /**
     * Common fixture setup for operations which own their transaction.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /**
     * Open station credentials using the common gate.
     *
     * @param mmogame $game Activity.
     * @param int $count Number of seats.
     * @return array
     */
    private function keys(mmogame $game, int $count = 2): array {
        global $USER;
        $start = start_sessions::execute($game->get_id(), 'moodle', (string)$USER->id, $count, 3, 10);
        $this->assertCount($count, array_unique($start['sessionkeys']));
        return $start['sessionkeys'];
    }

    /**
     * Exercise eligibility, portable settings and the native mode factory.
     */
    public function test_registration(): void {
        [$game, $record] = $this->fixture();
        $definition = type_registry::mode($record);
        $this->assertSame(['shortanswer'], $definition->qtypes);
        $this->assertTrue($definition->accepts_seats(8));
        $this->assertTrue($definition->accepts_seats(9));
        $this->assertFalse($definition->accepts_seats(10));
        $this->assertCount(8, word_bank::load($record));
        $this->assertSame(provider::TABLE, $game::get_table_attempts());
        $projected = settings::project($record, false);
        $this->assertSame(['seats' => 2, 'words' => 4], provider::options($projected));
        $this->assertFalse(property_exists($projected, 'pin'));
        $record->modeparams = '{"sessionkey":"unexpected"}';
        $this->expectException(\LogicException::class);
        settings::project($record, false);
    }

    /**
     * Resolve all Crossword modes through the installed parent registry.
     */
    public function test_platform_provider(): void {
        $provider = type_registry::get('crossword');
        $expected = ['split' => 9, 'alone' => 1, 'aduel' => 1, 'splitrace' => 8, 'cooperative' => 2];
        $this->assertInstanceOf(\mmogametype_crossword\local\provider::class, $provider);
        $this->assertSame(array_keys($expected), array_keys($provider->modes()));
        foreach ($expected as $name => $limit) {
            $definition = type_registry::mode((object)['type' => 'crossword', 'mode' => $name]);
            $this->assertSame(\mmogametype_crossword\local\mmogametype_crossword_split::class, $definition->gameclass);
            $this->assertSame('mmogametype_crossword/mmogametypecrossword' . $name, $definition->amdmodule);
            $this->assertSame(['shortanswer'], $definition->qtypes);
            $this->assertSame(['moodlequestion'], $definition->sources);
            $this->assertSame(['moodle', 'guid'], $definition->identities);
            $this->assertSame($limit, $definition->maxseats);
            $this->assertTrue($definition->accepts_seats($limit));
            $this->assertFalse($definition->accepts_seats($limit + 1));
        }
    }

    /**
     * Verify Unicode handling, unusable words and minimum connected grid size.
     */
    public function test_normalisation(): void {
        $this->assertSame('ΑΡΤΑ', word_bank::normalise("α\u{0301}ρτα"));
        $this->assertSame('ΜΑΙΟΣ', word_bank::normalise('Μάϊος'));
        $this->assertSame('SAOPAULO', word_bank::normalise('São Paulo'));
        foreach (['*', 'Α*Β', 'AΒ', 'A', '123', 'ABCDEFGHIJKLMNOP'] as $bad) {
            $this->assertSame('', word_bank::normalise($bad));
        }
        $this->assertSame([], grid::build([1 => 'ΑΒ', 2 => 'ΧΥ'], 4));
        $this->assertCount(2, grid::build([1 => 'ΑΒ', 2 => 'ΧΑ'], 4));
    }

    /**
     * Verify crossing letters, word boundaries and connectivity in multiple input orders.
     */
    public function test_grid(): void {
        $words = array_map([word_bank::class, 'normalise'], array_values(self::WORDS));
        for ($round = 0; $round < 8; $round++) {
            $layout = grid::build($words, 4);
            $this->assertCount(4, $layout);
            $cells = $starts = $runs = [];
            foreach ($layout as $entry) {
                $x = $entry['x'];
                $y = $entry['y'];
                $dx = $entry['dir'] === 1 ? 1 : 0;
                $dy = 1 - $dx;
                $starts[$x . ',' . $y] ??= count($starts) + 1;
                $this->assertSame($starts[$x . ',' . $y], $entry['number']);
                $letters = mb_str_split($words[$entry['id']]);
                $this->assertSame(count($letters), $entry['length']);
                $runs[] = [$x - $dx, $y - $dy];
                foreach ($letters as $letter) {
                    $this->assertGreaterThanOrEqual(0, min($x, $y));
                    $this->assertLessThan(word_bank::SIZE, max($x, $y));
                    $this->assertSame($letter, $cells[$x][$y]['letter'] ?? $letter);
                    $this->assertFalse(isset($cells[$x][$y][$entry['dir']]));
                    $cells[$x][$y]['letter'] = $letter;
                    $cells[$x][$y][$entry['dir']] = true;
                    $x += $dx;
                    $y += $dy;
                }
                $runs[] = [$x, $y];
            }
            foreach ($runs as [$x, $y]) {
                $this->assertFalse(isset($cells[$x][$y]));
            }
            $crossings = 0;
            foreach ($cells as $column) {
                foreach ($column as $cell) {
                    $crossings += (int)isset($cell[1], $cell[2]);
                }
            }
            $this->assertGreaterThanOrEqual(count($layout) - 1, $crossings);
            $words[] = array_shift($words);
        }
    }

    /**
     * Verify waiting, independent progress, mistakes, retries, reveals, next grid and results.
     */
    public function test_independent_boards(): void {
        global $DB;
        [$game, $record, $cmid] = $this->fixture();
        $keys = $this->keys($game);
        $all = implode(',', $keys);
        $this->assertSame(0, open::execute($all)['state']);
        $this->assertFalse($DB->record_exists(provider::TABLE, []));
        teacher::apply($cmid, 'state1', 1);
        $reply = external_api::clean_returnvalue(open::execute_returns(), open::execute($all));
        [$a, $b] = $reply['boards'];
        $this->assertNotSame($a['attemptkey'], $b['attemptkey']);
        $this->assertCount(4, $a['words']);
        foreach ($a['words'] as $word) {
            $this->assertSame('', $word['letters']);
            $this->assertArrayNotHasKey('id', $word);
        }
        $key = $a['attemptkey'];
        $bad = str_repeat('Ζ', $a['words'][0]['length']);
        $answer = self::WORDS[$a['words'][0]['clue']];
        $wrong = submit::execute($keys[0], $key, 0, 0, 'check', $bad)['boards'][0];
        $this->assertSame('again', $wrong['feedback']);
        $this->assertSame(0, $wrong['grade']);
        $right = submit::execute($keys[0], $key, 1, 0, 'check', $answer);
        $a = external_api::clean_returnvalue(submit::execute_returns(), $right)['boards'][0];
        $this->assertSame(1, $a['grade']);
        $this->assertSame(word_bank::normalise($answer), $a['words'][0]['letters']);
        $replay = submit::execute($keys[0], $key, 1, 0, 'check', $answer)['boards'][0];
        $this->assertSame('resume', $replay['feedback']);
        $this->assertSame(1, $replay['grade']);
        [$saved, $other] = open::execute($all)['boards'];
        $this->assertSame($a['words'], $saved['words']);
        $this->assertSame($b['words'], $other['words']);
        $this->assertSame(0, $other['grade']);
        $this->assertSame(2, $other['rank']);
        for ($i = 1; $i < 4; $i++) {
            $a = submit::execute($keys[0], $key, $a['revision'], $i, 'reveal')['boards'][0];
        }
        $this->assertTrue($a['complete']);
        $this->assertSame(1, $a['score']);
        $this->assertSame(4, (int)$DB->get_field_sql('SELECT SUM(countused) FROM {mmogame_aa_stats}'));
        $this->assertSame($key, open::execute($all)['boards'][0]['attemptkey']);
        $next = submit::execute($keys[0], $key, $a['revision'], 0, 'next')['boards'][0];
        $this->assertNotSame($key, $next['attemptkey']);
        $this->assertSame(2, $next['round']);
        $this->assertSame(1, $next['grade']);
        teacher::apply($cmid, 'state2', 1);
        $closed = submit::execute($keys[1], $b['attemptkey'], 0, 0, 'reveal');
        $this->assertSame(2, $closed['state']);
        $this->assertSame([], $closed['boards'][0]['words']);
        $this->assertSame(3, $DB->count_records(provider::TABLE, ['mmogameid' => $record->id]));
    }

    /**
     * Repeated boards earn points independently. Mastery counts distinct first-check streaks.
     */
    public function test_repeated_words(): void {
        global $DB;
        $words = ['A pet that purrs' => 'cat', 'A tall plant with a trunk' => 'tree'];
        [$game, $record] = $this->fixture('heuristic', $words);
        $game->update_state(1);
        $key = $this->keys($game, 1)[0];
        $scope = ['mmogameid' => $record->id, 'numgame' => 1];
        $board = open::execute($key)['boards'][0];
        foreach ([1, 2, 3] as $round) {
            $this->assertSame('en', $board['alphabet']);
            $this->assertCount(2, $board['words']);
            foreach ($board['words'] as $index => $word) {
                $action = $round === 3 ? 'reveal' : 'check';
                $guess = $round === 3 ? '' : $words[$word['clue']];
                $board = submit::execute($key, $board['attemptkey'], $index, $index, $action, $guess)['boards'][0];
            }
            $this->assertTrue($board['complete']);
            $this->assertSame(min(4, $round * 2), $board['grade']);
            $mastered = (int)$DB->get_field('mmogame_aa_grades', 'countmastered', $scope, MUST_EXIST);
            $this->assertSame($round === 3 ? 0 : 2, $mastered);
            $streak = $round === 3 ? 0 : $round;
            $this->assertSame(2, $DB->count_records('mmogame_aa_stats', $scope + ['serialcorrects' => $streak]));
            if ($round < 3) {
                $board = submit::execute($key, $board['attemptkey'], $board['revision'], 0, 'next')['boards'][0];
            }
        }
    }

    /**
     * IRT and first-play statistics are scoped to a period even on a reused station.
     */
    public function test_irt_and_periods(): void {
        global $DB;
        [$game, $record, $cmid] = $this->fixture('irt');
        $key = $this->keys($game, 1)[0];
        foreach ([1, 2] as $period) {
            teacher::apply($cmid, 'state1', $period);
            $board = open::execute($key)['boards'][0];
            $answer = self::WORDS[$board['words'][0]['clue']];
            $this->assertSame(0, $board['grade']);
            $result = submit::execute($key, $board['attemptkey'], 0, 0, 'check', $answer);
            $this->assertSame(1, $result['boards'][0]['grade']);
            $scope = ['mmogameid' => $record->id, 'numgame' => $period];
            $this->assertGreaterThan(0, (float)$DB->get_field('mmogame_aa_grades', 'theta', $scope));
            $this->assertCount(8, $DB->get_records('mmogame_as_irt', $scope));
            teacher::apply($cmid, 'nextnumgame', $period);
        }
    }

    /**
     * Reject another player's board even within the same device.
     */
    public function test_seat_boundary(): void {
        [$game] = $this->fixture();
        $game->update_state(1);
        $keys = $this->keys($game, 8);
        $boards = open::execute(implode(',', $keys))['boards'];
        $this->assertCount(8, array_unique(array_column($boards, 'attemptkey')));
        $this->expectException(\moodle_exception::class);
        submit::execute($keys[1], $boards[0]['attemptkey'], 0, 0, 'reveal');
    }

    /**
     * Reject mixed activities before changing a board.
     */
    public function test_activity_boundary(): void {
        [$game] = $this->fixture();
        [$other] = $this->fixture();
        $keys = [$this->keys($game)[0], $this->keys($other)[1]];
        $this->expectException(\moodle_exception::class);
        open::execute(implode(',', $keys));
    }

    /**
     * A non-crossing bank cannot start fake one-word rounds.
     */
    public function test_empty_bank(): void {
        global $DB;
        [$game] = $this->fixture('heuristic', ['first' => 'AB', 'second' => 'CD', 'third' => '*']);
        $game->update_state(1);
        $reply = open::execute($this->keys($game)[0]);
        $this->assertSame('emptybank', $reply['boards'][0]['feedback']);
        $this->assertFalse($DB->record_exists(provider::TABLE, []));
    }

    /**
     * A retired question cannot be scored and a deletion cannot affect another activity.
     */
    public function test_stale_bank_and_deletion(): void {
        global $DB;
        [$game, $record] = $this->fixture();
        [$other, $otherrecord] = $this->fixture();
        $game->update_state(1);
        $other->update_state(1);
        $key = $this->keys($game)[0];
        $board = open::execute($key)['boards'][0];
        open::execute($this->keys($other)[0]);
        $row = $DB->get_record(provider::TABLE, ['mmogameid' => $record->id], '*', MUST_EXIST);
        $id = json_decode($row->layout, true)[0]['id'];
        $DB->set_field('question_versions', 'status', 'draft', ['questionbankentryid' => $id]);
        $changed = submit::execute($key, $board['attemptkey'], 0, 0, 'reveal')['boards'][0];
        $this->assertSame('changed', $changed['feedback']);
        $this->assertEmpty($changed['words']);
        $this->assertNotSame($board['attemptkey'], open::execute($key)['boards'][0]['attemptkey']);
        $this->assertTrue(mmogame_delete_instance((int)$record->id));
        $this->assertFalse($DB->record_exists(provider::TABLE, ['mmogameid' => $record->id]));
        $this->assertTrue($DB->record_exists(provider::TABLE, ['mmogameid' => $otherrecord->id]));
    }

    /**
     * A shared Moodle login exposes counts only, and the disabled context can be erased atomically.
     */
    public function test_shared_privacy(): void {
        global $DB, $USER;
        [$game, $record, $cmid] = $this->fixture();
        $game->update_state(1);
        $keys = $this->keys($game);
        $boards = open::execute(implode(',', $keys))['boards'];
        $context = \core\context\module::instance($cmid);
        $export = \mod_mmogame\privacy\account_export::collect($context, (int)$USER->id);
        $this->assertCount(2, $export['actors']);
        foreach ($export['actors'] as $actor) {
            $this->assertSame('shared_or_ambiguous', $actor['attribution']);
            $this->assertSame(1, $actor['record_counts']['crossword_boards']);
            $this->assertArrayNotHasKey('grades', $actor);
        }
        $this->assertStringNotContainsString($boards[0]['attemptkey'], json_encode($export));
        $this->assertFalse(\mod_mmogame\local\backup\participant_backup::supports($record));
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $record->id]);
        \mod_mmogame\privacy\provider::delete_data_for_all_users_in_context($context);
        $this->assertFalse($DB->record_exists(provider::TABLE, ['mmogameid' => $record->id]));
        $this->assertFalse($DB->record_exists('mmogame_aa_users', ['mmogameid' => $record->id]));
        $this->assertTrue($DB->record_exists('mmogame', ['id' => $record->id]));
    }

    /**
     * A status poll cannot start a grid. Expiration of any presented seat prevents all seat writes.
     */
    public function test_poll_and_expiry(): void {
        global $DB;
        [$game] = $this->fixture();
        $game->update_state(1);
        $keys = $this->keys($game);
        $reply = open::execute(implode(',', $keys), '', 0, true);
        $this->assertEmpty($reply['boards'][0]['words']);
        $this->assertFalse($DB->record_exists(provider::TABLE, []));
        $DB->set_field('mmogame_aa_users', 'sessionexpires', 1, ['sessionkey' => $keys[1]]);
        try {
            open::execute(implode(',', $keys));
            $this->fail('Expired station member accepted');
        } catch (\moodle_exception $e) {
            $this->assertFalse($DB->record_exists(provider::TABLE, []));
        }
    }

    /**
     * Reject stale period actions without creating another grid or charging a point.
     */
    public function test_period_boundary(): void {
        global $DB;
        [$game, $record, $cmid] = $this->fixture();
        $game->update_state(1);
        $key = $this->keys($game, 1)[0];
        $board = open::execute($key)['boards'][0];
        teacher::apply($cmid, 'nextnumgame', 1);
        teacher::apply($cmid, 'state1', 2);
        $second = open::execute($key)['boards'][0];
        try {
            submit::execute($key, $board['attemptkey'], 0, 0, 'reveal');
            $this->fail('Old board accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame(0, (int)$DB->get_field(provider::TABLE, 'revision', ['attemptkey' => $second['attemptkey']]));
        }
        teacher::apply($cmid, 'prevnumgame', 2);
        $this->assertSame($board['attemptkey'], open::execute($key)['boards'][0]['attemptkey']);
    }

    /**
     * Ensure settings-only restore remaps categories while leaving the player records behind.
     */
    public function test_settings_restore(): void {
        [$game, $record] = $this->fixture();
        $data = settings::project($record, false);
        $restored = settings::restore($data, (int)$record->course, static fn(int $id): int => $id + 1);
        $this->assertSame('crossword', $restored->type);
        $this->assertSame('split', $restored->mode);
        $this->assertSame((int)$record->qbankparams + 1, (int)$restored->qbankparams);
        $this->assertSame(0, $restored->enabled);
        $this->assertSame(provider::options($record), provider::options($restored));
    }

    /**
     * Solve a word or reveal it via the actual service and validate the client schema.
     *
     * @param string $key Seat credential.
     * @param array $board Current seat.
     * @param int $index Word.
     * @param bool $solve Whether to solve.
     * @return array
     */
    private function answer(string $key, array $board, int $index, bool $solve = true): array {
        $word = $board['words'][$index];
        $reply = submit::execute(
            $key,
            $board['attemptkey'],
            $board['revision'],
            $index,
            $solve ? 'check' : 'reveal',
            $solve ? self::WORDS[$word['clue']] : ''
        );
        return external_api::clean_returnvalue(submit::execute_returns(), $reply)['boards'][0];
    }

    /**
     * Complete a grid with error recovery, then leave a second grid partially solved.
     *
     * @param string $selection Selection policy.
     * @return array Source record, module ID, seat credential, pupil account.
     */
    private function played_private_crossword(string $selection): array {
        global $DB;
        [$game, $source, $cmid] = $this->fixture($selection, array_slice(self::WORDS, 0, 2, true), 'alone', 1);
        $pupil = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($pupil->id, $source->course, 'student');
        $game->update_state(1);
        $this->setUser($pupil);
        $key = $this->keys($game, 1)[0];
        $board = open::execute($key)['boards'][0];
        $this->assertCount(2, $board['words']);
        $wrong = str_repeat('Ζ', $board['words'][0]['length']);
        $board = submit::execute($key, $board['attemptkey'], $board['revision'], 0, 'check', $wrong)['boards'][0];
        $this->assertSame('again', $board['feedback']);
        foreach (array_keys($board['words']) as $index) {
            $board = $this->answer($key, $board, $index);
        }
        $this->assertTrue($board['complete']);
        $this->assertSame(2, $board['grade']);
        $board = submit::execute($key, $board['attemptkey'], $board['revision'], 0, 'next')['boards'][0];
        $board = $this->answer($key, $board, 0, false);
        $wrong = str_repeat('Ζ', $board['words'][1]['length']);
        $board = submit::execute($key, $board['attemptkey'], $board['revision'], 1, 'check', $wrong)['boards'][0];
        $this->assertSame('again', $board['feedback']);
        $this->assertSame(2, $board['grade']);
        $this->assertFalse($board['complete']);
        $this->setAdminUser();
        $scope = ['mmogameid' => $source->id];
        $stats = $DB->get_records('mmogame_aa_stats', $scope);
        $this->assertEquals(4, array_sum(array_column($stats, 'countused')));
        $this->assertEquals(1, array_sum(array_column($stats, 'countcorrect')));
        $this->assertEquals(3, array_sum(array_column($stats, 'counterror')));
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $source->id]);
        $source = $DB->get_record('mmogame', ['id' => $source->id], '*', MUST_EXIST);
        return [$source, $cmid, $key, (int)$pupil->id];
    }

    /**
     * Validate the native Moodle archive with the heuristic selection policy.
     */
    public function test_native_participant_backup_restore(): void {
        $this->native_private_crossword('heuristic');
    }

    /**
     * Validate the native Moodle archive with online IRT, preserving stored calibration.
     */
    public function test_native_online_irt_backup_restore(): void {
        $this->native_private_crossword('irt');
    }

    /**
     * Transport independent history through native backup and restore, not an identity-only map.
     *
     * @param string $selection Selection method.
     */
    private function native_private_crossword(string $selection): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        [$source, $cmid, $key, $studentid] = $this->played_private_crossword($selection);
        $scope = ['mmogameid' => $source->id];
        $before = array_values($DB->get_records(provider::TABLE, $scope, 'numattempt ASC'));
        $this->assertCount(2, $before);
        $first = json_decode($before[0]->layout, true, 16, JSON_THROW_ON_ERROR);
        $partial = json_decode($before[1]->layout, true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame(['correct', 'correct'], array_column($first, 'result'));
        $this->assertSame([1, 0], array_column($first, 'errors'));
        $this->assertSame(['revealed', 'open'], array_column($partial, 'result'));
        $this->assertSame([0, 1], array_column($partial, 'errors'));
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
            $bc->get_plan()->get_setting('filename')->set_value('crossword-users-' . bin2hex(random_bytes(6)) . '.mbz');
            $bc->finish_ui();
            $bc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $bc->get_status());
            $file = $bc->get_results()['backup_destination'];
            $mbz = make_request_directory() . '/crossword-users.mbz';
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
            $packed = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
            $versions = array_column($packed['queries'], 'questionid', 'entryid');
            foreach ($packed['typedata']['boards'] as $row) {
                foreach (json_decode($row['layout'], true, 16, JSON_THROW_ON_ERROR) as $entry) {
                    $this->assertSame($versions[$entry['id']], $entry['version']);
                }
            }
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
            $this->assertSame('crossword', $copy->type);
            $this->assertSame('alone', $copy->mode);
            $this->assertSame($selection, $copy->selection);
            $this->assertEquals(0, $copy->enabled);
            $this->assertSame(provider::options($source), provider::options($copy));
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
                foreach (['numgame', 'numattempt', 'revision', 'grade', 'timestart', 'timeanswer'] as $field) {
                    $this->assertEquals($row->$field, $restored->$field);
                }
                $old = json_decode($row->layout, true, 16, JSON_THROW_ON_ERROR);
                $new = json_decode($restored->layout, true, 16, JSON_THROW_ON_ERROR);
                $this->assertCount(count($old), $new);
                foreach ($old as $index => $item) {
                    $mapped = $new[$index];
                    $this->assertSame($originalbank[$item['id']]['word'], $bank[$mapped['id']]['word']);
                    $this->assertSame($bank[$mapped['id']]['version'], $mapped['version']);
                    $querymap[$item['id']] = $mapped['id'];
                    foreach (['x', 'y', 'dir', 'length', 'number', 'result', 'errors'] as $field) {
                        $this->assertSame($item[$field], $mapped[$field]);
                    }
                }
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
     * Manipulated layouts or inconsistent results must reject the whole restore, including common rows.
     */
    public function test_participant_restore_rollback(): void {
        global $DB;
        [$source, $cmid] = $this->played_private_crossword('heuristic');
        [$settings] = participant_backup::backup($source->id, $cmid);
        $board = $DB->get_record(provider::TABLE, ['mmogameid' => $source->id, 'numattempt' => 1], '*', MUST_EXIST);
        $layout = json_decode($board->layout, true, 16, JSON_THROW_ON_ERROR);
        $layout[0]['version'] = str_repeat('0', 64);
        $DB->set_field(provider::TABLE, 'layout', json_encode($layout, JSON_THROW_ON_ERROR), ['id' => $board->id]);
        try {
            participant_backup::backup($source->id, $cmid);
            $this->fail('Stale Crossword source version was accepted');
        } catch (\LogicException $e) {
            $this->assertSame('Crossword question version changed', $e->getMessage());
        } finally {
            $DB->set_field(provider::TABLE, 'layout', $board->layout, ['id' => $board->id]);
        }
        $data = participant_backup::prepare_restore($settings, true, $source->course);
        $this->assertCount(2, $data['typedata']['boards']);
        $this->assertTrue(participant_backup::supports($source));
        $unsupported = clone $source;
        $unsupported->kinduser = 'guid';
        $this->assertFalse(participant_backup::supports($unsupported));
        $unsupported->kinduser = 'moodle';
        $unsupported->mode = 'aduel';
        $this->assertFalse(participant_backup::supports($unsupported));
        $target = $this->getDataGenerator()->create_module('mmogame', [
            'course' => $source->course, 'typemode' => 'crossword-alone', 'kinduser' => 'moodle', 'enabled' => 0,
            'pin' => 416372, 'selection' => 'heuristic', 'qbank' => 'moodlequestion', 'categoryid1' => $source->qbankparams,
        ]);
        $badboard = $badscore = $badlayout = $badposition = $badversion = $badstats = $disconnected = $data;
        $badboard['typedata']['boards'][0]['grade'] = 99;
        $badscore['common']['mmogame_aa_grades'][0]['grade'] = 99;
        $layout = json_decode($badlayout['typedata']['boards'][0]['layout'], true, 16, JSON_THROW_ON_ERROR);
        $layout[0]['by'] = 1;
        $badlayout['typedata']['boards'][0]['layout'] = json_encode($layout, JSON_THROW_ON_ERROR);
        $layout = json_decode($badposition['typedata']['boards'][0]['layout'], true, 16, JSON_THROW_ON_ERROR);
        $layout[0]['x'] = word_bank::SIZE;
        $badposition['typedata']['boards'][0]['layout'] = json_encode($layout, JSON_THROW_ON_ERROR);
        $layout = json_decode($badversion['typedata']['boards'][0]['layout'], true, 16, JSON_THROW_ON_ERROR);
        $layout[0]['version'] = $layout[1]['version'];
        $badversion['typedata']['boards'][0]['layout'] = json_encode($layout, JSON_THROW_ON_ERROR);
        // Valid bounds and numbering, but the words do not cross.
        $layout = json_decode($disconnected['typedata']['boards'][0]['layout'], true, 16, JSON_THROW_ON_ERROR);
        $layout[0]['x'] = $layout[0]['y'] = 0;
        $layout[0]['dir'] = $layout[0]['number'] = 1;
        $layout[1]['x'] = $layout[1]['y'] = 10;
        $layout[1]['dir'] = $layout[1]['number'] = 2;
        $disconnected['typedata']['boards'][0]['layout'] = json_encode($layout, JSON_THROW_ON_ERROR);
        // Keep the aggregate consistent but contradict the first-check records on the boards.
        $stat = &$badstats['common']['mmogame_aa_stats'][0];
        $stat['countcorrect']++;
        $stat['countused']++;
        foreach ($badstats['common']['mmogame_as_heuristic'] as &$aggregate) {
            if (
                (int)$aggregate['queryid'] === (int)$stat['queryid'] &&
                (int)$aggregate['numgame'] === (int)$stat['numgame']
            ) {
                $aggregate['countcorrect']++;
                $aggregate['countused']++;
            }
        }
        unset($aggregate, $stat);
        $cases = [
            'Invalid Crossword placement' => $badposition,
            'Disconnected Crossword grid' => $disconnected,
            'Participant question version changed' => $badversion,
            'Crossword participant statistics do not match the boards' => $badstats,
            'Invalid Crossword board result' => $badboard,
            'Crossword participant score does not match the boards' => $badscore,
            'Invalid participant record fields' => $badlayout,
        ];
        foreach ($cases as $message => $invalid) {
            try {
                participant_backup::restore($target->id, $target->cmid, $invalid, static fn(string $kind, int $id): int => $id);
                $this->fail('Manipulated Crossword board was accepted');
            } catch (\LogicException $e) {
                $this->assertSame($message, $e->getMessage());
                $tables = [provider::TABLE, 'mmogame_aa_users', 'mmogame_aa_grades', 'mmogame_aa_stats', 'mmogame_aa_states',
                    'mmogame_as_heuristic'];
                foreach ($tables as $table) {
                    $this->assertFalse($DB->record_exists($table, ['mmogameid' => $target->id]));
                }
            }
        }
    }

    /**
     * One seat, a separate grid on advance and no duel metadata.
     */
    public function test_alone(): void {
        global $USER;
        [$game, $record] = $this->fixture(mode: 'alone');
        $this->assertSame(1, provider::options($record)['seats']);
        $this->assertFalse(type_registry::mode($record)->accepts_seats(2));
        $bad = start_sessions::execute($game->get_id(), 'moodle', (string)$USER->id, 2, 3, 10);
        $this->assertSame('invalid_split_count', $bad['errorcode']);
        $game->update_state(1);
        $key = $this->keys($game, 1)[0];
        $board = open::execute($key)['boards'][0];
        foreach (array_keys($board['words']) as $index) {
            $board = $this->answer($key, $board, $index);
        }
        $this->assertSame(4, $board['grade']);
        $this->assertArrayNotHasKey('challenger', $board);
        $next = submit::execute($key, $board['attemptkey'], $board['revision'], 0, 'next')['boards'][0];
        $this->assertSame(2, $next['round']);
        $this->assertSame(4, $next['grade']);
        $this->assertFalse($next['complete']);
        $this->assertSame($next['attemptkey'], open::execute($key)['boards'][0]['attemptkey']);
    }

    /**
     * Two real accounts play the same board at different times. Both receive exclusive-word bonuses once.
     */
    public function test_aduel_settlement(): void {
        global $DB;
        [$game, $record] = $this->fixture('irt', mode: 'aduel');
        $other = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($other->id, $record->course, 'student');
        $game->update_state(1);
        $first = $this->keys($game, 1)[0];
        $a = open::execute($first)['boards'][0];
        $initial = $a['words'];
        $this->assertFalse($a['challenger']);
        foreach ([true, true, true, false] as $i => $solve) {
            $a = $this->answer($first, $a, $i, $solve);
        }
        $this->assertSame(3, $a['grade']);
        $this->assertFalse($a['ready']);
        $another = submit::execute($first, $a['attemptkey'], $a['revision'], 0, 'next')['boards'][0];
        $this->assertFalse($another['challenger']);
        $this->setUser($other);
        $second = $this->keys($game, 1)[0];
        $b = open::execute($second)['boards'][0];
        $this->assertTrue($b['challenger']);
        $this->assertNotSame($a['attemptkey'], $b['attemptkey']);
        $this->assertSame($initial, $b['words']);
        $this->assertArrayNotHasKey('lastrival', $b);
        foreach ([true, false, false] as $i => $solve) {
            $b = $this->answer($second, $b, $i, $solve);
        }
        $end = $this->answer($second, $b, 3);
        $this->assertTrue($end['ready']);
        $this->assertSame(3, $end['grade']);
        $this->assertSame(1, $end['lastbonus']);
        $this->assertSame(5, $end['lastrival']);
        $this->assertSame(3, $this->answer($second, $b, 3)['grade']);
        $this->setAdminUser();
        $late = open::execute($first, statusonly: true)['boards'][0];
        $this->assertSame(5, $late['grade']);
        $this->assertSame(2, $late['lastbonus']);
        $this->assertSame(3, $late['lastrival']);
        $this->assertSame(1, $late['duelround']);
        $this->assertSame($another['attemptkey'], open::execute($first)['boards'][0]['attemptkey']);
        $this->assertSame(8, (int)$DB->get_field_sql('SELECT SUM(countused) FROM {mmogame_aa_stats}'));
        $this->assertTrue(mmogame_delete_instance((int)$record->id));
        $this->assertFalse($DB->record_exists(provider::TABLE, []));
    }

    /**
     * An incomplete challenge cannot be assigned. Periods never share a challenge.
     */
    public function test_aduel_unfinished(): void {
        [$game, $record, $cmid] = $this->fixture(mode: 'aduel');
        $game->update_state(1);
        $key = $this->keys($game, 1)[0];
        $a = open::execute($key)['boards'][0];
        $this->answer($key, $a, 0);
        $other = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($other->id, $record->course, 'student');
        $this->setUser($other);
        $second = $this->keys($game, 1)[0];
        $b = open::execute($second)['boards'][0];
        $this->assertFalse($b['challenger']);
        foreach (array_keys($b['words']) as $index) {
            $b = $this->answer($second, $b, $index);
        }
        $this->setAdminUser();
        teacher::apply($cmid, 'nextnumgame', 1);
        teacher::apply($cmid, 'state1', 2);
        $fresh = open::execute($key)['boards'][0];
        $this->assertFalse($fresh['challenger']);
        $this->assertSame(0, $fresh['grade']);
    }

    /**
     * All seats start together. Accuracy wins and finish order breaks ties.
     */
    public function test_race(): void {
        global $DB;
        [$game, $record] = $this->fixture(mode: 'splitrace', seats: 3);
        $game->update_state(1);
        $keys = $this->keys($game, 3);
        $all = implode(',', $keys);
        $boards = open::execute($all)['boards'];
        $this->assertCount(3, array_unique(array_column($boards, 'attemptkey')));
        $this->assertSame($boards[0]['words'], $boards[1]['words']);
        $this->assertSame($boards[0]['words'], $boards[2]['words']);
        $this->assertSame(1, (int)$DB->get_field_sql('SELECT COUNT(DISTINCT timestart) FROM {mmogame_crossword_boards}'));
        foreach ([0, 2, 1] as $position => $seat) {
            $board = $boards[$seat];
            foreach (array_keys($board['words']) as $i) {
                $board = $this->answer($keys[$seat], $board, $i, $seat !== 0 || $i !== 0);
            }
            $this->assertSame($position + 1, $board['finishpos']);
            $this->assertSame($position === 2, $board['ready']);
            if ($seat === 0) {
                $this->assertSame($boards[1]['words'], open::execute($all)['boards'][1]['words']);
            }
        }
        $result = open::execute($all)['boards'];
        $this->assertSame([3, 2, 1], array_column($result, 'place'));
        $token = $boards[0]['attemptkey'];
        $next = open::execute($all, advance: $token)['boards'];
        $this->assertSame([2, 2, 2], array_column($next, 'round'));
        $this->assertSame([3, 4, 4], array_column($next, 'grade'));
        $this->assertSame($next, open::execute($all, advance: $token)['boards']);
        $this->assertSame(6, $DB->count_records(provider::TABLE, ['mmogameid' => $record->id]));
    }

    /**
     * Only the complete ordered station may start a cooperative board or race.
     */
    public function test_incomplete_station(): void {
        global $DB;
        foreach (['splitrace', 'cooperative'] as $mode) {
            [$game] = $this->fixture(mode: $mode);
            $game->update_state(1);
            $keys = $this->keys($game);
            foreach ([$keys[0], implode(',', array_reverse($keys))] as $invalid) {
                try {
                    open::execute($invalid);
                    $this->fail('Invalid station accepted');
                } catch (\invalid_parameter_exception $e) {
                    $this->assertFalse($DB->record_exists(provider::TABLE, []));
                }
            }
        }
    }

    /**
     * A finished player must wait for all other players before advancing.
     */
    public function test_early_advance(): void {
        [$game] = $this->fixture(mode: 'splitrace');
        $game->update_state(1);
        $keys = $this->keys($game);
        $all = implode(',', $keys);
        $board = open::execute($all)['boards'][0];
        foreach (array_keys($board['words']) as $i) {
            $board = $this->answer($keys[0], $board, $i);
        }
        try {
            submit::execute($keys[0], $board['attemptkey'], $board['revision'], 0, 'next');
            $this->fail('Single-seat advance was accepted');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame(1, open::execute($all)['boards'][0]['round']);
        }
        $this->expectException(\invalid_parameter_exception::class);
        open::execute($all, advance: $board['attemptkey']);
    }

    /**
     * One grid, two directions, separate credentials, per-seat statistics and one total.
     */
    public function test_cooperative(): void {
        global $DB;
        [$game] = $this->fixture('irt', mode: 'cooperative');
        $game->update_state(1);
        $keys = $this->keys($game);
        $all = implode(',', $keys);
        $boards = open::execute($all)['boards'];
        $this->assertSame($boards[0]['words'], $boards[1]['words']);
        $points = [0, 0];
        foreach ($boards[0]['words'] as $index => $word) {
            $owner = $word['dir'] - 1;
            $points[$owner]++;
            $boards[$owner] = $this->answer($keys[$owner], $boards[$owner], $index);
            $live = open::execute($all)['boards'];
            $this->assertSame($live[0]['words'], $live[1]['words']);
            $this->assertSame($points, array_column($live, 'grade'));
            $this->assertSame(array_sum($points), $live[0]['teamscore']);
            $this->assertSame($points, array_column($live, 'revision'));
        }
        $this->assertTrue($live[0]['complete']);
        $this->assertTrue($live[1]['complete']);
        $this->assertSame(4, $live[1]['teamscore']);
        $this->assertSame(4, (int)$DB->get_field_sql('SELECT SUM(countused) FROM {mmogame_aa_stats}'));
        $next = open::execute($all, advance: $live[0]['attemptkey'])['boards'];
        $this->assertSame([2, 2], array_column($next, 'round'));
        $this->assertSame([0, 0], array_column($next, 'teamscore'));
        $this->assertSame($next[0]['words'], $next[1]['words']);
    }

    /**
     * The server rejects a word owned by the other direction, including reveals.
     */
    public function test_wrong_direction(): void {
        [$game] = $this->fixture(mode: 'cooperative');
        $game->update_state(1);
        $keys = $this->keys($game);
        $boards = open::execute(implode(',', $keys))['boards'];
        $wrong = 2 - $boards[0]['words'][0]['dir'];
        $this->expectException(\moodle_exception::class);
        $this->answer($keys[$wrong], $boards[$wrong], 0, false);
    }

    /**
     * The settings-only transport preserves the chosen mode and authoritative number of seats.
     */
    public function test_mode_settings(): void {
        foreach (['alone' => 1, 'aduel' => 1, 'splitrace' => 8, 'cooperative' => 2] as $mode => $count) {
            [$game, $record] = $this->fixture(mode: $mode, seats: 8);
            $backup = settings::project($record, false);
            $restored = settings::restore($backup, (int)$record->course, static fn(int $id): int => $id + 1);
            $this->assertSame($mode, $restored->mode);
            $this->assertSame($count, provider::options($restored)['seats']);
            $this->assertSame(0, $restored->enabled);
        }
    }

    /**
     * The two seat selectors keep different ranges and save a single portable seat count.
     */
    public function test_station_form_fields(): void {
        [$game, $record] = $this->fixture(mode: 'splitrace', seats: 8);
        $provider = new provider();
        $provider->set_defaults($record);
        $this->assertSame(8, $record->typecrossword_raceseats);
        $record->typecrossword_seats = 1;
        $record->typecrossword_raceseats = '3';
        $this->assertSame([], $provider->validate($record));
        $provider->prepare($record);
        $this->assertSame(['seats' => 3, 'words' => 4], provider::options($record));
        $record->typecrossword_raceseats = 1;
        $this->assertArrayHasKey('typecrossword_raceseats', $provider->validate($record));
        $record->mode = 'split';
        $provider->prepare($record);
        $this->assertSame(1, provider::options($record)['seats']);
        $game->update_state(1);
        open::execute(implode(',', $this->keys($game, 8)));
        $record->mode = 'splitrace';
        $record->typecrossword_raceseats = 3;
        $this->expectException(\moodle_exception::class);
        $provider->prepare($record);
    }

    /**
     * All eight seats rotate as a group when a previously selected entry becomes unavailable.
     */
    public function test_race_replacement(): void {
        global $DB;
        [$game, $record] = $this->fixture('irt', mode: 'splitrace', seats: 8);
        $game->update_state(1);
        $keys = $this->keys($game, 8);
        $all = implode(',', $keys);
        $boards = open::execute($all)['boards'];
        $this->assertCount(8, array_unique(array_column($boards, 'attemptkey')));
        $first = $DB->get_record(provider::TABLE, ['attemptkey' => $boards[0]['attemptkey']], '*', MUST_EXIST);
        $id = json_decode($first->layout, true)[0]['id'];
        $this->answer($keys[7], $boards[7], 0);
        $DB->set_field('question_versions', 'status', 'draft', ['questionbankentryid' => $id]);
        $changed = $this->answer($keys[1], $boards[1], 0);
        $this->assertSame('changed', $changed['feedback']);
        $next = open::execute($all)['boards'];
        $this->assertSame(1, $next[7]['grade']);
        foreach ($next as $pos => $seat) {
            $this->assertSame(2, $seat['round']);
            $this->assertSame($next[0]['words'], $seat['words']);
            $this->assertNotSame($boards[$pos]['attemptkey'], $seat['attemptkey']);
        }
        $this->assertSame(16, $DB->count_records(provider::TABLE, ['mmogameid' => $record->id]));
        $record->typecrossword_seats = 4;
        $this->assertArrayHasKey('typemode', type_registry::validate($record));
        $record->mode = 'alone';
        $this->assertArrayHasKey('typemode', type_registry::validate($record));
    }

    /**
     * After a pause and resume the second seat sees all verified crossings and no duplicate points.
     */
    public function test_cooperative_resume(): void {
        global $DB;
        [$game, $record, $cmid] = $this->fixture(mode: 'cooperative');
        teacher::apply($cmid, 'state1', 1);
        $keys = $this->keys($game);
        $all = implode(',', $keys);
        $boards = open::execute($all)['boards'];
        $owner = $boards[0]['words'][0]['dir'] - 1;
        $a = $this->answer($keys[$owner], $boards[$owner], 0);
        $retry = $this->answer($keys[$owner], $boards[$owner], 0);
        $this->assertSame('resume', $retry['feedback']);
        $this->assertSame(1, $retry['teamscore']);
        teacher::apply($cmid, 'state0', 1);
        $waiting = open::execute($all);
        $this->assertSame(0, $waiting['state']);
        $this->assertSame([], $waiting['boards'][0]['words']);
        teacher::apply($cmid, 'state1', 1);
        $resumed = open::execute($all)['boards'];
        $this->assertSame($a['words'], $resumed[1 - $owner]['words']);
        $this->assertSame([1, 1], array_column($resumed, 'teamscore'));
        $this->assertSame(2, $DB->count_records(provider::TABLE, ['mmogameid' => $record->id]));
        $this->assertTrue(mmogame_delete_instance((int)$record->id));
        $this->assertFalse($DB->record_exists(provider::TABLE, ['mmogameid' => $record->id]));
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
        [$source, $cmid, , $studentid] = $this->played_private_crossword($selection);
        $pupil = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($pupil->id, $source->course, 'student');
        $DB->set_field('mmogame', 'enabled', 1, ['id' => $source->id]);
        $this->setUser($pupil);
        $key = start_sessions::execute((int)$source->id, 'moodle', (string)$pupil->id, 1, 3, 10)['sessionkeys'][0];
        $board = open::execute($key)['boards'][0];
        $this->answer($key, $board, 0);
        $this->setAdminUser();
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $source->id]);
        \mod_mmogame\private_type_privacy_scenario::check(
            $this,
            $source,
            $cmid,
            $studentid,
            (int)$pupil->id,
            provider::TABLE,
            'crossword_boards'
        );
    }

    /**
     * Open nine boards with nine avatar choices and score only the final seat.
     */
    public function test_split_nine_players(): void {
        global $DB;
        [$game, $record] = $this->fixture(seats: 9);
        $this->assertSame(9, provider::options($record)['seats']);
        $keys = $this->keys($game, 9);
        $game->update_state(1);
        $avatars = array_keys($DB->get_records('mmogame_aa_avatars', [], 'id', 'id', 0, 9));
        $this->assertCount(9, $avatars);
        $opened = open::execute(implode(',', $keys), implode(',', $avatars));
        $this->assertCount(9, array_unique(array_column($opened['boards'], 'attemptkey')));
        $board = $opened['boards'][8];
        $answer = self::WORDS[$board['words'][0]['clue']];
        $reply = submit::execute($keys[8], $board['attemptkey'], $board['revision'], 0, 'check', $answer);
        $this->assertSame(8, $reply['boards'][0]['slot']);
        $this->assertSame(1, $reply['boards'][0]['grade']);
        $this->assertSame(0, open::execute(implode(',', $keys))['boards'][0]['grade']);
    }
}
