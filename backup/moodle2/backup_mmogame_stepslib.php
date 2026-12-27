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
 * Versioned settings, participant and offline report-only backup.
 *
 * @package mod_mmogame
 * @copyright 2024 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_mmogame_activity_structure_step extends backup_questions_activity_structure_step {
    /**
     * {@inheritdoc}
     */
    protected function define_structure() {
        [$settings, $userids, $questionids] = \mod_mmogame\local\backup\snapshot::capture(
            (int)$this->task->get_activityid(),
            (int)$this->task->get_moduleid(),
            (bool)$this->get_setting_value('userinfo')
        );
        $history = $settings->backupformat === \mod_mmogame\local\backup\history_transport::FORMAT;
        $participants = $settings->backupformat === \mod_mmogame\local\backup\participant_backup::FORMAT;
        $root = new backup_nested_element('mmogame', ['id'], array_merge(
            ['backupformat'],
            \mod_mmogame\local\backup\settings::FIELDS,
            $history ? ['historypayload'] : [],
            $participants ? ['participantpayload'] : []
        ));
        $root->set_source_array([$settings]);
        $root->annotate_files('mod_mmogame', 'intro', null);
        if ($participants) {
            // Annotate the same captured IDs; never re-query participants outside the writer lock.
            $users = new backup_nested_element('participantusers');
            $user = new backup_nested_element('participantuser', null, ['userid']);
            $root->add_child($users);
            $users->add_child($user);
            $user->set_source_array(array_map(static fn(int $id): object => (object)['userid' => $id], $userids));
            $user->annotate_ids('user', 'userid');
            $questions = new backup_nested_element('participantquestions');
            $question = new backup_nested_element('participantquestion', null, ['entryid']);
            $root->add_child($questions);
            $questions->add_child($question);
            $question->set_source_array(array_map(static fn(int $id): object => (object)['entryid' => $id], $questionids));
            $question->annotate_ids('question_bank_entry', 'entryid');
        }
        return $this->prepare_activity_structure($root);
    }
}
