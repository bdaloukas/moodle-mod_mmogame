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
 * Two teams race on independent copies of the same anagram at one station.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogametype_anagram_splitteamrace extends dealt_word {
    /** @var int Two players per side at a minimum. */
    protected const MIN_PLAYERS = 4;

    /** @var int Alternate seats between teams A and B. */
    protected const SIDES = 2;

    /**
     * Keep each side's points across words in the same station and period.
     *
     * @param stdClass|null $previous Previous station layout.
     * @return array
     */
    protected function word_defaults(?stdClass $previous): array {
        $teams = [];
        for ($side = 0; $side < self::SIDES; $side++) {
            $teams[] = (object)[
                'order' => [],
                'votes' => [],
                'finish' => 0,
                'score' => $previous->teams[$side]->score ?? 0,
                'answer' => '',
                'result' => '',
            ];
        }
        return ['revision' => 0, 'teams' => $teams];
    }

    /**
     * Apply the whole batch under the station lock. A team has one attempt per word.
     * Completion priority is by accepted batch, never by seat, event order or client time.
     *
     * @param array $actors Players in split order.
     * @param array $rows Station attempts.
     * @param array $answers Ordered cooperative actions and expected revision.
     */
    protected function submit_moves(array $actors, array $rows, array $answers): void {
        $board = $rows[0]->board;
        if ($board->revision !== $answers['revision']) {
            throw new \invalid_parameter_exception('Stale team race board');
        }
        $batch = $board->revision + 1;
        $owners = [];
        foreach ($answers['actions'] as $move) {
            $seat = $move['slot'];
            if (!isset($rows[$seat]) || !hash_equals($rows[$seat]->attemptkey, $move['attemptkey'])) {
                throw new \invalid_parameter_exception('Expired or invalid team race seat');
            }
            $side = $seat % self::SIDES;
            $team = $board->teams[$side];
            if ($team->finish) {
                throw new \invalid_parameter_exception('This team has already finished');
            }
            $owners[$side] ??= $this->owners($board, $side);
            $this->apply_action($team, $owners[$side], $move);
            $board->revision++;
            if (
                count($team->order) === count($board->letters) ||
                count($team->votes) === count($this->members($this->size, $side))
            ) {
                $team->finish = $batch;
            }
        }
        $closed = !in_array(0, array_column($board->teams, 'finish'), true);
        $solved = $closed && $this->score_word($rows[0]);
        $this->save_team_word($rows, $closed, !$solved);
    }

    /**
     * Only grade after both sides finish. A wrong answer or pass cannot take first place.
     *
     * @param stdClass $first Station record.
     * @return bool Whether either team solved this word.
     */
    private function score_word(stdClass $first): bool {
        $board = $first->board;
        $correct = [];
        foreach ($board->teams as $side => $team) {
            $team->result = 'raceskip';
            if (count($team->order) === count($board->letters)) {
                $team->answer = puzzle::assemble($board->letters, $team->order);
                $team->result = 'racewrong';
                if ($this->matches($this->words[$first->queryid], $team->answer)) {
                    $correct[$side] = $team->finish;
                }
            }
            $team->order = [];
            $team->votes = [];
        }
        if (!$correct) {
            return false;
        }
        $earliest = min($correct);
        $tie = count(array_keys($correct, $earliest, true)) > 1;
        foreach ($correct as $side => $batch) {
            $team = $board->teams[$side];
            $team->score += $batch === $earliest ? 2 : 1;
            $team->result = $batch === $earliest ? ($tie ? 'racetie' : 'racefirst') : 'correct';
        }
        return true;
    }

    /**
     * Return totals even at a pause, at results or when the bank has no eligible word.
     *
     * @param array $actors Players.
     * @param array $players Public boards.
     * @param int $state Activity state.
     * @param array $ids Eligible questions.
     * @return array
     */
    protected function response(array $actors, array $players, int $state, array $ids): array {
        $data = parent::response($actors, $players, $state, $ids);
        if ($state !== 1 || !$ids) {
            $latest = $this->db->get_records_select(
                self::get_table_attempts(),
                'mmogameid = ? AND numgame = ? AND auserid = ? AND timeanswer > 0',
                [$this->get_id(), $this->get_numgame(), $actors[0]->id],
                'id DESC',
                'id, layout',
                0,
                1
            );
            $last = $latest ? json_decode(reset($latest)->layout, false, 512, JSON_THROW_ON_ERROR) : null;
            $data['teamscores'] = $last ? array_column($last->teams, 'score') : [0, 0];
        }
        return $data;
    }

    /**
     * A submitted word and its outcome stay hidden until the opposing side finishes.
     *
     * @param array $actors Players in station order.
     * @param array $rows Current attempts or an empty list.
     * @param array $ids Eligible questions.
     * @return array
     */
    protected function word_response(array $actors, array $rows, array $ids): array {
        $players = array_fill(0, $this->size, ['attempts' => [], 'result' => '', 'solution' => '', 'mastered' => 0]);
        if (!$rows) {
            return $this->response($actors, $players, 1, $ids);
        }
        $first = $rows[0];
        $board = $first->board;
        $closed = $this->completed($first);
        $teams = [];
        foreach ($board->teams as $side => $team) {
            $seats = $this->members($this->size, $side);
            if (!$team->finish) {
                $owners = $this->owners($board, $side);
                foreach ($seats as $seat) {
                    $players[$seat]['attempts'][] = $this->rack($rows[$seat], $board, $owners, $seat);
                }
            }
            $teams[] = [
                'seats' => $seats,
                'finished' => (bool)$team->finish,
                'order' => $team->finish ? [] : $team->order,
                'votes' => $team->finish ? [] : $team->votes,
                'answer' => $closed ? $team->answer : '',
                'result' => $closed ? $team->result : '',
            ];
        }
        $data = $this->response($actors, $players, 1, $ids);
        $data['teamscores'] = array_column($board->teams, 'score');
        $data['teamrace'] = [
            'number' => (int)$first->numqueryround,
            'revision' => $board->revision,
            'teams' => $teams,
            'token' => $closed ? $board->token : '',
            'solution' => $closed ? $this->words[$first->queryid]->answers[0] : '',
        ];
        return $data;
    }
}
