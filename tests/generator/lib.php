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
 * mod_mmogame Data generator.
 *
 * @package    mod_mmogame
 * @category   test
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * MMOGame data generator class.
 *
 * @package    mod_mmogame
 * @category   test
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mod_mmogame_generator extends testing_module_generator {
    /**
     * Creates instance of game record with default values.
     *
     * @param null $record
     * @param array|null $options
     * @return object mmogame instance
     * @throws coding_exception
     */
    public function create_instance($record = null, ?array $options = null): object {
        global $CFG;
        require_once($CFG->libdir . '/resourcelib.php');

        return parent::create_instance($record, (array)$options);
    }

    /**
     * Creates a question in the database.
     *
     * @param int $categoryid
     * @param string $name
     * @param string $questiontext
     * @param array $answers
     * @param array $answerids
     * @param array $answertexts
     * @return int question id
     * @throws dml_exception
     */
    public function create_multichoice_question(
        int $categoryid,
        string $name,
        string $questiontext,
        array $answers,
        array &$answerids,
        array &$answertexts
    ): int {
        global $DB;

        $answerids = $answertexts = [];
        $answers = array_values($answers);
        if (count($answers) < 2) {
            throw new \core\exception\coding_exception('At least two answers are required.');
        }
        foreach ($answers as $answer) {
            if (!is_string($answer) || trim($answer) === '') {
                throw new \core\exception\coding_exception('Answers must be non-empty strings.');
            }
        }

        $formanswers = [];
        $fractions = [];
        $feedback = [];
        foreach ($answers as $index => $answer) {
            $formanswers[] = ['text' => $answer, 'format' => FORMAT_PLAIN];
            $fractions[] = $index === 0 ? 1.0 : 0.0;
            $feedback[] = ['text' => '', 'format' => FORMAT_HTML];
        }

        // The core generator recursively merges overrides with the one_of_four template.
        // Explicitly blank its unused form slots so no default answers survive the merge.
        $formslots = max(5, count($answers));
        $formanswers = array_pad($formanswers, $formslots, ['text' => '', 'format' => FORMAT_PLAIN]);
        $fractions = array_pad($fractions, $formslots, 0.0);
        $feedback = array_pad($feedback, $formslots, ['text' => '', 'format' => FORMAT_HTML]);

        // The template also contains two hints; empty arrays alone do not override them.
        $emptyhints = array_fill(0, 2, ['text' => '', 'format' => FORMAT_HTML]);

        // Let Moodle create the question, bank entry, version and type-specific options.
        $questiongenerator = $this->datagenerator->get_plugin_generator('core_question');
        $question = $questiongenerator->create_question('multichoice', 'one_of_four', [
            'category' => $categoryid,
            'name' => $name,
            'questiontext' => ['text' => $questiontext, 'format' => FORMAT_HTML],
            'generalfeedback' => ['text' => '', 'format' => FORMAT_HTML],
            'defaultmark' => 1,
            'single' => 1,
            'shuffleanswers' => 1,
            'layout' => 0,
            'answernumbering' => 'abc',
            'shownumcorrect' => 0,
            'noanswers' => $formslots,
            'answer' => $formanswers,
            'fraction' => $fractions,
            'feedback' => $feedback,
            'correctfeedback' => ['text' => '', 'format' => FORMAT_HTML],
            'partiallycorrectfeedback' => ['text' => '', 'format' => FORMAT_HTML],
            'incorrectfeedback' => ['text' => '', 'format' => FORMAT_HTML],
            'numhints' => 0,
            'hint' => $emptyhints,
            'hintclearwrong' => [0, 0],
            'hintshownumcorrect' => [0, 0],
        ]);

        // Keep the existing contract: first returned answer ID is the correct one.
        $records = $DB->get_records('question_answers', ['question' => $question->id], 'id ASC');
        foreach ($records as $record) {
            $answerids[] = (int)$record->id;
            $answertexts[] = $record->answer;
        }
        if (count($answerids) !== count($answers)) {
            throw new \core\exception\coding_exception('Generated answer count does not match the requested count.');
        }
        return (int)$question->id;
    }

    /**
     * Create a question category in a course's test question bank.
     *
     * @param int $courseid Course ID.
     * @return stdClass Question category record.
     */
    public function create_bank_category(int $courseid): stdClass {
        $questiongenerator = $this->datagenerator->get_plugin_generator('core_question');
        // Moodle 5.x stores shared question banks in mod_qbank contexts.
        if (\mod_mmogame\local\qbank\question_pool_access::uses_activity_banks()) {
            $bank = $this->datagenerator->create_module('qbank', ['course' => $courseid]);
            $context = \core\context\module::instance($bank->cmid);
        } else {
            $context = \core\context\course::instance($courseid);
        }
        return $questiongenerator->create_question_category(['contextid' => $context->id]);
    }

    /**
     * Create a named, playable fixture for browser acceptance tests.
     *
     * @param array|stdClass $record Course shortname, name and mode.
     * @return stdClass Activity instance.
     */
    public function create_browser_game($record): stdClass {
        global $DB;
        $record = (array)$record;
        $course = $DB->get_record('course', ['shortname' => $record['course']], '*', MUST_EXIST);
        $mode = $record['mode'];
        if (!in_array($mode, ['alone', 'split', 'aduel', 'arguegraph', 'majority', 'unanimity'], true)) {
            throw new \coding_exception('Unsupported browser fixture mode.');
        }
        $category = $this->create_bank_category((int)$course->id);
        for ($i = 1; $i <= 2; $i++) {
            $ids = $texts = [];
            $this->create_multichoice_question(
                (int)$category->id,
                'Browser question ' . $i,
                'Choose one: ' . $i,
                ['First ' . $i, 'Second ' . $i, 'Third ' . $i],
                $ids,
                $texts
            );
        }
        return $this->datagenerator->create_module('mmogame', [
            'course' => $course->id, 'name' => $record['name'], 'qbank' => 'moodlequestion',
            'categoryid1' => $category->id, 'pin' => 123456, 'numgame' => 1, 'type' => 'quiz',
            'mode' => $mode, 'typemode' => 'quiz-' . $mode,
            'kinduser' => $record['kinduser'] ?? ($mode === 'arguegraph' ? 'guid' : 'moodle'),
            'selection' => 'heuristic', 'enabled' => 1, 'language' => 'en',
        ]);
    }
}
