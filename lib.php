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
 * lib
 *
 * @package    mod_mmogame
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Identifier the Moodle Questions as a source of question bank.
 */
const MMOGAME_QBANK_MOODLEQUESTION = 'moodlequestion';
/**
 * Identifier the Moodle Glossary as a source of question bank.
 */
const MMOGAME_QBANK_MOODLEGLOSSARY = 'moodleglossary';

/**
 * Given an object containing all the necessary data, will create a new instance and return the id number of the new instance.
 *
 * @param object $mform An object from the form in mod.html
 *
 * @return int The id of the newly inserted game record
 * @throws dml_exception
 */
function mmogame_add_instance(object $mform): int {
    global $DB;

    $mform->qbank = $mform->qbank ?? '';
    mmogame_before_add_or_update($mform);
    $provider = \mod_mmogame\local\type_registry::get((string)($mform->type ?? ''));
    if (!\mod_mmogame\local\type_registry::mode($mform)->selectable) {
        throw new moodle_exception('unknowngametype', 'mod_mmogame');
    }
    $provider->prepare($mform);

    if (!isset($mform->guid)) {
        $mform->guidgame = mmogame_guidv4();
    }

    if (!isset($mform->numgame)) {
        $mform->numgame = 1;
    }
    if (!isset($mform->numattempt)) {
        $mform->numattempt = 1;
    }
    $mform->id = $DB->insert_record("mmogame", $mform);

    return $mform->id;
}

/**
 * Given an ID of an instance of this module, this function will permanently delete the instance and any data that depends on it.
 *
 * @param int $mmogameid id of the module instance
 * @return boolean Success/Failure
 * @throws dml_exception
 */
function mmogame_delete_instance(int $mmogameid): bool {
    // Moodle core owns capability checks, recycle-bin policy and context/file cleanup.
    return \mod_mmogame\local\lifecycle\activity_deletion::delete($mmogameid);
}

/**
 * Updates some fields before writing to the database.
 *
 * @param stdClass $mform
 */
function mmogame_before_add_or_update(stdClass $mform): void {
    if (!isset($mform->qbank)) {
        return;
    }

    $a = explode('-', $mform->typemode ?? (($mform->type ?? '') . '-' . ($mform->mode ?? '')));
    if (count($a) !== 2) {
        throw new moodle_exception('unknowngametype', 'mod_mmogame');
    }
    $mform->type = $a[0];
    $mform->mode = $a[1];
    if (isset($mform->specificfeedback)) {
        $mform->specificfeedback = (int)!empty($mform->specificfeedback);
    }

    if (($mform->kinduser ?? '') === 'guid' && (int)($mform->pin ?? 0) <= 0) {
        throw new moodle_exception('missing_pin', 'mod_mmogame');
    }

    $errors = \mod_mmogame\local\type_registry::validate($mform);
    if ($errors) {
        throw new moodle_exception(reset($errors), 'mod_mmogame');
    }
    $mform->timemodified = time();

    switch ($mform->qbank) {
        case '':
            $mform->qbankparams = '';
            $mform->subcategories = 0;
            break;
        case MMOGAME_QBANK_MOODLEGLOSSARY:
            mmogame_before_add_or_update_glossary($mform);
            break;
        case MMOGAME_QBANK_MOODLEQUESTION:
            mmogame_before_add_or_update_question($mform);
            break;
    }
}

/**
 * Called before add or update for repairing glossary params.
 *
 * @param stdClass $mmogame
 */
function mmogame_before_add_or_update_glossary(stdClass $mmogame): void {
    if (!isset($mmogame->glossaryid)) {
        $mmogame->glossaryid = 0;
    }
    if (!isset($mmogame->glossarycategoryid)) {
        $mmogame->glossarycategoryid = 0;
    }

    $mmogame->qbankparams = $mmogame->glossaryid . ',' . $mmogame->glossarycategoryid;
}

/**
 * Called before add or update for repairing question params.
 *
 * @param stdClass $mmogame
 */
function mmogame_before_add_or_update_question(stdClass $mmogame): void {
    $a = [];

    // Iterate over all properties of the $mmogame object.
    foreach (get_object_vars($mmogame) as $name => $value) {
        // Check if the property name starts with 'categoryid' and has a non-zero value.
        if (!preg_match('/^categoryid[1-9][0-9]*$/D', $name) || in_array($value, [null, '', 0, '0'], true)) {
            continue;
        }
        if (
            (!is_int($value) && !is_string($value)) ||
            !preg_match('/^[1-9][0-9]*$/D', (string)$value) || (string)(int)$value !== (string)$value ||
            !\mod_mmogame\local\qbank\question_pool_access::can_use_category((int)$value)
        ) {
            throw new moodle_exception('mmogamequestionbankaccessdenied', 'mod_mmogame');
        }
        $a[(int)$value] = (int)$value;
    }

    $mmogame->qbankparams = implode(',', $a);
}

/**
 * Given an object containing all the necessary data, this function will update an existing instance with new data.
 *
 * @param object $mmogame An object from the form in mod.html
 * @return boolean Success/Fail
 * @throws dml_exception
 */
function mmogame_update_instance(object $mmogame): bool {
    global $DB;

    $mmogame->id = $mmogame->instance;

    mmogame_before_add_or_update($mmogame);
    return \mod_mmogame\local\legacy_access::with_game_lock((int)$mmogame->id, static function () use ($DB, $mmogame): bool {
        $transaction = $DB->start_delegated_transaction();
        try {
            $old = $DB->get_record('mmogame', ['id' => $mmogame->id], '*', MUST_EXIST);
            $newmode = $mmogame->mode ?? $old->mode;
            $newtype = $mmogame->type ?? $old->type;
            $newkind = $mmogame->kinduser ?? $old->kinduser;
            $newpin = (int)($mmogame->pin ?? $old->pin);
            if ($newkind === 'guid' && $newpin <= 0) {
                throw new moodle_exception('missing_pin', 'mod_mmogame');
            }
            if (
                isset($mmogame->pin) && $newtype === 'quiz' && $newkind === 'guid' &&
                    in_array($newmode, ['majority', 'unanimity', 'arguegraph'], true) && $newpin < 100000
            ) {
                throw new moodle_exception('collaborationpinminimum', 'mod_mmogame');
            }
            if ($old->type !== $newtype) {
                throw new moodle_exception('gametypechangeunsupported', 'mod_mmogame');
            }
            $olddefinition = \mod_mmogame\local\type_registry::mode($old);
            $newdefinition = \mod_mmogame\local\type_registry::mode((object)['type' => $newtype, 'mode' => $newmode]);
            if (
                !in_array($newkind, $newdefinition->identities, true) ||
                !in_array($mmogame->qbank ?? $old->qbank, $newdefinition->sources, true)
            ) {
                throw new moodle_exception('unknowngametype', 'mod_mmogame');
            }
            if (
                ($olddefinition->playerpage !== null || $newdefinition->playerpage !== null) &&
                    ($old->type !== $newtype || $old->mode !== $newmode || $old->kinduser !== $newkind)
            ) {
                throw new moodle_exception('collaborationnewactivity', 'mod_mmogame');
            }

            $provider = \mod_mmogame\local\type_registry::get($newtype);
            $proposed = (object)array_replace((array)$old, (array)$mmogame);
            // Partial administrative updates preserve stored options, and validate the actual resulting record.
            if (isset($mmogame->qbank) || $old->mode !== $newmode || $old->kinduser !== $newkind) {
                $errors = \mod_mmogame\local\type_registry::validate($proposed);
                if ($errors || (!$newdefinition->selectable && $old->mode !== $newmode)) {
                    throw new moodle_exception($errors ? reset($errors) : 'unknowngametype', 'mod_mmogame');
                }
            }
            \mod_mmogame\local\backup\paired_backup::assert_history_configuration($old, $proposed);
            $provider->prepare($proposed);
            if (property_exists($proposed, 'modeparams')) {
                $mmogame->modeparams = $proposed->modeparams;
            }

            // ArgueGraph periods are advanced only by the locked teacher restart operation.
            if ($olddefinition->teacherpage !== null) {
                unset($mmogame->numgame);
            }
            if (!$DB->update_record('mmogame', $mmogame)) {
                throw new \RuntimeException('Activity settings update failed');
            }
            // Do not delete the actor or any attempt data. A fresh admission rotates an expired legacy key.
            $scope = null;
            if ($old->kinduser !== $newkind) {
                $scope = ['mmogameid' => $old->id];
            } else if ($newkind === 'guid' && (int)$old->pin !== $newpin) {
                $scope = ['mmogameid' => $old->id, 'kind' => 'guid'];
            }
            if ($scope !== null && !$DB->set_field('mmogame_aa_users', 'sessionexpires', 0, $scope)) {
                throw new \RuntimeException('Session expiration failed');
            }
            $transaction->allow_commit();
            return true;
        } catch (\Throwable $e) {
            $transaction->rollback($e);
            throw $e;
        }
    });
}

/**
 * Returns a unique guid string version 4.
 *
 * @param bool $trim
 * @return string (the guid)
 */
function mmogame_guidv4(bool $trim = true): string {
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    $guid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    return $trim ? $guid : '{' . $guid . '}';
}

/**
 * Returns a list of sub-plugins.
 *
 * @return array of strings
 */
function mmogame_get_types(): array {
    return array_keys(\mod_mmogame\local\type_registry::all());
}

/**
 * Return the list if Moodle features this module supports
 *
 * @param string $feature FEATURE_xx constant for requested feature
 * @return ?bool True if module supports feature, false if not, null if it doesn't know or string for the module purpose.
 */
function mmogame_supports(string $feature): ?bool {
    switch ($feature) {
        case FEATURE_BACKUP_MOODLE2:
            return true;
        default:
            return null;
    }
}

/**
 * Returns the same as mmogame_num_attempt_summary() but wrapped in a link
 * to the mmogame reports.
 *
 * @param stdClass $mmogame the mmogame object. Only $mmogame->id is used at the moment.
 * @param stdClass $cm the cm object. Only $cm->course, $cm->groupmode and
 *      $cm->groupingid fields are used at the moment.
 * @param stdClass $context the mmogame context.
 * @param bool $returnzero if false (default), when no attempts have been made
 *      '' is returned instead of 'Attempts: 0'.
 * @param int $currentgroup if there is a concept of current group where this method is being called
 *         (e.g., a report) pass it in here. Default 0 which means no current group.
 * @return string HTML fragment for the link.
 */
function mmogame_attempt_summary_link_to_reports(
    stdClass $mmogame,
    stdClass $cm,
    stdClass $context,
    bool $returnzero = false,
    int $currentgroup = 0
): string {
    global $PAGE;

    return $PAGE->get_renderer('mod_mmogame')->mmogame_attempt_summary_link_to_reports(
        $mmogame,
        $cm,
        $context,
        $returnzero,
        $currentgroup
    );
}

/**
 * This function extends the settings navigation block for the site.
 *
 * It is safe to rely on PAGE here as we will only ever be within the module
 * context when this is called
 *
 * @param settings_navigation $settings
 * @param navigation_node $mmogamenode
 * @return void
 * @throws \core\exception\moodle_exception
 * @throws coding_exception
 */
function mmogame_extend_settings_navigation(settings_navigation $settings, navigation_node $mmogamenode): void {
    global $CFG;

    global $DB;
    $cm = $settings->get_page()->cm;
    $game = $DB->get_record('mmogame', ['id' => $cm->instance]);
    if (!$game) {
        return;
    }
    $provider = \mod_mmogame\local\type_registry::get($game->type);
    $definition = \mod_mmogame\local\type_registry::mode($game);
    if (in_array('moodlequestion', $definition->sources, true)) {
        require_once($CFG->libdir . '/questionlib.php');
        question_extend_settings_navigation($mmogamenode, $cm->context)->trim_if_empty();
    }
    if (!$provider instanceof \mod_mmogame\local\report_provider || !has_capability('mod/mmogame:viewreports', $cm->context)) {
        return;
    }
    $reports = $provider->reports($game);
    if ($reports) {
        $url = new moodle_url('/mod/mmogame/report.php', ['id' => $cm->id, 'mode' => array_key_first($reports)]);
        $node = $mmogamenode->add_node(navigation_node::create(
            get_string('results', 'mod_mmogame'),
            $url,
            navigation_node::TYPE_SETTING,
            null,
            'mmogame_report',
            new pix_icon('i/report', '')
        ));
        foreach ($reports as $report => $label) {
            $url = new moodle_url('/mod/mmogame/report.php', ['id' => $cm->id, 'mode' => $report]);
            $node->add_node(navigation_node::create(
                $label,
                $url,
                navigation_node::TYPE_SETTING,
                null,
                'mmogame_report_' . $report,
                new pix_icon('i/item', '')
            ));
        }
        $provider->report_navigation($settings, $mmogamenode);
    }
}
