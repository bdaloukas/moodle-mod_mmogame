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

namespace mmogametype_syllable\local;

/**
 * A shared tray of shuffled syllables. Only the server knows their target order.
 *
 * @package mmogametype_syllable
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class puzzle {
    /**
     * Deal one tile per distinct syllable. Repeated occurrences use a counter.
     *
     * @param array $entries Selected entries, keyed by bank entry ID.
     * @return array Private board.
     */
    public static function build(array $entries): array {
        if (!$entries || count($entries) > 8) {
            throw new \LogicException('Invalid Syllable board size');
        }
        $parts = array_column($entries, 'parts');
        $tiles = array_values(array_unique(array_merge(...$parts)));
        shuffle($tiles);
        if (count($tiles) > 1 && count($parts) === 1 && $tiles === array_values(array_unique($parts[0]))) {
            [$tiles[0], $tiles[1]] = [$tiles[1], $tiles[0]];
        }
        $positions = array_flip($tiles);
        $targets = [];
        foreach ($entries as $id => $entry) {
            $targets[] = [
                'id' => $id,
                'version' => $entry['version'],
                'order' => array_map(static fn($s) => $positions[$s], $entry['parts']),
                'resolved' => '',
                'time' => 0,
            ];
        }
        shuffle($targets);
        return ['tiles' => $tiles, 'targets' => $targets];
    }

    /**
     * Compute remaining multiplicities from the unresolved targets on each read.
     * No additional mutable counters are shared between the two sides of a duel.
     *
     * @param array $layout Saved board.
     * @return int[] Available uses by displayed tile index.
     */
    private static function remaining(array $layout): array {
        $counts = array_fill(0, count($layout['tiles']), 0);
        foreach ($layout['targets'] as $target) {
            if ($target['resolved'] === '') {
                foreach ($target['order'] as $pos) {
                    $counts[$pos]++;
                }
            }
        }
        return $counts;
    }

    /**
     * Distinguish invalid requests from a legal, incorrect combination.
     * The syllable boundaries must match even when two spellings concatenate to the same word.
     *
     * @param array $layout Private board.
     * @param array $pool Live bank.
     * @param int $index Active clue.
     * @param int[] $order Ordered, zero-based tile positions.
     */
    public static function matches(array $layout, array $pool, int $index, array $order): bool {
        $target = $layout['targets'][$index] ?? null;
        if (!$target || $target['resolved'] !== '' || count($order) !== count($target['order']) || !array_is_list($order)) {
            throw new \invalid_parameter_exception('Invalid clue or syllable count');
        }
        $left = self::remaining($layout);
        $parts = [];
        foreach ($order as $pos) {
            if (!is_int($pos) || empty($left[$pos])) {
                throw new \invalid_parameter_exception('Unavailable syllable');
            }
            $left[$pos]--;
            $parts[] = $layout['tiles'][$pos];
        }
        return $parts === $pool[$target['id']]['parts'];
    }

    /**
     * A changed question, spelling or syllable boundary invalidates the saved board.
     *
     * @param array $layout Private board.
     * @param array $pool Current questions.
     */
    public static function valid(array $layout, array $pool): bool {
        if (empty($layout['targets']) || empty($layout['tiles'])) {
            return false;
        }
        foreach ($layout['targets'] as $target) {
            $entry = $pool[$target['id']] ?? null;
            if (!$entry || $entry['version'] !== $target['version']) {
                return false;
            }
            $parts = array_map(static fn($pos) => $layout['tiles'][$pos] ?? null, $target['order']);
            if ($entry['parts'] !== $parts) {
                return false;
            }
        }
        return true;
    }

    /**
     * Expose a clue and the syllable count until resolution. No target IDs or tile mapping.
     *
     * @param array $layout Private board.
     * @param array $pool Current questions.
     */
    public static function visible(array $layout, array $pool): array {
        $clues = [];
        foreach ($layout['targets'] as $target) {
            $entry = $pool[$target['id']];
            $clue = ['text' => $entry['clue'], 'length' => count($target['order']), 'status' => $target['resolved']];
            if ($target['resolved'] !== '') {
                $clue += ['word' => $entry['word'], 'parts' => $entry['parts']];
            }
            $clues[] = $clue;
        }
        return ['tiles' => $layout['tiles'], 'counts' => self::remaining($layout), 'clues' => $clues];
    }
}
