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
use mod_mmogame\local\backup\arguegraph_history as Archive;
use mod_mmogame\local\type_collaboration_provider;
use mod_mmogame\local\backup\arguegraph_history_validator as Validator;
use mod_mmogame\local\lifecycle\activity_deletion as Deletion;
use mod_mmogame\local\mode\mmogame_collaborative_store as Store;

/**
 * Synthetic-only prototype: whole terminal session or one cosmetic profile row, never person-level erasure.
 * Retains identity registry, other epochs, portable archives and external backups.
 * No web route or Privacy API callback. The caller must explicitly approve the exact operation.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class shared_history_erasure {
    /**
     * Enforce the restricted offline test environment for shared history erasure.
     *
     * @return void
     */
    private static function guard(): void {
        global $CFG, $DB;
        $url = parse_url($CFG->wwwroot);
        if (
            PHP_SAPI !== 'cli' || !defined('CLI_SCRIPT') || !CLI_SCRIPT ||
                !defined('MMOGAME_SHARED_HISTORY_ERASURE_SELFTEST') || MMOGAME_SHARED_HISTORY_ERASURE_SELFTEST !== true ||
                empty($CFG->maintenance_enabled) || $DB->is_transaction_started() || !is_siteadmin() ||
                !is_array($url) || !in_array(strtolower($url['host'] ?? ''), ['localhost', '127.0.0.1', '[::1]'], true) ||
                !empty($CFG->reverseproxy) || !empty($CFG->sslproxy) ||
                (defined('MMOGAME_COLLABORATION_LAN_DEV') && MMOGAME_COLLABORATION_LAN_DEV !== false)
        ) {
            throw new \LogicException('Offline synthetic shared history erasure not enabled');
        }
    }

    /**
     * Resolve canonical fixture and validate again while holding the activity lock.
     *
     * @param int $cmid Course module identifier.
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $current Current value or state.
     * @param callable $fn Callback to execute.
     */
    private static function scope(int $cmid, int $gameid, int $epoch, int $current, callable $fn): array {
        global $DB;
        self::guard();
        if ($cmid < 1 || $gameid < 1 || $epoch < 1 || $epoch >= $current) {
            throw new \LogicException('Only a selected historical epoch is eligible');
        }
        $lock = lock_config::get_lock_factory('mod_mmogame_collaboration')->get_lock('game_' . $gameid, 10);
        if (!$lock) {
            throw new \RuntimeException('Activity is busy');
        }
        try {
            $cm = get_coursemodule_from_id('mmogame', $cmid);
            $game = $DB->get_record('mmogame', ['id' => $gameid]);
            if (
                !$cm || !$game || (int)$cm->instance !== $gameid || (int)$cm->course !== (int)$game->course ||
                    (int)$cm->visible !== 0 || !empty($cm->deletioninprogress) || (int)$game->enabled !== 0 ||
                    (int)$game->numgame !== $current || Store::protocol($game) !== type_collaboration_provider::ARGUEGRAPH ||
                    $game->kinduser !== 'guid' || $game->qbank !== 'moodlequestion' ||
                    !preg_match('/\AOLG BACKUP SELFTEST ARGUEGRAPH HISTORY [0-9a-f]{16}\z/D', $game->name)
            ) {
                throw new \LogicException('Not an eligible disabled synthetic history activity');
            }
            $course = $DB->get_record('course', ['id' => $cm->course]);
            if (
                !$course || $course->shortname !== 'OLG_BACKUP_SELFTEST_SOURCE' || (int)$course->visible !== 0 ||
                    (int)$course->id === SITEID
            ) {
                throw new \LogicException('Not the dedicated synthetic source course');
            }
            $context = module::instance($cmid);
            require_capability('mod/mmogame:manage', $context);
            require_capability('mod/mmogame:viewreports', $context);
            $scope = ['mmogameid' => $gameid];
            foreach (
                array_diff(
                    array_merge(Deletion::DIRECT, Deletion::PARENTS),
                    [Store::ARGROSTER, Store::PROFILES, 'mmogame_aa_users']
                ) as $table
            ) {
                if ($DB->record_exists($table, $scope)) {
                    throw new \LogicException('Mixed gameplay requires review');
                }
            }
            // Refuse an attached portable report; that is a different copy and retention scope.
            if (
                get_file_storage()->get_area_files(
                    $context->id,
                    'mod_mmogame',
                    'restoredhistory',
                    false,
                    'itemid, filepath, filename',
                    false
                )
            ) {
                throw new \LogicException('Portable report requires separate review');
            }
            return $fn($scope + ['numgame' => $epoch], (int)$context->id);
        } finally {
            $lock->release();
        }
    }

    /**
     * Inspect the uniquely scoped historical session for erasure planning.
     *
     * @param array $scope Database scope for the selected session.
     * @param int $contextid Context identifier.
     * @param int $current Current session number.
     * @return array Operation result or validated data.
     */
    private static function inspect(array $scope, int $contextid, int $current): array {
        global $DB;
        $rows = $DB->get_records(Store::ARGROSTER, $scope, 'id ASC');
        if (count($rows) !== 1) {
            throw new \LogicException('No unique historical session');
        }
        $row = reset($rows);
        if (strlen($row->rosterstate) > Archive::MAX_BYTES) {
            throw new \LogicException('Oversized historical session');
        }
        $state = json_decode($row->rosterstate, true, 512, JSON_THROW_ON_ERROR);
        $projected = Archive::project($state, $scope['numgame']);
        Validator::encode(['format' => Archive::FORMAT, 'kind' => 'arguegraph_historical_reports',
            'current_session_omitted' => false, 'sessions' => [$projected]]);
        $actors = [];
        foreach ($state['origin'] as $pair) {
            if (!$DB->record_exists('mmogame_aa_users_guid', ['id' => $pair['station']])) {
                throw new \LogicException('Missing station identity');
            }
            foreach ($pair['actors'] as $slot => $actor) {
                if (
                    !$DB->record_exists('mmogame_aa_users', ['mmogameid' => $scope['mmogameid'], 'id' => $actor,
                        'kind' => 'arguegraph_g', 'instanceid' => $pair['station'], 'splitnum' => $slot])
                ) {
                    throw new \LogicException('Historical actor scope mismatch');
                }
                $actors[$actor] = true;
            }
        }
        $profiles = $DB->get_records(Store::PROFILES, $scope, 'id ASC');
        $seen = [];
        foreach ($profiles as $p) {
            $actor = (int)$p->auserid;
            if (!isset($actors[$actor]) || isset($seen[$actor])) {
                throw new \LogicException('Profile scope mismatch');
            }
            $seen[$actor] = true;
        }
        // Fingerprint exact stored rows, not just projected report (which excludes profiles).
        $digest = hash('sha256', serialize([$contextid, $current, $scope, $row, $profiles]));
        return ['epoch' => $scope['numgame'], 'currentepoch' => $current, 'rosters' => 1, 'profiles' => count($profiles),
            'actors' => count($actors), 'fingerprint' => $digest];
    }

    /**
     * Review only. No raw identifiers, profile or answer data in the returned plan.
     *
     * @param int $cmid Course module identifier.
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $current Current value or state.
     */
    public static function plan(int $cmid, int $gameid, int $epoch, int $current): array {
        return self::scope($cmid, $gameid, $epoch, $current, static fn($scope, $ctx)=>self::inspect($scope, $ctx, $current));
    }

    /**
     * One stored cosmetic profile only; a selected seat is not a verified natural person.
     *
     * @param array $scope Operation scope.
     * @param int $contextid Moodle context identifier.
     * @param int $current Current value or state.
     * @param int $actor Participant actor identifier.
     */
    private static function inspect_profile(array $scope, int $contextid, int $current, int $actor): array {
        global $DB;
        if (!defined('MMOGAME_SHARED_PROFILE_ERASURE_SELFTEST') || MMOGAME_SHARED_PROFILE_ERASURE_SELFTEST !== true || $actor < 1) {
            throw new \LogicException('Offline synthetic profile erasure not enabled');
        }
        $whole = self::inspect($scope, $contextid, $current);
        $rows = $DB->get_records(Store::PROFILES, $scope + ['auserid' => $actor], 'id ASC');
        if (count($rows) !== 1) {
            throw new \LogicException('No unique selected profile');
        }
        $row = reset($rows);
        return ['epoch' => $scope['numgame'], 'currentepoch' => $current, 'profiles' => 1,
            'fingerprint' => hash('sha256', serialize(['profile-only-v1', $whole['fingerprint'], $actor, $row]))];
    }

    /**
     * Plan erasure of a participant profile in a historical session.
     *
     * @param int $cmid Course module identifier.
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $current Current session number.
     * @param int $actor Participant actor identifier.
     * @return array Operation result or validated data.
     */
    public static function plan_profile(int $cmid, int $gameid, int $epoch, int $current, int $actor): array {
        return self::scope(
            $cmid,
            $gameid,
            $epoch,
            $current,
            static fn($scope, $ctx)=>self::inspect_profile($scope, $ctx, $current, $actor)
        );
    }

    /**
     * Deletes only a profile row, preserving actors, votes, rosters and historical reports.
     *
     * @param int $cmid Course module identifier.
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $current Current value or state.
     * @param int $actor Participant actor identifier.
     * @param string $fingerprint Expected data fingerprint.
     * @param bool $confirmprofile Whether profile deletion was confirmed.
     * @param bool $rollback Whether to roll back the test operation.
     */
    public static function erase_profile(
        int $cmid,
        int $gameid,
        int $epoch,
        int $current,
        int $actor,
        string $fingerprint,
        bool $confirmprofile,
        bool $rollback = false
    ): array {
        global $DB;
        if (
            !$confirmprofile || !preg_match('/\A[0-9a-f]{64}\z/D', $fingerprint) || ($rollback &&
                (!defined('MMOGAME_SHARED_HISTORY_ROLLBACK_SELFTEST') || MMOGAME_SHARED_HISTORY_ROLLBACK_SELFTEST !== true))
        ) {
            throw new \LogicException('Explicit profile confirmation and authorized fault mode required');
        }
        return self::scope($cmid, $gameid, $epoch, $current, static function (
            $scope,
            $ctx
        ) use (
            $DB,
            $current,
            $actor,
            $fingerprint,
            $rollback
) {
            $tx = $DB->start_delegated_transaction();
            try {
                $plan = self::inspect_profile($scope, $ctx, $current, $actor);
                if (!hash_equals($plan['fingerprint'], $fingerprint)) {
                    throw new \LogicException('Stale profile plan');
                }
                $where = $scope + ['auserid' => $actor];
                $DB->delete_records(Store::PROFILES, $where);
                if ($DB->record_exists(Store::PROFILES, $where)) {
                    throw new \RuntimeException('Profile still present');
                }
                if ($rollback) {
                    throw new \RuntimeException('Synthetic profile rollback');
                }
                $tx->allow_commit();
                return $plan;
            } catch (\Throwable $e) {
                $tx->rollback($e);
                throw $e;
            }
        });
    }

    /**
     * Separate explicit whole-session confirmation with exact current fingerprint.
     *
     * @param int $cmid Course module identifier.
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $current Current value or state.
     * @param string $fingerprint Expected data fingerprint.
     * @param bool $confirmwholesession Whether whole-session erasure was confirmed.
     * @param int $rollbackpoint Test-only rollback injection point.
     */
    public static function erase(
        int $cmid,
        int $gameid,
        int $epoch,
        int $current,
        string $fingerprint,
        bool $confirmwholesession,
        int $rollbackpoint = 0
    ): array {
        global $DB;
        if (!$confirmwholesession || !preg_match('/\A[0-9a-f]{64}\z/D', $fingerprint)) {
            throw new \LogicException('Explicit whole-session confirmation required');
        }
        // Fault injection is strictly opt-in in the existing synthetic-only CLI scope.
        if (
            !in_array($rollbackpoint, [0, 1, 2], true) || ($rollbackpoint !== 0 &&
                (!defined('MMOGAME_SHARED_HISTORY_ROLLBACK_SELFTEST') || MMOGAME_SHARED_HISTORY_ROLLBACK_SELFTEST !== true))
        ) {
            throw new \LogicException('Invalid or disabled shared history rollback test');
        }
        return self::scope($cmid, $gameid, $epoch, $current, static function (
            $scope,
            $ctx
        ) use (
            $DB,
            $current,
            $fingerprint,
            $rollbackpoint
) {
            $transaction = $DB->start_delegated_transaction();
            try {
                $plan = self::inspect($scope, $ctx, $current);
                if (!hash_equals($plan['fingerprint'], $fingerprint)) {
                    throw new \LogicException('Stale shared history plan');
                }
                $DB->delete_records(Store::PROFILES, $scope);
                if ($rollbackpoint === 1) {
                    if ($DB->record_exists(Store::PROFILES, $scope) || !$DB->record_exists(Store::ARGROSTER, $scope)) {
                        throw new \RuntimeException('Unexpected intermediate shared history state');
                    }
                    throw new \RuntimeException('Synthetic shared history rollback point 1');
                }
                $DB->delete_records(Store::ARGROSTER, $scope);
                if ($DB->record_exists(Store::PROFILES, $scope) || $DB->record_exists(Store::ARGROSTER, $scope)) {
                    throw new \RuntimeException('Incomplete shared history erasure');
                }
                if ($rollbackpoint === 2) {
                    throw new \RuntimeException('Synthetic shared history rollback point 2');
                }
                $transaction->allow_commit();
                return $plan;
            } catch (\Throwable $e) {
                $transaction->rollback($e);
                throw $e;
            }
        });
    }
}
