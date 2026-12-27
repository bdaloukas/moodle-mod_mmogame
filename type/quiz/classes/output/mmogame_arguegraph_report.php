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

namespace mmogametype_quiz\output;

use html_writer;
use html_table;
use mod_mmogame\local\mode\mmogame_collaborative_strings as Strings;

/**
 * Shared view for current and archived completed sessions.
 *
 * @package mmogametype_quiz
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogame_arguegraph_report {
    /**
     * Format a score using its number of answered questions as the denominator.
     *
     * @param int $correct Number of correct answers.
     * @param int $answered Number of answered questions.
     * @return string The resulting string.
     */
    private static function score(int $correct, int $answered): string {
        return $answered ? $correct . '/' . $answered : Strings::label('N/A (0 resolved)');
    }
    /**
     * Render the ArgueGraph scoring report.
     *
     * @param array $scores Calculated scoring report.
     * @return void
     */
    public static function render(array $scores): void {
        global $OUTPUT;
        echo html_writer::tag('p', Strings::label(
            'Scores use the frozen question bank. Initially agreed questions retain their common answer. ' .
                'Final individual scores represent the pair response, not an independent post-test. Unresolved ' .
                'items are excluded from final score denominators and transitions; score change is unavailable ' .
            'if any item is unresolved. No Moodle grades are updated.'
        ));
        if (!empty($scores['flexible'])) {
            echo html_writer::tag('p', Strings::label(
                'Initial scores use all submitted answers; final scores and transitions use only questions ' .
                    'answered by both partners. Change is unavailable if the denominators differ or answers remain ' .
                'unresolved.'
            ));
        }
        $n = $scores['questions'];
        $t = $scores['totals'];
        $np = count($scores['players']);
        echo html_writer::tag('p', s(Strings::label('Initial individual total: ') . self::score(
            $t['initialcorrect'],
            $t['initialanswered'] ?? $np * $n
        ) .
            Strings::label(' | Final individual total: ') . self::score($t['finalcorrect'], $t['finalanswered']) .
            Strings::label(' | Group total: ') . self::score($t['groupcorrect'], $t['groupanswered'])
                . Strings::label(' | Unresolved pair-items: ') . intdiv($t['unresolved'], 2) .
            Strings::label(' | Disagreements: ') . $t['disagreements'] . Strings::label(' | Discussion attempts: ') . $t['attempts']
                . Strings::label(' | Retries: ') . $t['retries']));
        $players = new html_table();
        $players->head = [Strings::label('Player (origin)'), Strings::label('Final station / seat'), Strings::label('Initial'),
            Strings::label('Final'), Strings::label('Change'), Strings::label('Wrong → correct'), Strings::label('Correct → wrong'),
            Strings::label('Correct → correct'), Strings::label('Wrong → wrong'), Strings::label('Unresolved'),
            Strings::label('Withdrew')];
        foreach ($scores['players'] as $p) {
            $players->data[] = [s($p['player']), s($p['station'] . ' / ' . $p['seat']), self::score(
                $p['initialcorrect'],
                $p['initialanswered'] ?? $n
            ),
                self::score($p['finalcorrect'], $p['finalanswered']), $p['change'] === null ? Strings::label('N/A') : sprintf(
                    '%+d',
                    $p['change']
                ), $p['wrong_to_correct'],
                $p['correct_to_wrong'], $p['correct_to_correct'], $p['wrong_to_wrong'], $p['unresolved'],
                    $p['withdrawn'] ? Strings::label('Yes') : Strings::label('No')];
        }
        echo html_writer::table($players);
        $pairs = new html_table();
        $pairs->head = [Strings::label('Station'), Strings::label('Left'), Strings::label('Right'),
            Strings::label('Initial individual total'), Strings::label('Final group score'), Strings::label('Disagreements'),
            Strings::label('Skipped'), Strings::label('Attempts'), Strings::label('Retries'), Strings::label('Unresolved'),
            Strings::label('Withdrawn seat')];
        foreach ($scores['pairs'] as $p) {
            $pairs->data[] = [$p['station'], s($p['left']), s($p['right']), self::score(
                $p['initialcorrect'],
                $p['initialanswered'] ?? 2 * $n
            ),
                self::score($p['finalcorrect'], $p['finalanswered']), $p['disagreements'], $p['skipped'], $p['attempts'],
                    $p['retries'], $p['unresolved'], [0 => Strings::label('None'), 1 => Strings::label('Left'),
                    2 => Strings::label('Right')][$p['withdrawn_seat']]];
        }
        echo $OUTPUT->heading(Strings::label('Pair results'), 3);
        echo html_writer::table($pairs);
        $items = new html_table();
        $items->head = [Strings::label('Question'), Strings::label('Bank entry ID'), Strings::label('Initial individual correct'),
            Strings::label('Final individual correct'), Strings::label('Groups correct'), Strings::label('Disagreements'),
            Strings::label('Attempts'), Strings::label('Wrong → correct'), Strings::label('Correct → wrong'),
            Strings::label('Unresolved (individual)')];
        foreach ($scores['items'] as $q) {
            $items->data[] = [$q['question'], $q['entryid'], self::score($q['initialcorrect'], $q['initialanswered'] ?? $np),
                self::score($q['finalcorrect'], $q['finalanswered']), self::score($q['groupcorrect'], $q['groupanswered']),
                    $q['disagreements'],
                $q['attempts'], $q['wrong_to_correct'], $q['correct_to_wrong'], $q['unresolved']];
        }
        echo $OUTPUT->heading(Strings::label('Question results'), 3);
        echo html_writer::table($items);
        if (!empty($scores['practice'])) {
            echo $OUTPUT->heading(Strings::label('Additional questions'), 3);
            echo html_writer::tag('p', s(Strings::label('Additional questions are excluded from the initial/final comparison.')));
            echo html_writer::tag('p', s(Strings::label('Extra scores use the last completed answer to each question.')));
            $practice = new html_table();
            $practice->head = [Strings::label('Station'), Strings::label('Pair score'), Strings::label('Unresolved'),
                Strings::label('Repeated presentations')];
            foreach ($scores['practice'] as $row) {
                $repeats = array_sum(array_map(static fn($item) => count($item['previous'] ?? []), $row['items']));
                $practice->data[] = [$row['station'], self::score($row['correct'], $row['answered']), $row['unresolved'], $repeats];
            }
            echo html_writer::table($practice);
        }
    }
}
