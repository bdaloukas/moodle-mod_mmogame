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

namespace mod_mmogame\local\mode;

/**
 * Immutable snapshot and binary scoring for a single-answer text question.
 * @package mod_mmogame
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @copyright 2026 Vasilis Daloukas
 */
final class mmogame_collaborative_question {
    /**
     * Validate and convert supported question text to plain text.
     *
     * @param string $text Question text.
     * @return string The resulting string.
     */
    private static function plain(string $text): string {
        // Development stage: do not silently drop media, equations, or embedded files.
        if (preg_match('~@@PLUGINFILE@@|<\s*(img|audio|video|object|embed|iframe|svg|math|script|style|table)\b~i', $text)) {
            throw new \InvalidArgumentException('Unsupported non-text question');
        }
        $text = preg_replace('~<\s*br\s*/?\s*>|</(?:p|div|li)>~i', "\n", $text);
        $text = trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($text === '' || strlen($text) > 16000) {
            throw new \InvalidArgumentException('Empty or oversized question text');
        }
        return $text;
    }

    /**
     * Build snapshot from trusted DB records, never from browser data.
     *
     * @param int $entryid Question or response entry identifier.
     * @param int $questionid Question identifier.
     * @param string $text Text to process.
     * @param array $answers Answer data or identifiers.
     */
    public static function snapshot(int $entryid, int $questionid, string $text, array $answers): array {
        if ($entryid <= 0 || $questionid <= 0 || count($answers) < 2 || count($answers) > 9) {
            throw new \InvalidArgumentException('Unsupported question');
        }
        $options = [];
        $correct = [];
        foreach ($answers as $a) {
            $id = (int)$a->id;
            $fraction = (float)$a->fraction;
            if (
                $id <= 0 || isset($options[$id]) || !is_finite($fraction) ||
                    ($fraction > 0 && abs($fraction - 1.0) >= 0.0000001)
            ) {
                throw new \InvalidArgumentException('Expected binary scoring');
            }
            $options[$id] = ['id' => $id, 'text' => self::plain($a->answer)];
            if (abs($fraction - 1.0) < 0.0000001) {
                $correct[] = $id;
            }
        }
        if (count($correct) !== 1) {
            throw new \InvalidArgumentException('Expected exactly one correct option');
        }
        // Never preserve the bank's fraction-sorted order. Persist one common layout.
        $options = array_values($options);
        shuffle($options);
        return ['entryid' => $entryid, 'questionid' => $questionid, 'text' => self::plain($text),
            'options' => $options, 'correctid' => $correct[0]];
    }

    /**
     * No correctness until an agreed response. Unresolved rounds stay ungraded.
     *
     * @param array $state Current game or round state.
     * @param bool $feedback Whether specific explanations are enabled.
     */
    public static function project(array $state, bool $feedback = false): array {
        $q = $state['question'];
        $graded = $state['phase'] === mmogame_collaborative_round::AGREED;
        $slots = [];
        foreach ($state['players'] as $slot => $actor) {
            $slots[] = ['slot' => $slot,
                'initialcorrect' => $graded ? (int)($state['initial'][$actor] === $q['correctid']) : -1,
                'finalcorrect' => $graded ? (int)($state['current'][$actor] === $q['correctid']) : -1];
            if ($graded && $feedback) {
                foreach (['initial', 'current'] as $phase) {
                    $id = (int)$state[$phase][$actor];
                    if ($id !== $q['correctid']) {
                        $message = \mod_mmogame\local\qbank\specific_feedback::for_answer($q['questionid'], $id);
                        if ($message !== '') {
                            $slots[array_key_last($slots)][$phase . 'feedback'] = $message;
                        }
                    }
                }
            }
        }
        return ['text' => $q['text'], 'options' => $q['options'], 'graded' => $graded,
            'correctanswerid' => $graded ? $q['correctid'] : 0,
            'groupscore' => $graded ? (int)($state['result'] === $q['correctid']) : -1,
            'slotscores' => $slots];
    }
}
