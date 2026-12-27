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

namespace mmogametype_snakes\local;

/**
 * Transfer approved definitions into a reviewable GIFT bank without changing a glossary.
 *
 * @package mmogametype_snakes
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class glossary {
    /**
     * Only visible, exportable glossaries in this course may contribute content.
     * @param int $courseid Activity course.
     */
    public static function available(int $courseid): array {
        $items = [];
        foreach (get_fast_modinfo($courseid)->get_instances_of('glossary') as $cm) {
            if (
                $cm->uservisible && has_capability('mod/glossary:view', $cm->context) &&
                has_capability('mod/glossary:export', $cm->context)
            ) {
                $items[$cm->id] = $cm;
            }
        }
        return $items;
    }

    /**
     * Convert the definition to a question and the concept to a literal short answer.
     * @param int $courseid Activity course.
     * @param int $cmid Glossary module.
     */
    public static function gift(int $courseid, int $cmid): string {
        global $CFG, $DB;
        $module = self::available($courseid)[$cmid] ?? null;
        if (!$module) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
        require_once($CFG->dirroot . '/question/format.php');
        require_once($CFG->dirroot . '/question/format/gift/format.php');
        $format = new \qformat_gift();
        $records = $DB->get_recordset('glossary_entries', ['glossaryid' => $module->instance, 'approved' => 1], 'id');
        $text = '';
        $index = 0;
        try {
            foreach ($records as $record) {
                $prompt = question_bank::plain($record->definition);
                $answer = question_bank::plain($record->concept);
                if (
                    $prompt === '' || $answer === '' || mb_strlen($prompt) > 800 || mb_strlen($answer) > 250 ||
                    str_contains($answer, '*') || str_contains($record->definition, '@@PLUGINFILE@@') ||
                    preg_match('/<(img|audio|video|iframe|object|math)\b/i', $record->definition) ||
                    preg_match('/^%[+-]?[0-9.]+%/', $answer)
                ) {
                    continue;
                }
                $name = 'Snakes ' . ++$index;
                $text .= '::' . $name . '::' . $format->write_questiontext($prompt, FORMAT_PLAIN) .
                    ' {=' . $format->write_questiontext($answer, FORMAT_PLAIN, FORMAT_PLAIN) . "}\n\n";
            }
        } finally {
            $records->close();
        }
        return $text;
    }
}
