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

use core\context\module;
use core\lock\lock_config;
use mod_mmogame\local\type_erasure_provider;
use mod_mmogame\local\type_registry;

/**
 * Offline prototype for a single historical legacy GUID actor. No endpoint or Privacy API callback.
 * Possession of a credential is not proof of a natural person's identity or controller approval.
 * Deleting the identity revokes access to its old actor/session, NOT future registration.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class guid_erasure {
    /**
     * Tables containing direct participant records handled by erasure.
     */
    private const TABLES = ['mmogame_aa_stats', 'mmogame_aa_grades'];
    /**
     * Participant kinds linked to GUID identities.
     */
    private const GUID_KINDS = ['guid', 'collabguid', 'arguegraph_g'];

    /**
     * Read-only shape check, not authorization. No credentials in the result.
     *
     * @param \context $context Moodle context for the operation.
     * @param int $guidid GUID identity identifier.
     */
    public static function eligibility(\context $context, int $guidid): array {
        return self::resolve($context, $guidid)['blockers'];
    }

    /**
     * Resolve participant data and erasure blockers within the given context.
     *
     * @param \context $context Moodle context for the operation.
     * @param int $guidid GUID identity identifier.
     * @return array Operation result or validated data.
     */
    private static function resolve(\context $context, int $guidid): array {
        global $DB;
        $p = erasure_preflight::inspect($context, 'guid', $guidid);
        if (!$p) {
            return ['blockers' => ['no_scoped_guid_actor']];
        }
        // Preflight's generic GUID attribution flag is resolved only by the additional
        // single-slot, legacy UUID and isolated-history checks below, not by token possession.
        $b = array_values(array_diff($p['blockers'], ['deletion_not_authorized_by_preflight',
            'verified_guid_request_and_revocation_policy_required', 'shared_or_unverified_attribution']));
        $cm = get_coursemodule_from_id('mmogame', $context->instanceid);
        $game = $DB->get_record(
            'mmogame',
            ['id' => $cm->instance, 'course' => $cm->course]
        );
        $provider = $game ? type_registry::get($game->type) : null;
        $identity = $DB->get_record('mmogame_aa_users_guid', ['id' => $guidid], 'id,guid');
        if (!$identity || !is_string($identity->guid) || !self::legacy_uuid($identity->guid)) {
            $b[] = 'not_legacy_uuid_identity';
        }
        if (
            !$game || !$provider instanceof type_erasure_provider || !$provider->permits_solo_erasure($game) ||
                $game->kinduser !== 'guid' ||
                (int)$game->numgame < 1 || (int)$game->enabled !== 0
        ) {
            $b[] = 'not_disabled_solo_guid_quiz';
        }
        if (!$game || !$provider instanceof type_erasure_provider) {
            return ['blockers' => array_values(array_unique($b))];
        }
        $gameid = (int)$game->id;
        $actors = $DB->get_records(
            'mmogame_aa_users',
            ['mmogameid' => $gameid, 'kind' => 'guid', 'instanceid' => $guidid],
            'id ASC',
            'id,splitnum,sessionexpires'
        );
        if (count($actors) !== 1 || $p['actor_count'] !== 1 || $p['outside_activity_actor_count'] !== 0) {
            $b[] = 'not_single_global_legacy_actor';
            return ['blockers' => array_values(array_unique($b))];
        }
        $actor = reset($actors);
        if ((int)$actor->splitnum !== 0) {
            $b[] = 'not_single_global_legacy_actor';
        }
        if ($actor->sessionexpires === null || (int)$actor->sessionexpires >= time()) {
            $b[] = 'active_or_unknown_session';
        }
        // Unknown identity kinds with the same numeric reference cannot be assumed unrelated.
        foreach ($DB->get_records('mmogame_aa_users', ['instanceid' => $guidid], 'id ASC', 'id,kind') as $a) {
            if (!in_array($a->kind, array_merge(self::GUID_KINDS, ['moodle', 'arguegraph_u', 'usercode']), true)) {
                $b[] = 'unknown_identity_namespace';
            }
        }
        foreach ($DB->get_records('mmogame_aa_users', ['mmogameid' => $gameid], 'id ASC', 'id,kind,splitnum') as $a) {
            if ($a->kind !== 'guid' || (int)$a->splitnum !== 0) {
                $b[] = 'mixed_identity_history';
            }
        }
        foreach (['mmogame_am_aduel_pairs', 'mmogame_am_coll_profiles'] as $table) {
            if ($DB->record_exists($table, ['mmogameid' => $gameid])) {
                $b[] = 'shared_activity_history';
            }
        }
        if ($DB->record_exists('mmogame_aa_stats', ['mmogameid' => $gameid, 'auserid' => 0])) {
            $b[] = 'unattributed_statistics';
        }
        $scope = ['mmogameid' => $gameid, 'auserid' => (int)$actor->id];
        foreach (self::TABLES as $table) {
            $fields = 'id,numgame,numteam' . ($table === 'mmogame_aa_grades' ? ',usercode' : '');
            foreach ($DB->get_records($table, $scope, 'id ASC', $fields) as $r) {
                if ($r->numgame === null || (int)$r->numgame < 0 || (int)$r->numgame >= (int)$game->numgame) {
                    $b[] = 'not_strictly_historical';
                }
                if (
                    ($r->numteam !== null && (int)$r->numteam !== 0) ||
                        ($table === 'mmogame_aa_grades' && (int)$r->usercode !== 0)
                ) {
                    $b[] = 'legacy_team_or_code';
                }
            }
        }
        $b = array_merge($b, $provider->actor_erasure_blockers($game, $scope, false, true));
        return ['blockers' => array_values(array_unique($b)), 'scope' => $scope, 'actor' => (int)$actor->id,
            'provider' => $provider];
    }

    /**
     * Check whether the credential is a legacy version-four UUID.
     *
     * @param string $credential Participant credential to validate.
     * @return bool Whether the check succeeds.
     */
    private static function legacy_uuid(string $credential): bool {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $credential) === 1;
    }

    /**
     * Dedicated development fixture only, no production CLI. Caller must independently
     * verify subject/authority and isolate ALL site writers. Never pass a credential via CLI args.
     * The old GUID may subsequently register as a fresh actor through legacy registration.
     *
     * @param \context $context Moodle context for the operation.
     * @param int $guidid GUID identity identifier.
     * @param string $credential Participant or station credential.
     * @param int $testfailafter Test-only failure injection threshold.
     * @return array Counts of erased or updated records by table.
     */
    public static function erase_offline(
        \context $context,
        int $guidid,
        #[\SensitiveParameter] string $credential,
        int $testfailafter = 0
    ): array {
        global $DB, $CFG;
        if (
            PHP_SAPI !== 'cli' || !defined('MMOGAME_PRIVACY_ERASURE_OFFLINE_DEV') ||
                MMOGAME_PRIVACY_ERASURE_OFFLINE_DEV !== true || empty($CFG->maintenance_enabled) ||
                !$context instanceof module || $guidid <= 0 || !self::legacy_uuid($credential) || $DB->is_transaction_started()
        ) {
            throw new \LogicException('Offline GUID erasure disabled or invalid scope');
        }
        $cm = get_coursemodule_from_id('mmogame', $context->instanceid);
        if (!$cm) {
            throw new \LogicException('Invalid erasure context');
        }
        // Process-local, explicitly scoped injection for newly generated test fixtures only.
        if (
            $testfailafter !== 0 && ($testfailafter < 1 || $testfailafter > 5 ||
                !defined('MMOGAME_PRIVACY_GUID_ROLLBACK_SELFTEST') ||
                MMOGAME_PRIVACY_GUID_ROLLBACK_SELFTEST !== [(int)$cm->id, $guidid])
        ) {
            throw new \LogicException('GUID erasure fault injection disabled');
        }
        $lock = lock_config::get_lock_factory('mod_mmogame_collaboration')->get_lock('game_' . (int)$cm->instance, 10);
        if (!$lock) {
            throw new \RuntimeException('Erasure activity busy');
        }
        try {
            $tx = $DB->start_delegated_transaction();
            try {
                $plan = self::resolve($context, $guidid);
                $identity = $DB->get_record('mmogame_aa_users_guid', ['id' => $guidid], 'id,guid');
                if (
                    $plan['blockers'] || (int)$cm->instance !== $plan['scope']['mmogameid'] ||
                        !$identity || !hash_equals((string)$identity->guid, $credential)
                ) {
                    throw new \LogicException('GUID erasure scope or credential blocked');
                }
                if ($testfailafter !== 0) {
                    $fixture = $DB->get_record(
                        'mmogame',
                        ['id' => $cm->instance, 'course' => $cm->course, 'enabled' => 0],
                        'id,name'
                    );
                    if (
                        !$fixture || !preg_match('/\AOLG GUID ERASURE SELFTEST TARGET [0-9a-f]{16}\z/D', $fixture->name) ||
                            !isset($cm->visible) || (int)$cm->visible !== 0 || !empty($cm->deletioninprogress) ||
                            !$DB->record_exists('course', ['id' => $cm->course, 'shortname' => 'OLG_BACKUP_SELFTEST_SOURCE',
                                'visible' => 0])
                    ) {
                        throw new \LogicException('GUID erasure fault injection disabled');
                    }
                }
                $stored = $DB->get_record('mmogame', ['id' => $cm->instance], '*', MUST_EXIST);
                type_registry::assert_data_boundary($stored);
                $counts = $plan['provider']->erase_actor_records($plan['scope']);
                $step = 1;
                if ($step === $testfailafter) {
                    throw new \RuntimeException('GUID selftest rollback after step ' . $step);
                }
                foreach (self::TABLES as $table) {
                    $counts[$table] = $DB->count_records($table, $plan['scope']);
                    $DB->delete_records($table, $plan['scope']);
                    if ($DB->record_exists($table, $plan['scope'])) {
                        throw new \RuntimeException('Erasure incomplete');
                    }
                    if (++$step === $testfailafter) {
                        throw new \RuntimeException('GUID selftest rollback after step ' . $step);
                    }
                }
                $DB->delete_records('mmogame_aa_users', ['id' => $plan['actor'], 'mmogameid' => $plan['scope']['mmogameid'],
                    'kind' => 'guid', 'instanceid' => $guidid, 'splitnum' => 0]);
                if ($DB->record_exists('mmogame_aa_users', ['id' => $plan['actor']])) {
                    throw new \RuntimeException('Actor erasure incomplete');
                }
                $counts['mmogame_aa_users'] = 1;
                if (++$step === $testfailafter) {
                    throw new \RuntimeException('GUID selftest rollback after step ' . $step);
                }
                foreach (self::GUID_KINDS as $kind) {
                    if ($DB->record_exists('mmogame_aa_users', ['kind' => $kind, 'instanceid' => $guidid])) {
                        throw new \RuntimeException('GUID still referenced');
                    }
                }
                // No tombstone: deliberately do not persist a bearer secret or a new tracking identifier.
                // ID-scoped delete avoids sending a bearer credential to DML logging.
                $DB->delete_records('mmogame_aa_users_guid', ['id' => $guidid]);
                if ($DB->record_exists('mmogame_aa_users_guid', ['id' => $guidid])) {
                    throw new \RuntimeException('GUID erasure incomplete');
                }
                $counts['mmogame_aa_users_guid'] = 1;
                if (++$step === $testfailafter) {
                    throw new \RuntimeException('GUID selftest rollback after step ' . $step);
                }
                $tx->allow_commit();
                return $counts;
            } catch (\Throwable $e) {
                $tx->rollback($e);
                throw $e;
            }
        } finally {
            $lock->release();
        }
    }
}
