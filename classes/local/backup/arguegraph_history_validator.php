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

namespace mod_mmogame\local\backup;

use mod_mmogame\local\mode\mmogame_arguegraph_roster as Roster;

/**
 * Validate an untrusted report archive. No DB, credential, or playable state is returned.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class arguegraph_history_validator {
    // Envelope overhead is bounded separately from the format-1 session payload budget.
    /**
     * Maximum size of the complete history document in bytes.
     */
    public const MAX_DOCUMENT_BYTES = arguegraph_history::MAX_BYTES + 4096;
    /**
     * Maximum accepted number of attempts.
     */
    public const MAX_ATTEMPTS = 1000000;

    /**
     * Reject an invalid portable report archive.
     *
     * @param bool $ok Whether the validation condition holds.
     * @return void
     */
    private static function need(bool $ok): void {
        if (!$ok) {
            throw new \LogicException('Invalid portable ArgueGraph report archive');
        }
    }

    /**
     * Validate and return an integer within the allowed range.
     *
     * @param mixed $v Value to validate.
     * @param int $min Minimum accepted integer.
     * @param int $max Maximum accepted integer.
     * @return int The resulting integer.
     */
    private static function integer($v, int $min, int $max): int {
        self::need(is_int($v) && $v >= $min && $v <= $max);
        return $v;
    }

    /**
     * Validate the required set of fields.
     *
     * @param mixed $v Value to validate.
     * @param array $keys Expected field names.
     * @return array Operation result or validated data.
     */
    private static function fields($v, array $keys): array {
        self::need(is_array($v) && array_keys($v) === $keys);
        return $v;
    }

    /**
     * Validate a list with the expected number of rows.
     *
     * @param mixed $v Value to validate.
     * @param int $count Expected row count.
     * @return array Operation result or validated data.
     */
    private static function rows($v, int $count): array {
        self::need(is_array($v) && array_is_list($v) && count($v) === $count);
        return $v;
    }

    /**
     * Canonical format-1 bytes, as produced by PHP json_encode with JSON_THROW_ON_ERROR.
     * Exact round trip rejects duplicate keys, alternate object/list shapes and noncanonical input.
     *
     * @param string $json JSON-encoded payload.
     */
    public static function decode(string $json): array {
        self::need(strlen($json) <= self::MAX_DOCUMENT_BYTES);
        try {
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
            self::need(is_array($data) && json_encode($data, JSON_THROW_ON_ERROR) === $json);
            self::validate($data);
        } catch (\JsonException | \LogicException | \TypeError | \ArithmeticError $e) {
            // Never disclose user-supplied values, JSON snippets or local synthetic state.
            throw new \LogicException('Invalid portable ArgueGraph report archive');
        }
        return $data;
    }

    /**
     * The only supported transport encoding. No DB writes or Moodle API calls.
     *
     * @param array $archive Portable historical report archive.
     */
    public static function encode(array $archive): string {
        try {
            $json = json_encode($archive, JSON_THROW_ON_ERROR, 32);
        } catch (\JsonException $e) {
            throw new \LogicException('Invalid portable ArgueGraph report archive');
        }
        self::decode($json);
        return $json;
    }

    /**
     * Validate the structure and contents of a portable report archive.
     *
     * @param array $archive Historical report archive.
     * @return void
     */
    private static function validate(array $archive): void {
        self::fields($archive, ['format', 'kind', 'current_session_omitted', 'sessions']);
        self::need($archive['format'] === arguegraph_history::FORMAT &&
            $archive['kind'] === 'arguegraph_historical_reports' && is_bool($archive['current_session_omitted']) &&
            is_array($archive['sessions']) && array_is_list($archive['sessions']) &&
            count($archive['sessions']) <= arguegraph_history::MAX_SESSIONS);
        $previous = 0;
        $bytes = 0;
        foreach ($archive['sessions'] as $s) {
            self::fields($s, ['epoch', 'phase', 'bank', 'report']);
            $epoch = self::integer($s['epoch'], 1, PHP_INT_MAX);
            self::need($epoch > $previous);
            $previous = $epoch;
            $bytes += strlen(json_encode($s, JSON_THROW_ON_ERROR));
            self::need($bytes <= arguegraph_history::MAX_BYTES);
            self::session($s);
        }
    }

    /**
     * Recalculate report values on ephemeral local ordinals, not original identities.
     * Reuse the production scoring/projection contract; no synthetic state escapes this method.
     *
     * @param array $s Input state or string.
     */
    private static function session(array $s): void {
        $phase = $s['phase'];
        self::need(in_array($phase, ['collaborative_complete', 'initial_cancelled'], true));
        $complete = $phase === 'collaborative_complete';
        $practice = $s['report']['practice'] ?? null;
        if (array_key_exists('practice', $s['report'])) {
            self::need($complete && is_array($practice) && array_is_list($practice) && !empty($practice) &&
                array_key_last($s['report']) === 'practice');
            unset($s['report']['practice']);
        }
        $flexible = is_array($s['report']) && ($s['report']['flexible'] ?? false) === true;
        $extra = $flexible ? ['initialanswered', 'comparable'] : [];
        $r = self::fields($s['report'], array_merge(
            ['strategy', 'questions', 'expectedstations', 'enrolledstations'],
            $flexible ? ['flexible'] : [],
            $complete ? ['teacherstopped', 'players', 'pairs', 'items', 'responses', 'totals'] : ['termination', 'initial']
        ));
        $n = self::integer($r['questions'], 1, 100);
        $expected = self::integer($r['expectedstations'], 2, Roster::MAX_STATIONS);
        $enrolled = self::integer($r['enrolledstations'], $complete ? $expected : 0, $expected);
        $bank = [];
        foreach (self::rows($s['bank'], $n) as $i => $q) {
            self::fields($q, ['question', 'text', 'options', 'correct_choice']);
            self::need($q['question'] === $i + 1 && is_array($q['options']) && array_is_list($q['options']) &&
                count($q['options']) >= 2 && count($q['options']) <= 9);
            $opts = [];
            foreach ($q['options'] as $j => $opt) {
                self::fields($opt, ['choice', 'text']);
                self::need($opt['choice'] === $j + 1);
                $opts[] = ['id' => $j + 1, 'text' => $opt['text']];
            }
            $correct = self::integer($q['correct_choice'], 1, count($opts));
            $bank[] = ['entryid' => $i + 1, 'questionid' => $i + 1, 'text' => $q['text'], 'options' => $opts,
                'correctid' => $correct];
        }
        $origin = $initial = [];
        for ($i = 1; $i <= $enrolled; ++$i) {
            $origin[] = ['station' => $i, 'actors' => [2 * $i - 1, 2 * $i]];
        }
        $state = ['phase' => $phase, 'phase1' => ['strategy' => $r['strategy'], 'stations' => $expected, 'bank' => $bank],
            'origin' => $origin, 'initial' => []];
        if ($flexible) {
            $state['phase1']['flexible'] = true;
        }
        if (!$complete) {
            $state['termination'] = self::fields($r['termination'], ['phase', 'reason']);
            $rows = self::rows($r['initial'], 2 * $enrolled * $n);
            for ($actor = 1; $actor <= 2 * $enrolled; ++$actor) {
                for ($q = 1; $q <= $n; ++$q) {
                    $row = self::fields(
                        $rows[($actor - 1) * $n + $q - 1],
                        ['player', 'origin', 'seat', 'question', 'initialanswered', 'initial_choice', 'initialcorrect']
                    );
                    if ($row['initial_choice'] !== null) {
                        $initial[$actor][$q] = self::integer($row['initial_choice'], 1, count($bank[$q - 1]['options']));
                    }
                }
            }
        } else {
            $stop = self::integer($r['teacherstopped'], 0, 1);
            $pairs = self::rows($r['pairs'], $enrolled);
            $rows = self::rows($r['responses'], 2 * $enrolled * $n);
            $permutation = $seen = $pairdata = [];
            $moves = $disagreements = 0;
            foreach ($pairs as $i => $pair) {
                self::fields($pair, array_merge(['station', 'left', 'right', 'initialcorrect', 'finalcorrect', 'finalanswered',
                    'unresolved',
                    'disagreements', 'attempts', 'retries', 'withdrawn_seat', 'skipped'], $extra));
                self::need(is_string($pair['right']) && preg_match('/\AS([1-9][0-9]{0,2})-R\z/D', $pair['right'], $m) === 1);
                $j = self::integer((int)$m[1], 1, $enrolled) - 1;
                self::need(!isset($seen[$j]));
                $seen[$j] = true;
                $permutation[] = $j;
                $moves += (int)($i !== $j);
                $actors = [2 * $i + 1, 2 * $j + 2];
                $pairdata[$i + 1] = ['pending' => [], 'previous' => [], 'queue' => [], 'agreed' => [],
                    'withdrawnseat' => self::integer($pair['withdrawn_seat'], 0, 2)];
                if ($flexible) {
                    foreach ($actors as $actor) {
                        $initial[$actor] = [];
                    }
                }
                for ($q = 1; $q <= $n; ++$q) {
                    $count = count($bank[$q - 1]['options']);
                    $local = [];
                    foreach ($actors as $slot => $actor) {
                        $row = self::fields($rows[2 * ($i * $n + $q - 1) + $slot], ['player', 'origin', 'station', 'seat',
                            'question',
                            'initial_choice', 'final_choice', 'initialcorrect', 'finalcorrect', 'changed_choice', 'unresolved',
                            'resolution', 'withdrawn', 'disagreement', 'skipped', 'attempts', 'retries', 'transition']);
                        if (!$flexible || $row['initial_choice'] !== null) {
                            $initial[$actor][$q] = self::integer($row['initial_choice'], 1, $count);
                        }
                        $local[] = $row;
                    }
                    [$l, $right] = $local;
                    self::need($l['final_choice'] === $right['final_choice'] && $l['attempts'] === $right['attempts'] &&
                        $l['resolution'] === $right['resolution']);
                    $final = $l['final_choice'] === null ? null : self::integer($l['final_choice'], 1, $count);
                    $attempts = self::integer($l['attempts'], 0, self::MAX_ATTEMPTS);
                    if (
                        $l['initial_choice'] !== null && $right['initial_choice'] !== null
                        && $l['initial_choice'] !== $right['initial_choice']
                    ) {
                        self::need($final !== null ? $l['resolution'] === 'agreed' : in_array(
                            $l['resolution'],
                            ['teacher_unresolved', 'stop_current', 'stop_not_reached', 'withdrawal_current',
                            'withdrawal_not_reached'],
                            true
                        ));
                        ++$disagreements;
                        $pairdata[$i + 1]['queue'][] = $q;
                        $pairdata[$i + 1]['agreed'][$q] = ['choice' => $final, 'attempts' => $attempts,
                            'reason' => $l['resolution']];
                    }
                }
            }
            $state['current'] = Roster::relocate($origin, $permutation);
            $state['solution'] = ['right_for_left' => $permutation, 'moves' => $moves, 'total_disagreement' => $disagreements];
            $state['phase2'] = ['pairs' => $pairdata, 'teacherstopped' => $stop];
        }
        $state['initial'] = $initial;
        // Exact comparison checks all original derived values, types, key/row order and cross-references.
        self::need(arguegraph_history::project($state, $s['epoch']) === $s);
        $previous = 0;
        foreach ($practice ?? [] as $row) {
            self::fields($row, ['station', 'required', 'answered', 'correct', 'unresolved', 'items']);
            $station = self::integer($row['station'], $previous + 1, $enrolled);
            $previous = $station;
            self::need(\mod_mmogame\local\mode\mmogame_arguegraph_practice::report_row($station, $row['items']) === $row);
            foreach ($row['items'] as $i => $item) {
                if (in_array($item['resolution'], ['stop_current', 'withdrawal_current'], true)) {
                    self::need($i === count($row['items']) - 1);
                    self::need($item['resolution'] === 'stop_current' ? $r['teacherstopped'] === 1 :
                        $r['pairs'][$station - 1]['withdrawn_seat'] > 0);
                }
            }
        }
    }
}
