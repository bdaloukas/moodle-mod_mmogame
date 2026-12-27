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
 * Independent proposals and complete ballots for a shared anagram.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class voting_word extends team_word {
    /**
     * Minimum number of matching proposals needed to decide the word.
     *
     * @return int
     */
    abstract protected function threshold(): int;

    /**
     * A pending proposal is null. An empty permutation is an explicit vote to pass.
     *
     * @param stdClass|null $previous Last layout in this period.
     * @return array
     */
    protected function word_defaults(?stdClass $previous): array {
        return [
            'round' => 1,
            'votes' => array_fill(0, $this->size, null),
            'previous' => [],
            'answer' => '',
            'result' => '',
        ];
    }

    /**
     * Accept one proposal per seat per ballot under the shared station lock.
     *
     * @param array $actors Validated station.
     * @param array $rows Current attempts.
     * @param array $answers Submitted moves keyed by seat.
     */
    protected function submit_moves(array $actors, array $rows, array $answers): void {
        $board = $rows[0]->board;
        foreach ($answers as $seat => $move) {
            if (
                !isset($rows[$seat]) || $board->votes[$seat] !== null ||
                !hash_equals($rows[$seat]->attemptkey, $move['attemptkey'])
            ) {
                throw new \invalid_parameter_exception('Invalid or repeated anagram proposal');
            }
            $this->submitted_word($rows[$seat], $move);
            $board->votes[$seat] = $move['order'];
        }
        if (!in_array(null, $board->votes, true)) {
            $this->resolve_votes($rows);
        }
        $closed = $board->result !== '';
        $this->save_team_word($rows, $closed, $closed && $board->result !== 'correct');
    }

    /**
     * Compare the words, allowing repeated letters and the question's case policy.
     * If no proposal reaches the threshold, start a fresh ballot without grading any choice.
     *
     * @param array $rows Attempts in seat order.
     */
    private function resolve_votes(array $rows): void {
        $board = $rows[0]->board;
        $word = $this->words[$rows[0]->queryid];
        $choices = [];
        foreach ($board->votes as $order) {
            $answer = $order ? puzzle::assemble($board->letters, $order) : '';
            $choices[] = $word->usecase ? $answer : puzzle::fold($answer);
        }
        // The empty string is a pass and counts as a proposal. All seats have now voted.
        $counts = array_count_values($choices);
        $support = max($counts);
        if ($support < $this->threshold()) {
            $board->round++;
            $board->previous = $board->votes;
            $board->votes = array_fill(0, $this->size, null);
            foreach ($rows as $row) {
                $row->attemptkey = self::createkey();
                $this->db->update_record(self::get_table_attempts(), ['id' => $row->id, 'attemptkey' => $row->attemptkey]);
            }
            return;
        }

        // Only one proposal can reach a strict majority. Keep the first matching seat's original spelling.
        $winner = array_search($support, $counts, true);
        $seat = array_search($winner, $choices, true);
        $order = $board->votes[$seat];
        $board->support = $support;
        $board->answer = $order ? puzzle::assemble($board->letters, $order) : '';
        $board->result = !$order ? 'skipped' : ($this->matches($word, $board->answer) ? 'correct' : 'wrong');
        $board->votes = [];
        $board->previous = [];
    }

    /**
     * Hide the current proposals until everyone has voted. Only show the solution at closure.
     *
     * @param array $actors Players in station order.
     * @param array $rows Current attempts or an empty list.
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
        $done = 0;
        foreach ($rows as $seat => $row) {
            if ($closed || $board->votes[$seat] !== null) {
                $players[$seat]['result'] = $closed ? $board->result : 'voted';
                $done++;
                continue;
            }
            $players[$seat]['attempts'][] = [
                'attemptkey' => $row->attemptkey,
                'number' => (int)$row->numattempt,
                'definition' => $word->definition,
                'tip' => $word->tip,
                'difficulty' => 0,
                'letters' => $board->letters,
            ];
        }
        $proposals = [];
        foreach ($board->previous as $order) {
            $proposals[] = ['order' => $order, 'word' => $order ? puzzle::assemble($board->letters, $order) : ''];
        }
        $solution = '';
        if ($closed) {
            $solution = $board->result === 'correct' ? $board->answer : $word->answers[0];
        }
        $data = $this->response($actors, $players, 1, $ids);
        $mode = $this->get_mode();
        $data[$mode] = [
            'number' => (int)$first->numqueryround,
            'round' => $board->round,
            'done' => $done,
            'proposals' => $proposals,
            'answer' => $board->answer,
            'result' => $board->result,
            'token' => $closed ? $board->token : '',
            'solution' => $solution,
        ];
        if ($mode === 'majority') {
            $data[$mode]['threshold'] = $this->threshold();
            $data[$mode]['support'] = $closed ? $board->support : 0;
        }
        return $data;
    }
}
