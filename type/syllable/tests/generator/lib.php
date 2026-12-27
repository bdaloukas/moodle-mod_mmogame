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
 * Synthetic Syllable fixtures for browser acceptance tests.
 *
 * @package mmogametype_syllable
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Generate a playable short-answer activity using native Moodle records.
 */
class mmogametype_syllable_generator extends component_generator_base {
    /**
     * Create an enabled, initially stopped game and a private test question bank.
     *
     * @param array|stdClass $record Course shortname, name and mode.
     * @return stdClass Created activity.
     */
    public function create_browser_game($record): stdClass {
        global $DB;
        $record = (array)$record;
        $course = $DB->get_record('course', ['shortname' => $record['course']], '*', MUST_EXIST);
        $mode = $record['mode'];
        if (!array_key_exists($mode, \mod_mmogame\local\type_registry::get('syllable')->modes())) {
            throw new \coding_exception('Unsupported Syllable fixture mode.');
        }
        $category = $this->datagenerator->get_plugin_generator('mod_mmogame')->create_bank_category((int)$course->id);
        $questions = $this->datagenerator->get_plugin_generator('core_question');
        // The accents and repeated syllables exercise the displayed form.
        foreach (['μπα-νά-να', 'κα-ρά-βι', 'πα-ρά-θυ-ρο', 'κα-ρό-το'] as $index => $word) {
            $clue = 'Browser clue ' . ($index + 1);
            $questions->create_question('shortanswer', 'frogtoad', [
                'category' => $category->id,
                'name' => $clue,
                'questiontext' => ['text' => '<p>' . $clue . '</p>', 'format' => FORMAT_HTML],
                'answer' => [$word, 'partial', '*'],
                'fraction' => [1.0, 0.5, 0.0],
            ]);
        }
        return $this->datagenerator->create_module('mmogame', [
            'course' => $course->id,
            'name' => $record['name'],
            'qbank' => 'moodlequestion',
            'categoryid1' => $category->id,
            'pin' => 123456,
            'numgame' => 1,
            'type' => 'syllable',
            'mode' => $mode,
            'typesyllable_division' => 2,
            'typesyllable_words' => 4,
            'typemode' => 'syllable-' . $mode,
            'kinduser' => 'moodle',
            'selection' => 'heuristic',
            'enabled' => 1,
            'language' => 'en',
        ]);
    }
}
