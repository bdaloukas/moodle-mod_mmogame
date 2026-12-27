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
 * Answer-specific explanations from the Moodle question bank.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class specific_feedback {
    /**
     * Convert supported feedback to safe, readable plain text.
     *
     * @param string $text Original feedback.
     * @param int $format Moodle text format.
     * @return string Plain text only.
     */
    public static function plain(string $text, int $format): string {
        if ($format === (int)FORMAT_HTML || $format === (int)FORMAT_MOODLE) {
            $text = preg_replace('~<(script|style)\b[^>]*>.*?</\1>~isu', ' ', $text);
            $text = preg_replace('~<(?:br\b[^>]*|/p|/div|/li)>~iu', "\n", $text);
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        } else if ($format !== (int)FORMAT_PLAIN && $format !== (int)FORMAT_MARKDOWN) {
            return '';
        }
        $text = preg_replace('~@@PLUGINFILE@@[^\s]*~u', '', $text);
        return trim(preg_replace('/[\p{Z}\s]+/u', ' ', $text));
    }

    /**
     * Only the selected, non-fully-correct answer belonging to this question version.
     *
     * Call after the mode's answer/review barrier, never in the question projection.
     *
     * @param int $questionid Question version ID.
     * @param int $answerid Submitted answer ID.
     * @return string Explanation or empty string.
     */
    public static function for_answer(int $questionid, int $answerid): string {
        global $DB;
        if ($questionid <= 0 || $answerid <= 0) {
            return '';
        }
        $answer = $DB->get_record(
            'question_answers',
            ['id' => $answerid, 'question' => $questionid],
            'fraction, feedback, feedbackformat'
        );
        if (!$answer || abs((float)$answer->fraction - 1.0) < 0.0000001) {
            return '';
        }
        return self::plain((string)$answer->feedback, (int)$answer->feedbackformat);
    }

    /**
     * Multiple-choice review with one submitted option.
     *
     * @param \stdClass $game Activity configuration.
     * @param \stdClass $query Graded question.
     * @param string|null $answer Submitted option ID.
     * @return string Explanation or empty string.
     */
    public static function quiz(\stdClass $game, \stdClass $query, ?string $answer): string {
        if (
            empty($game->specificfeedback) || $query->qtype !== 'multichoice' ||
            !preg_match('/^[1-9][0-9]*$/D', (string)$answer) || (string)(int)$answer !== $answer
        ) {
            return '';
        }
        return self::for_answer((int)$query->questionid, (int)$answer);
    }
}
