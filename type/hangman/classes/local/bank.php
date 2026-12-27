<?php
// This file is part of Moodle - https://moodle.org/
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

/**
 * Hangman for Octopus Learning Games.
 *
 * @package mmogametype_hangman
 * @copyright 2026 Vasilis Daloukas
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mmogametype_hangman\local;

/**
 * Literal full-credit answers from the configured Moodle categories only.
 */
final class bank {
    /**
     * Resolve the same latest-ready candidates as the common course form.
     * The selected qbank can belong to another course the editor has access to.
     *
     * @param \stdClass $game Persisted settings with categories checked by the parent.
     * @return \stdClass[] Usable words keyed by bank entry ID.
     */
    public static function words(\stdClass $game): array {
        global $DB;
        if ($game->qbank !== 'moodlequestion') {
            return [];
        }
        $definition = \mod_mmogame\local\type_registry::mode($game);
        $pool = \mod_mmogame\local\qbank\question_pool::candidates(
            explode(',', (string)$game->qbankparams),
            $definition->qtypes,
            $definition->include_descendants($game)
        );
        if (!$pool) {
            return [];
        }
        $byquestion = [];
        foreach ($pool as $entry) {
            $byquestion[$entry->questionid] = $entry;
        }
        $words = [];
        $seen = [];
        foreach (array_chunk(array_keys($byquestion), 500) as $ids) {
            [$in, $params] = $DB->get_in_or_equal($ids);
            $sql = "SELECT id, question, answer FROM {question_answers}
                     WHERE question $in AND fraction >= 1 ORDER BY question, id";
            foreach ($DB->get_records_sql($sql, $params) as $answerrow) {
                $a = $byquestion[$answerrow->question];
                if (isset($words[$a->id])) {
                    continue;
                }
                $answer = self::plain($answerrow->answer);
                $lang = rules::language($answer);
                $clue = self::plain($a->questiontext);
                if (!$lang || $clue === '') {
                    continue;
                }
                $normal = rules::fold($answer);
                if (isset($seen[$normal])) {
                    continue;
                }
                $seen[$normal] = true;
                $words[$a->id] = (object)[
                    'queryid' => $a->id, 'categoryid' => $a->questioncategoryid, 'lang' => $lang,
                    'concept' => $answer, 'definition' => $clue,
                ];
            }
        }
        return $words;
    }

    /**
     * Convert a question or answer to plain text and normalise whitespace.
     *
     * @param string $html Question or answer text.
     * @return string
     */
    private static function plain(string $html): string {
        $text = html_entity_decode(strip_tags(preg_replace('/<[^>]*>/', ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/[\s\p{Z}]+/u', ' ', $text));
    }
}
