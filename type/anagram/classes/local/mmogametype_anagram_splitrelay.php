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

namespace mmogametype_anagram\local;

use stdClass;

/**
 * A rotating seat gets one turn to solve the word before handing it to the next seat.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogametype_anagram_splitrelay extends team_word {
    /**
     * The next player starts even when the previous word was solved after a handover.
     *
     * @param stdClass|null $previous Last layout in this period.
     * @return array
     */
    protected function word_defaults(?stdClass $previous): array {
        $seat = ($previous->size ?? 0) === $this->size ? $previous->seat : 0;
        return ['seat' => $seat, 'done' => 0, 'last' => ''];
    }

    /**
     * Accept a single complete permutation or pass from the one active seat.
     *
     * @param array $actors Validated station.
     * @param array $rows Current attempts.
     * @param array $answers Submitted moves keyed by seat.
     */
    protected function submit_moves(array $actors, array $rows, array $answers): void {
        $first = $rows[0];
        $board = $first->board;
        $seat = $board->seat;
        $move = $answers[$seat] ?? null;
        if (
            count($answers) !== 1 || !$move || !isset($rows[$seat]) || $board->done >= $this->size ||
            !hash_equals($rows[$seat]->attemptkey, $move['attemptkey'])
        ) {
            throw new \invalid_parameter_exception('Invalid relay turn');
        }
        $answer = $this->submitted_word($rows[$seat], $move);
        $correct = !$move['skip'] && $this->matches($this->words[$first->queryid], $answer);
        $board->last = $correct ? 'correct' : ($move['skip'] ? 'passed' : 'missed');
        $board->done++;
        $board->seat = ($seat + 1) % $this->size;
        if ($correct) {
            // Preserve a valid alternative rather than revealing a different canonical answer on reload.
            $board->order = $move['order'];
        }
        $closed = $correct || $board->done === $this->size;
        $this->save_team_word($rows, $closed, $closed && !$correct);
    }

    /**
     * Give only the current player a playable rack and withhold the solution until the word ends.
     *
     * @param array $actors Players in station order.
     * @param array $rows Shared attempts, if a valid word exists.
     * @param array $ids Playable questions.
     * @return array
     */
    protected function word_response(array $actors, array $rows, array $ids): array {
        $players = array_fill(0, $this->size, ['attempts' => [], 'result' => '', 'solution' => '', 'mastered' => 0]);
        if (!$rows) {
            return $this->response($actors, $players, 1, $ids);
        }
        $first = $rows[0];
        $board = $first->board;
        $word = $this->words[$first->queryid];
        $closed = $this->completed($first);
        $solution = '';
        if ($closed) {
            $solution = $board->last === 'correct' ? puzzle::assemble($board->letters, $board->order) : $word->answers[0];
        } else {
            $current = $rows[$board->seat];
            $players[$board->seat]['attempts'][] = [
                'attemptkey' => $current->attemptkey,
                'number' => (int)$current->numattempt,
                'definition' => $word->definition,
                'tip' => $word->tip,
                'difficulty' => 0,
                'letters' => $board->letters,
            ];
        }
        $data = $this->response($actors, $players, 1, $ids);
        $data['relay'] = [
            'number' => (int)$first->numqueryround,
            'seat' => $board->seat,
            'done' => $board->done,
            'last' => $board->last,
            'token' => $closed ? $board->token : '',
            'solution' => $solution,
        ];
        return $data;
    }
}
