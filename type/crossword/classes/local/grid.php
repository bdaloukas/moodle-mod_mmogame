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

namespace mmogametype_crossword\local;

/**
 * Bounded connected crossword generator. Coordinates are zero-based, with x growing to the right.
 *
 * @package mmogametype_crossword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class grid {
    /** @var array Occupied coordinates with their letter and direction mask. */
    private array $cells = [];
    /** @var array Placements indexed by entry ID. */
    private array $placed = [];
    /** @var int Leftmost occupied column. */
    private int $left = 0;
    /** @var int Top occupied row. */
    private int $top = 0;
    /** @var int Rightmost occupied column. */
    private int $right = 0;
    /** @var int Bottom occupied row. */
    private int $bottom = 0;

    /**
     * Prefer earlier adaptive candidates. Ensure a legal crossing can seed the search
     * even when the first few bank entries use a different alphabet.
     *
     * @param array $words Distinct normalised words keyed by bank entry ID.
     * @param int $target Maximum word count.
     * @return array Empty when no two words cross.
     */
    public static function build(array $words, int $target): array {
        $seen = [];
        $pair = [];
        $candidates = [];
        foreach ($words as $id => $word) {
            $letters = mb_str_split($word, 1, 'UTF-8');
            foreach (array_unique($letters) as $letter) {
                if (isset($seen[$letter]) && !$pair) {
                    $first = $seen[$letter];
                    $pair = [$first => mb_str_split($words[$first], 1, 'UTF-8'), $id => $letters];
                }
                $seen[$letter] ??= $id;
            }
            if (count($candidates) < 40) {
                $candidates[$id] = $letters;
            } else if ($pair) {
                break;
            }
        }
        if (!$pair) {
            return [];
        }
        $candidates = $pair + $candidates;
        $best = null;
        $target = min(8, $target, count($candidates));
        foreach (array_slice($candidates, 0, 10, true) as $id => $letters) {
            $trial = new self();
            $trial->place($id, $letters, 0, 0, 1);
            while (count($trial->placed) < $target) {
                if (!$trial->extend($candidates)) {
                    break;
                }
            }
            if (
                !$best || count($trial->placed) > count($best->placed) ||
                (count($trial->placed) === count($best->placed) && $trial->area() < $best->area())
            ) {
                $best = $trial;
            }
            if (count($best->placed) === $target) {
                break;
            }
        }
        return count($best->placed) >= 2 ? $best->export() : [];
    }

    /**
     * Find a compact legal placement crossing one or more existing words.
     *
     * @param array $candidates Ordered character arrays.
     * @return bool Whether a word was placed.
     */
    private function extend(array $candidates): bool {
        $anchors = [];
        foreach ($this->cells as $x => $column) {
            foreach ($column as $y => [$letter, $mask]) {
                if ($mask !== 3) {
                    $anchors[$letter][] = [$x, $y, 3 - $mask];
                }
            }
        }
        $best = null;
        $bestcost = PHP_INT_MAX;
        $priority = 0;
        foreach (array_diff_key($candidates, $this->placed) as $id => $letters) {
            foreach ($letters as $i => $letter) {
                foreach ($anchors[$letter] ?? [] as [$cx, $cy, $dir]) {
                    $x = $cx - ($dir === 1 ? $i : 0);
                    $y = $cy - ($dir === 2 ? $i : 0);
                    $cost = $this->cost($letters, $x, $y, $dir);
                    if ($cost !== null && $cost + 4 * $priority < $bestcost) {
                        $best = [$id, $letters, $x, $y, $dir];
                        $bestcost = $cost + 4 * $priority;
                    }
                }
            }
            if (++$priority >= 12 && $best !== null) {
                break;
            }
        }
        if ($best === null) {
            return false;
        }
        $this->place(...$best);
        return true;
    }

    /**
     * Disallow adjacent parallel words, accidental runs, conflicting crossings and oversize grids.
     *
     * @param array $letters Candidate letters.
     * @param int $x Start column.
     * @param int $y Start row.
     * @param int $dir 1 across, 2 down.
     * @return int|null Lower is better, null for illegal moves.
     */
    private function cost(array $letters, int $x, int $y, int $dir): ?int {
        $dx = $dir === 1 ? 1 : 0;
        $dy = 1 - $dx;
        $len = count($letters);
        $w = max($this->right, $x + ($len - 1) * $dx) - min($this->left, $x) + 1;
        $h = max($this->bottom, $y + ($len - 1) * $dy) - min($this->top, $y) + 1;
        if (
            max($w, $h) > word_bank::SIZE || isset($this->cells[$x - $dx][$y - $dy]) ||
            isset($this->cells[$x + $len * $dx][$y + $len * $dy])
        ) {
            return null;
        }
        $crossings = 0;
        foreach ($letters as $letter) {
            $cell = $this->cells[$x][$y] ?? null;
            if ($cell !== null) {
                if ($letter !== $cell[0] || ($cell[1] & $dir)) {
                    return null;
                }
                $crossings++;
            } else if (isset($this->cells[$x - $dy][$y - $dx]) || isset($this->cells[$x + $dy][$y + $dx])) {
                return null;
            }
            $x += $dx;
            $y += $dy;
        }
        return $crossings === $len ? null : $w * $h + abs($w - $h) * 2 - 12 * $crossings;
    }

    /**
     * Commit one verified placement.
     *
     * @param int $id Bank entry ID.
     * @param array $letters Letter sequence.
     * @param int $x Start column.
     * @param int $y Start row.
     * @param int $dir Direction bit.
     */
    private function place(int $id, array $letters, int $x, int $y, int $dir): void {
        $this->placed[$id] = ['id' => $id, 'x' => $x, 'y' => $y, 'dir' => $dir, 'length' => count($letters)];
        foreach ($letters as $letter) {
            $this->cells[$x][$y] = [$letter, ($this->cells[$x][$y][1] ?? 0) | $dir];
            $this->left = min($this->left, $x);
            $this->top = min($this->top, $y);
            $this->right = max($this->right, $x);
            $this->bottom = max($this->bottom, $y);
            if ($dir === 1) {
                $x++;
            } else {
                $y++;
            }
        }
    }

    /**
     * Compute occupied bounding box area.
     *
     * @return int
     */
    private function area(): int {
        return ($this->right - $this->left + 1) * ($this->bottom - $this->top + 1);
    }

    /**
     * Crop the board and number start cells in reading order. Both directions share a start number.
     *
     * @return array
     */
    private function export(): array {
        $entries = array_values($this->placed);
        usort($entries, static fn($a, $b) => [$a['y'], $a['x'], $a['dir']] <=> [$b['y'], $b['x'], $b['dir']]);
        $numbers = [];
        foreach ($entries as &$entry) {
            $entry['x'] -= $this->left;
            $entry['y'] -= $this->top;
            $key = $entry['y'] * word_bank::SIZE + $entry['x'];
            $numbers[$key] ??= count($numbers) + 1;
            $entry['number'] = $numbers[$key];
        }
        unset($entry);
        return $entries;
    }
}
