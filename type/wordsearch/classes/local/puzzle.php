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

namespace mmogametype_wordsearch\local;

/**
 * Bounded grid construction, straight-line selection and public board projections.
 *
 * @package mmogametype_wordsearch
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class puzzle {
    /** @var array Allowed (column, row) steps, in difficulty order. */
    private const STEPS = [[1, 0], [0, 1], [1, 1], [1, -1], [-1, 0], [0, -1], [-1, -1], [-1, 1]];

    /**
     * Generate an independent board. The fallback always has enough rows.
     * @param array $entries Selected vocabulary keyed by entry ID.
     * @param int $directions Number of supported directions.
     * @return array Server-only layout and solution map.
     */
    public static function build(array $entries, int $directions): array {
        if (!$entries || count($entries) > 8 || !in_array($directions, [2, 3, 8], true)) {
            throw new \LogicException('Invalid puzzle parameters');
        }
        $words = [];
        $scripts = [];
        foreach ($entries as $id => $entry) {
            $word = $entry['word'];
            if (word_bank::normalise($word) !== $word || $word === '') {
                throw new \LogicException('Invalid grid word');
            }
            $words[$id] = mb_str_split($word);
            $scripts[preg_match('/^[A-Z]/', $word) ? 'latin' : 'greek'] = true;
        }
        uasort($words, static fn($a, $b) => count($b) <=> count($a));
        $size = max(8, 6 + count($words), count(reset($words)));
        $steps = array_slice(self::STEPS, 0, $directions);
        for ($round = 0; $round <= 4; $round++) {
            $cells = array_fill(0, $size * $size, '');
            $targets = [];
            $rows = range(0, $size - 1);
            shuffle($rows);
            foreach ($words as $id => $letters) {
                $length = count($letters);
                if ($round === 4) {
                    $start = array_pop($rows) * $size + random_int(0, $size - $length);
                    $path = range($start, $start + $length - 1);
                } else {
                    $path = self::place($size, $cells, $letters, $steps);
                }
                if (!$path) {
                    continue 2;
                }
                foreach ($path as $index => $pos) {
                    $cells[$pos] = $letters[$index];
                }
                $targets[] = [
                    'id' => $id,
                    'version' => $entries[$id]['version'],
                    'start' => $path[0],
                    'end' => end($path),
                    'length' => $length,
                    'resolved' => '',
                    'time' => 0,
                ];
            }
            break;
        }
        shuffle($targets);
        $alphabet = mb_str_split((isset($scripts['greek']) ? 'ΑΒΓΔΕΖΗΘΙΚΛΜΝΞΟΠΡΣΤΥΦΧΨΩ' : '') .
            (isset($scripts['latin']) ? 'ABCDEFGHIJKLMNOPQRSTUVWXYZ' : ''));
        foreach ($cells as $pos => $value) {
            if ($value === '') {
                $cells[$pos] = $alphabet[random_int(0, count($alphabet) - 1)];
            }
        }
        return ['size' => $size, 'cells' => $cells, 'targets' => $targets, 'directions' => $directions];
    }

    /**
     * Scan shuffled, in-bounds paths. Crossings must share the same letter.
     * @param int $size Grid width.
     * @param array $cells Current grid.
     * @param array $letters Word to place.
     * @param array $steps Allowed directions.
     */
    private static function place(int $size, array $cells, array $letters, array $steps): array {
        $paths = [];
        $last = count($letters) - 1;
        foreach ($steps as [$dx, $dy]) {
            for ($y = max(0, -$dy * $last); $y < $size - max(0, $dy * $last); $y++) {
                for ($x = max(0, -$dx * $last); $x < $size - max(0, $dx * $last); $x++) {
                    $paths[] = [$y * $size + $x, $dy * $size + $dx];
                }
            }
        }
        shuffle($paths);
        foreach ($paths as [$pos, $step]) {
            $path = [];
            $free = false;
            foreach ($letters as $letter) {
                if ($cells[$pos] !== '' && $cells[$pos] !== $letter) {
                    continue 2;
                }
                $free = $free || $cells[$pos] === '';
                $path[] = $pos;
                $pos += $step;
            }
            if ($free) {
                return $path;
            }
        }
        return [];
    }

    /**
     * Validate geometry by row and column before indexing, so lines cannot wrap.
     * @param int $size Grid width.
     * @param int $start First zero-based cell.
     * @param int $end Last zero-based cell.
     * @return array Ordered cells or an empty array for an invalid selection.
     */
    public static function path(int $size, int $start, int $end): array {
        if (min($start, $end) < 0 || max($start, $end) >= $size * $size) {
            return [];
        }
        $dx = ($end % $size) - ($start % $size);
        $dy = intdiv($end, $size) - intdiv($start, $size);
        $length = max(abs($dx), abs($dy));
        if ($length < 2 || ($dx && $dy && abs($dx) !== abs($dy))) {
            return [];
        }
        $step = ($dx <=> 0) + $size * ($dy <=> 0);
        return range($start, $end, abs($step));
    }

    /**
     * Accept either traversal and valid incidental occurrences of a target.
     * @param array $layout Server board.
     * @param array $pool Active vocabulary.
     * @param int $start First cell.
     * @param int $end Last cell.
     * @return int|null Index in targets.
     */
    public static function match(array $layout, array $pool, int $start, int $end): ?int {
        $path = self::path($layout['size'], $start, $end);
        if (!$path) {
            throw new \invalid_parameter_exception('Invalid WordSearch line');
        }
        $letters = array_map(static fn($pos) => $layout['cells'][$pos], $path);
        $values = [implode('', $letters), implode('', array_reverse($letters))];
        foreach ($layout['targets'] as $index => $target) {
            if (in_array($pool[$target['id']]['word'], $values, true)) {
                return $index;
            }
        }
        return null;
    }

    /**
     * Check that a resumed board still references the current configured questions.
     * @param array $layout Stored layout.
     * @param array $pool Current vocabulary.
     */
    public static function valid(array $layout, array $pool): bool {
        foreach ($layout['targets'] as $target) {
            if (($pool[$target['id']]['version'] ?? null) !== $target['version']) {
                return false;
            }
            $path = self::path($layout['size'], $target['start'], $target['end']);
            $letters = array_map(static fn($pos) => $layout['cells'][$pos], $path);
            $word = $pool[$target['id']]['word'];
            if (!in_array($word, [implode('', $letters), implode('', array_reverse($letters))], true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Only solved definitions include their answers and selected coordinates.
     * @param array $layout Stored layout.
     * @param array $pool Current vocabulary.
     */
    public static function visible(array $layout, array $pool): array {
        $clues = [];
        foreach ($layout['targets'] as $target) {
            $entry = $pool[$target['id']];
            $clue = ['text' => $entry['clue'], 'length' => $target['length'], 'status' => $target['resolved']];
            if ($target['resolved'] !== '') {
                $clue += ['start' => $target['start'], 'end' => $target['end'], 'word' => $entry['word']];
            }
            $clues[] = $clue;
        }
        return ['size' => $layout['size'], 'cells' => $layout['cells'], 'clues' => $clues, 'directions' => $layout['directions']];
    }
}
