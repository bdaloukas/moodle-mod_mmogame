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

namespace mod_mmogame\local\lifecycle;

use core\lock\lock_config;
use mod_mmogame\local\mode\mmogame_collaborative_store as Store;
use mod_mmogame\local\type_collaboration_provider;
use mod_mmogame\local\type_erasure_provider;
use mod_mmogame\local\type_registry;
use mod_mmogame\privacy\voting_erasure;

/**
 * Scoped plugin-table deletion, invoked only by Moodle's authorised module lifecycle.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class activity_deletion {
    /**
     * Children with a direct activity owner, in dependency order.
     */
    public const DIRECT = [
        'mmogame_am_aduel_pairs', 'mmogame_am_arg_roster',
        'mmogame_am_coll_profiles', 'mmogame_aa_grades', 'mmogame_aa_stats',
        'mmogame_as_heuristic', 'mmogame_as_irt', 'mmogame_as_irt_ausers',
        'mmogame_aa_states', 'mmogame_aa_users', 'mmogame_aa_users_code',
    ];
    /**
     * Children whose owner is inherited from a parent row.
     */
    public const INDIRECT = [
        'mmogame_am_coll_events' => ['mmogame_am_coll_rounds', 'roundid'],
        'mmogame_am_coll_members' => ['mmogame_am_coll_rounds', 'roundid'],
        'mmogame_as_irt_queries' => ['mmogame_as_irt_key', 'keyid'],
    ];
    /**
     * Tables containing parent records for dependent activity data.
     */
    public const PARENTS = ['mmogame_am_coll_rounds', 'mmogame_as_irt_key'];
    /**
     * Tables shared across activities.
     */
    public const SHARED = ['mmogame_aa_users_guid', 'mmogame_aa_avatars', 'mmogame_aa_colorpalettes'];

    /**
     * Refuse cross-activity actor/IRT/code references rather than damage surviving data.
     *
     * @param int $gameid Activity instance identifier.
     */
    public static function assert_activity_boundary(int $gameid): void {
        global $DB;
        $actors = [
            'mmogame_aa_grades' => ['auserid'],
            'mmogame_aa_stats' => ['auserid'], 'mmogame_am_aduel_pairs' => ['auserid1', 'auserid2'],
            'mmogame_am_coll_profiles' => ['auserid'], 'mmogame_as_irt_ausers' => ['auserid'],
        ];
        foreach ($actors as $table => $fields) {
            foreach ($fields as $field) {
                self::crosscheck("SELECT 1 FROM {{$table}} d JOIN {mmogame_aa_users} p ON p.id = d.{$field}", $gameid);
            }
        }
        foreach (['mmogame_am_coll_events', 'mmogame_am_coll_members'] as $table) {
            self::crosscheck("SELECT 1 FROM {{$table}} c JOIN {mmogame_am_coll_rounds} d ON d.id = c.roundid " .
                'JOIN {mmogame_aa_users} p ON p.id = c.auserid', $gameid);
            // A missing round has no reliable owner; refuse if it references a target actor.
            if (
                $DB->record_exists_sql("SELECT 1 FROM {{$table}} c JOIN {mmogame_aa_users} p ON p.id = c.auserid " .
                    'LEFT JOIN {mmogame_am_coll_rounds} r ON r.id = c.roundid WHERE p.mmogameid = ? AND r.id IS NULL', [$gameid])
            ) {
                throw new \LogicException('Unowned collaborative reference requires review');
            }
        }
        self::crosscheck('SELECT 1 FROM {mmogame_as_irt_ausers} d JOIN {mmogame_as_irt_key} p ON p.id = d.keyid', $gameid);
        self::crosscheck(
            'SELECT 1 FROM {mmogame_aa_users} d JOIN {mmogame_aa_users_code} p ON p.id = d.instanceid',
            $gameid,
            "d.kind = 'usercode' AND "
        );
    }

    /**
     * The aliases d and p both carry activity ownership.
     *
     * @param string $sql SQL statement.
     * @param int $gameid Activity instance identifier.
     * @param string $prefix Prefix used by the operation.
     */
    private static function crosscheck(string $sql, int $gameid, string $prefix = ''): void {
        global $DB;
        if (
            $DB->record_exists_sql(
                $sql . ' WHERE ' . $prefix .
                '((d.mmogameid = ? AND p.mmogameid <> ?) OR (p.mmogameid = ? AND d.mmogameid <> ?))',
                [$gameid, $gameid, $gameid, $gameid]
            )
        ) {
            throw new \LogicException('Cross-activity dependency requires review');
        }
    }

    /**
     * Remove plugin-owned rows. Moodle core removes the module context and all its files.
     *
     * @param int $gameid Activity instance identifier.
     */
    public static function delete(int $gameid): bool {
        global $DB;
        if ($gameid <= 0) {
            throw new \InvalidArgumentException('Invalid activity ID');
        }
        // Never release the activity lock before an enclosing transaction commits.
        if ($DB->is_transaction_started()) {
            throw new \LogicException('Activity deletion requires its own transaction');
        }
        $lock = lock_config::get_lock_factory('mod_mmogame_collaboration')->get_lock('game_' . $gameid, 10);
        if (!$lock) {
            throw new \RuntimeException('Activity is busy; retry deletion');
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $game = $DB->get_record('mmogame', ['id' => $gameid]);
                if (!$game) {
                    $transaction->allow_commit();
                    return true; // Missing parent is not authority to delete existing orphan rows.
                }
                self::delete_scoped_rows($game);
                $DB->delete_records('mmogame', ['id' => $gameid]);
                $transaction->allow_commit();
                return true;
            } catch (\Throwable $e) {
                $transaction->rollback($e);
                throw $e;
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Delete the dependent rows of one activity, retaining its configuration.
     * Caller must hold the activity lock and an open transaction.
     *
     * @param \stdClass $game Activity record.
     */
    private static function delete_scoped_rows(\stdClass $game): void {
        global $DB;
        $gameid = (int)$game->id;
        $provider = type_registry::get($game->type);
        self::assert_activity_boundary($gameid);
        type_registry::assert_data_boundary($game);
        $provider->delete_activity_data($gameid);
        if ($provider->has_activity_data($gameid)) {
            throw new \RuntimeException('Type data deletion incomplete');
        }
        foreach (self::INDIRECT as $table => [$parent, $key]) {
            $DB->delete_records_select($table, "{$key} IN (SELECT id FROM {{$parent}} WHERE mmogameid = ?)", [$gameid]);
        }
        foreach (array_merge(self::DIRECT, self::PARENTS) as $table) {
            $DB->delete_records($table, ['mmogameid' => $gameid]);
        }
    }

    /**
     * Erase all activity-local participant data in an explicitly isolated offline context.
     * Keep settings, intro files, question bank and shared identity/catalogue tables.
     * The operator must stop other writers; maintenance mode alone is not isolation.
     *
     * @param \core\context\module $context Approved activity context.
     */
    public static function purge_context_offline(\core\context\module $context): void {
        global $DB, $CFG;
        $test = defined('PHPUNIT_TEST') && PHPUNIT_TEST;
        $enabled = defined('MMOGAME_PRIVACY_CONTEXT_ERASURE_OFFLINE_DEV') && MMOGAME_PRIVACY_CONTEXT_ERASURE_OFFLINE_DEV === true &&
            defined('MMOGAME_PRIVACY_ERASURE_OFFLINE_DEV') && MMOGAME_PRIVACY_ERASURE_OFFLINE_DEV === true &&
            defined('MMOGAME_PRIVACY_APPROVED_ERASURE_DEV') && MMOGAME_PRIVACY_APPROVED_ERASURE_DEV === true;
        if (
            PHP_SAPI !== 'cli' || (!$test && !$enabled) || empty($CFG->maintenance_enabled) || !is_siteadmin() ||
            $DB->is_transaction_started()
        ) {
            throw new \LogicException('Offline context erasure not enabled');
        }
        self::purge_context_internal($context, true);
    }

    /**
     * Erase all participant data owned by an approved disabled activity.
     * Only the Moodle privacy provider may supply production approval. No HTTP endpoint.
     * Shared global GUID and catalogue rows are not owned by one module context.
     *
     * @param \core\context\module $context Approved activity context.
     */
    public static function purge_context(\core\context\module $context): void {
        self::purge_context_internal($context, false);
    }

    /**
     * Execute scoped erasure under the shared lock and an independent transaction.
     * Reviewed terminal collaboration is supported; opaque histories require separate review.
     *
     * @param \core\context\module $context Approved activity context.
     * @param bool $offline Whether the guarded offline path was used.
     */
    private static function purge_context_internal(\core\context\module $context, bool $offline): void {
        global $DB;
        if ($DB->is_transaction_started()) {
            throw new \LogicException('Context erasure requires its own transaction');
        }
        $cm = get_coursemodule_from_id('mmogame', $context->instanceid);
        if (!$cm || !empty($cm->deletioninprogress)) {
            throw new \LogicException('Invalid erasure context');
        }
        $gameid = (int)$cm->instance;
        $lock = lock_config::get_lock_factory('mod_mmogame_collaboration')->get_lock('game_' . $gameid, 10);
        if (!$lock) {
            throw new \RuntimeException('Activity is busy; retry erasure');
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $game = $DB->get_record('mmogame', ['id' => $gameid, 'course' => $cm->course]);
                if (!$game || (int)$game->enabled !== 0) {
                    throw new \LogicException('Context erasure requires a disabled supported activity');
                }
                $currentcm = get_coursemodule_from_id('mmogame', $context->instanceid);
                if (!$currentcm || (int)$currentcm->instance !== $gameid || !empty($currentcm->deletioninprogress)) {
                    throw new \LogicException('Erasure context changed');
                }
                $provider = type_registry::get($game->type);
                if (!$provider instanceof type_erasure_provider || !$provider->permits_context_erasure($game, $offline)) {
                    throw new \LogicException('Type context erasure requires review');
                }
                if (!$offline && voting_erasure::supports($game)) {
                    voting_erasure::validate($game, $context);
                } else if (!$offline && Store::protocol($game) === type_collaboration_provider::ARGUEGRAPH) {
                    Store::assert_arguegraph_context_erasure($game);
                } else if (!$offline) {
                    foreach (['mmogame_am_arg_roster', 'mmogame_am_coll_rounds', 'mmogame_am_coll_profiles'] as $table) {
                        if ($DB->record_exists($table, ['mmogameid' => $gameid])) {
                            throw new \LogicException('Historical collaborative context requires review');
                        }
                    }
                    $states = $DB->get_records('mmogame_aa_states', ['mmogameid' => $gameid], 'id ASC', 'id,info,param1');
                    foreach ($states as $state) {
                        if ((string)$state->info !== '' || (int)$state->param1 !== 0) {
                            throw new \LogicException('Opaque game state requires review');
                        }
                    }
                }
                self::delete_scoped_rows($game);
                $fs = get_file_storage();
                $fs->delete_area_files($context->id, 'mod_mmogame', 'restoredhistory');
                if ($fs->get_area_files($context->id, 'mod_mmogame', 'restoredhistory', false, 'id', false)) {
                    throw new \RuntimeException('Restored history erasure incomplete');
                }
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
                throw $e;
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Read-only, aggregate audit. No orphan is automatically declared safe to erase.
     */
    public static function orphan_counts(): array {
        global $DB;
        $counts = [];
        foreach (array_merge(self::DIRECT, self::PARENTS) as $table) {
            $counts[$table] = (int)$DB->count_records_sql("SELECT COUNT(1) FROM {{$table}} c " .
                'LEFT JOIN {mmogame} p ON p.id = c.mmogameid WHERE p.id IS NULL');
        }
        foreach (self::INDIRECT as $table => [$parent, $key]) {
            $counts[$table] = (int)$DB->count_records_sql("SELECT COUNT(1) FROM {{$table}} c " .
                "LEFT JOIN {{$parent}} p ON p.id = c.{$key} WHERE p.id IS NULL");
        }
        foreach (type_registry::all(true) as $provider) {
            $counts = array_merge($counts, $provider->orphan_counts());
        }
        return $counts;
    }
}
