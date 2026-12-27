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

namespace mmogametype_crossword\local;

use mod_mmogame\local\qbank\question_pool;
use mod_mmogame\local\type_registry;
use stdClass;

/**
 * Builds a plain-text clue and one full-credit solution per ready bank entry.
 *
 * @package mmogametype_crossword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class word_bank {
    /** @var int Maximum length of either grid dimension. */
    public const SIZE = 15;

    /**
     * Convert Greek or Latin text into a sequence of unaccented uppercase cells.
     * Reject Moodle patterns, digits, isolated punctuation and mixed alphabets.
     *
     * @param string $answer Literal answer.
     * @return string Empty for unusable answers.
     */
    public static function normalise(string $answer): string {
        if (strlen($answer) > 256 || !mb_check_encoding($answer, 'UTF-8')) {
            return '';
        }
        $plain = \Normalizer::normalize($answer, \Normalizer::FORM_D);
        $plain = preg_replace('/[\p{M}]+/u', '', $plain);
        $plain = preg_replace("/[\s\p{Z}'’‐‑-]+/u", '', $plain);
        $word = mb_strtoupper($plain, 'UTF-8');
        if (!preg_match('/\A(?:[Α-ΡΣ-Ω]+|[A-Z]+)\z/uD', $word)) {
            return '';
        }
        $length = mb_strlen($word, 'UTF-8');
        return $length >= 2 && $length <= self::SIZE ? $word : '';
    }

    /**
     * Load the current, authorised category set once per station request.
     * Use the lowest answer ID among valid full-credit literals.
     *
     * @param stdClass $game Stored activity.
     * @return array Indexed by question bank entry ID.
     */
    public static function load(stdClass $game): array {
        global $DB;
        $mode = type_registry::mode($game);
        $pool = question_pool::candidates(
            explode(',', (string)$game->qbankparams),
            $mode->qtypes,
            $mode->include_descendants($game)
        );
        $byquestion = [];
        foreach ($pool as $entry) {
            $byquestion[$entry->questionid] = $entry;
        }
        $bank = [];
        $seen = [];
        foreach (array_chunk(array_keys($byquestion), 500) as $ids) {
            [$sql, $params] = $DB->get_in_or_equal($ids);
            $answers = $DB->get_records_select(
                'question_answers',
                "question $sql AND fraction = 1",
                $params,
                'question ASC, id ASC',
                'id, question, answer'
            );
            foreach ($answers as $answer) {
                $entry = $byquestion[$answer->question];
                if (isset($bank[$entry->id])) {
                    continue;
                }
                $word = self::normalise(html_entity_decode($answer->answer, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($word === '' || isset($seen[$word])) {
                    continue;
                }
                $text = html_entity_decode(strip_tags(preg_replace(
                    '~<(?:br|/p|/div)\b[^>]*>~i',
                    ' ',
                    $entry->questiontext
                )), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $clue = trim(preg_replace('/[\s\p{Z}]+/u', ' ', $text));
                if ($clue === '' || mb_strlen($clue) > 1000) {
                    continue;
                }
                $seen[$word] = true;
                $bank[$entry->id] = [
                    'category' => (int)$entry->questioncategoryid,
                    'word' => $word,
                    'clue' => $clue,
                    'version' => hash('sha256', $entry->questionid . "\0" . $clue . "\0" . $word),
                ];
            }
        }
        return $bank;
    }
}
