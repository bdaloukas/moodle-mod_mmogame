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

use mod_mmogame\local\mode\mmogame_mode_aduel;
use stdClass;

/**
 * Independent Anagram boards on one station, using the same round and selection services as Quiz Split.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogametype_anagram_split extends mmogametype_anagram {
    /**
     * Create an independent batch per local player.
     *
     * @param int[] $selected Question bank entries.
     * @param int $number Next attempt number.
     */
    protected function open_round(array $selected, int $number): void {
        $first = $second = false;
        $round = mmogame_mode_aduel::get_aduel($this, -1, $first, $second, false);
        $position = 0;
        foreach ($selected as $queryid) {
            $this->insert_puzzle($queryid, $round->id, ++$position, $number++);
        }
    }

    /**
     * Close a local batch only when its final word has been resolved.
     *
     * @param stdClass $attempt Graded puzzle.
     * @param stdClass $grade Current player grade.
     * @param bool $correct Whether the word was solved.
     * @param array $player Feedback.
     */
    protected function finish_move(stdClass $attempt, stdClass $grade, bool $correct, array &$player): void {
        if (!$this->pending()) {
            mmogame_mode_aduel::close_user1($this, $attempt->numteam, $grade);
        }
    }
}
