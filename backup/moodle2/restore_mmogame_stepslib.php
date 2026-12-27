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
 * Restore settings and supported participants as a new disabled activity.
 *
 * @package mod_mmogame
 * @copyright 2024 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_mmogame_activity_structure_step extends restore_questions_activity_structure_step {
    /**
     * @var string|null History payload pending restoration.
     */
    private ?string $pendinghistory = null;
    /**
     * @var array|null Participant payload pending final Moodle mappings.
     */
    private ?array $pendingparticipants = null;
    /**
     * @var int ID of the restored activity instance.
     */
    private int $newgameid = 0;
    /**
     * @var int[] Original category IDs from the archive, not temporary restore IDs.
     */
    private array $sourcecategories = [];

    /**
     * {@inheritdoc}
     */
    protected function define_structure() {
        return $this->prepare_activity_structure([
            new restore_path_element('mmogame', '/activity/mmogame'),
        ]);
    }

    /**
     * Restore the activity record and retain its pending history payload.
     *
     * @param array|object $data Restored activity data.
     * @return void
     */
    protected function process_mmogame($data) {
        global $DB;
        $data = (object)(array)$data;
        $history = null;
        $participants = null;
        if ($this->newgameid !== 0) {
            throw new moodle_exception('mmogamerestoreconfigurationunsupported', 'mod_mmogame');
        }
        try {
            if ((string)($data->backupformat ?? '') === '3') {
                if (property_exists($data, 'historypayload')) {
                    throw new \LogicException('Mixed participant and report formats');
                }
                $participants = \mod_mmogame\local\backup\participant_backup::prepare_restore(
                    $data,
                    (bool)$this->get_setting_value('userinfo'),
                    $this->get_courseid()
                );
                $data->backupformat = \mod_mmogame\local\backup\settings::FORMAT;
                unset($data->participantpayload);
            } else if (property_exists($data, 'participantpayload')) {
                throw new \LogicException('Unexpected participant payload');
            } else if ((string)($data->backupformat ?? '') === '2') {
                $history = \mod_mmogame\local\backup\history_transport::prepare_restore(
                    $data,
                    (bool)$this->get_setting_value('userinfo'),
                    $this->get_courseid()
                );
                $data->backupformat = \mod_mmogame\local\backup\settings::FORMAT;
                unset($data->historypayload);
            } else if (property_exists($data, 'historypayload')) {
                throw new \LogicException('Unexpected report payload');
            }
            $this->sourcecategories = \mod_mmogame\local\backup\settings::categories($data->qbankparams ?? null);
            $record = \mod_mmogame\local\backup\settings::restore(
                (object)$data,
                $this->get_courseid(),
                fn(int $oldid): int => (int)$this->get_mappingid('question_category', $oldid, 0)
            );
        } catch (\LogicException | \JsonException $e) {
            throw new moodle_exception('mmogamerestoreconfigurationunsupported', 'mod_mmogame');
        }
        // Core can delete temporary course-level categories during its final restore steps.
        // Never persist their IDs as a usable question pool.
        $record->qbankparams = '';
        $newid = $DB->insert_record('mmogame', $record);
        $this->apply_activity_instance($newid);
        $this->newgameid = (int)$newid;
        $this->pendinghistory = $history;
        $this->pendingparticipants = $participants;
    }

    /**
     * {@inheritdoc}
     */
    protected function after_execute() {
        $this->add_related_files('mod_mmogame', 'intro', null);
        if ($this->pendinghistory !== null) {
            try {
                if (!\mod_mmogame\local\backup\history_transport::enabled()) {
                    throw new \LogicException('Report restore no longer enabled');
                }
                \mod_mmogame\local\backup\restored_history::store(
                    (int)$this->task->get_moduleid(),
                    $this->pendinghistory,
                    $this->newgameid
                );
                $this->pendinghistory = null;
            } catch (\LogicException | \RuntimeException $e) {
                throw new moodle_exception('mmogamehistoryrestorefailed', 'mod_mmogame');
            }
        }
    }

    /**
     * A live category must belong to a real accessible Moodle question bank.
     *
     * @param int $id Record identifier.
     * @param int $contextid Moodle context identifier.
     */
    private function usable_category(int $id, int $contextid): ?\stdClass {
        global $DB;
        if ($id <= 0 || $contextid <= 0) {
            return null;
        }
        $category = $DB->get_record('question_categories', ['id' => $id, 'contextid' => $contextid]);
        if (!$category) {
            return null;
        }
        $context = \core\context::instance_by_id($contextid, IGNORE_MISSING);
        if (!$context || !\mod_mmogame\local\qbank\question_pool_access::can_use_bank($context)) {
            return null;
        }
        return $category;
    }

    /**
     * Test whether Moodle keeps an original external bank on a same-site activity-only restore.
     * The archive category identity and the original accessible category must match.
     *
     * @param int $oldid Source category ID.
     * @param object $mapping Core category mapping.
     * @return bool
     */
    private function reuses_original_category(int $oldid, object $mapping): bool {
        if (!\mod_mmogame\local\qbank\question_pool_access::uses_activity_banks()) {
            // Moodle 4.5 has no shared-bank relocation step; use its native final mapping.
            return false;
        }
        $oldcontext = (int)($mapping->info->contextid ?? 0);
        if (
            !$this->task->is_samesite() || $oldcontext <= 0 || $this->get_mapping('questionbank', $oldcontext) ||
            $this->get_mapping('context', $oldcontext)
        ) {
            return false;
        }
        $original = $this->usable_category($oldid, $oldcontext);
        $stamp = (string)($mapping->info->stamp ?? '');
        return $original && $stamp !== '' && (string)$original->stamp === $stamp;
    }

    /**
     * Resolve the category after core has moved or removed temporary categories.
     *
     * @param int $oldid Identifier from the source backup.
     */
    private function final_category(int $oldid): int {
        $mapping = $this->get_mapping('question_category', $oldid);
        if (!$mapping || !is_object($mapping->info ?? null) || (int)($mapping->info->id ?? 0) !== $oldid) {
            throw new \LogicException('Missing category mapping metadata');
        }
        if ($this->reuses_original_category($oldid, $mapping)) {
            return $oldid;
        }
        // For copied banks or other-site restores, use only core's final mapping.
        $newid = (int)($mapping->newitemid ?? 0);
        $contextid = (int)($mapping->parentitemid ?? 0);
        if (!$this->usable_category($newid, $contextid)) {
            throw new \LogicException('Final question category unavailable');
        }
        return $newid;
    }

    /**
     * Resolve participant references after core has finalised the external-bank policy.
     * For reused original banks, core question mappings may still point to temporary copies.
     * Original IDs are allowed only after category, version, fingerprint and native mapping checks.
     *
     * @param array $data Participant payload.
     * @return callable
     */
    private function participant_mapper(array $data): callable {
        $metadata = \mod_mmogame\local\backup\participant_mapping::validate_metadata($data['queries']);
        $reuse = [];
        foreach ($metadata as $row) {
            $categoryid = $row['categoryid'];
            $mapping = $this->get_mapping('question_category', $categoryid);
            if (!$mapping || !is_object($mapping->info ?? null) || (int)($mapping->info->id ?? 0) !== $categoryid) {
                throw new \LogicException('Missing participant category mapping');
            }
            if (!$this->reuses_original_category($categoryid, $mapping)) {
                continue;
            }
            $original = \mod_mmogame\local\backup\participant_mapping::describe_query($row['entryid']);
            if ($original !== $row) {
                throw new \LogicException('Original participant question changed since backup');
            }
            $references = ['question_bank_entry' => [$row['entryid']], 'question' => [$row['questionid']],
                'question_answer' => $row['answerids']];
            foreach ($references as $kind => $ids) {
                foreach ($ids as $id) {
                    if (!(int)$this->get_mappingid($kind, $id, 0)) {
                        throw new \LogicException('Missing native mapping for original participant reference');
                    }
                    $reuse[$kind][$id] = $id;
                }
            }
        }
        return function (string $kind, int $oldid) use ($reuse): int {
            if ($kind === 'question_category') {
                return $this->final_category($oldid);
            }
            return $reuse[$kind][$oldid] ?? (int)$this->get_mappingid($kind, $oldid, 0);
        };
    }

    /**
     * Core calls this after its final category move/cleanup and before dropping mappings.
     */
    protected function after_restore() {
        global $DB;
        if ($this->newgameid <= 0 || (!$this->sourcecategories && $this->pendingparticipants === null)) {
            return;
        }
        try {
            $mapped = [];
            foreach ($this->sourcecategories as $oldid) {
                $newid = $this->final_category($oldid);
                if (isset($mapped[$newid])) {
                    throw new \LogicException('Distinct categories collapsed during restore');
                }
                $mapped[$newid] = $newid;
            }
            // Commit only after all categories have passed; touch only the fresh instance.
            $game = $DB->get_record('mmogame', ['id' => $this->newgameid, 'course' => $this->get_courseid()], '*', MUST_EXIST);
            if ((int)$game->enabled !== 0 || (int)$game->numgame !== 1 || (string)$game->qbankparams !== '') {
                throw new \LogicException('Unexpected restored activity state');
            }
            $DB->set_field('mmogame', 'qbankparams', implode(',', $mapped), ['id' => $this->newgameid]);
            if ($this->pendingparticipants !== null) {
                \mod_mmogame\local\backup\participant_backup::restore(
                    $this->newgameid,
                    (int)$this->task->get_moduleid(),
                    $this->pendingparticipants,
                    $this->participant_mapper($this->pendingparticipants)
                );
                $this->pendingparticipants = null;
            }
        } catch (\LogicException | \JsonException $e) {
            $key = $this->pendingparticipants === null ?
                'mmogamerestoreconfigurationunsupported' : 'mmogameparticipantrestorefailed';
            throw new moodle_exception($key, 'mod_mmogame');
        }
    }

    /**
     * {@inheritdoc}
     *
     * @param int $newusageid Restored question usage identifier; unused by settings-only restore.
     */
    protected function inform_new_usage_id($newusageid) {
        // No native question usages are restored by these formats.
    }
}
