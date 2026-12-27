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

namespace mmogametype_pwn\local;

/**
 * Deterministic PWN rules, adapted from the April 2025 PWN AloneSplit client.
 *
 * @package mmogametype_pwn
 * @copyright 2025 onwards Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class engine {
    /** @var string[] Turns with no automatic fall. */
    public const MANUAL = ['step', 'puzzle', 'majority', 'unanimity'];

    /** @var string[] Modes with a score objective. */
    public const TARGET = ['cooperative', 'splitcoop', 'splitrelay', 'splitrace', 'splitteamrace', 'sprint'];

    /** @var string[] One piece is placed after voting. */
    public const VOTES = ['majority', 'unanimity'];

    /**
     * Initialise independent, team or shared wells. Columns are stored bottom first.
     * @param string $mode Game mode.
     * @param array $options Activity options.
     * @param array $seats Ordered zero-based seat IDs.
     * @param int $seed Initial pseudo-random seed.
     * @param int $round Round number.
     */
    public static function start(string $mode, array $options, array $seats, int $seed, int $round = 1): array {
        $limit = $options['limit'];
        if (in_array($mode, ['aduel', 'classchallenge'], true)) {
            $limit = $limit ?: 30;
        } else if (in_array($mode, ['splitsurvival', 'marathon'], true)) {
            $limit = 0;
        }
        $groups = [];
        foreach ($seats as $seat) {
            $group = match ($mode) {
                'splitrace', 'splitsurvival', 'cooperative' => $seat,
                'splitteamrace' => $seat % 2,
                default => 0,
            };
            $groups[$group][] = $seat;
        }
        $wells = [];
        foreach ($groups as $members) {
            $wells[] = [
                'members' => $members, 'cols' => array_fill(0, 9, []), 'score' => 0, 'lost' => false,
                'steps' => 0, 'last' => [], 'rank' => 1,
            ];
        }
        $goal = in_array($mode, self::TARGET, true) ? $options['goal'] : 0;
        $state = compact('mode', 'options', 'seats', 'round', 'seed', 'limit', 'goal', 'wells') + [
            'w' => 123456789 + $seed, 'z' => 987654321 - $seed,
            'turn' => 0, 'votes' => [], 'pending' => [], 'end' => '', 'queue' => [],
        ];
        if ($mode === 'puzzle') {
            // Each initial stack has one guaranteed complement. The five pieces can always clear the board.
            $state['limit'] = 5;
            $free = range(0, 8);
            for ($i = 0; $i < 5; $i++) {
                $col = array_splice($free, self::random($state, count($free)) - 1, 1)[0];
                $num = self::random($state, min(9, $options['sum'] - 1));
                $state['queue'][] = $num;
                $left = $options['sum'] - $num;
                while ($left > 0) {
                    $state['wells'][0]['cols'][$col][] = min(9, $left);
                    $left -= 9;
                }
            }
        }
        self::refill($state);
        return $state;
    }

    /**
     * Match the original JavaScript signed shifts and unsigned 32-bit output.
     * @param array $state Private state.
     * @param int $max Inclusive upper bound.
     */
    private static function random(array &$state, int $max): int {
        foreach (['z' => 36969, 'w' => 18000] as $k => $mul) {
            $v = $mul * ($state[$k] & 65535) + ($state[$k] >> 16);
            $state[$k] = $v >= 2147483648 ? $v - 4294967296 : $v;
        }
        $value = (($state['z'] & 65535) << 16) + ($state['w'] & 65535);
        return 1 + (int)floor($value / 4294967296 * $max);
    }

    /**
     * Keep two turns buffered. A race consumes one common number, not one number per seat.
     * @param array $state Private state.
     */
    private static function refill(array &$state): void {
        if ($state['mode'] === 'puzzle') {
            return;
        }
        $count = $state['mode'] === 'splitcoop' ? count($state['seats']) : 1;
        while (count($state['queue']) < 2 * $count) {
            $state['queue'][] = self::random($state, min(9, $state['options']['sum']));
        }
    }

    /**
     * Check the persisted random stream at an individual turn, independent of the chosen columns.
     * The bound limits work when validating untrusted archives.
     *
     * @param array $state Validated private solo state.
     * @return array Initial state and most recently consumed piece.
     */
    public static function backup_stream(array $state): array {
        $initial = self::start($state['mode'], $state['options'], [0], $state['seed'], $state['round']);
        $stream = $initial;
        $last = null;
        for ($i = 0; $i < $state['turn']; $i++) {
            if (!$stream['queue']) {
                throw new \LogicException('Invalid PWN number stream');
            }
            $last = array_shift($stream['queue']);
            self::refill($stream);
        }
        foreach (['w', 'z', 'queue', 'limit', 'goal'] as $field) {
            if ($stream[$field] !== $state[$field]) {
                throw new \LogicException('Invalid PWN number stream');
            }
        }
        return [$initial, $last];
    }

    /**
     * Identify the exact people who can place or vote on this turn.
     * @param array $state Board state.
     */
    public static function tasks(array $state): array {
        if ($state['end'] !== '') {
            return [];
        }
        $tasks = [];
        $mode = $state['mode'];
        foreach ($state['wells'] as $index => $well) {
            if ($well['lost']) {
                continue;
            }
            $members = $well['members'];
            $size = count($members);
            $rotation = ($state['turn'] + $state['round'] - 1) % $size;
            $active = match ($mode) {
                'splitrelay', 'splitteamrace' => [$members[$rotation]],
                default => $members,
            };
            foreach ($active as $seat) {
                $left = 1;
                $right = 9;
                $slot = 0;
                $stride = 1;
                if ($mode === 'splitcoop') {
                    $slot = ($seat + $rotation) % $size;
                    $stride = $size;
                    $left = intdiv(9 * $slot, $size) + 1;
                    $right = intdiv(9 * ($slot + 1), $size);
                }
                $number = $state['queue'][$slot];
                // In SplitCoop the preview follows the player into the next section.
                $nextslot = $stride + (($slot + 1) % $stride);
                $next = !empty($state['options']['preview']) ? ($state['queue'][$nextslot] ?? 0) : 0;
                if ($state['limit'] && $state['turn'] + 1 >= $state['limit']) {
                    $next = 0;
                }
                $locked = isset($state['pending'][$seat]);
                $tasks[$seat] = compact('seat', 'index', 'left', 'right', 'number', 'next', 'locked');
            }
        }
        ksort($tasks);
        return $tasks;
    }

    /**
     * Find the contiguous suffix reaching the target. An oversized top sum cannot be rescued by skipping a tile.
     * @param array $column Numbers, bottom first.
     * @param int $target Target sum.
     */
    public static function match_count(array $column, int $target): int {
        $sum = 0;
        for ($i = count($column) - 1; $i >= 0; $i--) {
            $sum += $column[$i];
            if ($sum >= $target) {
                return $sum === $target ? count($column) - $i : 0;
            }
        }
        return 0;
    }

    /**
     * Land one piece. As in PWN 2025 overflow is checked before clearing the top run.
     * @param array $well One playing board.
     * @param array $options Rules.
     * @param int $col Destination column, one-based.
     * @param int $number Falling number.
     */
    public static function land(array &$well, array $options, int $col, int $number): void {
        if ($col < 1 || $col > 9 || $number < 1 || $number > min($options['sum'], 9)) {
            throw new \invalid_parameter_exception('Invalid PWN tile');
        }
        $column = &$well['cols'][$col - 1];
        $cleared = [];
        $overflow = count($column) >= $options['height'];
        if ($overflow) {
            $well['lost'] = true;
        } else {
            $column[] = $number;
            $count = self::match_count($column, $options['sum']);
            if ($count) {
                $cleared = array_splice($column, -$count);
                $well['score'] += $count;
            }
        }
        $well['last'][] = compact('col', 'number', 'cleared', 'overflow');
    }

    /**
     * Commit a single timed drop or a private column proposal.
     * @param array $state Server state.
     * @param int $seat Authorised seat.
     * @param int $column Destination column.
     */
    public static function commit(array &$state, int $seat, int $column): string {
        $tasks = self::tasks($state);
        $task = $tasks[$seat] ?? null;
        if (!$task || $task['locked'] || $column < $task['left'] || $column > $task['right']) {
            throw new \invalid_parameter_exception('Invalid seat or column for the current turn');
        }
        $state['pending'][$seat] = $column;
        if (count($state['pending']) < count($tasks)) {
            return 'waiting';
        }
        $mode = $state['mode'];
        $moves = $state['pending'];
        $state['pending'] = [];
        if (in_array($mode, self::VOTES, true)) {
            $votes = array_count_values($moves);
            ksort($votes);
            $state['votes'] = $votes;
            $needed = $mode === 'majority' ? intdiv(count($tasks), 2) + 1 : count($tasks);
            if (max($votes) < $needed) {
                return 'revote';
            }
            $moves = [array_key_first($tasks) => array_search(max($votes), $votes, true)];
        }
        foreach ($state['wells'] as &$well) {
            $well['last'] = [];
            if (!$well['lost']) {
                $well['steps']++;
            }
        }
        unset($well);
        foreach ($tasks as $i => $item) {
            if (isset($moves[$i])) {
                self::land($state['wells'][$item['index']], $state['options'], $moves[$i], $item['number']);
            }
        }
        $state['turn']++;
        array_splice($state['queue'], 0, $mode === 'splitcoop' ? count($tasks) : 1);
        self::refill($state);
        self::finish($state);
        return 'placed';
    }

    /**
     * Settle all boards together and assign shared ranks on ties.
     * @param array $state Round state.
     */
    private static function finish(array &$state): void {
        $mode = $state['mode'];
        $wells = $state['wells'];
        $scores = array_column($wells, 'score');
        $alive = count($wells) - array_sum(array_column($wells, 'lost'));
        $score = $mode === 'cooperative' ? array_sum($scores) : max($scores);
        if ($mode === 'puzzle' && $state['turn'] >= $state['limit']) {
            $state['end'] = array_filter($wells[0]['cols']) ? 'unsolved' : 'solved';
        } else if ($mode === 'splitsurvival' && $alive <= 1) {
            $state['end'] = 'survival';
        } else if (!$alive) {
            $state['end'] = 'overflow';
        } else if ($state['goal'] && $score >= $state['goal']) {
            $state['end'] = 'reached';
        } else if ($state['limit'] && $state['turn'] >= $state['limit']) {
            $state['end'] = 'limitreached';
        }
        $values = [];
        foreach ($wells as $well) {
            $values[] = $mode === 'splitsurvival'
                ? [(int)!$well['lost'], $well['steps'], $well['score']]
                : [$well['score'], (int)!$well['lost']];
        }
        foreach ($values as $index => $value) {
            $state['wells'][$index]['rank'] = 1 + count(array_filter($values, static fn($other) => $other > $value));
        }
    }

    /**
     * Points earned by a seat, with common credit in cooperative modes.
     * @param array $state Station state.
     * @param int $seat Seat identifier.
     */
    public static function result(array $state, int $seat): array {
        $shared = $state['mode'] === 'cooperative';
        foreach ($state['wells'] as $well) {
            if (in_array($seat, $well['members'], true)) {
                $score = $shared ? array_sum(array_column($state['wells'], 'score')) : $well['score'];
                return [$score, $well['steps'], (int)$well['lost']];
            }
        }
        throw new \LogicException('Seat does not belong to this round');
    }

    /**
     * Export only the information required to render the next turn.
     * @param array $state Private state.
     */
    public static function project(array $state): array {
        $mode = $state['mode'];
        $speed = $state['options']['speed'];
        if (in_array($mode, self::MANUAL, true)) {
            $speed = 0;
        } else if (in_array($mode, ['marathon', 'splitsurvival'], true)) {
            $speed = max(800, $speed - intdiv($state['turn'], 5) * 200);
        }
        return array_intersect_key($state, array_flip(['wells', 'turn', 'round', 'end', 'limit', 'goal', 'votes'])) +
            ['tasks' => array_values(self::tasks($state)), 'speed' => $speed];
    }
}
