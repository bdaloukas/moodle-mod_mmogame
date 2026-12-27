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
 * Deterministic station assignment and local ranking. Internal indices are zero-based.
 *
 * @package mmogametype_wordsearch
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class round_rules {
    /**
     * List panel membership in display order.
     * @param string $mode Stored identifier.
     * @param int $count Admitted seats.
     */
    public static function teams(string $mode, int $count): array {
        $teams = [];
        for ($seat = 0; $seat < $count; $seat++) {
            $index = match ($mode) {
                'splitrace' => $seat,
                'splitteamrace' => $seat % 2,
                default => 0,
            };
            $teams[$index][] = $seat;
        }
        return $teams;
    }

    /**
     * Cycle the starting role between successive boards.
     * @param array $members Team seats.
     * @param int $number Board sequence number.
     * @param int $step Clue index or number of completed relay turns.
     */
    public static function role(array $members, int $number, int $step): int {
        return $members[($number - 1 + $step) % count($members)];
    }

    /**
     * Correct answers outrank speed. The transaction that closes the board fixes its finish order.
     * @param array $teams Teams in display order.
     * @param array $rows Per-seat contributions.
     * @param string $mode Stored identifier.
     */
    public static function results(array $teams, array $rows, string $mode): array {
        $groups = [];
        $done = true;
        foreach ($teams as $members) {
            $lead = $rows[$members[0]];
            $won = 0;
            foreach ($members as $seat) {
                $won += (int)$rows[$seat]->grade;
            }
            $turn = -1;
            if ($mode === 'splitrelay' && !$lead->timeanswer) {
                $layout = json_decode($lead->layout, true, 16, JSON_THROW_ON_ERROR);
                $step = count(array_filter(array_column($layout['targets'], 'resolved')));
                $turn = self::role($members, (int)$lead->numattempt, $step);
            }
            $done = $done && $lead->timeanswer;
            $groups[] = ['members' => $members, 'won' => $won, 'turn' => $turn, 'finish' => (int)$lead->finishpos, 'place' => 0];
        }
        if ($done && count($groups) > 1) {
            $order = array_keys($groups);
            usort($order, static fn($a, $b) => ($groups[$b]['won'] <=> $groups[$a]['won'])
                ?: ($groups[$a]['finish'] <=> $groups[$b]['finish']));
            foreach ($order as $rank => $index) {
                $groups[$index]['place'] = $rank + 1;
            }
        }
        return ['groups' => $groups, 'done' => $done];
    }
}
