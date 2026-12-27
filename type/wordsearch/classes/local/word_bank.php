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

namespace mmogametype_wordsearch\local;

use mod_mmogame\local\qbank\question_pool;

/**
 * Creates a vocabulary from the current, ready versions in the configured bank.
 *
 * @package mmogametype_wordsearch
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class word_bank {
    /**
     * Extract plain text for textContent rendering, without embedded files or markup.
     * @param string $html Moodle text.
     */
    public static function plain(string $html): string {
        $html = preg_replace('~<(script|style)\b[^>]*>.*?</\1>~isu', ' ', $html);
        $html = preg_replace('~<(?:br\b[^>]*|/p|/div|/li)>~iu', ' ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/[\p{Z}\s]+/u', ' ', $text));
    }

    /**
     * Make one cell per letter, including final sigma and decomposed accented characters.
     * @param string $answer Candidate answer.
     */
    public static function normalise(string $answer): string {
        $text = \Normalizer::normalize(self::plain($answer), \Normalizer::FORM_D);
        $text = preg_replace("/[\p{M}\p{Z}\p{Pd}\s'’]+/u", '', $text);
        $text = mb_strtoupper($text, 'UTF-8');
        return preg_match('/\A(?:[Α-ΡΣ-Ω]{3,16}|[A-Z]{3,16})\z/uD', $text) ? $text : '';
    }

    /**
     * Accept one literal full-credit answer per item and one item per distinct line.
     * @param \stdClass $game Stored configuration.
     * @return array Entries keyed by question bank entry, never by version.
     */
    public static function load(\stdClass $game): array {
        global $DB;
        $mode = \mod_mmogame\local\type_registry::mode($game);
        $candidates = question_pool::candidates(
            explode(',', (string)$game->qbankparams),
            $mode->qtypes,
            $mode->include_descendants($game)
        );
        $choices = [];
        foreach (array_chunk(array_column($candidates, 'questionid'), 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk);
            $sql = "SELECT a.id, a.question, a.answer, q.qtype
                      FROM {question_answers} a
                      JOIN {question} q ON q.id = a.question
                 LEFT JOIN {qtype_multichoice_options} m ON m.questionid = a.question
                     WHERE a.question $in AND a.fraction = 1
                       AND (q.qtype = 'shortanswer' OR (q.qtype = 'multichoice' AND m.single = 1))
                  ORDER BY a.id";
            foreach ($DB->get_records_sql($sql, $params) as $row) {
                $word = self::normalise($row->answer);
                if ($word !== '') {
                    $choices[$row->question][] = $word;
                }
            }
        }
        $pool = $seen = [];
        foreach ($candidates as $id => $entry) {
            $answers = $choices[$entry->questionid] ?? [];
            $clue = self::plain($entry->questiontext);
            if (!$answers || $clue === '' || str_contains($clue, '@@PLUGINFILE@@') || mb_strlen($clue) > 500) {
                continue;
            }
            $word = $answers[0];
            $reverse = implode('', array_reverse(mb_str_split($word)));
            if (isset($seen[$word]) || isset($seen[$reverse])) {
                continue;
            }
            $seen[$word] = true;
            $pool[$id] = [
                'clue' => $clue,
                'word' => $word,
                'category' => (int)$entry->questioncategoryid,
                'version' => (int)$entry->questionid,
            ];
        }
        return $pool;
    }
}
