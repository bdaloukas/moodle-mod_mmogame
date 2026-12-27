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

use mod_mmogame\local\type_pair_participant_provider;
use mod_mmogame\local\type_registry;

/**
 * Transport terminal legacy pair records without retaining their database identities.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class paired_backup {
    /**
     * @var string Common legacy pair table.
     */
    public const TABLE = 'mmogame_am_aduel_pairs';
    /**
     * @var string[] Portable pair fields.
     */
    private const FIELDS = ['id', 'numgame', 'auserid1', 'auserid2', 'timestart1', 'timestart2',
        'timeclose', 'timelimit', 'isclosed1', 'isclosed2', 'tools1', 'tools2', 'rankvalue1'];

    /**
     * Determine whether a provider opts into this common protocol.
     *
     * @param \stdClass $game Activity configuration.
     * @return ?string
     */
    public static function policy(\stdClass $game): ?string {
        $provider = type_registry::get($game->type);
        if (!$provider instanceof type_pair_participant_provider) {
            return null;
        }
        $policy = $provider->participant_pair_policy($game);
        if ($policy !== null && !in_array($policy, ['duel', 'single'], true)) {
            throw new \LogicException('Unknown participant pair policy');
        }
        return $policy;
    }

    /**
     * Detached duel periods are history only. Prevent restoring them to active play or changing their protocol.
     * Called by settings and teacher controls under the activity lock.
     *
     * @param \stdClass $current Stored activity.
     * @param \stdClass $proposed Proposed activity settings.
     */
    public static function assert_history_configuration(\stdClass $current, \stdClass $proposed): void {
        global $DB;
        if (self::policy($current) !== 'duel') {
            return;
        }
        $where = 'mmogameid = ? AND auserid2 IS NULL AND isclosed1 = 1 AND isclosed2 = 1';
        if (!$DB->record_exists_select(self::TABLE, $where, [$current->id])) {
            return;
        }
        if (
            $proposed->type !== $current->type || $proposed->mode !== $current->mode ||
            $proposed->kinduser !== $current->kinduser || $proposed->selection !== $current->selection ||
            $DB->record_exists_select(self::TABLE, $where . ' AND numgame >= ?', [$current->id, $proposed->numgame])
        ) {
            throw new \moodle_exception('mmogamedetachedhistorylocked', 'mod_mmogame');
        }
    }

    /**
     * Validate the exact terminal pair envelope and map its members.
     *
     * @param mixed $row Pair archive record.
     * @param \stdClass $game Activity configuration.
     * @param participant_mapping $mapping Reference mapper.
     * @return array
     */
    private static function map_row(mixed $row, \stdClass $game, participant_mapping $mapping): array {
        $row = participant_mapping::record($row, self::FIELDS);
        participant_mapping::integer($row['id'], 1);
        $row['numgame'] = $mapping->period($row['numgame']);
        $row['auserid1'] = $mapping->actor($row['auserid1']);
        $row['auserid2'] = $row['auserid2'] === null ? null : $mapping->actor($row['auserid2']);
        foreach (['timestart1', 'timestart2', 'timeclose', 'timelimit', 'isclosed1', 'isclosed2'] as $field) {
            $row[$field] = participant_mapping::integer($row[$field]);
        }
        foreach (['tools1', 'tools2'] as $field) {
            if ($row[$field] !== null && participant_mapping::integer($row[$field]) > 99) {
                throw new \LogicException('Invalid pair tool flags');
            }
        }
        if ($row['rankvalue1'] !== null && (!is_numeric($row['rankvalue1']) || !is_finite((float)$row['rankvalue1']))) {
            throw new \LogicException('Invalid pair rank');
        }
        if ($row['isclosed1'] !== 1 || $row['timestart1'] === 0 || $row['isclosed2'] > 1) {
            throw new \LogicException('Unfinished participant pair');
        }
        if (self::policy($game) === 'duel') {
            if ($row['auserid2'] === null) {
                // A detached historical duel has no opponent metadata and cannot be reopened.
                if (
                    !in_array($game->selection, ['heuristic', 'irt'], true) || $row['numgame'] >= (int)$game->numgame ||
                    $row['isclosed2'] !== 1 || $row['timestart2'] !== 0 || $row['timeclose'] !== 0 ||
                    $row['timelimit'] !== 0 || $row['tools2'] === null || (int)$row['tools2'] !== 0 ||
                    $row['rankvalue1'] === null || (float)$row['rankvalue1'] !== 0.0
                ) {
                    throw new \LogicException('Invalid detached historical duel');
                }
            } else if (
                $row['auserid1'] === $row['auserid2'] || $row['isclosed2'] !== 1 || $row['timestart2'] === 0
            ) {
                throw new \LogicException('Unmatched or unfinished participant duel');
            }
        } else if ($row['auserid2'] !== null || $row['timestart2'] !== 0 || $row['isclosed2'] !== 0) {
            throw new \LogicException('Unexpected second participant in single-player group');
        }
        unset($row['id']);
        return ['mmogameid' => (int)$game->id] + $row;
    }

    /**
     * Capture pairs and register their source identity for validating attempts.
     *
     * @param \stdClass $game Source activity.
     * @param participant_mapping $mapping Reference mapper.
     * @return array
     */
    public static function backup(\stdClass $game, participant_mapping $mapping): array {
        global $DB;
        $rows = [];
        foreach ($DB->get_records(self::TABLE, ['mmogameid' => $game->id], 'id ASC', '*', 0, 20001) as $record) {
            $row = participant_mapping::project($record, self::FIELDS);
            $mapped = self::map_row($row, $game, $mapping);
            $mapping->register_pair($row['id'], (int)$record->id, $mapped);
            $rows[] = $row;
        }
        return participant_mapping::records($rows);
    }

    /**
     * Insert pairs before their dependent attempts inside the parent transaction.
     *
     * @param \stdClass $game Destination activity.
     * @param mixed $rows Portable pair records.
     * @param participant_mapping $mapping Reference mapper.
     */
    public static function restore(\stdClass $game, mixed $rows, participant_mapping $mapping): void {
        global $DB;
        foreach (participant_mapping::records($rows) as $row) {
            $mapped = self::map_row($row, $game, $mapping);
            $newid = $DB->insert_record(self::TABLE, (object)$mapped);
            $mapping->register_pair($row['id'], (int)$newid, $mapped);
        }
    }
}
