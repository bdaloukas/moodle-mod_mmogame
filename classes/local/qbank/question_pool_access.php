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

namespace mod_mmogame\local\qbank;

use core\context;
use core\context\module;

/**
 * Authorize the operator configuring or backing up a Moodle question pool.
 * Learners use the already configured pool, not their own question-bank capabilities.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class question_pool_access {
    /**
     * Determine which core question-bank model is installed.
     *
     * @return bool Whether core uses activity-based shared question banks (Moodle 5.0+).
     */
    public static function uses_activity_banks(): bool {
        global $CFG;
        return (int)$CFG->version >= 2025041400;
    }

    /**
     * Only real, accessible Moodle question banks can provide a pool.
     *
     * @param context $context Question bank context.
     * @return bool Whether the operator can use the entire bank.
     */
    public static function can_use_bank(context $context): bool {
        if (!self::uses_activity_banks()) {
            // Moodle 4.5 shared banks are course, course-category or system contexts.
            // Private activity banks are intentionally excluded, as in Moodle 5.x.
            return in_array((int)$context->contextlevel, [CONTEXT_COURSE, CONTEXT_COURSECAT, CONTEXT_SYSTEM], true) &&
                has_capability('moodle/question:viewall', $context) &&
                has_capability('moodle/question:useall', $context);
        }
        if (!$context instanceof module) {
            return false;
        }
        $cm = get_coursemodule_from_id('qbank', $context->instanceid, 0, false, IGNORE_MISSING);
        return $cm && empty($cm->deletioninprogress) &&
            has_capability('mod/qbank:view', $context) &&
            has_capability('moodle/question:viewall', $context) &&
            has_capability('moodle/question:useall', $context);
    }

    /**
     * Discover accessible bank contexts associated with the current course.
     *
     * @param int $courseid Course ID.
     * @return int[] Context identifiers.
     */
    public static function course_bank_context_ids(int $courseid): array {
        global $DB;
        if (self::uses_activity_banks()) {
            $sql = "SELECT ctx.id AS contextid
                      FROM {context} ctx
                      JOIN {course_modules} cm ON cm.id = ctx.instanceid
                      JOIN {modules} m ON m.id = cm.module
                     WHERE ctx.contextlevel = ? AND cm.course = ? AND m.name = ?";
            $ids = array_keys($DB->get_records_sql($sql, [CONTEXT_MODULE, $courseid, 'qbank']));
        } else {
            // A course may use its own bank and shared banks in ancestor contexts.
            $coursecontext = \core\context\course::instance($courseid);
            $ids = $coursecontext->get_parent_context_ids(true);
        }
        $allowed = [];
        foreach ($ids as $id) {
            $context = context::instance_by_id($id, IGNORE_MISSING);
            if ($context && self::can_use_bank($context)) {
                $allowed[] = (int)$id;
            }
        }
        return $allowed;
    }

    /**
     * Determine whether a legacy backup can include category ancestry without exporting unrelated questions.
     *
     * @param int[] $pool Selected category IDs.
     * @param int[] $ancestry Parent category IDs required by core restore.
     * @return bool Whether nonselected ancestors are empty.
     */
    public static function legacy_backup_safe(array $pool, array $ancestry): bool {
        global $DB;
        $parents = array_values(array_diff($ancestry, $pool));
        if (!$parents) {
            return true;
        }
        [$insql, $params] = $DB->get_in_or_equal($parents);
        return !$DB->record_exists_select('question_bank_entries', 'questioncategoryid ' . $insql, $params);
    }

    /**
     * Validate a submitted category even when the form's options were bypassed.
     *
     * @param int $categoryid Question category identifier.
     * @return bool Whether the category can be configured by the operator.
     */
    public static function can_use_category(int $categoryid): bool {
        global $DB;
        if ($categoryid <= 0) {
            return false;
        }
        $category = $DB->get_record('question_categories', ['id' => $categoryid], 'id,contextid');
        if (!$category) {
            return false;
        }
        $context = context::instance_by_id($category->contextid, IGNORE_MISSING);
        return $context && self::can_use_bank($context);
    }

    /**
     * Expand configured categories only within their own bank contexts.
     * Learners are not required to hold question-bank editing capabilities.
     * Cycles and malformed cross-context parent links are never traversed twice.
     *
     * @param int[] $roots Configured category IDs.
     * @return int[] Existing category IDs in the configured pool.
     */
    public static function descendant_ids(array $roots): array {
        global $DB;
        $roots = array_values(array_unique(array_filter(array_map('intval', $roots), static fn($id) => $id > 0)));
        if (!$roots) {
            return [];
        }
        $contexts = [];
        foreach ($DB->get_records_list('question_categories', 'id', $roots, 'id ASC', 'id,contextid') as $row) {
            $contexts[(int)$row->id] = (int)$row->contextid;
        }
        $pending = array_keys($contexts);
        while ($pending) {
            $children = $DB->get_records_list('question_categories', 'parent', $pending, 'id ASC', 'id,parent,contextid');
            $pending = [];
            foreach ($children as $row) {
                $id = (int)$row->id;
                $contextid = (int)$row->contextid;
                if (!isset($contexts[$id]) && ($contexts[(int)$row->parent] ?? 0) === $contextid) {
                    $contexts[$id] = $contextid;
                    $pending[] = $id;
                }
            }
        }
        return array_keys($contexts);
    }
}
