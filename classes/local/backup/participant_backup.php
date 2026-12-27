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

use core\context\module;
use mod_mmogame\local\legacy_access;
use mod_mmogame\local\lifecycle\activity_deletion;
use mod_mmogame\local\mmogame;
use mod_mmogame\local\mode\mmogame_collaborative_store;
use mod_mmogame\local\type_participant_provider;
use mod_mmogame\local\type_registry;

/**
 * Versioned, fail-closed participant backup for explicitly supported private modes.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class participant_backup {
    /**
     * @var int Participant XML format (formats 1 and 2 retain their old meanings).
     */
    public const FORMAT = 3;
    /**
     * @var int Maximum decoded payload size.
     */
    public const MAX_BYTES = 2097152;
    /**
     * @var string[] Actor fields; IP, keys, expiry and computation cache are not transported.
     */
    private const ACTOR_FIELDS = ['id', 'instanceid', 'lastlogin'];
    /**
     * @var array<string, string[]> Explicit common table allowlists.
     */
    private const TABLES = [
        'mmogame_aa_grades' => ['numgame', 'auserid', 'timemodified', 'avatarid', 'usercode', 'nickname',
            'colorpaletteid', 'grade', 'numteam', 'countmastered', 'theta', 'countalone', 'thetafull'],
        'mmogame_aa_stats' => ['numgame', 'queryid', 'auserid', 'numteam', 'counterror', 'timeerror',
            'countcorrect', 'countused', 'percent', 'serialcorrects', 'nextattempt', 'isvalid', 'randkey'],
        'mmogame_as_heuristic' => ['numgame', 'queryid', 'isvalid', 'countcorrect', 'countused', 'percent'],
        'mmogame_aa_states' => ['numgame', 'state', 'statetime', 'param1', 'info', 'countqueries'],
    ];
    /**
     * @var array<string, string[]> Online IRT data, distinct from operator-owned saved reports.
     */
    private const ONLINE_IRT = [
        'mmogame_as_irt' => ['numgame', 'queryid', 'isvalid', 'difficulty', 'timemodified', 'irtrank', 'difficultyfull'],
    ];

    /**
     * @var array<string, string[]> Shared resources identified by content, not copied or modified.
     */
    private const RESOURCES = [
        'avatarid' => ['mmogame_aa_avatars', ['directory', 'filename']],
        'colorpaletteid' => ['mmogame_aa_colorpalettes', ['category', 'name', 'color1', 'color2', 'color3',
            'color4', 'color5', 'colorsort1', 'colorsort2', 'colorsort3', 'colorsort4', 'colorsort5']],
    ];

    /**
     * Common data schema depends on the selected algorithm; old heuristic format 3 stays unchanged.
     *
     * @param \stdClass $game Activity configuration.
     * @return array
     */
    private static function tables(\stdClass $game): array {
        return ($game->selection ?? '') === 'irt' ? self::TABLES + self::ONLINE_IRT : self::TABLES;
    }

    /**
     * Resolve the installed type's explicitly supported private-account transport.
     *
     * @param \stdClass $game Activity configuration.
     * @return bool
     */
    public static function supports(\stdClass $game): bool {
        $provider = type_registry::get((string)$game->type);
        return ($game->kinduser ?? '') === 'moodle' && $provider instanceof type_participant_provider &&
            $provider->supports_participant_backup($game);
    }

    /**
     * Refuse unsupported configuration instead of attempting a partial backup.
     *
     * @param \stdClass $game Activity configuration.
     * @return type_participant_provider
     */
    private static function provider(\stdClass $game): type_participant_provider {
        if (!self::supports($game)) {
            throw new \LogicException('Participant format is not supported by this configuration');
        }
        return type_registry::get($game->type);
    }

    /**
     * Reject every common table not explicitly covered by this format.
     *
     * @param \stdClass $game Activity record.
     * @param int $cmid Course module ID.
     * @param bool $empty Require a completely fresh destination.
     */
    private static function assert_scope(\stdClass $game, int $cmid, bool $empty): void {
        global $DB;
        if ((int)$game->enabled !== 0 || !empty($game->deletioninprogress)) {
            throw new \LogicException('Participant transport requires a disabled activity');
        }
        activity_deletion::assert_activity_boundary((int)$game->id);
        type_registry::assert_data_boundary($game);
        $scope = ['mmogameid' => (int)$game->id];
        $covered = array_merge(['mmogame_aa_users'], array_keys(self::tables($game)));
        if (voting_backup::supports($game)) {
            $covered = array_merge($covered, [mmogame_collaborative_store::ROUNDS, mmogame_collaborative_store::PROFILES]);
        }
        if (paired_backup::policy($game) !== null) {
            $covered[] = paired_backup::TABLE;
        }
        if (saved_irt_backup::supports($game)) {
            $covered = array_merge($covered, saved_irt_backup::TABLES);
        }
        foreach (array_merge(activity_deletion::DIRECT, activity_deletion::PARENTS) as $table) {
            if (($empty || !in_array($table, $covered, true)) && $DB->record_exists($table, $scope)) {
                throw new \LogicException('Unsupported or nonempty participant scope');
            }
        }
        if ($empty && self::provider($game)->has_activity_data((int)$game->id)) {
            throw new \LogicException('Destination already has type-owned participant data');
        }
        $context = module::instance($cmid);
        if (get_file_storage()->get_area_files($context->id, 'mod_mmogame', restored_history::AREA, false, 'id', false)) {
            throw new \LogicException('Archived report history cannot be merged');
        }
    }

    /**
     * Resolve the exact activity context, never a caller-supplied foreign course or instance.
     *
     * @param int $gameid Activity ID.
     * @param int $cmid Course module ID.
     * @return \stdClass
     */
    private static function game(int $gameid, int $cmid): \stdClass {
        global $DB;
        $cm = get_coursemodule_from_id('mmogame', $cmid, 0, false, MUST_EXIST);
        if ((int)$cm->instance !== $gameid || !empty($cm->deletioninprogress)) {
            throw new \LogicException('Invalid participant activity scope');
        }
        return $DB->get_record('mmogame', ['id' => $gameid, 'course' => $cm->course], '*', MUST_EXIST);
    }

    /**
     * Project a shared resource identity. Zero and null are preserved as absent references.
     *
     * @param string $field Shared resource field.
     * @param mixed $id Local resource ID.
     * @return array|int|null
     */
    private static function resource(string $field, mixed $id): array|int|null {
        global $DB;
        if ($id === null || participant_mapping::integer($id) === 0) {
            return $id === null ? null : 0;
        }
        [$table, $fields] = self::RESOURCES[$field];
        $row = $DB->get_record($table, ['id' => $id]);
        if (!$row) {
            throw new \LogicException('Missing shared participant resource');
        }
        return participant_mapping::project($row, $fields);
    }

    /**
     * Resolve an existing shared resource by its exact portable identity, never write its table.
     *
     * @param string $field Shared resource field.
     * @param mixed $value Portable resource identity.
     * @return int|null
     */
    private static function map_resource(string $field, mixed $value): ?int {
        global $DB;
        if ($value === null || $value === 0) {
            if ($field === 'avatarid' && $value === null) {
                throw new \LogicException('Missing avatar reference');
            }
            return $value;
        }
        [$table, $fields] = self::RESOURCES[$field];
        $identity = participant_mapping::record($value, $fields);
        $rows = $DB->get_records($table, $identity, 'id ASC', 'id', 0, 2);
        if (count($rows) !== 1) {
            throw new \LogicException('Missing or ambiguous shared participant resource');
        }
        return (int)reset($rows)->id;
    }

    /**
     * Validate and remap one common record. Return only database columns owned by this activity.
     *
     * @param string $table Known common table.
     * @param mixed $row Archive record.
     * @param \stdClass $game Destination or source for validation.
     * @param participant_mapping $mapping Reference mapper.
     * @return array
     */
    private static function map_row(string $table, mixed $row, \stdClass $game, participant_mapping $mapping): array {
        $row = participant_mapping::record($row, self::tables($game)[$table], array_keys(self::RESOURCES));
        $row['numgame'] = $mapping->period($row['numgame']);
        if (array_key_exists('auserid', $row)) {
            $row['auserid'] = $mapping->actor($row['auserid']);
        }
        if (array_key_exists('queryid', $row)) {
            $row['queryid'] = $mapping->question($row['queryid']);
        }
        if (array_key_exists('numteam', $row) && participant_mapping::integer($row['numteam'] ?? 0) !== 0) {
            throw new \LogicException('Shared participant history is not supported');
        }
        if ($table === 'mmogame_aa_grades') {
            if (participant_mapping::integer($row['usercode'] ?? 0) !== 0) {
                throw new \LogicException('Historical access code requires review');
            }
            foreach (array_keys(self::RESOURCES) as $field) {
                $row[$field] = self::map_resource($field, $row[$field]);
            }
        }
        if ($table === 'mmogame_aa_states') {
            if (participant_mapping::integer($row['param1'] ?? 0) !== 0 || !in_array($row['info'], [null, ''], true)) {
                throw new \LogicException('Opaque game state is not supported');
            }
            $row['hashcompute'] = '';
        }
        foreach (
            ['timemodified', 'countmastered', 'countalone', 'counterror', 'timeerror', 'serialcorrects',
                'nextattempt', 'isvalid', 'randkey', 'state', 'countqueries', 'irtrank'] as $field
        ) {
            if (isset($row[$field])) {
                participant_mapping::integer($row[$field]);
            }
        }
        foreach (['grade', 'theta', 'thetafull', 'percent', 'statetime', 'difficulty', 'difficultyfull'] as $field) {
            if (isset($row[$field]) && (!is_numeric($row[$field]) || !is_finite((float)$row[$field]))) {
                throw new \LogicException('Invalid participant numeric field');
            }
        }
        if (isset($row['nickname']) && (!is_string($row['nickname']) || \core_text::strlen($row['nickname']) > 50)) {
            throw new \LogicException('Invalid participant nickname');
        }
        if (isset($row['isvalid']) && participant_mapping::integer($row['isvalid']) > 1) {
            throw new \LogicException('Invalid participant validity flag');
        }
        // Preserve the finite stored full estimates and nonnegative rank verbatim.
        // Their values are historical calibration data, not a request to recompute IRT.
        if (array_key_exists('countused', $row)) {
            if (participant_mapping::integer($row['countcorrect']) > participant_mapping::integer($row['countused'])) {
                throw new \LogicException('Invalid participant counters');
            }
        }
        return ['mmogameid' => (int)$game->id] + $row;
    }

    /**
     * Verify that aggregate counts can be attributed to the transported private accounts.
     *
     * @param array $common Portable common tables.
     */
    private static function validate_totals(array $common): void {
        $totals = $seen = [];
        foreach ($common['mmogame_aa_stats'] as $row) {
            $row = participant_mapping::record($row, self::TABLES['mmogame_aa_stats']);
            $key = participant_mapping::integer($row['numgame']) . ':' . participant_mapping::integer($row['queryid'], 1);
            $actor = $key . ':' . participant_mapping::integer($row['auserid'], 1);
            if (isset($seen[$actor])) {
                throw new \LogicException('Duplicate participant statistics');
            }
            $seen[$actor] = true;
            $totals[$key][0] = ($totals[$key][0] ?? 0) + participant_mapping::integer($row['countcorrect']);
            $totals[$key][1] = ($totals[$key][1] ?? 0) + participant_mapping::integer($row['countused']);
        }
        $seen = [];
        foreach ($common['mmogame_as_heuristic'] as $row) {
            $row = participant_mapping::record($row, self::TABLES['mmogame_as_heuristic']);
            $key = participant_mapping::integer($row['numgame']) . ':' . participant_mapping::integer($row['queryid'], 1);
            $counts = [participant_mapping::integer($row['countcorrect']), participant_mapping::integer($row['countused'])];
            if (isset($seen[$key]) || $counts !== ($totals[$key] ?? [0, 0])) {
                throw new \LogicException('Ambiguous heuristic aggregate');
            }
            $seen[$key] = true;
        }
        $seen = [];
        foreach ($common['mmogame_as_irt'] ?? [] as $row) {
            $row = participant_mapping::record($row, self::ONLINE_IRT['mmogame_as_irt']);
            $key = participant_mapping::integer($row['numgame']) . ':' . participant_mapping::integer($row['queryid'], 1);
            if (isset($seen[$key])) {
                throw new \LogicException('Duplicate online IRT estimate');
            }
            $seen[$key] = true;
        }
    }

    /**
     * Capture one coherent snapshot with native user and question annotations.
     *
     * @param int $gameid Source activity ID.
     * @param int $cmid Source course module ID.
     * @return array Settings record, user IDs and question IDs.
     */
    public static function backup(int $gameid, int $cmid): array {
        global $DB;
        return legacy_access::with_game_lock($gameid, static function () use ($DB, $gameid, $cmid): array {
            $game = self::game($gameid, $cmid);
            $context = legacy_access::require_report_context(
                get_coursemodule_from_id('mmogame', $cmid, 0, false, MUST_EXIST)
            );
            require_capability('moodle/backup:userinfo', $context);
            $provider = self::provider($game);
            self::assert_scope($game, $cmid, false);
            $mapping = new participant_mapping($game, static fn(string $kind, int $id): int => $id);
            $data = ['type' => $game->type, 'mode' => $game->mode, 'kinduser' => $game->kinduser,
                'epoch' => participant_mapping::integer($game->numgame, 1), 'actors' => [], 'common' => [],
                'typedata' => [], 'queries' => []];
            $users = $identities = $stations = [];
            $voting = voting_backup::supports($game);
            $paired = paired_backup::policy($game) !== null;
            $slotmax = $paired ? 7 : ($voting ? 3 : 0);
            $scope = ['mmogameid' => $gameid];
            foreach ($DB->get_records('mmogame_aa_users', $scope, 'id ASC', '*', 0, 20001) as $row) {
                $slot = participant_mapping::integer($row->splitnum);
                if (
                    $row->kind !== 'moodle' || $slot > $slotmax ||
                    ($voting && (int)$row->sessionexpires !== 0)
                ) {
                    throw new \LogicException('Ambiguous participant identity');
                }
                $id = $mapping->user($row->instanceid);
                $identity = $id . ':' . $slot;
                if (isset($identities[$identity])) {
                    throw new \LogicException('Duplicate participant account');
                }
                $identities[$identity] = true;
                $users[$id] = $id;
                $stations[(int)$row->id] = ['user' => $id, 'slot' => $slot];
                $mapping->register_actor($row->id, (int)$row->id);
                participant_mapping::integer($row->lastlogin);
                $data['actors'][] = participant_mapping::project(
                    $row,
                    ($voting || $paired) ? array_merge(self::ACTOR_FIELDS, ['splitnum']) : self::ACTOR_FIELDS
                );
            }
            participant_mapping::records($data['actors']);
            foreach (self::tables($game) as $table => $fields) {
                $rows = [];
                foreach ($DB->get_records($table, $scope, 'id ASC', '*', 0, 20001) as $record) {
                    $row = participant_mapping::project($record, $fields);
                    if ($table === 'mmogame_aa_grades') {
                        foreach (array_keys(self::RESOURCES) as $field) {
                            $row[$field] = self::resource($field, $row[$field]);
                        }
                    }
                    self::map_row($table, $row, $game, $mapping);
                    $rows[] = $row;
                }
                $data['common'][$table] = participant_mapping::records($rows);
            }
            self::validate_totals($data['common']);
            if ($paired) {
                $data['pairs'] = paired_backup::backup($game, $mapping);
            }
            $data['typedata'] = $provider->export_participants($game, $mapping);
            $mapping->assert_pair_attempts();
            if ($voting) {
                self::validate_voting_common($data);
                $data['voting'] = voting_backup::backup($game, $mapping, $stations, self::resource(...), self::map_resource(...));
            }
            if (saved_irt_backup::supports($game)) {
                $reports = saved_irt_backup::backup($game, $mapping, $users);
                if ($reports['reports']) {
                    $data['savedirt'] = $reports;
                }
            }
            $data['queries'] = $mapping->source_metadata();
            $json = json_encode($data, JSON_THROW_ON_ERROR);
            if (strlen($json) > self::MAX_BYTES) {
                throw new \LogicException('Participant snapshot exceeds transport limit');
            }
            $settings = settings::project($game, false);
            $settings->backupformat = self::FORMAT;
            $settings->participantpayload = base64_encode($json);
            return [$settings, array_values($users), $mapping->question_ids()];
        });
    }

    /**
     * Decode the supported archive envelope before inserting the activity.
     *
     * @param \stdClass $settings Restore settings from XML.
     * @param bool $userinfo Moodle user data setting.
     * @param int $courseid Destination course ID.
     * @return array Decoded snapshot.
     */
    public static function prepare_restore(\stdClass $settings, bool $userinfo, int $courseid): array {
        if (!$userinfo || $courseid <= 0 || (string)$settings->backupformat !== (string)self::FORMAT) {
            throw new \LogicException('Participant restore requires user information');
        }
        require_capability('moodle/restore:userinfo', \core\context\course::instance($courseid));
        self::provider($settings);
        $payload = $settings->participantpayload ?? null;
        if (!is_string($payload) || strlen($payload) > 4 * (int)ceil(self::MAX_BYTES / 3)) {
            throw new \LogicException('Invalid participant transport size');
        }
        $json = base64_decode($payload, true);
        if ($json === false || strlen($json) > self::MAX_BYTES || base64_encode($json) !== $payload) {
            throw new \LogicException('Invalid participant transport encoding');
        }
        $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        self::validate_envelope($settings, $data);
        return $data;
    }

    /**
     * Require an exact envelope and common table schema; never dispatch using an archive type.
     *
     * @param \stdClass $game Activity configuration.
     * @param mixed $data Decoded archive.
     */
    private static function validate_envelope(\stdClass $game, mixed $data): void {
        $fields = ['type', 'mode', 'kinduser', 'epoch', 'actors', 'common', 'typedata', 'queries'];
        $nested = ['actors', 'common', 'typedata', 'queries'];
        if (voting_backup::supports($game)) {
            $fields[] = 'voting';
            $nested[] = 'voting';
        }
        if (paired_backup::policy($game) !== null) {
            $fields[] = 'pairs';
            $nested[] = 'pairs';
        }
        if (is_array($data) && array_key_exists('savedirt', $data)) {
            if (!saved_irt_backup::supports($game)) {
                throw new \LogicException('Saved IRT is not supported by this type');
            }
            $fields[] = 'savedirt';
            $nested[] = 'savedirt';
            saved_irt_backup::validate_envelope($data['savedirt']);
        }
        participant_mapping::record($data, $fields, $nested);
        foreach (['type', 'mode', 'kinduser'] as $field) {
            if ($data[$field] !== $game->$field) {
                throw new \LogicException('Foreign participant payload');
            }
        }
        participant_mapping::integer($data['epoch'], 1);
        participant_mapping::records($data['actors']);
        if (paired_backup::policy($game) !== null) {
            participant_mapping::records($data['pairs']);
        }
        participant_mapping::validate_metadata($data['queries']);
        $tables = array_keys(self::tables($game));
        participant_mapping::record($data['common'], $tables, $tables);
        foreach ($data['common'] as $rows) {
            participant_mapping::records($rows);
        }
        self::validate_totals($data['common']);
        if (!is_array($data['typedata'])) {
            throw new \LogicException('Invalid type-specific participant data');
        }
        if (voting_backup::supports($game)) {
            self::validate_voting_common($data);
            participant_mapping::record($data['voting'], ['rounds', 'profiles'], ['rounds', 'profiles']);
            participant_mapping::records($data['voting']['rounds']);
            participant_mapping::records($data['voting']['profiles']);
        }
    }

    /**
     * Do not mix the shared voting protocol with legacy grades, statistics or IRT data.
     *
     * @param array $data Participant envelope.
     */
    private static function validate_voting_common(array $data): void {
        foreach ($data['common'] as $table => $rows) {
            if ($table !== 'mmogame_aa_states' && $rows) {
                throw new \LogicException('Mixed legacy and voting history is not supported');
            }
        }
    }

    /**
     * Restore a snapshot into a fresh disabled activity after Moodle finalises bank mappings.
     * All participant writes, including the epoch change, roll back on any failure.
     *
     * @param int $gameid Destination activity ID.
     * @param int $cmid Destination course module ID.
     * @param array $data Decoded snapshot.
     * @param callable $mapper Moodle restore mapping callback.
     */
    public static function restore(int $gameid, int $cmid, array $data, callable $mapper): void {
        global $DB;
        legacy_access::with_game_lock($gameid, static function () use ($DB, $gameid, $cmid, $data, $mapper): void {
            $game = self::game($gameid, $cmid);
            require_capability('moodle/restore:userinfo', \core\context\course::instance($game->course));
            $provider = self::provider($game);
            self::validate_envelope($game, $data);
            self::assert_scope($game, $cmid, true);
            if ((int)$game->numgame !== 1) {
                throw new \LogicException('Unexpected destination epoch');
            }
            $game->numgame = participant_mapping::integer($data['epoch'], 1);
            $mapping = new participant_mapping($game, $mapper);
            $mapping->bind_metadata($data['queries']);
            $transaction = $DB->start_delegated_transaction();
            try {
                $identities = $stations = [];
                $voting = voting_backup::supports($game);
                $paired = paired_backup::policy($game) !== null;
                $slotmax = $paired ? 7 : ($voting ? 3 : 0);
                foreach ($data['actors'] as $row) {
                    $fields = ($voting || $paired) ? array_merge(self::ACTOR_FIELDS, ['splitnum']) : self::ACTOR_FIELDS;
                    $row = participant_mapping::record($row, $fields);
                    $slot = ($voting || $paired) ? participant_mapping::integer($row['splitnum']) : 0;
                    $userid = $mapping->user($row['instanceid']);
                    $identity = $userid . ':' . $slot;
                    if ($slot > $slotmax || isset($identities[$identity])) {
                        throw new \LogicException('Duplicate destination participant account');
                    }
                    $identities[$identity] = true;
                    $stations[participant_mapping::integer($row['id'], 1)] = [
                        'user' => participant_mapping::integer($row['instanceid'], 1), 'slot' => $slot,
                    ];
                    $newid = $DB->insert_record('mmogame_aa_users', (object)[
                        'mmogameid' => $gameid, 'kind' => 'moodle', 'instanceid' => $userid, 'splitnum' => $slot,
                        'lastlogin' => participant_mapping::integer($row['lastlogin']), 'lastip' => '',
                        'sessionkey' => mmogame::createkey(), 'sessionexpires' => 0, 'hashcompute' => '',
                    ]);
                    $mapping->register_actor($row['id'], (int)$newid);
                }
                foreach (array_keys(self::tables($game)) as $table) {
                    foreach ($data['common'][$table] as $row) {
                        $DB->insert_record($table, (object)self::map_row($table, $row, $game, $mapping));
                    }
                }
                if ($paired) {
                    paired_backup::restore($game, $data['pairs'], $mapping);
                }
                $provider->restore_participants($game, $data['typedata'], $mapping);
                $mapping->assert_pair_attempts();
                if ($voting) {
                    voting_backup::restore($game, $data['voting'], $mapping, $stations, self::map_resource(...));
                }
                if (isset($data['savedirt'])) {
                    saved_irt_backup::restore($game, $mapping, $data['savedirt']);
                }
                activity_deletion::assert_activity_boundary($gameid);
                type_registry::assert_data_boundary($game);
                $DB->set_field('mmogame', 'numgame', $game->numgame, ['id' => $gameid]);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
                throw $e;
            }
        });
    }
}
