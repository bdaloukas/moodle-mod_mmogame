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

/**
 * Shared candidate query for question-type aware category counts and selection.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class question_pool {
    /**
     * Select latest ready entries from existing categories, with optional child categories.
     *
     * @param array $roots Category identifiers.
     * @param array $qtypes Declared Moodle question types.
     * @param bool $children Include descendants.
     * @param bool $singlechoice Require a single correct choice for multichoice candidates.
     * @return array Records keyed by question bank entry ID.
     */
    public static function candidates(array $roots, array $qtypes, bool $children, bool $singlechoice = false): array {
        global $DB;
        $roots = array_values(array_unique(array_filter(array_map('intval', $roots), static fn($id) => $id > 0)));
        $categoryids = $children ? question_pool_access::descendant_ids($roots) : $roots;
        if (!$categoryids || !$qtypes) {
            return [];
        }
        [$categories, $categoryparams] = $DB->get_in_or_equal($categoryids);
        [$types, $typeparams] = $DB->get_in_or_equal($qtypes);
        $sql = "SELECT qbe.id, qbe.questioncategoryid, q.id AS questionid, q.questiontext, q.questiontextformat
                  FROM {question_bank_entries} qbe
                  JOIN {question_versions} qv ON qbe.id = qv.questionbankentryid
                  JOIN {question} q ON qv.questionid = q.id
                 WHERE qbe.questioncategoryid $categories AND q.qtype $types AND qv.status = ?
                   AND qv.version = (SELECT MAX(v.version) FROM {question_versions} v WHERE v.questionbankentryid = qbe.id)";
        if ($singlechoice) {
            $sql .= " AND EXISTS (SELECT 1 FROM {qtype_multichoice_options} mc WHERE mc.questionid = q.id AND mc.single = 1)";
        }
        return $DB->get_records_sql($sql . ' ORDER BY qbe.id', array_merge($categoryparams, $typeparams, ['ready']));
    }
}
