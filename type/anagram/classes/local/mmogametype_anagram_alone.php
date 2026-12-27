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
 * Single-player practice with adaptive selection after each solved or skipped word.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogametype_anagram_alone extends mmogametype_anagram {
    /** @var int Select exactly one word at a time. */
    protected const BATCH_SIZE = 1;

    /**
     * Solo attempts have no partner or pair record.
     *
     * @param int[] $selected Selected bank entry.
     * @param int $number Next attempt number.
     */
    protected function open_round(array $selected, int $number): void {
        $this->insert_puzzle((int)reset($selected), 0, 1, $number);
    }
}
