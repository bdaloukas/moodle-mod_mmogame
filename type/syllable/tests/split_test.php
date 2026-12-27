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

namespace mmogametype_syllable;

use mmogametype_syllable\external\play;
use mmogametype_syllable\local\mmogametype_syllable_split;
use mmogametype_syllable\local\provider;
use mmogametype_syllable\local\puzzle;
use mmogametype_syllable\local\segmenter;
use mmogametype_syllable\local\teacher;
use mmogametype_syllable\local\word_bank;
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
 * Syllable Split tests using Moodle question versions, admission, scoring and cleanup.
 *
 * @package mmogametype_syllable
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @coversNothing
 */
final class split_test extends \advanced_testcase {
    /**
     * Digraphs, stress, diaeresis, doubling, adjacent vowels and final sigma.
     */
    public function test_greek(): void {
        $cases = [
            'Θάλασσα' => 'ΘΑ-ΛΑΣ-ΣΑ', 'Πάτρα' => 'ΠΑ-ΤΡΑ', 'ΣπάΡτη' => 'ΣΠΑΡ-ΤΗ',
            'Αθήνα' => 'Α-ΘΗ-ΝΑ', 'ΣΧΟΛΕΙΟ' => 'ΣΧΟ-ΛΕΙ-Ο', 'άστρο' => 'Α-ΣΤΡΟ',
            'παϊδάκι' => 'ΠΑ-Ϊ-ΔΑ-ΚΙ', 'αυτοκίνητο' => 'ΑΥ-ΤΟ-ΚΙ-ΝΗ-ΤΟ', 'ρολόι' => 'ΡΟ-ΛΟ-Ι',
            'ΟΔΥΣΣΕΑΣ' => 'Ο-ΔΥΣ-ΣΕ-ΑΣ', 'παιδιά' => 'ΠΑΙ-ΔΙΑ', 'μαϊμού' => 'ΜΑ-Ϊ-ΜΟΥ',
            "Αθη\u{0301}να" => 'Α-ΘΗ-ΝΑ', 'κούκλα' => 'ΚΟΥ-ΚΛΑ', 'ουρανός' => 'ΟΥ-ΡΑ-ΝΟΣ',
        ];
        foreach ($cases as $word => $division) {
            $this->assertSame(explode('-', $division), segmenter::split($word), $word);
        }
    }

    /**
     * Vowel groups, consonant-le, silent final e, repeated syllables and explicit overrides.
     */
    public function test_english(): void {
        $cases = [
            'computer' => 'COM-PU-TER', 'apple' => 'AP-PLE', 'banana' => 'BA-NA-NA',
            'RainBow' => 'RAIN-BOW', 'table' => 'TA-BLE', 'little' => 'LIT-TLE',
            'hello' => 'HEL-LO', 'rabbit' => 'RAB-BIT', 'butterfly' => 'BUT-TER-FLY',
            'teacher' => 'TEACH-ER', 'elephant' => 'EL-E-PHANT', 'sunshine' => 'SUN-SHINE',
        ];
        foreach ($cases as $word => $division) {
            $this->assertSame(explode('-', $division), segmenter::split($word), $word);
        }
        $this->assertSame(['A', 'NI', 'MAL'], segmenter::split('a-ni-mal'));
        $this->assertSame(['EL', 'E', 'PHANT'], segmenter::split('el·e·phant', true));
        $this->assertSame(['ΘΑ', 'ΛΑΣ', 'ΣΑ'], segmenter::split('Θά-λασ-σα', true));
        $this->assertSame([], segmenter::split('computer', true));
    }

    /**
     * Tones influence the cut but are never printed. Accented duplicates share the same counter.
     */
    public function test_unaccented_capitals(): void {
        $parts = segmenter::split('μπανάνα');
        $this->assertSame(['ΜΠΑ', 'ΝΑ', 'ΝΑ'], $parts);
        $this->assertSame($parts, segmenter::split('ΜΠΑ-ΝΆ-ΝΑ'));
        $this->assertSame(['ΜΑ', 'ΜΑ'], segmenter::split('μαμά'));
        $this->assertSame(['ΜΑ', 'Ϊ', 'ΟΥ'], segmenter::split('Μαΐου'));
        $this->assertSame(['ΜΑ', 'Ι', 'ΟΣ'], segmenter::split('Μάιος'));
        $this->assertSame(['Α', 'Υ', 'ΠΝΟΣ'], segmenter::split('άυπνος'));
        $this->assertSame(['ΠΑΙ', 'ΔΙΑ'], segmenter::split('ΠΑΙΔΙΑ'));
        $this->assertSame(['ΠΑΙ', 'ΔΙ', 'Α'], segmenter::split('ΠΑΙ-ΔΙ-Α'));
        $this->assertSame(['ΜΑ', 'ΤΙΑ'], segmenter::split('ΜΑΤΙΑ'));
        $this->assertSame(['ΡΟ', 'ΛΟ', 'Ι'], segmenter::split('ΡΟΛΟΙ'));
        $this->assertSame(['ΣΧΟ', 'ΛΕΙΟ'], segmenter::split('σχολειό'));
        $this->assertSame(['ΜΑ', 'Ϊ', 'ΟΥ'], segmenter::split("ΜΑ-Ι\u{0308}\u{0301}-ΟΥ"));
        $this->assertSame(['Α', 'Ϋ', 'ΠΝΙ', 'Α'], segmenter::split("Α-Υ\u{0308}\u{0301}-ΠΝΙ-Α"));
        $word = ['clue' => 'Φρούτο', 'parts' => $parts, 'word' => 'ΜΠΑΝΑΝΑ', 'version' => 44];
        $layout = puzzle::build([10 => $word]);
        $public = puzzle::visible($layout, [10 => $word]);
        $this->assertSame(['ΝΑ', 'ΜΠΑ'], $public['tiles']);
        $this->assertSame([2, 1], $public['counts']);
        $this->assertTrue(puzzle::matches($layout, [10 => $word], 0, [1, 0, 0]));
        $layout['targets'][0]['resolved'] = 'found';
        $this->assertSame('ΜΠΑΝΑΝΑ', puzzle::visible($layout, [10 => $word])['clues'][0]['word']);
    }

    /**
     * Malformed spelling, more than eight units, mixed alphabets and monosyllables.
     */
    public function test_exclusions(): void {
        foreach (
            ['', 'book', 'one', 'φως', 'γη', 'α*α', 'μήλο2', 'mήλο', '-μήλο', 'μή--λο', 'μή-λο-', 'Νέα Υόρκη',
                'σ-πίτι', 'a--ble', 'a-b', 'a-a-a-a-a-a-a-a-a', 'a-a-a-a-@@@@@@@@@@@', str_repeat('ba', 17)] as $word
        ) {
            $this->assertSame([], segmenter::split($word), $word);
        }
        $this->assertSame('ένα δύο', word_bank::plain('<p>ένα</p><script>hidden</script>δύο'));
    }

    /**
     * Identical syllables can be spent exactly as many times as they occur.
     */
    public function test_multiplicity(): void {
        $pool = [
            72 => ['clue' => 'Fruit', 'parts' => ['BA', 'NA', 'NA'], 'version' => 213, 'word' => 'BANANA'],
            98 => ['clue' => 'Name', 'parts' => ['NA', 'NA'], 'version' => 214, 'word' => 'NANA'],
        ];
        $layout = puzzle::build($pool);
        $board = puzzle::visible($layout, $pool);
        $this->assertCount(2, $board['tiles']);
        $na = array_search('NA', $board['tiles'], true);
        $ba = array_search('BA', $board['tiles'], true);
        $index = array_search(72, array_column($layout['targets'], 'id'), true);
        $this->assertSame(4, $board['counts'][$na]);
        $this->assertTrue(puzzle::valid($layout, $pool));
        $this->assertTrue(puzzle::matches($layout, $pool, $index, [$ba, $na, $na]));
        $this->assertFalse(puzzle::matches($layout, $pool, $index, [$na, $ba, $na]));
        $layout['targets'][$index]['resolved'] = 'found';
        $after = puzzle::visible($layout, $pool);
        $this->assertSame(2, $after['counts'][$na]);
        $this->assertSame(0, $after['counts'][$ba]);
        $this->assertSame('BANANA', $after['clues'][$index]['word']);
        $this->assertArrayNotHasKey('parts', $after['clues'][1 - $index]);
        $this->assertTrue(puzzle::matches($layout, $pool, 1 - $index, [$na, $na]));
        $this->expectException(\invalid_parameter_exception::class);
        puzzle::matches($layout, $pool, 1 - $index, [$ba, $na]);
    }

    /**
     * Two syllable sequences spelling the same word are not interchangeable.
     */
    public function test_boundaries(): void {
        $pool = [
            1 => ['clue' => 'A', 'parts' => ['PA', 'PER'], 'word' => 'PAPER', 'version' => 8],
            2 => ['clue' => 'B', 'parts' => ['PAP', 'ER', 'Y'], 'word' => 'PAPERY', 'version' => 9],
        ];
        $layout = puzzle::build($pool);
        $ids = array_flip($layout['tiles']);
        $i = array_search(1, array_column($layout['targets'], 'id'), true);
        $this->assertFalse(puzzle::matches($layout, $pool, $i, [$ids['PAP'], $ids['ER']]));
        $pool[1]['parts'] = ['PAP', 'ER'];
        $this->assertFalse(puzzle::valid($layout, $pool));
        $this->assertSame(['ER', 'PAP'], puzzle::build([$pool[1]])['tiles']);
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
            $answers = [$student ? 'μπα-νά-να' : 'Οδυσσέας', 'Πάτρα', 'ΠΑΤΡΑ', 'Μακεδονία', 'X*Y'];
            foreach ($answers as $i => $answer) {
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
            'pin' => 145612, 'numgame' => 1, 'type' => 'syllable', 'mode' => $mode, 'typesyllable_seats' => $seats,
            'typemode' => 'syllable-' . $mode, 'selection' => $selection, 'enabled' => 1,
            'kinduser' => $kind, 'typesyllable_division' => 1, 'groupmode' => 0,
        ]);
        $game = mmogame::create(new mmogame_database_moodle(), (int)$record->id);
        $this->assertInstanceOf(mmogametype_syllable_split::class, $game);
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
        $args = [$keys, 'select', '', 7, $board['key'], 0, 0, implode(',', $target['order'])];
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
            $reveal = $this->call($keys, 'reveal', '', 7, $board['key'], $i, $i);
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
        $args = [$keys, 'select', '', 0, $board['key'], 0, 0, implode(',', $target['order'])];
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
            $this->call($keys, 'reveal', '', 0, $opened['boards'][1]['key'], 0, 0);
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
            $bc->get_plan()->get_setting('filename')->set_value('syllable-' . bin2hex(random_bytes(6)) . '.mbz');
            $bc->finish_ui();
            $bc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $bc->get_status());
            $file = $bc->get_results()['backup_destination'];
            $mbz = make_request_directory() . '/syllable.mbz';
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
            $this->assertSame('syllable', $copy->type);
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
        $this->assertSame('syllable', $settings->type);
        $this->assertSame(1, json_decode($settings->modeparams)->division);
        $game->update_state(1);
        $this->call($keys, 'open');
        [$other, $otherkeys, $othergame] = $this->fixture();
        $othergame->update_state(1);
        $this->call($otherkeys, 'open');
        $provider = type_registry::get('syllable');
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
        $single = array_search(1, $board['counts'], true);
        foreach (
            [
            ['select', '', 0, $key, 0, -1, '0,1'],
            ['select', '', 0, $key, 0, 0, '0'],
            ['select', '', 0, $key, 0, 0, '01,1'],
            ['select', '', 0, $key, 0, 0, '1,-1'],
            ['select', '', 0, $key, 0, 0, '0,0,0,0,0,0,0,0,0'],
            ['select', '', 0, $key, 0, 0, implode(',', array_fill(0, $board['clues'][0]['length'], 99))],
            ['select', '', 0, $key, 0, 0, implode(',', array_fill(0, $board['clues'][0]['length'], $single))],
            ['reveal', '', 0, $key, 0, 0, '0,1'],
            ['reveal', '', 0, $key, 0, 4],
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
        $reverse = implode(',', array_reverse($this->solution($board)['order']));
        $miss = $this->call($keys, 'select', '', 0, $key, 0, 0, $reverse);
        $this->assertSame('miss', $miss['feedback']);
        $this->assertSame([0, 0], $miss['grades']);
        $this->assertSame(1, $miss['boards'][0]['revision']);
        $this->assertSame('stale', $this->call($keys, 'select', '', 0, $key, 0, 0, $reverse)['feedback']);
        $this->assertSame($opened['boards'][1], $this->call($keys, 'open')['boards'][1]);
    }

    /**
     * Only admitted options can be submitted or round-tripped through the parent.
     */
    public function test_options(): void {
        $provider = new provider();
        $this->assertSame(provider::DEFAULTS, $provider->options(new \stdClass()));
        $game = (object)['typesyllable_words' => '6', 'typesyllable_division' => '2', 'typesyllable_seats' => '8'];
        $provider->prepare($game);
        $this->assertSame(['words' => 6, 'division' => 2, 'seats' => 8], $provider->options($game, false));
        $restored = (object)['modeparams' => $provider->portable_params($game)];
        $provider->set_defaults($restored);
        $this->assertSame(8, $restored->typesyllable_seats);
        foreach (
            [
            '{"words":0}', '{"seats":10}', '{"seats":null}', '{"division":4}', '{"extra":1}', '[]', '{', '{"words":true}',
            ] as $raw
        ) {
            $this->assertArrayHasKey('typemode', $provider->validate((object)['modeparams' => $raw]));
        }
        $this->assertArrayHasKey('selection', $provider->validate((object)['selection' => 'unknown']));
        $this->assertSame(array_keys(provider::MODES), array_keys($provider->modes()));
    }

    /**
     * A changed source retires the old tray. Replaying a previous board cannot score.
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
        $move = [$keys, 'select', '', 0, $board['key'], 0, $index, implode(',', $target['order'])];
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
            $index,
            $solve ? implode(',', $target['order']) : ''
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
    private function played_private_syllable(string $selection): array {
        global $DB, $USER;
        $this->begin();
        [$record, $keys, $game] = $this->fixture(1, $selection, false, 'moodle', 'alone', true);
        $studentid = (int)$USER->id;
        $game->update_state(1);
        $state = $this->call($keys, 'open');
        $board = $state['boards'][0];
        $order = $this->solution($board)['order'];
        $wrong = $order;
        $different = null;
        foreach ($order as $index => $pos) {
            if ($pos !== $order[0]) {
                $different = $index;
                break;
            }
        }
        $this->assertNotNull($different);
        [$wrong[0], $wrong[$different]] = [$wrong[$different], $wrong[0]];
        $state = $this->call($keys, 'select', '', 0, $board['key'], $board['revision'], 0, implode(',', $wrong));
        $this->assertSame('miss', $state['feedback']);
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
        $this->native_private_syllable('heuristic');
    }

    /**
     * Validate the native Moodle archive with online IRT, preserving stored calibration.
     */
    public function test_native_online_irt_backup_restore(): void {
        $this->native_private_syllable('irt');
    }

    /**
     * Transport independent history through native backup and restore, not an identity-only map.
     *
     * @param string $selection Selection method.
     */
    private function native_private_syllable(string $selection): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        [$record, $source, $key, $studentid] = $this->played_private_syllable($selection);
        $scope = ['mmogameid' => $record->id];
        $before = array_values($DB->get_records(provider::TABLE, $scope, 'numattempt ASC'));
        $this->assertCount(2, $before);
        $this->assertEquals(1, $before[0]->mistakes);
        $first = json_decode($before[0]->layout, true, 16, JSON_THROW_ON_ERROR);
        $repeated = array_filter(
            $first['targets'],
            static fn($target) => count($target['order']) > count(array_unique($target['order']))
        );
        $this->assertNotEmpty($repeated);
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
            $bc->get_plan()->get_setting('filename')->set_value('syllable-users-' . bin2hex(random_bytes(6)) . '.mbz');
            $bc->finish_ui();
            $bc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $bc->get_status());
            $file = $bc->get_results()['backup_destination'];
            $mbz = make_request_directory() . '/syllable-users.mbz';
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
            $this->assertSame('syllable', $copy->type);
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
                $this->assertSame($old['tiles'], $new['tiles']);
                $this->assertCount(count($old['targets']), $new['targets']);
                foreach ($old['targets'] as $index => $item) {
                    $mapped = $new['targets'][$index];
                    $this->assertSame($originalbank[$item['id']]['parts'], $bank[$mapped['id']]['parts']);
                    $querymap[$item['id']] = $mapped['id'];
                    foreach (['order', 'resolved', 'time'] as $field) {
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
     * Manipulated layouts or inconsistent results must reject the whole restore, including common rows.
     */
    public function test_participant_restore_rollback(): void {
        global $DB;
        [$record, $source] = $this->played_private_syllable('heuristic');
        [$settings] = participant_backup::backup($record->id, $record->cmid);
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
            'course' => $source->course, 'typemode' => 'syllable-alone', 'kinduser' => 'moodle', 'enabled' => 0,
            'pin' => 416372, 'selection' => 'heuristic', 'qbank' => 'moodlequestion', 'categoryid1' => $source->qbankparams,
        ]);
        $badboard = $badscore = $badlayout = $badtile = $badorder = $badstats = $data;
        $badboard['typedata']['boards'][0]['grade'] = 99;
        $badscore['common']['mmogame_aa_grades'][0]['grade'] = 99;
        $layout = json_decode($badlayout['typedata']['boards'][0]['layout'], true, 16, JSON_THROW_ON_ERROR);
        $layout['targets'][0]['by'] = 1;
        $badlayout['typedata']['boards'][0]['layout'] = json_encode($layout, JSON_THROW_ON_ERROR);
        $layout = json_decode($badtile['typedata']['boards'][0]['layout'], true, 16, JSON_THROW_ON_ERROR);
        $layout['tiles'][] = $layout['tiles'][0];
        $badtile['typedata']['boards'][0]['layout'] = json_encode($layout, JSON_THROW_ON_ERROR);
        $layout = json_decode($badorder['typedata']['boards'][0]['layout'], true, 16, JSON_THROW_ON_ERROR);
        $layout['targets'][0]['order'][0] = count($layout['tiles']);
        $badorder['typedata']['boards'][0]['layout'] = json_encode($layout, JSON_THROW_ON_ERROR);
        // Keep the common heuristic aggregate internally consistent, but disagree with the actual board.
        $stat = &$badstats['common']['mmogame_aa_stats'][0];
        $stat['countcorrect'] = 0;
        $stat['countused'] = 0;
        foreach ($badstats['common']['mmogame_as_heuristic'] as &$aggregate) {
            if (
                (int)$aggregate['queryid'] === (int)$stat['queryid'] &&
                (int)$aggregate['numgame'] === (int)$stat['numgame']
            ) {
                $aggregate['countcorrect'] = 0;
                $aggregate['countused'] = 0;
            }
        }
        unset($aggregate, $stat);
        $cases = [
            'Duplicate Syllable tile' => $badtile,
            'Invalid Syllable tile position' => $badorder,
            'Syllable participant statistics do not match the boards' => $badstats,
            'Invalid Syllable board result' => $badboard,
            'Syllable participant score does not match the boards' => $badscore,
            'Invalid participant record fields' => $badlayout,
        ];
        foreach ($cases as $message => $invalid) {
            try {
                participant_backup::restore($target->id, $target->cmid, $invalid, static fn(string $kind, int $id): int => $id);
                $this->fail('Manipulated Syllable board was accepted');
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
            $this->assertSame($original['tiles'], $state['boards'][0]['tiles']);
            $this->assertSame($original['counts'], $state['boards'][0]['counts']);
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
        $this->assertSame($state['boards'][0]['tiles'], $state['boards'][2]['tiles']);
        foreach ([2, 1, 0] as $i) {
            foreach (range(0, 3) as $j) {
                $state = $this->move($keys, $state['boards'][$i], $j, $i !== 2);
            }
            if ($i === 2) {
                $this->assertFalse($state['round']['done']);
                $this->assertArrayNotHasKey('word', $state['boards'][2]['clues'][0]);
                $this->assertArrayNotHasKey('parts', $state['boards'][2]['clues'][0]);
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
        $this->assertSame($next['boards'][1]['tiles'], $next['boards'][0]['tiles']);
        $this->assertFalse($next['round']['done']);
    }

    /**
     * Assigned clues, source version changes and individual attribution on a shared tray.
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
        $reverse = implode(',', array_reverse($this->solution($state['boards'][0])['order']));
        $miss = $this->call($keys, 'select', '', 0, $state['boards'][0]['key'], 0, 0, $reverse);
        $this->assertSame($state['boards'][0]['counts'], $miss['boards'][0]['counts']);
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
        $original->typesyllable_groupseats = 4;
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
            'typesyllable_words' => '1', 'typesyllable_seats' => '3',
            'typesyllable_groupseats' => '7', 'typesyllable_teamseats' => '5',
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
     * Import both bundled GIFT files with the Moodle parser. Test the literal-only policy too.
     */
    public function test_gift_banks(): void {
        global $CFG;
        $this->begin();
        require_once($CFG->libdir . '/questionlib.php');
        require_once($CFG->dirroot . '/question/format.php');
        require_once($CFG->dirroot . '/question/format/gift/format.php');
        $data = $this->getDataGenerator();
        $course = $data->create_course(['groupmode' => 0]);
        $generator = $data->get_plugin_generator('mod_mmogame');
        foreach (['el' => 'ΜΠΑΝΑΝΑ', 'en' => 'BANANA'] as $lang => $fruit) {
            $category = $generator->create_bank_category((int)$course->id);
            $file = 'syllable_demo_' . $lang . '.txt';
            $gift = new \qformat_gift();
            $gift->setCategory($category);
            $gift->setCourse($course);
            $gift->setFilename(__DIR__ . '/../docs/' . $file);
            $gift->setRealfilename($file);
            $gift->setMatchgrades('error');
            $gift->set_display_progress(false);
            $this->assertTrue($gift->importpreprocess());
            $this->assertTrue($gift->importprocess());
            $this->assertTrue($gift->importpostprocess());
            $data->get_plugin_generator('core_question')->create_question('shortanswer', 'frogtoad', [
                'category' => $category->id,
                'name' => 'Auto',
                'questiontext' => ['text' => 'Automatic', 'format' => FORMAT_HTML],
                'answer' => ['Καλημέρα', 'partial', '*'],
            ]);
            $game = (object)[
                'type' => 'syllable', 'mode' => 'alone', 'qbank' => 'moodlequestion', 'qbankparams' => (string)$category->id,
                'modeparams' => '{"division":2}',
            ];
            $manual = word_bank::load($game);
            $this->assertCount(12, $manual);
            $this->assertContains($fruit, array_column($manual, 'word'));
            foreach ($manual as $entry) {
                $this->assertTrue($entry['manual']);
                $this->assertMatchesRegularExpression('/^[A-ZΑ-ΡΣ-ΩΪΫ]+$/uD', $entry['word']);
                $this->assertSame($entry['word'], implode('', $entry['parts']));
            }
            $game->modeparams = '{"division":1}';
            $this->assertCount(13, word_bank::load($game));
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
        [$record, $source, , $studentid] = $this->played_private_syllable($selection);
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
            'syllable_boards'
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
        $hit = $this->call($keys, 'select', '', 8, $board['key'], 0, 0, implode(',', $target['order']));
        $this->assertSame('correct', $hit['feedback']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0, 1], $hit['grades']);
        $this->assertSame($boards[0], $this->call($keys, 'open')['boards'][0]);
    }
}
