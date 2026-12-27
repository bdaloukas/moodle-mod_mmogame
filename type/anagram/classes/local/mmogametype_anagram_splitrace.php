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
 * Race to solve a synchronised word on one screen.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogametype_anagram_splitrace extends shared_word {
    /** @var bool A submitted move is final. */
    protected const RETRY = false;

    /**
     * Persist a move now and grade all players together after the last submission.
     * Server batches determine priority so slot order and client clocks cannot break a tie.
     *
     * @param array $actors Validated station.
     * @param array $rows Current attempts.
     * @param array $answers Moves in this batch.
     */
    protected function submit_moves(array $actors, array $rows, array $answers): void {
        $done = count(array_filter(array_column($rows, 'timeanswer')));
        foreach ($answers as $pos => $action) {
            $row = $rows[$pos];
            if ($row->timeanswer || !hash_equals($row->attemptkey, $action['attemptkey'])) {
                throw new \invalid_parameter_exception('Invalid or already submitted race move');
            }
            $row->useranswer = $this->submitted_word($row, $action);
            $row->tools = $action['skip'] ? 2 : 0;
            $row->timeanswer = time();
            $row->board->batch = $done + 1;
            $this->db->update_record(self::get_table_attempts(), [
                'id' => $row->id,
                'useranswer' => $row->useranswer,
                'tools' => $row->tools,
                'timeanswer' => $row->timeanswer,
                'layout' => json_encode($row->board, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
        }
        if ($done + count($answers) < $this->size) {
            return;
        }

        $earliest = PHP_INT_MAX;
        foreach ($rows as $row) {
            $row->iscorrect = !$row->tools && $this->matches($this->words[$row->queryid], $row->useranswer);
            if ($row->iscorrect) {
                $earliest = min($earliest, $row->board->batch);
            }
        }
        foreach ($rows as $pos => $row) {
            $this->bind_player($actors[$pos], null);
            $row->grade = $row->iscorrect ? ($row->board->batch === $earliest ? 2 : 1) : 0;
            $feedback = [];
            $this->grade_answer($row, (string)$row->useranswer, (bool)$row->tools, $row->iscorrect, $row->grade, $feedback);
        }
    }

    /**
     * Keep the ranking local to the players sharing this screen, including during results.
     *
     * @param array $actors Players.
     * @param array $players Public boards.
     * @param int $state Activity state.
     * @param array $ids Eligible entries.
     * @return array
     */
    protected function response(array $actors, array $players, int $state, array $ids): array {
        $data = parent::response($actors, $players, $state, $ids);
        $scores = array_column($data['players'], 'grade');
        rsort($scores, SORT_NUMERIC);
        foreach ($data['players'] as $pos => $player) {
            $data['players'][$pos]['rank'] = 1 + array_search($player['grade'], $scores, true);
        }
        return $data;
    }

    /**
     * Never return earlier submissions, points for the current word or the solution before everyone finishes.
     *
     * @param array $actors Players in slot order.
     * @param array $rows Current word or an empty list.
     * @param array $ids Playable questions.
     * @return array
     */
    protected function word_response(array $actors, array $rows, array $ids): array {
        $complete = $rows && $rows[0]->grade !== null;
        $winners = count(array_filter($rows, static fn($row) => (int)$row->grade === 2));
        $players = [];
        foreach ($actors as $pos => $actor) {
            $player = ['attempts' => [], 'result' => '', 'solution' => ''];
            $player['mastered'] = (int)$this->get_rgrade($actor->id)->countmastered;
            $row = $rows[$pos] ?? null;
            if ($complete) {
                $player['result'] = match ((int)$row->grade) {
                    2 => $winners > 1 ? 'racetie' : 'racefirst',
                    1 => 'correct',
                    default => $row->tools ? 'raceskip' : 'racewrong',
                };
            } else if ($row && $row->timeanswer) {
                $player['result'] = 'racelocked';
            } else if ($row) {
                $player['attempts'][] = $this->public_board($row);
            }
            $players[] = $player;
        }
        $data = $this->response($actors, $players, 1, $ids);
        if ($rows) {
            $data['race'] = [
                'number' => (int)$rows[0]->numqueryround,
                'done' => count(array_filter(array_column($rows, 'timeanswer'))),
                'token' => $complete ? $rows[0]->board->token : '',
                'solution' => $complete ? $this->words[$rows[0]->queryid]->answers[0] : '',
            ];
        }
        return $data;
    }
}
