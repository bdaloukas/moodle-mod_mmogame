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
 * Defines the mmogame module Settings form.
 *
 * @package    mod_mmogame
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

define('MMOGAME_PIN_DIGITS', 6);

define('MMOGAME_KINDUSER_GUID', 'guid');
define('MMOGAME_KINDUSER_MOODLE', 'moodle');

require_once(__DIR__ . '/../../course/moodleform_mod.php');

/**
 * class mod_mmogame_mod_form extends class moodleform_mod
 *
 * @package    mod_mmogame
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mod_mmogame_mod_form extends moodleform_mod {
    /**
     * Return the id.
     */
    public function get_id() {
        return $this->_instance;
    }

    /**
     * Definition of form.
     * @throws coding_exception
     * @throws dml_exception
     */
    protected function definition(): void {
        global $CFG;
        $mform = $this->_form;

        // -------------------------------------------------------------------------------
        $mform->addElement('header', 'general', get_string('general', 'form'));

        // Name.
        $mform->addElement('text', 'name', get_string('name'), ['size' => '64']);
        if (!empty($CFG->formatstringstriptags)) {
            $mform->setType('name', PARAM_TEXT);
        } else {
            $mform->setType('name', PARAM_CLEANHTML);
        }
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        if (!isset($g)) {
            $mform->setDefault('name', get_string('pluginname', 'mmogame'));
        }

        // Introduction.
        $this->standard_intro_elements(get_string('introduction', 'mmogame'));

        $qbankoptions = [];
        foreach (\mod_mmogame\local\type_registry::all() as $provider) {
            foreach ($provider->modes() as $definition) {
                if (in_array(MMOGAME_QBANK_MOODLEQUESTION, $definition->sources, true)) {
                    $qbankoptions[MMOGAME_QBANK_MOODLEQUESTION] = get_string('sourcemodule_question', 'mmogame');
                }
                if (in_array('', $definition->sources, true)) {
                    $qbankoptions[''] = get_string('noquestionbank', 'mod_mmogame');
                }
            }
        }

        $mform->addElement('select', 'qbank', get_string('sourcemodule', 'mmogame'), $qbankoptions);

        $this->definition_question($mform);

        $usersoptions = [];
        $usersoptions[MMOGAME_KINDUSER_GUID] = get_string('kinduser_guid', 'mmogame');
        $usersoptions[MMOGAME_KINDUSER_MOODLE] = get_string('kinduser_moodle', 'mmogame');
        $mform->addElement('select', 'kinduser', get_string('kinduser', 'mmogame'), $usersoptions);

        $this->definition_modes($mform);

        $this->standard_coursemodule_elements();

        $this->add_action_buttons();
    }

    /**
     * Definition for params about modes
     *
     * @param object $mform
     * @throws coding_exception
     */
    protected function definition_modes(object $mform): void {
        $modes = [];
        $current = $this->get_current();
        foreach (\mod_mmogame\local\type_registry::all() as $type => $provider) {
            foreach ($provider->modes() as $mode => $definition) {
                if ($definition->selectable || (($current->type ?? '') === $type && ($current->mode ?? '') === $mode)) {
                    $modes[$type . '-' . $mode] = $definition->name;
                }
            }
        }
        $mform->addElement('select', 'typemode', get_string('type', 'mmogame'), $modes);
        if (empty($this->get_id()) && isset($modes['quiz-alone'])) {
            $mform->setDefault('typemode', 'quiz-alone');
        }

        // Pin.
        $mform->addElement('text', 'pin', "PIN", ['size' => '10']);
        $mform->setType('pin', PARAM_INT);
        $mform->hideIf('pin', 'kinduser', 'neq', MMOGAME_KINDUSER_GUID);

        // Enabled.
        $mform->addElement(
            'advcheckbox',
            'enabled',
            get_string('enabled', 'mmogame'),
            get_string('yesno', 'mmogame'),
            ['group' => 1],
            [0, 1]
        );

        // Strip tags.
        $mform->addElement(
            'advcheckbox',
            'striptags',
            get_string('striptags', 'mmogame'),
            get_string('yesno', 'mmogame'),
            ['group' => 1],
            [0, 1]
        );

        $mform->addElement('selectyesno', 'specificfeedback', get_string('specificfeedback', 'mod_mmogame'));
        $mform->setType('specificfeedback', PARAM_BOOL);
        $mform->setDefault('specificfeedback', 1);
        $mform->addHelpButton('specificfeedback', 'specificfeedback', 'mod_mmogame');
        $mform->hideIf('specificfeedback', 'qbank', 'neq', 'moodlequestion');
        foreach (\mod_mmogame\local\type_registry::all() as $type => $provider) {
            if (!in_array($type, ['quiz', 'snakes'], true)) {
                foreach ($provider->modes() as $mode => $definition) {
                    $mform->hideIf('specificfeedback', 'typemode', 'eq', $type . '-' . $mode);
                }
            }
        }

        foreach (\mod_mmogame\local\type_registry::all() as $provider) {
            $provider->define_form($mform);
        }
    }

    /**
     * data_preprocessing
     *
     * @param array $defaultvalues Form defaults, modified in place.
     */
    public function data_preprocessing(&$defaultvalues): void {
        // Completion settings check.
        if (empty($defaultvalues['completionusegrade'])) {
            $defaultvalues['completionpass'] = 0; // Forced unchecked.
        }
    }

    /**
     * validation
     *
     * @param array $data
     * @param array $files
     *
     * @return array
     * @throws coding_exception
     */
    public function validation($data, $files): array {

        $errors = parent::validation($data, $files);

        if (($data['qbank'] ?? '') === MMOGAME_QBANK_MOODLEQUESTION) {
            foreach (['categoryid1', 'categoryid2', 'categoryid3'] as $field) {
                if (!empty($data[$field]) && !\mod_mmogame\local\qbank\question_pool_access::can_use_category((int)$data[$field])) {
                    $errors[$field] = get_string('mmogamequestionbankaccessdenied', 'mod_mmogame');
                }
            }
        }

        if ($data['kinduser'] == MMOGAME_KINDUSER_GUID) {
            if ((int)$data['pin'] <= 0) {
                $errors['pin'] = get_string('missing_pin', 'mmogame');
            }
        }

        $parts = explode('-', $data['typemode'] ?? '');
        try {
            if (count($parts) !== 2) {
                throw new moodle_exception('unknowngametype', 'mod_mmogame');
            }
            $proposed = (object)($data + ['type' => $parts[0], 'mode' => $parts[1]]);
            $proposed->type = $parts[0];
            $proposed->mode = $parts[1];
            $definition = \mod_mmogame\local\type_registry::mode($proposed);
            foreach (\mod_mmogame\local\type_registry::validate($proposed) as $field => $message) {
                $errors[$field] = get_string($message, 'mod_mmogame');
            }
            if (!empty($data['instance'])) {
                global $DB;
                $old = $DB->get_record('mmogame', ['id' => $data['instance']], '*', MUST_EXIST);
                $olddefinition = \mod_mmogame\local\type_registry::mode($old);
                if ($old->type !== $proposed->type) {
                    $errors['typemode'] = get_string('gametypechangeunsupported', 'mod_mmogame');
                } else if (
                    ($definition->playerpage !== null || $olddefinition->playerpage !== null) &&
                    ($old->mode !== $proposed->mode || $old->kinduser !== $proposed->kinduser)
                ) {
                    $errors['typemode'] = get_string('collaborationnewactivity', 'mod_mmogame');
                }
            }
        } catch (moodle_exception $e) {
            $errors['typemode'] = get_string('unknowngametype', 'mod_mmogame');
        }
        return $errors;
    }

    /**
     * Display module-specific activity completion rules.
     * Part of the API defined by moodleform_mod
     * @return array Array of string IDs of added items, empty array if none
     */
    public function add_completion_rules(): array {
        return [];
    }

    /**
     * Called during validation. Indicates whether a module-specific completion rule is selected.
     *
     * @param array $data Input data (not yet validated)
     * @return bool True if one or more rules is enabled, false if none are.
     */
    public function completion_rule_enabled($data): bool {
        return !empty($data['completionattemptsexhausted']) || !empty($data['completionpass']);
    }

    /**
     * Computes the categories of all question of the current course;
     *
     * @return bool|array of question categories
     * @throws coding_exception
     * @throws ddl_exception
     * @throws dml_exception
     */
    public function get_array_question_categories(): ?array {
        global $DB, $COURSE;

        $courseid = $COURSE->id;

        $sql = "SELECT ctx.id AS contextid
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid
                  JOIN {modules} m ON m.id = cm.module
                 WHERE ctx.contextlevel = ? AND cm.course = ? AND m.name = ?";
        $recs = $DB->get_records_sql($sql, [CONTEXT_MODULE, $courseid, 'qbank']);
        $contextids = [];
        foreach ($recs as $rec) {
            $context = \core\context::instance_by_id($rec->contextid, IGNORE_MISSING);
            if ($context && \mod_mmogame\local\qbank\question_pool_access::can_use_bank($context)) {
                $contextids[] = $rec->contextid;
            }
        }
        // Preserve accessible external banks from a same-site restore when editing the activity.
        $current = $this->get_current();
        $configured = ($current->qbank ?? '') === MMOGAME_QBANK_MOODLEQUESTION ? (string)$current->qbankparams : '';
        foreach (explode(',', $configured) as $id) {
            if (!\mod_mmogame\local\qbank\question_pool_access::can_use_category((int)$id)) {
                continue;
            }
            $contextids[] = $DB->get_field('question_categories', 'contextid', ['id' => (int)$id], MUST_EXIST);
        }
        $contextids = array_values(array_unique($contextids));
        if (count($contextids) == 0) {
            return [0 => ''];
        }

        $ret = [0 => ''];

        $policies = [];
        foreach (\mod_mmogame\local\type_registry::all() as $provider) {
            foreach ($provider->modes() as $definition) {
                if ($definition->selectable) {
                    foreach ($definition->qtypes as $qtype) {
                        $key = $qtype . ':' . (int)$definition->singlechoiceonly;
                        $policies[$key] = [$qtype, $definition->singlechoiceonly];
                    }
                }
            }
        }
        [$insql, $params] = $DB->get_in_or_equal($contextids);
        $sql = 'SELECT id,name FROM {question_categories} WHERE contextid ' . $insql;
        foreach ($DB->get_records_sql($sql, $params) as $rec) {
            $parts = [];
            foreach ($policies as [$qtype, $singlechoice]) {
                $direct = count(\mod_mmogame\local\qbank\question_pool::candidates(
                    [(int)$rec->id],
                    [$qtype],
                    false,
                    $singlechoice
                ));
                $total = count(\mod_mmogame\local\qbank\question_pool::candidates(
                    [(int)$rec->id],
                    [$qtype],
                    true,
                    $singlechoice
                ));
                $label = $qtype . ($singlechoice ? ' (' . get_string('singlechoiceonly', 'mod_mmogame') . ')' : '');
                $parts[] = $label . ': ' . $direct . ($direct === $total ? '' : ' - ' . $total);
            }
            $ret[$rec->id] = $rec->name . ($parts ? ' (' . implode('; ', $parts) . ')' : '');
        }

        return $ret;
    }

    /**
     * Set data
     *
     * @param mixed $defaultvalues
     */
    public function set_data(mixed $defaultvalues): void {
        if (isset($defaultvalues->type) && isset($defaultvalues->mode)) {
            $defaultvalues->typemode = $defaultvalues->type . '-' . $defaultvalues->mode;
            \mod_mmogame\local\type_registry::get($defaultvalues->type)->set_defaults($defaultvalues);
        }
        if (!isset($defaultvalues->pin) || $defaultvalues->pin == 0) {
            $min = 10 ** (MMOGAME_PIN_DIGITS - 1);
            $max = 10 ** MMOGAME_PIN_DIGITS - 1;
            $defaultvalues->pin = random_int($min, $max);
        }

        if (empty($defaultvalues->selection)) {
            $defaultvalues->selection = 'heuristic';
        }
        if (!isset($defaultvalues->enabled)) {
            $defaultvalues->enabled = 1;
        }

        $this->set_data_categories($defaultvalues);

        parent::set_data($defaultvalues);
    }

    /**
     * Set data about categories
     *
     * @param object $defaultvalues
     */
    public function set_data_categories(object $defaultvalues): void {
        if (!isset($defaultvalues->instance)) {
            $defaultvalues->instance = 0;
        }

        if (isset($defaultvalues->qbankparams)) {
            $a = explode(',', $defaultvalues->qbankparams);
            if ($defaultvalues->qbank == MMOGAME_QBANK_MOODLEQUESTION) {
                $n = 0;
                foreach ($a as $s) {
                    $n++;
                    $name = 'categoryid' . $n;
                    $defaultvalues->$name = $s;
                }
            }
        }
    }


    /**
     * Computes the categories of all question of the current course
     *
     * @param object $mform
     * @throws coding_exception
     * @throws dml_exception
     */
    public function definition_question(object $mform): void {
        $numcategories = 3;
        $categories = $this->get_array_question_categories();

        for ($i = 1; $i <= $numcategories; $i++) {
            $name1 = 'categoryid' . $i;
            $mform->addElement('select', $name1, get_string('category', 'question') . $i, $categories);
            $mform->setType($name1, PARAM_INT);
            $mform->hideIf($name1, 'qbank', 'neq', MMOGAME_QBANK_MOODLEQUESTION);
        }

        $mform->addElement('select', 'selection', get_string('selectionalgorithm', 'mod_mmogame'), [
            'heuristic' => get_string('selectionheuristic', 'mod_mmogame'),
            'irt' => get_string('selectionirt', 'mod_mmogame'),
        ]);
        $mform->setDefault('selection', 'heuristic');
        $mform->hideIf('selection', 'qbank', 'neq', MMOGAME_QBANK_MOODLEQUESTION);

        // Subcategories.
        $mform->addElement('selectyesno', 'subcategories', get_string('include_subcategories', 'mod_mmogame'));
        $mform->hideIf('subcategories', 'qbank', 'neq', MMOGAME_QBANK_MOODLEQUESTION);
    }
}
