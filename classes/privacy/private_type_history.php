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

namespace mod_mmogame\privacy;

/**
 * Shared attribution checks for the reviewed individual word-game and board-game histories.
 *
 * The table policy is fixed in code. The parent owns account approval, locks, common records
 * and transactions. This helper never infers an individual from a shared seat.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class private_type_history {
    /** @var array Type-owned record policies and safe personal summary fields. */
    private const TABLES = [
        'mmogame_crossword_boards' => ['type' => 'crossword', 'selflink' => false, 'shared' => ['finishpos', 'bonus'],
            'summary' => ['numgame', 'numattempt', 'revision', 'grade', 'timestart', 'timeanswer']],
        'mmogame_wordsearch_attempts' => ['type' => 'wordsearch', 'selflink' => false, 'shared' => ['finishpos', 'bonus'],
            'summary' => ['numgame', 'numattempt', 'revision', 'mistakes', 'grade', 'timestart', 'timeanswer']],
        'mmogame_syllable_boards' => ['type' => 'syllable', 'selflink' => false, 'shared' => ['finishpos', 'bonus'],
            'summary' => ['numgame', 'numattempt', 'revision', 'mistakes', 'grade', 'timestart', 'timeanswer']],
        'mmogame_snakes_boards' => ['type' => 'snakes', 'selflink' => true, 'shared' => [],
            'summary' => ['numgame', 'numattempt', 'revision', 'mistakes', 'grade', 'timestart', 'timeanswer', 'square', 'steps']],
        'mmogame_pwn_boards' => ['type' => 'pwn', 'selflink' => true, 'shared' => [],
            'summary' => ['numgame', 'numattempt', 'revision', 'grade', 'timestart', 'timeanswer', 'lost', 'steps']],
        'mmogame_hangman_attempts' => ['type' => 'hangman', 'selflink' => null, 'shared' => ['numteam', 'bonus', 'timeclose'],
            'summary' => ['numgame', 'numattempt', 'queryid', 'lang', 'letters', 'errors', 'timestart',
                'timeanswer', 'iscorrect', 'score']],
    ];

    /**
     * Resolve only an installed, explicitly reviewed table policy.
     *
     * @param string $table Type-owned table.
     * @return array
     */
    private static function policy(string $table): array {
        if (!isset(self::TABLES[$table])) {
            throw new \LogicException('Unreviewed private history table');
        }
        return self::TABLES[$table];
    }

    /**
     * Refuse mixed or ambiguous ownership, shared markers and links in either direction.
     * Do not consult a live question bank: personal erasure may include retired questions.
     *
     * @param string $table Type-owned table.
     * @param int $gameid Activity.
     * @return bool Whether attribution is not safe.
     */
    public static function has_shared_history(string $table, int $gameid): bool {
        global $DB;
        $policy = self::policy($table);
        $game = $DB->get_record('mmogame', ['id' => $gameid, 'type' => $policy['type']], 'id,mode,kinduser');
        if (!$game || $game->kinduser !== 'moodle') {
            return true;
        }
        // Every account must be represented by one slot-zero Moodle actor.
        $accounts = [];
        foreach ($DB->get_records('mmogame_aa_users', ['mmogameid' => $gameid], 'id ASC', 'id,kind,instanceid,splitnum') as $a) {
            if (
                $a->kind !== 'moodle' || (int)$a->splitnum !== 0 || (int)$a->instanceid <= 0 ||
                isset($accounts[(int)$a->instanceid])
            ) {
                return true;
            }
            $accounts[(int)$a->instanceid] = true;
        }
        // Inspect both foreign references into this table and orphaned local records.
        $sql = "SELECT 1 FROM {{$table}} b LEFT JOIN {mmogame_aa_users} a ON a.id = b.auserid
                 WHERE (b.mmogameid = ? AND (a.id IS NULL OR a.mmogameid <> ?))
                    OR (a.mmogameid = ? AND b.mmogameid <> ?)";
        if ($DB->record_exists_sql($sql, [$gameid, $gameid, $gameid, $gameid])) {
            return true;
        }
        $markers = $policy['shared'];
        foreach ($markers as $field) {
            if ($DB->record_exists_select($table, "mmogameid = ? AND {$field} <> 0", [$gameid])) {
                return true;
            }
        }
        if ($policy['selflink'] === null) {
            return $DB->record_exists('mmogame_hangman_rounds', ['mmogameid' => $gameid]) ||
                $DB->record_exists_select($table, "mmogameid = ? AND devicehash <> ?", [$gameid, '']);
        }
        $expected = $policy['selflink'] ? 'id' : '0';
        if ($DB->record_exists_select($table, "mmogameid = ? AND roundid <> {$expected}", [$gameid])) {
            return true;
        }
        $sql = "SELECT 1 FROM {{$table}} b JOIN {{$table}} h ON h.roundid = b.id AND h.id <> b.id
                 WHERE b.mmogameid = ?";
        if ($DB->record_exists_sql($sql, [$gameid])) {
            return true;
        }
        if ($policy['type'] === 'pwn') {
            // A private self-link alone is insufficient for a well containing multiple seats.
            $records = $DB->get_recordset($table, ['mmogameid' => $gameid], 'id ASC', 'id,layout');
            try {
                foreach ($records as $row) {
                    try {
                        $state = json_decode($row->layout, true, 16, JSON_THROW_ON_ERROR);
                    } catch (\JsonException $e) {
                        return true;
                    }
                    if (
                        !is_array($state) || ($state['mode'] ?? null) !== $game->mode ||
                        ($state['seats'] ?? null) !== [0] || !is_array($state['wells'] ?? null) ||
                        count($state['wells']) !== 1 || ($state['wells'][0]['members'] ?? null) !== [0] ||
                        ($state['pending'] ?? null) !== [] || ($state['votes'] ?? null) !== []
                    ) {
                        return true;
                    }
                }
            } finally {
                $records->close();
            }
        }
        return false;
    }

    /**
     * Project only the approved actor's result summary. Never export layouts, keys or seed state.
     *
     * @param string $table Type-owned table.
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public static function project(string $table, array $scope): array {
        global $DB;
        $policy = self::policy($table);
        $fields = $policy['summary'];
        $select = 'mmogameid = ? AND auserid = ?';
        if ($policy['type'] === 'hangman') {
            $select .= ' AND timestart > 0';
        }
        $out = [];
        $records = $DB->get_recordset_select(
            $table,
            $select,
            [$scope['mmogameid'], $scope['auserid']],
            'id ASC',
            'id,' . implode(',', $fields)
        );
        try {
            foreach ($records as $record) {
                unset($record->id);
                $out[] = (array)$record;
            }
        } finally {
            $records->close();
        }
        return $out;
    }

    /**
     * Count owned, current-period and foreign references.
     *
     * @param string $table Type-owned table.
     * @param array $scope Activity and actor identifiers.
     * @param int $period Current activity period.
     * @return array
     */
    public static function reference_counts(string $table, array $scope, int $period): array {
        global $DB;
        self::policy($table);
        $count = $DB->count_records($table, $scope);
        return [
            'counts' => [$table => $count],
            'current' => $DB->count_records($table, $scope + ['numgame' => $period]),
            'foreign' => $DB->count_records($table, ['auserid' => $scope['auserid']]) - $count,
        ];
    }

    /**
     * Validate the attribution and permitted period before the parent deletes anything.
     *
     * @param string $table Type-owned table.
     * @param \stdClass $game Activity.
     * @param array $scope Activity and actor identifiers.
     * @param bool $allowcurrent Approved erasure may include current period.
     * @param bool $guid GUID policy (never admitted by this helper).
     * @return array
     */
    public static function blockers(string $table, \stdClass $game, array $scope, bool $allowcurrent, bool $guid): array {
        global $DB;
        if ($guid || self::has_shared_history($table, (int)$game->id)) {
            return ['shared_station'];
        }
        $blockers = [];
        foreach ($DB->get_records($table, $scope, 'id ASC', 'id,numgame') as $row) {
            if ($row->numgame === null || (int)$row->numgame < 1 || (int)$row->numgame > (int)$game->numgame) {
                $blockers[] = 'invalid_period';
            } else if (!$allowcurrent && (int)$row->numgame === (int)$game->numgame) {
                $blockers[] = 'not_strictly_historical';
            }
        }
        return array_values(array_unique($blockers));
    }

    /**
     * Refuse shared activity history before aggregate reconciliation.
     *
     * @param string $table Type-owned table.
     * @param int $gameid Activity identifier.
     */
    public static function assert_unshared(string $table, int $gameid): void {
        if (self::has_shared_history($table, $gameid)) {
            throw new \LogicException('Shared or invalid private history requires review');
        }
    }

    /**
     * Delete only the already approved actor scope. The parent owns the transaction.
     *
     * @param string $table Type-owned table.
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public static function erase(string $table, array $scope): array {
        global $DB;
        self::assert_unshared($table, (int)$scope['mmogameid']);
        $count = $DB->count_records($table, $scope);
        $DB->delete_records($table, $scope);
        if ($DB->record_exists($table, $scope)) {
            throw new \RuntimeException('Type erasure incomplete');
        }
        return [$table => $count];
    }
}
