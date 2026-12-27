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

namespace mod_mmogame\local\mode;

/**
 * CSV projections from the completed teacher-only score snapshot.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogame_arguegraph_csv {
    /**
     * Ordered CSV column names for each dataset.
     */
    private const COLUMNS = [
        'players' => ['player', 'origin', 'station', 'seat', 'initialcorrect', 'finalcorrect', 'change',
            'wrong_to_correct', 'correct_to_wrong', 'correct_to_correct', 'wrong_to_wrong', 'finalanswered', 'unresolved',
                'withdrawn'],
        'pairs' => ['station', 'left', 'right', 'initialcorrect', 'finalcorrect', 'disagreements', 'skipped', 'attempts', 'retries',
            'finalanswered', 'unresolved', 'withdrawn_seat'],
        'questions' => ['question', 'entryid', 'questionid', 'initialcorrect', 'finalcorrect', 'groupcorrect', 'disagreements',
            'attempts', 'wrong_to_correct', 'correct_to_wrong', 'correct_to_correct', 'wrong_to_wrong', 'finalanswered',
                'unresolved', 'groupanswered'],
        'responses' => ['player', 'origin', 'station', 'seat', 'question', 'entryid', 'questionid', 'initial_choice',
            'final_choice',
            'initialcorrect', 'finalcorrect', 'changed_choice', 'disagreement', 'skipped', 'attempts', 'retries', 'transition',
                'unresolved', 'resolution', 'withdrawn'],
    ];

    /**
     * Separate rectangular dataset for a cancelled session. Rows only for enrolled origin actors.
     *
     * @param array $state Current game or round state.
     */
    public static function initial_data(array $state): array {
        if (($state['phase'] ?? '') !== 'initial_cancelled') {
            throw new \LogicException('Initial export unavailable');
        }
        $termination = $state['termination'];
        if (
            !in_array($termination['phase'], ['enrolling', 'initial', 'matched', 'relocated'], true) ||
                !in_array($termination['reason'], ['time', 'withdrawal', 'other'], true)
        ) {
            throw new \LogicException('Invalid cancellation');
        }
        $bank = $state['phase1']['bank'];
        $rows = [];
        foreach ($state['origin'] as $i => $pair) {
            foreach ($pair['actors'] as $slot => $actor) {
                foreach ($bank as $j => $q) {
                    $choice = $state['initial'][$actor][$q['entryid']] ?? null;
                    $index = $choice === null ? null : array_search($choice, array_column($q['options'], 'id'), true);
                    if ($index === false) {
                        throw new \LogicException('Invalid stored choice');
                    }
                    $rows[] = ['player' => 'S' . ($i + 1) . ($slot ? '-R' : '-L'), 'origin' => $i + 1, 'seat' => $slot ? 'R' : 'L',
                    'question' => $j + 1, 'entryid' => $q['entryid'], 'questionid' => $q['questionid'],
                    'initialanswered' => (int)($choice !== null), 'initial_choice' => $index === null ? null : $index + 1,
                    'initialcorrect' => $choice === null ? null : (int)($choice === $q['correctid'])];
                }
            }
        }
        return ['strategy' => $state['phase1']['strategy'], 'questions' => count($bank),
            'expectedstations' => $state['phase1']['stations'], 'enrolledstations' => count($state['origin']),
            'termination' => $termination, 'rows' => $rows];
    }

    /**
     * Render the trusted initial-data projection; no final answer or raw identity fields.
     *
     * @param array $data Input data for the operation.
     * @param int $cmid Course module identifier.
     * @param int $epoch Game session number.
     */
    public static function render_initial(array $data, int $cmid, int $epoch): string {
        if ($cmid < 1 || $epoch < 1 || count($data['rows']) !== 2 * $data['enrolledstations'] * $data['questions']) {
            throw new \LogicException('Invalid initial export');
        }
        $f = fopen('php://temp', 'w+b');
        if ($f === false) {
            throw new \RuntimeException('Cannot open CSV stream');
        }
        try {
            $columns = ['player', 'origin', 'seat', 'question', 'entryid', 'questionid', 'initialanswered', 'initial_choice',
                'initialcorrect'];
            $prefix = [$cmid, $epoch, $data['strategy'], $data['questions'], $data['expectedstations'], $data['enrolledstations'],
                $data['termination']['phase'], $data['termination']['reason']];
            if (
                fputcsv($f, array_merge(['cmid', 'numgame', 'strategy', 'n_questions', 'expectedstations', 'enrolledstations',
                    'phase_at_stop', 'stop_reason'], $columns), ',', '"', '', "\r\n") === false
            ) {
                throw new \RuntimeException('CSV write failed');
            }
            foreach ($data['rows'] as $row) {
                $values = $prefix;
                foreach ($columns as $key) {
                    $values[] = $row[$key] ?? '';
                }
                if (fputcsv($f, $values, ',', '"', '', "\r\n") === false) {
                    throw new \RuntimeException('CSV write failed');
                }
            }
            rewind($f);
            $result = stream_get_contents($f);
            if ($result === false) {
                throw new \RuntimeException('CSV read failed');
            }
            return $result;
        } finally {
            fclose($f);
        }
    }

    /**
     * Serialize only allowlisted columns. No nicknames, tokens, raw player IDs, or question text.
     *
     * @param array $scores Score data.
     * @param string $dataset Requested export dataset identifier.
     * @param int $cmid Course module identifier.
     * @param int $epoch Game session number.
     */
    public static function render(array $scores, string $dataset, int $cmid, int $epoch): string {
        if ($dataset === 'practice') {
            return self::render_practice($scores, $cmid, $epoch);
        }
        if (
            !isset(self::COLUMNS[$dataset]) || $cmid < 1 || $epoch < 1 ||
                !in_array($scores['strategy'] ?? '', [mmogame_arguegraph_matching::MIN_MOVES,
                    mmogame_arguegraph_matching::MAX_DISAGREEMENT], true)
        ) {
            throw new \InvalidArgumentException('Invalid CSV request');
        }
        $source = $dataset === 'questions' ? 'items' : $dataset;
        $n = $scores['questions'];
        $players = count($scores['players']);
        $pairs = count($scores['pairs']);
        $expected = match ($dataset) {
            'players'=>$players, 'pairs'=>$pairs, 'questions'=>$n, 'responses'=>$players * $n,
        };
        if ($n < 1 || $pairs < 2 || $players !== 2 * $pairs || count($scores[$source]) !== $expected) {
            throw new \LogicException('Invalid CSV row count');
        }
        $prefix = [$cmid, $epoch, $scores['strategy'], $n, $players, $pairs];
        $columns = self::COLUMNS[$dataset];
        if (!empty($scores['flexible']) && $dataset !== 'responses') {
            $columns = array_merge($columns, ['initialanswered', 'comparable']);
        }
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('Cannot open CSV stream');
        }
        try {
            $write = static function (array $row) use ($stream): void {
                if (fputcsv($stream, $row, ',', '"', '', "\r\n") === false) {
                    throw new \RuntimeException('Cannot write CSV');
                }
            };
            $write(array_merge(
                ['cmid', 'numgame', 'strategy', 'n_questions', 'n_players', 'n_pairs'],
                $columns,
                ['teacherstopped']
            ));
            foreach ($scores[$source] as $record) {
                $row = $prefix;
                foreach ($columns as $key) {
                    if (!array_key_exists($key, $record)) {
                        throw new \LogicException('Missing CSV value: ' . $key);
                    }
                    $value = $record[$key];
                    if (
                        $value === null && (($dataset === 'responses' && in_array($key, ['initial_choice', 'initialcorrect',
                        'final_choice', 'finalcorrect', 'changed_choice'], true)) ||
                            ($dataset === 'players' && $key === 'change'))
                    ) {
                        $row[] = '';
                        continue;
                    }
                    // Text values are controlled labels/enums only. Fail closed if unexpected text appears.
                    if (
                        !is_int($value) && !(is_string($value) && preg_match(
                            '/\A(?:S[1-9][0-9]*-[LR]|[LR]|unresolved|not_comparable|agreed|initial_agreement|' .
                                'teacher_unresolved|stop_current|stop_not_reached|withdrawal_current|withdrawal_not_reached|' .
                                '(?:wrong|correct)_to_(?:wrong|correct))\z/D',
                            $value
                        ))
                    ) {
                        throw new \LogicException('Unexpected CSV value: ' . $key);
                    }
                    $row[] = $value;
                }
                $row[] = (int)($scores['teacherstopped'] ?? 0);
                $write($row);
            }
            rewind($stream);
            $result = stream_get_contents($stream);
            if ($result === false) {
                throw new \RuntimeException('Cannot read CSV');
            }
            return $result;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Export separate practice results without altering the established research CSV schemas.
     *
     * @param array $scores Terminal score data.
     * @param int $cmid Course module ID.
     * @param int $epoch Game period.
     * @return string
     */
    private static function render_practice(array $scores, int $cmid, int $epoch): string {
        if ($cmid < 1 || $epoch < 1 || !isset($scores['practice']) || !is_array($scores['practice'])) {
            throw new \LogicException('Additional CSV unavailable');
        }
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('Cannot open CSV stream');
        }
        try {
            $write = static function (array $row) use ($stream): void {
                if (fputcsv($stream, $row, ',', '"', '', "\r\n") === false) {
                    throw new \RuntimeException('Cannot write CSV');
                }
            };
            $write(['cmid', 'numgame', 'station', 'question', 'choice', 'correct_choice', 'correct', 'attempts', 'resolution',
                'previous_incorrect_choices', 'previous_discussion_attempts', 'scored_choice', 'scored_correct']);
            foreach ($scores['practice'] as $row) {
                if (mmogame_arguegraph_practice::report_row($row['station'], $row['items']) !== $row) {
                    throw new \LogicException('Invalid additional CSV data');
                }
                foreach ($row['items'] as $i => $item) {
                    $previous = $item['previous'] ?? [];
                    $scored = $item['choice'] ?? ($previous ? $previous[array_key_last($previous)]['choice'] : null);
                    $write([$cmid, $epoch, $row['station'], $i + 1, $item['choice'] ?? '', $item['correct_choice'],
                        $item['choice'] === null ? '' : (int)($item['choice'] === $item['correct_choice']),
                        $item['attempts'], $item['resolution'],
                        implode(';', array_column($item['previous'] ?? [], 'choice')),
                        implode(';', array_column($previous, 'attempts')), $scored ?? '',
                        $scored === null ? '' : (int)($scored === $item['correct_choice'])]);
                }
            }
            rewind($stream);
            $result = stream_get_contents($stream);
            if ($result === false) {
                throw new \RuntimeException('Cannot read CSV');
            }
            return $result;
        } finally {
            fclose($stream);
        }
    }
}
