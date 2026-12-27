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
 * Distribute the same set of tiles once per team and validate each player's actions.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class dealt_word extends team_word {
    /** @var int Teams at this station. */
    protected const SIDES = 1;

    /**
     * Allocate consecutive seats in rotation. Side zero always has the largest share.
     *
     * @param int $size Number of players at this station.
     * @param int $side Zero-based team.
     * @return int[] Zero-based seats.
     */
    protected function members(int $size, int $side): array {
        return range($side, $size - 1, static::SIDES);
    }

    /**
     * Give each seat at least one real letter, even in a phrase with separators.
     *
     * @param int|null $only Optional entry to revalidate.
     * @return array Eligible entries.
     */
    protected function load_words(?int $only = null): array {
        $ids = parent::load_words($only);
        $minimum = count($this->members($this->size, 0));
        foreach ($this->words as $id => $word) {
            if (count(preg_grep('/\p{L}/u', $word->letters)) < $minimum) {
                unset($ids[$id]);
            }
        }
        // Keep the full source list so a size mismatch cannot retire a live word.
        return $ids;
    }

    /**
     * Letter indices come from the persisted shuffle. Deal letters first, then separators.
     * Rotate the first seat so it does not always get an extra tile.
     *
     * @param stdClass $board Saved station layout.
     * @param int $side Zero-based team.
     * @return int[] Owner seat indexed by original tile position.
     */
    protected function owners(stdClass $board, int $side = 0): array {
        $seats = $this->members($board->size, $side);
        $letters = preg_grep('/\p{L}/u', $board->letters);
        $tiles = $letters + $board->letters;
        $owners = [];
        $start = $board->number - 1;
        foreach ($tiles as $tile => $letter) {
            $owners[$tile] = $seats[$start++ % count($seats)];
        }
        ksort($owners);
        return $owners;
    }

    /**
     * Remove only the acting seat's last tile. Editing cancels every outstanding pass vote.
     *
     * @param stdClass $board Mutable station state.
     * @param array $owners Tile owners.
     * @param array $move One validated input event.
     */
    protected function apply_action(stdClass $board, array $owners, array $move): void {
        $seat = $move['slot'];
        $tile = $move['tile'];
        $action = $move['action'];
        if ($action === 'pick') {
            if (($owners[$tile] ?? null) !== $seat || in_array($tile, $board->order, true)) {
                throw new \invalid_parameter_exception('This seat cannot use that tile');
            }
            $board->order[] = $tile;
            $board->votes = [];
            return;
        }
        if ($tile !== -1) {
            throw new \invalid_parameter_exception('Only a pick accepts a tile');
        }
        if ($action === 'undo') {
            foreach (array_reverse($board->order, true) as $index => $placed) {
                if ($owners[$placed] === $seat) {
                    array_splice($board->order, $index, 1);
                    $board->votes = [];
                    return;
                }
            }
        }
        $vote = array_search($seat, $board->votes, true);
        if ($action === 'vote' && $vote === false) {
            $board->votes[] = $seat;
            return;
        }
        if ($action === 'unvote' && $vote !== false) {
            array_splice($board->votes, $vote, 1);
            return;
        }
        throw new \invalid_parameter_exception('Invalid cooperative action');
    }

    /**
     * Return a single player's tiles with their original indices.
     *
     * @param stdClass $row Attempt for this player.
     * @param stdClass $board Station layout.
     * @param int[] $owners Tile owners for this team.
     * @param int $seat Zero-based seat.
     * @return array
     */
    protected function rack(stdClass $row, stdClass $board, array $owners, int $seat): array {
        $word = $this->words[$row->queryid];
        $tiles = array_keys($owners, $seat, true);
        return [
            'attemptkey' => $row->attemptkey,
            'number' => (int)$row->numattempt,
            'definition' => $word->definition,
            'tip' => $word->tip,
            'difficulty' => 0,
            'tileids' => $tiles,
            'letters' => array_map(static fn($id) => $board->letters[$id], $tiles),
        ];
    }
}
