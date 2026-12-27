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

use mod_mmogame\local\backup\participant_mapping;
use mod_mmogame\local\mmogame;

/**
 * Portable history of single-account, source-free PWN boards.
 *
 * @package mmogametype_pwn
 * @copyright 2026 Vasilis Daloukas
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class participant_backup {
    /** @var string[] Board fields excluding IDs, round links and credentials. */
    private const FIELDS = ['numgame', 'auserid', 'numattempt', 'layout', 'revision', 'grade',
        'timestart', 'timeanswer', 'lost', 'steps'];

    /**
     * Reject shared modes, live games and non-bank-free selection history.
     *
     * @param \stdClass $game Activity.
     */
    private static function check_game(\stdClass $game): void {
        global $DB;
        if ((int)$game->enabled !== 0 || !(new provider())->supports_participant_backup($game)) {
            throw new \LogicException('PWN participant backup requires a disabled private activity');
        }
        foreach (['mmogame_aa_stats', 'mmogame_as_heuristic', 'mmogame_as_irt'] as $table) {
            if ($DB->record_exists($table, ['mmogameid' => $game->id])) {
                throw new \LogicException('Unexpected PWN question statistics');
            }
        }
        $sql = 'SELECT 1 FROM {mmogame_pwn_boards} b
                  JOIN {mmogame_pwn_boards} h ON h.id = b.roundid
                 WHERE (b.mmogameid = ? OR h.mmogameid = ?) AND b.mmogameid <> h.mmogameid';
        if ($DB->record_exists_sql($sql, [$game->id, $game->id])) {
            throw new \LogicException('Cross-activity round reference');
        }
    }

    /**
     * Check exact object fields, including explicitly typed booleans and arrays.
     *
     * @param mixed $value Decoded value.
     * @param array $fields Required fields.
     * @return array
     */
    private static function fields(mixed $value, array $fields): array {
        return participant_mapping::record($value, $fields, $fields);
    }

    /**
     * Check a list of integer tiles.
     *
     * @param mixed $value Decoded list.
     * @param int $limit Maximum length.
     * @param int $max Maximum tile value.
     * @return array
     */
    private static function tiles(mixed $value, int $limit, int $max): array {
        if (!is_array($value) || !array_is_list($value) || count($value) > $limit) {
            throw new \LogicException('Invalid PWN tile list');
        }
        foreach ($value as $tile) {
            if (!is_int($tile) || $tile < 1 || $tile > $max) {
                throw new \LogicException('Invalid PWN tile');
            }
        }
        return $value;
    }

    /**
     * Verify the stored well, deterministic stream, point accounting and last move.
     * Earlier column choices are not persisted by the runtime and cannot be replayed.
     *
     * @param \stdClass $game Activity.
     * @param array $row Board fields.
     */
    private static function check_layout(\stdClass $game, array $row): void {
        $state = self::fields(json_decode($row['layout'], true, 16, JSON_THROW_ON_ERROR), [
            'mode', 'options', 'seats', 'round', 'seed', 'limit', 'goal', 'wells',
            'w', 'z', 'turn', 'votes', 'pending', 'end', 'queue',
        ]);
        $options = self::fields($state['options'], array_keys(provider::DEFAULTS));
        $check = clone $game;
        $check->modeparams = json_encode($options, JSON_THROW_ON_ERROR);
        $provider = new provider();
        if ($provider->options($check, false) !== $options) {
            throw new \LogicException('Invalid PWN saved settings');
        }
        $current = $provider->options($game, false);
        foreach (['sum', 'height', 'speed', 'limit', 'goal', 'sequence', 'preview', 'seats'] as $field) {
            if ($current[$field] !== $options[$field]) {
                throw new \LogicException('PWN mechanical settings changed');
            }
        }
        if (
            $state['mode'] !== $game->mode || $state['seats'] !== [0] || $state['round'] !== $row['numattempt'] ||
            $state['turn'] !== $row['steps'] || $row['revision'] !== $row['steps'] ||
            !is_int($state['seed']) || $state['seed'] < 1 || $state['seed'] > 900000000 ||
            ($options['sequence'] && $state['seed'] !== 1) || $row['steps'] > 100000 ||
            $state['pending'] !== [] || $state['votes'] !== [] ||
            !is_array($state['wells']) || !array_is_list($state['wells']) || count($state['wells']) !== 1
        ) {
            throw new \LogicException('Invalid PWN private state');
        }
        $well = self::fields($state['wells'][0], ['members', 'cols', 'score', 'lost', 'steps', 'last', 'rank']);
        if (
            $well['members'] !== [0] || $well['score'] !== $row['grade'] || $well['steps'] !== $row['steps'] ||
            !is_bool($well['lost']) || (int)$well['lost'] !== $row['lost'] || $well['rank'] !== 1 ||
            !is_array($well['cols']) || !array_is_list($well['cols']) || count($well['cols']) !== 9
        ) {
            throw new \LogicException('Invalid PWN well');
        }
        $tiles = 0;
        foreach ($well['cols'] as $column) {
            $tiles += count(self::tiles($column, $options['height'], 9));
        }
        self::tiles($state['queue'], 5, 9);
        [$initial, $lastnumber] = engine::backup_stream($state);
        $initialtiles = array_sum(array_map('count', $initial['wells'][0]['cols']));
        if ($initialtiles + $row['steps'] - $row['lost'] !== $tiles + $row['grade']) {
            throw new \LogicException('Invalid PWN tile accounting');
        }
        if (!$row['steps']) {
            if ($state !== $initial) {
                throw new \LogicException('Invalid PWN initial state');
            }
        } else {
            if (!is_array($well['last']) || !array_is_list($well['last']) || count($well['last']) !== 1) {
                throw new \LogicException('Invalid PWN last move');
            }
            $last = self::fields($well['last'][0], ['col', 'number', 'cleared', 'overflow']);
            $col = participant_mapping::integer($last['col'], 1);
            $removed = self::tiles($last['cleared'], $options['height'], 9);
            if (
                $col > 9 || $last['number'] !== $lastnumber || $last['overflow'] !== $well['lost'] ||
                ($removed && (array_sum($removed) !== $options['sum'] || end($removed) !== $lastnumber))
            ) {
                throw new \LogicException('Invalid PWN last move');
            }
            $prior = $well;
            $prior['lost'] = false;
            $prior['score'] -= count($removed);
            $prior['last'] = [];
            if (!$well['lost']) {
                if ($removed) {
                    array_pop($removed);
                    $prior['cols'][$col - 1] = array_merge($prior['cols'][$col - 1], $removed);
                } else if (array_pop($prior['cols'][$col - 1]) !== $lastnumber) {
                    throw new \LogicException('Invalid PWN last tile');
                }
            }
            if ($prior['score'] < 0 || count($prior['cols'][$col - 1]) > $options['height']) {
                throw new \LogicException('Invalid PWN previous well');
            }
            engine::land($prior, $options, $col, $lastnumber);
            if ($prior !== $well) {
                throw new \LogicException('Invalid PWN last move result');
            }
        }
        $end = '';
        if ($game->mode === 'puzzle' && $row['steps'] >= $state['limit']) {
            $end = $tiles ? 'unsolved' : 'solved';
        } else if ($well['lost']) {
            $end = 'overflow';
        } else if ($state['goal'] && $row['grade'] >= $state['goal']) {
            $end = 'reached';
        } else if ($state['limit'] && $row['steps'] >= $state['limit']) {
            $end = 'limitreached';
        }
        if (
            $state['end'] !== $end || ($end !== '') !== ($row['timeanswer'] > 0) ||
            ($row['timeanswer'] && $row['timeanswer'] < $row['timestart']) ||
            ($state['limit'] && $row['steps'] > $state['limit'])
        ) {
            throw new \LogicException('Invalid PWN board outcome');
        }
    }

    /**
     * Map private history and check stored grade totals.
     *
     * @param \stdClass $game Activity.
     * @param array $rows Portable or local boards.
     * @param participant_mapping $mapping Reference mapper.
     * @return array
     */
    private static function mapped_rows(\stdClass $game, array $rows, participant_mapping $mapping): array {
        global $DB;
        $out = $last = $scores = [];
        $budget = 1000000;
        foreach (participant_mapping::records($rows) as $raw) {
            $row = participant_mapping::record($raw, self::FIELDS);
            $row['numgame'] = $mapping->period($row['numgame']);
            $row['auserid'] = $mapping->actor($row['auserid']);
            foreach (['numattempt', 'timestart'] as $field) {
                $row[$field] = participant_mapping::integer($row[$field], 1);
            }
            foreach (['grade', 'revision', 'timeanswer', 'lost', 'steps'] as $field) {
                $row[$field] = participant_mapping::integer($row[$field]);
            }
            $scope = $row['numgame'] . ':' . $row['auserid'];
            $prior = $last[$scope] ?? null;
            if (
                $row['numattempt'] !== ($prior['numattempt'] ?? 0) + 1 ||
                ($prior && (!$prior['timeanswer'] || $prior['timeanswer'] > $row['timestart'])) ||
                !is_string($row['layout'])
            ) {
                throw new \LogicException('Invalid PWN board sequence');
            }
            $budget -= $row['steps'];
            if ($budget < 0) {
                throw new \LogicException('PWN participant validation budget exceeded');
            }
            self::check_layout($game, $row);
            $last[$scope] = $row;
            $scores[$scope] = ($scores[$scope] ?? 0) + $row['grade'];
            $out[] = ['mmogameid' => (int)$game->id] + $row;
        }
        $seen = [];
        foreach ($DB->get_records('mmogame_aa_grades', ['mmogameid' => $game->id], 'id ASC') as $grade) {
            $key = $grade->numgame . ':' . $grade->auserid;
            if (isset($seen[$key]) || (float)$grade->grade !== (float)($scores[$key] ?? 0)) {
                throw new \LogicException('PWN participant score does not match wells');
            }
            $seen[$key] = true;
            unset($scores[$key]);
        }
        if ($scores) {
            throw new \LogicException('Missing PWN participant grade');
        }
        return $out;
    }

    /**
     * Export each independent board, excluding its redundant local self-link.
     *
     * @param \stdClass $game Source.
     * @param participant_mapping $mapping Source reference validator.
     * @return array
     */
    public static function export(\stdClass $game, participant_mapping $mapping): array {
        global $DB;
        self::check_game($game);
        $rows = [];
        foreach ($DB->get_records(provider::TABLE, ['mmogameid' => $game->id], 'id ASC', '*', 0, 20001) as $record) {
            if ((int)$record->roundid !== (int)$record->id) {
                throw new \LogicException('Unexpected shared PWN round');
            }
            $rows[] = participant_mapping::project($record, self::FIELDS);
        }
        $portable = self::mapped_rows($game, $rows, $mapping);
        foreach ($portable as &$row) {
            unset($row['mmogameid']);
        }
        unset($row);
        return ['boards' => $portable];
    }

    /**
     * Restore each independent board with a new access key and local self-link.
     *
     * @param \stdClass $game Destination.
     * @param array $data Type-specific history.
     * @param participant_mapping $mapping Destination mapper.
     */
    public static function restore(\stdClass $game, array $data, participant_mapping $mapping): void {
        global $DB;
        self::check_game($game);
        participant_mapping::record($data, ['boards'], ['boards']);
        foreach (self::mapped_rows($game, $data['boards'], $mapping) as $row) {
            $row['attemptkey'] = mmogame::createkey();
            $row['roundid'] = 0;
            $id = $DB->insert_record(provider::TABLE, (object)$row);
            $DB->set_field(provider::TABLE, 'roundid', $id, ['id' => $id]);
        }
    }
}
