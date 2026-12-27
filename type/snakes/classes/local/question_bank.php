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

use mod_mmogame\local\qbank\question_pool;

/**
 * Creates a question pool from the current, ready versions in the configured bank.
 *
 * @package mmogametype_snakes
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class question_bank {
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
     * Find eligible text-only questions and their current response options.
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
        $answers = [];
        foreach (array_chunk(array_column($candidates, 'questionid'), 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk);
            $sql = "SELECT a.id, a.question, a.answer, a.fraction, q.qtype, m.shuffleanswers, f.trueanswer, s.usecase
                      FROM {question_answers} a
                      JOIN {question} q ON q.id = a.question
                 LEFT JOIN {qtype_multichoice_options} m ON m.questionid = a.question
                 LEFT JOIN {qtype_shortanswer_options} s ON s.questionid = a.question
                 LEFT JOIN {question_truefalse} f ON f.question = a.question
                     WHERE a.question $in AND (q.qtype = 'shortanswer'
                           OR (q.qtype = 'multichoice' AND m.single = 1)
                           OR (q.qtype = 'truefalse' AND (a.id = f.trueanswer OR a.id = f.falseanswer)))
                  ORDER BY a.id";
            foreach ($DB->get_records_sql($sql, $params) as $row) {
                $answers[$row->question][] = $row;
            }
        }
        $pool = [];
        foreach ($candidates as $id => $entry) {
            $items = $answers[$entry->questionid] ?? [];
            $prompt = self::plain($entry->questiontext);
            if (!$items || !self::usable($entry->questiontext, $prompt, 800)) {
                continue;
            }
            $type = $items[0]->qtype;
            $choices = $solutions = $choiceids = [];
            $correct = -1;
            foreach ($items as $item) {
                $full = (float)$item->fraction === 1.0;
                if ($type === 'shortanswer') {
                    if ($full && !str_contains($item->answer, '*') && self::usable($item->answer, trim($item->answer), 250)) {
                        $solutions[] = trim($item->answer);
                    }
                    continue;
                }
                $answer = self::plain($item->answer);
                if ($type === 'truefalse') {
                    $answer = get_string($item->trueanswer == $item->id ? 'true' : 'false', 'qtype_truefalse');
                }
                if (!self::usable($item->answer, $answer, 350) || in_array($answer, $choices, true)) {
                    continue 2;
                }
                if ($full) {
                    $correct = count($choices);
                    $solutions[] = $answer;
                }
                $choices[] = $answer;
                $choiceids[] = (int)$item->id;
            }
            $invalid = count($solutions) !== 1 || count($choices) < 2 || count($choices) > 8;
            if (!$solutions || ($type !== 'shortanswer' && $invalid)) {
                continue;
            }
            $pool[$id] = compact('prompt', 'choices', 'solutions', 'correct', 'type') + [
                'usecase' => !empty($items[0]->usecase),
                'shuffle' => $type === 'multichoice' && !empty($items[0]->shuffleanswers),
                'category' => (int)$entry->questioncategoryid,
                'version' => (int)$entry->questionid,
                'choiceids' => $choiceids,
            ];
        }
        return $pool;
    }

    /**
     * Keep questions playable when only their plain-text version is available.
     * @param string $raw Source.
     * @param string $clean Renderable text.
     * @param int $limit Maximum number of characters.
     */
    private static function usable(string $raw, string $clean, int $limit): bool {
        return $clean !== '' && mb_strlen($clean) <= $limit && !str_contains($raw, '@@PLUGINFILE@@') &&
            !preg_match('/<(img|audio|video|iframe|object|math)\b/i', $raw);
    }

    /**
     * Check the native short-answer grading policy or the displayed option order.
     * @param array $item Private question.
     * @param array $order Answer permutation.
     * @param array $request Validated user input.
     * @param bool $feedback Whether specific feedback is enabled.
     * @param int|null $matchedanswer Matching incorrect answer ID, if feedback is present.
     */
    public static function check(
        array $item,
        array $order,
        array $request,
        bool $feedback = false,
        ?int &$matchedanswer = null
    ): bool {
        if ($item['type'] === 'shortanswer') {
            if ($request['choice'] !== -1 || trim($request['response']) === '') {
                throw new \invalid_parameter_exception('Expected text');
            }
            global $CFG;
            require_once($CFG->libdir . '/questionlib.php');
            $question = \question_bank::load_question($item['version']);
            $response = ['answer' => trim($request['response'])];
            [$fraction] = $question->grade_response($response);
            if ($feedback && (float)$fraction !== 1.0) {
                $matched = $question->get_matching_answer($response);
                if (
                    $matched && \mod_mmogame\local\qbank\specific_feedback::for_answer(
                        $item['version'],
                        (int)$matched->id
                    ) !== ''
                ) {
                    $matchedanswer = (int)$matched->id;
                }
            }
            return (float)$fraction === 1.0;
        }
        if (!isset($order[$request['choice']]) || $request['response'] !== '') {
            throw new \invalid_parameter_exception('Expected an available option');
        }
        return $order[$request['choice']] === $item['correct'];
    }
}
