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

namespace mmogametype_snakes\local;

/**
 * Deterministic play from a private seed shared by opponents in the same round.
 *
 * @package mmogametype_snakes
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class round_rules {
    /**
     * Verify the pinned versions before applying another move or matching a challenge.
     * @param array $plan Shared board definition.
     * @param array $pool Live bank.
     */
    public static function valid(array $plan, array $pool): bool {
        if (empty($plan['deck']) || empty($plan['seed'])) {
            return false;
        }
        foreach ($plan['deck'] as $card) {
            if (($pool[$card['id']]['version'] ?? null) !== $card['version']) {
                return false;
            }
        }
        return true;
    }

    /**
     * Return a stable die and answer permutation. Opponents consume identical rolls by question number.
     * @param array $plan Private seed and versioned deck.
     * @param int $index Zero-based question number.
     * @param array $pool Live questions.
     */
    public static function draw(array $plan, int $index, array $pool): array {
        $deck = $plan['deck'];
        $id = $deck[$index % count($deck)]['id'];
        $item = $pool[$id];
        $order = array_keys($item['choices']);
        $seed = hash_hmac('sha256', (string)$index, $plan['seed']);
        if ($item['shuffle']) {
            usort($order, static fn($a, $b) => strcmp(hash('sha256', $seed . $a), hash('sha256', $seed . $b)));
        }
        // Reject 252..255 to give all six faces an equal probability.
        $i = 0;
        do {
            $value = ord(hash_hmac('sha256', 'die' . $i++, $seed, true)[0]);
        } while ($value >= 252);
        return ['id' => $id, 'order' => $order, 'die' => 1 + $value % 6];
    }

    /**
     * Describe the pawns and the seats entitled to answer. Seat indices are zero-based.
     * @param string $mode Stored ruleset.
     * @param array $seats Ordered station positions.
     * @param int $number Board number, starting at one.
     * @param int $index Zero-based turn.
     */
    public static function groups(string $mode, array $seats, int $number, int $index): array {
        $groups = [];
        foreach ($seats as $seat) {
            $team = match ($mode) {
                'splitrace' => $seat,
                'splitteamrace' => $seat % 2,
                default => 0,
            };
            $groups[$team]['members'][] = $seat;
        }
        foreach ($groups as &$group) {
            $members = $group['members'];
            $group['active'] = $mode === 'cooperative' ? $members : [$members[($index + $number - 1) % count($members)]];
        }
        unset($group);
        return $groups;
    }

    /**
     * Rank by square, then by fewer turns and then correct answers. Equal results share a place.
     * @param array $groups Pawn summaries.
     */
    public static function places(array $groups): array {
        $values = array_map(static fn($g) => [
            (int)($g['move']['finished'] ?? false), $g['square'], -$g['steps'], $g['score'],
        ], $groups);
        return array_map(static fn($v) => 1 + count(array_filter($values, static fn($x) => $x > $v)), $values);
    }
}
