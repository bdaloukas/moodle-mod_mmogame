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
 * Common word selection, progress and station score for cooperative modes.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class team_word extends shared_word {
    /**
     * Draw a least-seen eligible word for this station. Do not select by individual ability.
     *
     * @param array $ids Eligible questions for this group size.
     * @return array
     */
    protected function new_round(array $ids): array {
        $number = $this->compute_next_numattempt(self::get_table_attempts(), $this->auserid);
        $selected = [];
        if ((int)$this->auser->splitnum === 0) {
            $sql = "SELECT queryid, COUNT(1) AS seen
                      FROM {mmogame_anagram_attempts}
                     WHERE mmogameid = ? AND numgame = ? AND auserid = ?
                  GROUP BY queryid";
            $counts = array_fill_keys(array_keys($ids), 0);
            $params = [$this->get_id(), $this->get_numgame(), $this->auserid];
            foreach ($this->db->get_records_sql($sql, $params) as $record) {
                if (isset($counts[$record->queryid])) {
                    $counts[$record->queryid] = (int)$record->seen;
                }
            }
            if (count($counts) > 1) {
                unset($counts[$this->previous]);
            }
            $selected = array_keys($counts, min($counts), true);
            shuffle($selected);
        }
        $this->open_round($selected, $number);
        return $this->pending();
    }

    /**
     * A cooperative result must leave the individual grade and correctness fields empty.
     *
     * @param stdClass $first First seat.
     * @return bool
     */
    protected function completed(stdClass $first): bool {
        return !empty($first->timeanswer);
    }

    /**
     * Store the authoritative board on the first seat and close all seats together.
     *
     * @param array $rows Station attempts.
     * @param bool $closed Whether the word has ended.
     * @param bool $skipped Whether the team finished without solving the word.
     */
    protected function save_team_word(array $rows, bool $closed, bool $skipped): void {
        $first = $rows[0];
        $board = $first->board;
        $this->db->update_record(self::get_table_attempts(), [
            'id' => $first->id,
            'layout' => json_encode($board, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
        if ($closed) {
            $now = time();
            foreach ($rows as $row) {
                $row->timeanswer = $now;
                $row->tools = $skipped ? 2 : 0;
                $this->db->update_record(self::get_table_attempts(), [
                    'id' => $row->id,
                    'timeanswer' => $now,
                    'tools' => $row->tools,
                ]);
            }
        }
    }

    /**
     * Count each solved word once. Scores belong to this station for the current period.
     *
     * @param array $actors Players.
     * @param array $players Public boards.
     * @param int $state Activity state.
     * @param array $ids Bank entries.
     * @return array
     */
    protected function response(array $actors, array $players, int $state, array $ids): array {
        $data = parent::response($actors, $players, $state, $ids);
        $data['teamscore'] = $this->db->count_records_select(
            self::get_table_attempts(),
            'mmogameid = ? AND numgame = ? AND auserid = ? AND timeanswer > 0 AND tools = 0',
            [$this->get_id(), $this->get_numgame(), $actors[0]->id]
        );
        return $data;
    }
}
