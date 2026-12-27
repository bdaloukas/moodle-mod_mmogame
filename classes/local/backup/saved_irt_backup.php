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

use mod_mmogame\local\irt\report_filter;
use mod_mmogame\local\irt_provider;
use mod_mmogame\local\type_registry;

/**
 * Transport completed, attributable activity-scoped IRT reports independently of online estimates.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class saved_irt_backup {
    /**
     * @var string[] Directly owned tables covered by this extension.
     */
    public const TABLES = ['mmogame_as_irt_key', 'mmogame_as_irt_ausers'];
    /**
     * @var string[] Saved report header fields.
     */
    private const KEY_FIELDS = ['numgame', 'userid', 'timecomputed', 'filter', 'removedpersons'];
    /**
     * @var string[] Saved question estimates.
     */
    private const ITEM_FIELDS = ['position', 'queryid', 'name', 'querytext', 'b', 'b_online', 'seb', 'infit',
        'std_infit', 'outfit', 'std_outfit', 'corrects', 'wrongs', 'nulls', 'percent'];
    /**
     * @var string[] Saved person estimates.
     */
    private const PERSON_FIELDS = ['position', 'numgame', 'auserid', 'theta', 'theta_online', 'corrects',
        'wrongs', 'nulls', 'queries', 'percent'];

    /**
     * Whether the installed provider declares IRT support.
     *
     * @param \stdClass $game Activity configuration.
     * @return bool
     */
    public static function supports(\stdClass $game): bool {
        $provider = type_registry::get($game->type);
        return $provider instanceof irt_provider && $provider->supports_irt($game);
    }

    /**
     * Map only portable filter predicates using the same restricted parser as the report.
     * ID inequalities are not portable under arbitrary Moodle ID mappings.
     *
     * @param mixed $filter Stored source filter.
     * @param int $sourcegame Source activity ID (never used as a restore database lookup).
     * @param int $targetgame Destination activity ID.
     * @param participant_mapping $mapping Participant references.
     * @return ?string Canonical mapped filter, preserving null.
     */
    public static function map_filter(
        mixed $filter,
        int $sourcegame,
        int $targetgame,
        participant_mapping $mapping
    ): ?string {
        if ($filter === null) {
            return null;
        }
        if (!is_string($filter)) {
            throw new \LogicException('Invalid saved IRT filter');
        }
        $params = [];
        try {
            $sql = report_filter::compile($filter, $params);
        } catch (\moodle_exception $e) {
            throw new \LogicException('Unsupported saved IRT filter', 0, $e);
        }
        $offset = 0;
        $result = preg_replace_callback(
            '/a\.(auserid|mmogameid|numgame) (IN \(\?(?:,\?)*\)|(?:<=|>=|<>|=|<|>) \?)/',
            static function (array $match) use (&$offset, $params, $sourcegame, $targetgame, $mapping): string {
                $field = $match[1];
                $predicate = $match[2];
                if ($field !== 'numgame' && $predicate !== '= ?' && !str_starts_with($predicate, 'IN (')) {
                    throw new \LogicException('Nonportable saved IRT ID comparison');
                }
                $predicate = preg_replace_callback(
                    '/\?/',
                    static function () use (&$offset, $params, $field, $sourcegame, $targetgame, $mapping): string {
                        $value = $params[$offset++] ?? null;
                        if ($field === 'mmogameid') {
                            if ($value !== $sourcegame) {
                                throw new \LogicException('Foreign activity in saved IRT filter');
                            }
                            return (string)$targetgame;
                        }
                        if ($field === 'auserid') {
                            return (string)$mapping->actor($value);
                        }
                        return (string)participant_mapping::integer($value);
                    },
                    $predicate
                );
                return 'a.' . $field . ' ' . $predicate;
            },
            $sql
        );
        if ($result === null || $offset !== count($params) || strlen($result) > 4000) {
            throw new \LogicException('Invalid mapped IRT filter');
        }
        $check = [];
        report_filter::compile($result, $check);
        return $result;
    }

    /**
     * Check the exact archive extension structure before writing anything.
     *
     * @param mixed $data Saved analysis envelope.
     */
    public static function validate_envelope(mixed $data): void {
        $data = participant_mapping::record($data, ['sourcegame', 'reports'], ['reports']);
        participant_mapping::integer($data['sourcegame'], 1);
        $count = 0;
        foreach (participant_mapping::records($data['reports']) as $report) {
            participant_mapping::record($report, ['key', 'items', 'persons'], ['key', 'items', 'persons']);
            self::key_record($report['key']);
            participant_mapping::records($report['items']);
            participant_mapping::records($report['persons']);
            $count += 1 + count($report['items']) + count($report['persons']);
            if ($count > 20000) {
                throw new \LogicException('Saved IRT transport exceeds row limit');
            }
        }
    }

    /**
     * Normalize legacy report headers and validate the explicit snapshot redaction count.
     *
     * @param mixed $key Archive header.
     * @return array Validated header.
     */
    private static function key_record(mixed $key): array {
        if (is_array($key) && !array_key_exists('removedpersons', $key)) {
            $key['removedpersons'] = 0;
        }
        $key = participant_mapping::record($key, self::KEY_FIELDS);
        $key['removedpersons'] = participant_mapping::integer($key['removedpersons']);
        if ($key['removedpersons'] > 20000) {
            throw new \LogicException('Invalid saved IRT redaction count');
        }
        return $key;
    }

    /**
     * Validate finite estimates and nonnegative count/position fields.
     *
     * @param array $row Item or person row.
     * @param string[] $estimates Numeric optional fields.
     */
    private static function validate_values(array $row, array $estimates): void {
        foreach (['position', 'corrects', 'wrongs', 'nulls'] as $field) {
            participant_mapping::integer($row[$field]);
        }
        foreach ($estimates as $field) {
            if ($row[$field] !== null && (!is_numeric($row[$field]) || !is_finite((float)$row[$field]))) {
                throw new \LogicException('Invalid saved IRT estimate');
            }
        }
        if ($row['percent'] !== null && ((float)$row['percent'] < 0 || (float)$row['percent'] > 100)) {
            throw new \LogicException('Invalid saved IRT percentage');
        }
    }

    /**
     * Validate and map one complete report with unique identities and positions.
     *
     * @param array $report Source report.
     * @param int $sourcegame Source activity.
     * @param \stdClass $game Destination activity.
     * @param participant_mapping $mapping Reference mapper.
     * @return array Mapped rows without primary keys.
     */
    private static function map_report(array $report, int $sourcegame, \stdClass $game, participant_mapping $mapping): array {
        $key = self::key_record($report['key']);
        $removed = $key['removedpersons'];
        $key['numgame'] = $mapping->period($key['numgame']);
        $key['userid'] = $mapping->user($key['userid']);
        $key['timecomputed'] = participant_mapping::integer($key['timecomputed'], 1);
        $key['filter'] = self::map_filter($key['filter'], $sourcegame, (int)$game->id, $mapping);
        if ($removed && str_contains((string)$key['filter'], 'a.auserid')) {
            throw new \LogicException('Redacted IRT person filter requires review');
        }
        $items = $persons = $seen = [];
        $itemrows = participant_mapping::records($report['items']);
        $personrows = participant_mapping::records($report['persons']);
        if (
            (bool)$itemrows !== (bool)$personrows || count($personrows) + $removed > 20000 ||
            ($removed && count($personrows) < 3)
        ) {
            throw new \LogicException('Incomplete saved IRT report');
        }
        foreach ($itemrows as $row) {
            $row = participant_mapping::record($row, self::ITEM_FIELDS);
            self::validate_values($row, ['b', 'b_online', 'seb', 'infit', 'std_infit', 'outfit', 'std_outfit', 'percent']);
            $row['queryid'] = $mapping->question($row['queryid']);
            $position = participant_mapping::integer($row['position']);
            if (isset($seen[$row['queryid']]) || isset($items[$position]) || $position >= count($itemrows)) {
                throw new \LogicException('Duplicate or invalid saved IRT item');
            }
            if ($row['name'] !== null && (!is_string($row['name']) || \core_text::strlen($row['name']) > 40)) {
                throw new \LogicException('Invalid saved IRT item name');
            }
            if ($row['querytext'] !== null && !is_string($row['querytext'])) {
                throw new \LogicException('Invalid saved IRT item text');
            }
            if ((int)$row['corrects'] + (int)$row['wrongs'] + (int)$row['nulls'] !== count($personrows) + $removed) {
                throw new \LogicException('Inconsistent saved IRT item totals');
            }
            $seen[$row['queryid']] = true;
            $items[$position] = $row;
        }
        $seen = [];
        foreach ($personrows as $row) {
            $row = participant_mapping::record($row, self::PERSON_FIELDS);
            self::validate_values($row, ['theta', 'theta_online', 'percent']);
            $row['numgame'] = $mapping->period($row['numgame']);
            $row['auserid'] = $mapping->actor($row['auserid']);
            $position = participant_mapping::integer($row['position']);
            $queries = participant_mapping::integer($row['queries']);
            if (
                $row['numgame'] !== $key['numgame'] || isset($seen[$row['auserid']]) || isset($persons[$position]) ||
                $position >= count($personrows) + $removed || $queries !== (int)$row['corrects'] + (int)$row['wrongs'] ||
                $queries + (int)$row['nulls'] !== count($itemrows)
            ) {
                throw new \LogicException('Inconsistent saved IRT person');
            }
            $seen[$row['auserid']] = true;
            $persons[$position] = ['mmogameid' => (int)$game->id] + $row;
        }
        foreach (['corrects', 'wrongs', 'nulls'] as $field) {
            $difference = array_sum(array_column($items, $field)) - array_sum(array_column($persons, $field));
            if ($difference < 0 || $difference > $removed * count($items)) {
                throw new \LogicException('Inconsistent saved IRT matrix totals');
            }
        }
        ksort($items);
        ksort($persons);
        return ['key' => ['mmogameid' => (int)$game->id] + $key, 'items' => $items, 'persons' => $persons];
    }

    /**
     * Capture saved reports under the participant snapshot lock and annotate report operators as users.
     *
     * @param \stdClass $game Source activity.
     * @param participant_mapping $mapping Source reference validator.
     * @param array $users Native user annotations, updated in place.
     * @return array Saved reports extension.
     */
    public static function backup(\stdClass $game, participant_mapping $mapping, array &$users): array {
        global $DB;
        $scope = ['mmogameid' => (int)$game->id];
        $reports = $seen = [];
        $personcount = $count = $bytes = 0;
        $keys = $DB->get_records('mmogame_as_irt_key', $scope, 'id ASC', '*', 0, 20001);
        participant_mapping::records(array_values($keys));
        foreach ($keys as $key) {
            $report = ['key' => participant_mapping::project($key, self::KEY_FIELDS), 'items' => [], 'persons' => []];
            $keyscope = ['keyid' => $key->id];
            foreach ($DB->get_records('mmogame_as_irt_queries', $keyscope, 'position ASC, id ASC', '*', 0, 20001) as $row) {
                $report['items'][] = participant_mapping::project($row, self::ITEM_FIELDS);
            }
            foreach ($DB->get_records('mmogame_as_irt_ausers', $keyscope, 'position ASC, id ASC', '*', 0, 20001) as $row) {
                if ((int)$row->mmogameid !== (int)$game->id) {
                    throw new \LogicException('Foreign saved IRT person');
                }
                $report['persons'][] = participant_mapping::project($row, self::PERSON_FIELDS);
                $personcount++;
            }
            $count += 1 + count($report['items']) + count($report['persons']);
            $bytes += strlen(json_encode($report, JSON_THROW_ON_ERROR));
            if ($count > 20000 || $bytes > participant_backup::MAX_BYTES) {
                throw new \LogicException('Saved IRT transport exceeds limits');
            }
            $mapped = self::map_report($report, (int)$game->id, $game, $mapping);
            $identity = $mapped['key']['numgame'] . ':' . $mapped['key']['userid'];
            if (isset($seen[$identity])) {
                throw new \LogicException('Duplicate saved IRT report owner and period');
            }
            $seen[$identity] = true;
            $userid = $mapped['key']['userid'];
            $users[$userid] = $userid;
            if (!$mapped['key']['removedpersons']) {
                unset($report['key']['removedpersons']);
            }
            $reports[] = $report;
        }
        if ($personcount !== $DB->count_records('mmogame_as_irt_ausers', $scope)) {
            throw new \LogicException('Unowned saved IRT person records');
        }
        return ['sourcegame' => (int)$game->id, 'reports' => $reports];
    }

    /**
     * Restore reports within the existing participant transaction using fresh report keys.
     *
     * @param \stdClass $game Destination activity.
     * @param participant_mapping $mapping Reference mapper.
     * @param array $data Saved reports envelope.
     */
    public static function restore(\stdClass $game, participant_mapping $mapping, array $data): void {
        global $DB;
        self::validate_envelope($data);
        $sourcegame = participant_mapping::integer($data['sourcegame'], 1);
        $seen = [];
        foreach ($data['reports'] as $report) {
            $mapped = self::map_report($report, $sourcegame, $game, $mapping);
            $identity = $mapped['key']['numgame'] . ':' . $mapped['key']['userid'];
            if (isset($seen[$identity])) {
                throw new \LogicException('Duplicate restored IRT report owner and period');
            }
            $seen[$identity] = true;
            $keyid = $DB->insert_record('mmogame_as_irt_key', (object)$mapped['key']);
            foreach (['items' => 'mmogame_as_irt_queries', 'persons' => 'mmogame_as_irt_ausers'] as $kind => $table) {
                foreach ($mapped[$kind] as $row) {
                    $DB->insert_record($table, (object)(['keyid' => $keyid] + $row));
                }
            }
        }
    }
}
