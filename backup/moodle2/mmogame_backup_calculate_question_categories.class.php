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
 * Backup step for the configured MMOGame question pool.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Annotate the configured question pool before Moodle calculates backup categories.
 * No question discovery through pupil attempts, grades or statistics.
 */
class mmogame_backup_calculate_question_categories extends backup_calculate_question_categories {
    /**
     * {@inheritdoc}
     */
    protected function define_execution() {
        static::calculate_question_categories($this->get_backupid(), $this->task->get_contextid());
    }

    /**
     * Calculate the question categories required by the activity backup.
     *
     * @param string $backupid Backup operation identifier.
     * @param int $contextid Context identifier.
     * @return void
     */
    protected static function calculate_question_categories($backupid, $contextid) {
        global $DB;
        $sql = "SELECT g.*
                  FROM {context} c
                  JOIN {course_modules} cm ON cm.id = c.instanceid
                  JOIN {mmogame} g ON g.id = cm.instance AND g.course = cm.course
                  JOIN {modules} m ON m.id = cm.module
                 WHERE c.id = ? AND c.contextlevel = ? AND m.name = ?";
        $game = $DB->get_record_sql($sql, [$contextid, CONTEXT_MODULE, 'mmogame'], MUST_EXIST);
        $definition = \mod_mmogame\local\type_registry::mode($game);
        if (($game->qbank ?? '') === '') {
            return;
        }
        $ids = \mod_mmogame\local\backup\settings::categories($game->qbankparams);
        $pool = [];
        $ancestry = [];
        $queue = $ids;
        // Match the declared selection policy; Quiz keeps its historical descendant inclusion.
        for ($i = 0; $i < count($queue); ++$i) {
            $id = (int)$queue[$i];
            if (isset($pool[$id])) {
                continue;
            }
            $category = $DB->get_record('question_categories', ['id' => $id], '*', MUST_EXIST);
            $context = \core\context::instance_by_id($category->contextid, MUST_EXIST);
            // Exporting an entire question pool requires access to all its questions.
            if (!\mod_mmogame\local\qbank\question_pool_access::can_use_bank($context)) {
                throw new moodle_exception('mmogamebackupconfigurationunsupported', 'mod_mmogame');
            }
            $pool[$id] = $category;
            $children = $definition->include_descendants($game)
                ? $DB->get_records('question_categories', ['parent' => $id], '', 'id, contextid') : [];
            foreach ($children as $child) {
                if ((int)$child->contextid !== (int)$category->contextid) {
                    throw new moodle_exception('mmogamebackupconfigurationunsupported', 'mod_mmogame');
                }
                $queue[] = (int)$child->id;
            }
            // Keep the full parent path, but do not include unrelated sibling questions.
            $cursor = $category;
            $seen = [$id => true];
            while ((int)$cursor->parent > 0) {
                $parentid = (int)$cursor->parent;
                if (isset($seen[$parentid])) {
                    throw new moodle_exception('mmogamebackupconfigurationunsupported', 'mod_mmogame');
                }
                $seen[$parentid] = true;
                $cursor = $DB->get_record('question_categories', ['id' => $parentid], '*', MUST_EXIST);
                if ((int)$cursor->contextid !== (int)$category->contextid) {
                    throw new moodle_exception('mmogamebackupconfigurationunsupported', 'mod_mmogame');
                }
                $ancestry[$parentid] = true;
            }
        }
        if (!\mod_mmogame\local\qbank\question_pool_access::uses_activity_banks()) {
            // Moodle 4.5 exports every question in each annotated category. Do not call
            // calculate_question_categories() here: it can expand to the whole bank context.
            // Parent categories are necessary for restore, but their unrelated questions must not be exported.
            self::annotate_legacy_categories($backupid, array_keys($pool), array_keys($ancestry));
            return;
        }
        // Moodle 5.x resolves external question pools through question_bank_entry annotations.
        // Include all entries of the selected pool: the core serialises versions, answers and files.
        foreach ($pool as $id => $category) {
            foreach ($DB->get_fieldset_select('question_bank_entries', 'id', 'questioncategoryid = ?', [$id]) as $entryid) {
                backup_structure_dbops::insert_backup_ids_record($backupid, 'question_bank_entry', (int)$entryid);
            }
        }
        backup_question_dbops::calculate_question_categories($backupid, $contextid);
        // Ensure empty configured categories and full ancestor chains can also be mapped.
        // Do not mark external categories complete: entries were explicitly scoped above.
        foreach (array_keys($pool + $ancestry) as $id) {
            backup_structure_dbops::insert_backup_ids_record($backupid, 'question_category', (int)$id);
        }
    }

    /**
     * Annotate exactly the selected categories and empty nonselected ancestors on Moodle 4.5.
     *
     * @param string $backupid Backup operation identifier.
     * @param int[] $pool Selected categories, including requested descendants.
     * @param int[] $ancestry Parent categories needed to reconstruct the tree.
     */
    protected static function annotate_legacy_categories($backupid, array $pool, array $ancestry): void {
        if (!\mod_mmogame\local\qbank\question_pool_access::legacy_backup_safe($pool, $ancestry)) {
            // Refuse rather than silently include questions outside the selected pool.
            throw new moodle_exception('mmogamelegacybackupancestor', 'mod_mmogame');
        }
        foreach (array_unique(array_merge($pool, $ancestry)) as $id) {
            backup_structure_dbops::insert_backup_ids_record($backupid, 'question_category', (int)$id);
        }
    }
}
