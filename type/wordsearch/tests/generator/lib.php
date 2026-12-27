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
 * Synthetic WordSearch fixtures for browser acceptance tests.
 *
 * @package mmogametype_wordsearch
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Generate a playable short-answer activity using native Moodle records.
 */
class mmogametype_wordsearch_generator extends component_generator_base {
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
        if (!array_key_exists($mode, \mod_mmogame\local\type_registry::get('wordsearch')->modes())) {
            throw new \coding_exception('Unsupported WordSearch fixture mode.');
        }
        $category = $this->datagenerator->get_plugin_generator('mod_mmogame')->create_bank_category((int)$course->id);
        $questions = $this->datagenerator->get_plugin_generator('core_question');
        // Four distinct literal words, sufficient for every fixture mode.
        foreach (['CART', 'CARE', 'CARD', 'CAT'] as $index => $word) {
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
            'typemode' => 'wordsearch-' . $mode,
            'kinduser' => 'moodle',
            'selection' => 'heuristic',
            'enabled' => 1,
            'language' => 'en',
            'typewordsearch_seats' => 2,
            'typewordsearch_groupseats' => 2,
            'typewordsearch_teamseats' => 4,
            'typewordsearch_directions' => 3,
            'typewordsearch_words' => 4,
        ]);
    }
}
