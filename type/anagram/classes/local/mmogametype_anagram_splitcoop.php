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

/**
 * One shared answer, with each tile controlled by exactly one seat.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogametype_anagram_splitcoop extends dealt_word {
    /**
     * Apply each action to the same locked layout. Only seat zero stores the changing state.
     *
     * @param array $actors Players.
     * @param array $rows Shared attempts.
     * @param array $answers Expected revision and ordered actions.
     */
    protected function submit_moves(array $actors, array $rows, array $answers): void {
        $first = $rows[0];
        $board = $first->board;
        $board->revision ??= 0;
        $board->order ??= [];
        $board->votes ??= [];
        $board->mistakes ??= 0;
        if ($board->revision !== $answers['revision']) {
            throw new \invalid_parameter_exception('Stale cooperative board');
        }
        $owners = $this->owners($board);
        $closed = false;
        foreach ($answers['actions'] as $move) {
            $seat = $move['slot'];
            if ($closed || !isset($rows[$seat]) || !hash_equals($rows[$seat]->attemptkey, $move['attemptkey'])) {
                throw new \invalid_parameter_exception('Invalid seat or expired word');
            }
            $this->apply_action($board, $owners, $move);
            $board->revision++;
            $closed = count($board->votes) === $this->size || count($board->order) === count($owners);
        }
        $skipped = count($board->votes) === $this->size;
        if ($closed && !$skipped) {
            $word = puzzle::assemble($board->letters, $board->order);
            if (!$this->matches($this->words[$first->queryid], $word)) {
                $board->order = [];
                $board->mistakes++;
                $closed = false;
            }
        }

        $this->save_team_word($rows, $closed, $skipped);
    }

    /**
     * Send each seat its own rack and provide one shared answer, revealed only on completion.
     *
     * @param array $actors Ordered players.
     * @param array $rows Current word if available.
     * @param array $ids Playable questions for this group.
     * @return array
     */
    protected function word_response(array $actors, array $rows, array $ids): array {
        $closed = $rows && $this->completed($rows[0]);
        $board = $rows[0]->board ?? null;
        $owners = $board ? $this->owners($board) : [];
        $players = [];
        foreach ($actors as $seat => $actor) {
            $player = ['attempts' => [], 'result' => '', 'solution' => '', 'mastered' => 0];
            if ($rows && !$closed) {
                $row = $rows[$seat];
                $player['attempts'][] = $this->rack($row, $board, $owners, $seat);
            }
            $players[] = $player;
        }
        $data = $this->response($actors, $players, 1, $ids);
        if ($rows) {
            $skipped = $closed && (int)$rows[0]->tools === 2;
            $solution = '';
            if ($closed) {
                $solution = $skipped ? $this->words[$rows[0]->queryid]->answers[0] :
                    puzzle::assemble($board->letters, $board->order);
            }
            $data['coop'] = [
                'number' => (int)$rows[0]->numqueryround,
                'revision' => $board->revision ?? 0,
                'order' => $closed ? [] : ($board->order ?? []),
                'votes' => $board->votes ?? [],
                'mistakes' => $board->mistakes ?? 0,
                'token' => $closed ? $board->token : '',
                'solution' => $solution,
                'skipped' => $skipped,
            ];
        }
        return $data;
    }
}
