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
use mod_mmogame\local\irt\report_filter;
use mod_mmogame\local\irt_provider;
use mod_mmogame\local\type_erasure_provider;
use mod_mmogame\local\type_registry;

/**
 * Scoped erasure kernel for approved Moodle privacy requests in disabled activities.
 * Direct prototype calls retain their offline guard. No independent HTTP endpoint.
 * Unsupported shared, ambiguous and inconsistent records must not be erased speculatively.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class account_erasure {
    /**
     * Tables containing direct participant records handled by erasure.
     */
    private const TABLES = ['mmogame_aa_stats', 'mmogame_aa_grades'];

    /**
     * Read-only eligibility; never grants authorization.
     *
     * @param \context $context Moodle context for the operation.
     * @param int $userid Moodle user identifier.
     */
    public static function eligibility(\context $context, int $userid): array {
        return self::resolve($context, $userid)['blockers'];
    }

    /**
     * Resolve participant data and erasure blockers within the given context.
     *
     * @param \context $context Moodle context for the operation.
     * @param int $userid Moodle user identifier.
     * @param bool $approved Whether the approved-list rules apply.
     * @return array Operation result or validated data.
     */
    private static function resolve(\context $context, int $userid, bool $approved = false): array {
        global $DB;
        $p = erasure_preflight::inspect($context, 'account', $userid);
        if (!$p) {
            return self::resolve_operator($context, $userid);
        }
        $handled = ['deletion_not_authorized_by_preflight'];
        if ($approved) {
            // These are revalidated explicitly below, not silently ignored.
            $handled = array_merge($handled, ['current_epoch_references', 'derived_data_ownership_or_recalculation_required',
                'legacy_state_or_code_review_required']);
        }
        $blockers = array_values(array_diff($p['blockers'], $handled));
        $cm = get_coursemodule_from_id('mmogame', $context->instanceid);
        $gameid = (int)$cm->instance;
        $game = $DB->get_record('mmogame', ['id' => $gameid, 'course' => $cm->course]);
        $actors = $DB->get_records(
            'mmogame_aa_users',
            ['mmogameid' => $gameid, 'kind' => 'moodle', 'instanceid' => $userid],
            'id ASC',
            'id,splitnum'
        );
        if (!$game || $game->kinduser !== 'moodle' || count($actors) !== 1 || $p['actor_count'] !== 1) {
            $blockers[] = 'not_single_moodle_actor';
            return ['blockers' => array_values(array_unique($blockers))];
        }
        $provider = type_registry::get($game->type);
        if (!$provider instanceof type_erasure_provider || !$provider->permits_solo_erasure($game)) {
            return ['blockers' => array_values(array_unique(array_merge($blockers, ['shared_or_unverified_attribution'])))];
        }
        $actor = reset($actors);
        $scope = ['mmogameid' => $gameid, 'auserid' => (int)$actor->id];
        if ((int)$actor->splitnum !== 0) {
            $blockers[] = 'not_single_moodle_actor';
        }
        // Current mode is not proof of historical mode. Reject any shared legacy indicators
        // in the activity, even for another actor. No speculative rewriting of shared data.
        foreach (['mmogame_am_aduel_pairs', 'mmogame_am_coll_profiles'] as $table) {
            if ($DB->record_exists($table, ['mmogameid' => $gameid])) {
                $blockers[] = 'shared_activity_history';
            }
        }
        foreach (['arguegraph_u', 'arguegraph_g', 'collabguid', 'guid', 'usercode'] as $kind) {
            if ($DB->record_exists('mmogame_aa_users', ['mmogameid' => $gameid, 'kind' => $kind])) {
                $blockers[] = 'mixed_identity_history';
            }
        }
        foreach ($DB->get_records('mmogame_aa_users', ['mmogameid' => $gameid], 'id ASC', 'id,kind,splitnum') as $a) {
            if ($a->kind !== 'moodle' || (int)$a->splitnum !== 0) {
                $blockers[] = 'mixed_identity_history';
            }
        }
        // Unattributed statistics may contain aggregate contributions.
        if ($DB->record_exists('mmogame_aa_stats', ['mmogameid' => $gameid, 'auserid' => 0])) {
            $blockers[] = 'unattributed_statistics';
        }
        foreach (self::TABLES as $table) {
            $fields = 'id,numgame,numteam' . ($table === 'mmogame_aa_grades' ? ',usercode' : '');
            foreach ($DB->get_records($table, $scope, 'id ASC', $fields) as $r) {
                if ($r->numgame === null || (int)$r->numgame < 0 || (int)$r->numgame > (int)$game->numgame) {
                    $blockers[] = 'invalid_period';
                } else if (!$approved && (int)$r->numgame === (int)$game->numgame) {
                    $blockers[] = 'not_strictly_historical';
                }
                if (
                    ($r->numteam !== null && (int)$r->numteam !== 0) ||
                        ($table === 'mmogame_aa_grades' && (int)$r->usercode !== 0)
                ) {
                    $blockers[] = 'legacy_team_or_code';
                }
            }
        }
        $blockers = array_merge($blockers, $provider->actor_erasure_blockers($game, $scope, $approved));
        $plan = ['scope' => $scope, 'actor' => (int)$actor->id, 'provider' => $provider];
        if ($approved && !$blockers) {
            // Inspect derived data only after validating identity, mode and historical ownership.
            try {
                $plan['heuristic'] = solo_derived_erasure::plan(
                    $gameid,
                    (int)$actor->id,
                    false,
                    $game->selection === 'irt'
                );
            } catch (\LogicException $e) {
                $blockers[] = 'derived_data_ownership_or_recalculation_required';
            }
            $reports = self::plan_saved_irt($context, $game, $userid, (int)$actor->id);
            $blockers = array_merge($blockers, $reports['blockers']);
            $plan += $reports;
        }
        return ['blockers' => array_values(array_unique($blockers))] + $plan;
    }

    /**
     * Plan scoped person-row removal without recalculating an original report.
     * Actor-specific filters and very small remaining samples require separate review.
     *
     * @param \context $context Approved activity context.
     * @param \stdClass $game Stored activity.
     * @param int $userid Approved Moodle account.
     * @param int $actorid Approved actor.
     * @return array Plan and blockers.
     */
    public static function plan_saved_irt(\context $context, \stdClass $game, int $userid, int $actorid): array {
        global $DB;
        $provider = type_registry::get($game->type);
        $scope = ['mmogameid' => (int)$game->id];
        $keys = $DB->get_records('mmogame_as_irt_key', $scope, 'id ASC');
        $plan = ['blockers' => [], 'irtredactions' => []];
        $sql = "SELECT 1 FROM {mmogame_as_irt_ausers} r
                  LEFT JOIN {mmogame_as_irt_key} k ON k.id = r.keyid
                 WHERE r.mmogameid = ? AND (k.id IS NULL OR k.mmogameid <> ?)";
        if ($DB->record_exists_sql($sql, [$game->id, $game->id])) {
            $plan['blockers'][] = 'cross_activity_or_orphan_reference';
        }
        $ownkeys = false;
        foreach ($keys as $key) {
            if ((int)$key->userid === $userid) {
                $ownkeys = true;
                continue;
            }
            if (
                !$provider instanceof irt_provider || !$provider->supports_irt($game) ||
                !self::independent_irt_report($game, $key, $actorid)
            ) {
                $plan['blockers'][] = 'derived_data_ownership_or_recalculation_required';
                continue;
            }
            $person = $DB->get_record('mmogame_as_irt_ausers', ['keyid' => $key->id, 'auserid' => $actorid]);
            if ($person) {
                $plan['irtredactions'][(int)$key->id] = (int)$person->id;
            }
        }
        if ($ownkeys) {
            $operator = self::resolve_operator($context, $userid);
            $plan['blockers'] = array_merge($plan['blockers'], $operator['blockers']);
            $plan['irtkeys'] = $operator['irtkeys'] ?? [];
        }
        $personrows = $DB->get_records('mmogame_as_irt_ausers', $scope + ['auserid' => $actorid], 'id ASC', 'id,keyid');
        foreach ($personrows as $row) {
            if (
                !in_array((int)$row->keyid, $plan['irtkeys'] ?? [], true) &&
                ($plan['irtredactions'][(int)$row->keyid] ?? 0) !== (int)$row->id
            ) {
                $plan['blockers'][] = 'derived_data_ownership_or_recalculation_required';
            }
        }
        return $plan;
    }

    /**
     * Validate completed snapshots and original counts before preserving or removing a target person row.
     * Do not infer anonymity from aggregate statistics or recalibrate an original report matrix.
     *
     * @param \stdClass $game Stored activity.
     * @param \stdClass $key Saved report key.
     * @param int $actorid Approved actor.
     * @return bool
     */
    private static function independent_irt_report(\stdClass $game, \stdClass $key, int $actorid): bool {
        global $DB;
        if (
            (int)$key->timecomputed <= 0 || (int)$key->numgame < 0 || (int)$key->numgame > (int)$game->numgame ||
            (int)$key->userid <= 0 || !$DB->record_exists('user', ['id' => $key->userid])
        ) {
            return false;
        }
        try {
            $params = [];
            $filter = report_filter::compile((string)$key->filter, $params);
            if (str_contains($filter, 'a.auserid')) {
                return false;
            }
        } catch (\moodle_exception $e) {
            return false;
        }
        // Ensure every retained person row has an existing actor and the same activity and period.
        $sql = "SELECT 1 FROM {mmogame_as_irt_ausers} r
                  LEFT JOIN {mmogame_aa_users} a ON a.id = r.auserid
                 WHERE r.keyid = ? AND (r.mmogameid <> ? OR r.numgame <> ?
                       OR a.id IS NULL OR a.mmogameid <> ?)";
        if ($DB->record_exists_sql($sql, [$key->id, $game->id, $key->numgame, $game->id])) {
            return false;
        }
        // Do not mistake a previously incomplete matrix for a report that never included the actor.
        $items = $DB->get_records('mmogame_as_irt_queries', ['keyid' => $key->id], 'id ASC', '*', 0, 20001);
        $persons = $DB->get_records('mmogame_as_irt_ausers', ['keyid' => $key->id], 'id ASC', '*', 0, 20001);
        $removed = (int)$key->removedpersons;
        $target = $DB->record_exists('mmogame_as_irt_ausers', ['keyid' => $key->id, 'auserid' => $actorid]);
        if (
            $removed < 0 || $removed > 20000 || count($items) > 20000 || count($persons) + $removed > 20000 ||
            (bool)$items !== (bool)$persons || (($removed || $target) && count($persons) - (int)$target < 3)
        ) {
            return false;
        }
        $seen = $positions = [];
        $totals = ['corrects' => 0, 'wrongs' => 0, 'nulls' => 0];
        $persontotals = $totals;
        foreach ($items as $item) {
            if (
                (int)$item->queryid <= 0 || isset($seen[$item->queryid]) || isset($positions[$item->position]) ||
                (int)$item->position < 0 || (int)$item->position >= count($items) ||
                (int)$item->corrects < 0 || (int)$item->wrongs < 0 || (int)$item->nulls < 0 ||
                (int)$item->corrects + (int)$item->wrongs + (int)$item->nulls !== count($persons) + $removed
            ) {
                return false;
            }
            $seen[$item->queryid] = $positions[$item->position] = true;
            foreach (array_keys($totals) as $field) {
                $totals[$field] += (int)$item->$field;
            }
        }
        $seen = $positions = [];
        foreach ($persons as $person) {
            if (
                isset($seen[$person->auserid]) || isset($positions[$person->position]) ||
                (int)$person->position < 0 || (int)$person->position >= count($persons) + $removed ||
                (int)$person->corrects < 0 || (int)$person->wrongs < 0 || (int)$person->nulls < 0 ||
                (int)$person->queries !== (int)$person->corrects + (int)$person->wrongs ||
                (int)$person->queries + (int)$person->nulls !== count($items)
            ) {
                return false;
            }
            $seen[$person->auserid] = $positions[$person->position] = true;
            foreach (array_keys($persontotals) as $field) {
                $persontotals[$field] += (int)$person->$field;
            }
        }
        foreach ($totals as $field => $total) {
            $difference = $total - $persontotals[$field];
            if ($difference < 0 || $difference > $removed * count($items)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Resolve an operator-only scope. Completed, attributable report snapshots are disposable
     * derived data; raw attempts and other operators' analyses must not be changed.
     * Invalidated legacy keys and portable history require separate review.
     *
     * @param \context $context Approved activity context.
     * @param int $userid Moodle account identifier.
     * @return array Erasure plan or blockers.
     */
    private static function resolve_operator(\context $context, int $userid): array {
        global $DB;
        $cm = $context instanceof module ? get_coursemodule_from_id('mmogame', $context->instanceid) : false;
        if (!$cm || $userid <= 0) {
            return ['blockers' => ['no_scoped_account_actor']];
        }
        $gameid = (int)$cm->instance;
        $keys = $DB->get_records(
            'mmogame_as_irt_key',
            ['mmogameid' => $gameid, 'userid' => $userid],
            'id ASC',
            'id,numgame,timecomputed'
        );
        if (!$keys) {
            return ['blockers' => ['no_scoped_account_actor']];
        }
        $game = $DB->get_record('mmogame', ['id' => $gameid, 'course' => $cm->course], 'id,type,enabled');
        if (
            !$game || (int)$game->enabled !== 0 || !empty($cm->deletioninprogress) ||
                !(type_registry::get($game->type) instanceof irt_provider)
        ) {
            return ['blockers' => ['irt_operator_erasure_requires_review']];
        }
        if (!$DB->record_exists('user', ['id' => $userid])) {
            return ['blockers' => ['missing_identity_row']];
        }
        if (get_file_storage()->get_area_files($context->id, 'mod_mmogame', 'restoredhistory', false, 'id', false)) {
            return ['blockers' => ['portable_history_requires_review']];
        }
        foreach ($keys as $key) {
            if ((int)$key->timecomputed <= 0 || (int)$key->numgame < 0) {
                return ['blockers' => ['irt_operator_erasure_requires_review']];
            }
            // Person results must belong to both the key's activity and its period, and to an existing actor.
            $sql = "SELECT 1 FROM {mmogame_as_irt_ausers} r
                      LEFT JOIN {mmogame_aa_users} a ON a.id = r.auserid
                     WHERE r.keyid = ? AND (r.mmogameid <> ? OR r.numgame <> ?
                           OR a.id IS NULL OR a.mmogameid <> ?)";
            if ($DB->record_exists_sql($sql, [$key->id, $gameid, $key->numgame, $gameid])) {
                return ['blockers' => ['cross_activity_or_orphan_reference']];
            }
        }
        return ['blockers' => [], 'scope' => ['mmogameid' => $gameid], 'irtkeys' => array_map('intval', array_keys($keys))];
    }

    /**
     * Remove a validated person row, preserving original item estimates and all remaining person rows.
     * Recheck the remaining sample size for combined approvals under the parent lock and transaction.
     *
     * @param array $plan Validated actor plan.
     * @param int $keyid Report identifier.
     * @param int $personid Person result identifier.
     */
    private static function erase_saved_person(array $plan, int $keyid, int $personid): void {
        global $DB;
        $scope = ['id' => $keyid, 'mmogameid' => $plan['scope']['mmogameid']];
        $key = $DB->get_record('mmogame_as_irt_key', $scope, '*', MUST_EXIST);
        $personscope = $plan['scope'] + ['id' => $personid, 'keyid' => $keyid];
        if (
            !$DB->record_exists('mmogame_as_irt_ausers', $personscope) ||
            $DB->count_records('mmogame_as_irt_ausers', ['keyid' => $keyid]) <= 3
        ) {
            throw new \LogicException('Saved IRT person erasure requires review');
        }
        $DB->delete_records('mmogame_as_irt_ausers', $personscope);
        $DB->set_field('mmogame_as_irt_key', 'removedpersons', (int)$key->removedpersons + 1, $scope);
        if (
            $DB->record_exists('mmogame_as_irt_ausers', ['id' => $personid]) ||
            (int)$DB->get_field('mmogame_as_irt_key', 'removedpersons', $scope, MUST_EXIST) !== (int)$key->removedpersons + 1
        ) {
            throw new \RuntimeException('Saved IRT person erasure incomplete');
        }
    }

    /**
     * Remove only the preflighted operator's report snapshots under the caller's lock and transaction.
     *
     * @param array $plan Validated operator-only plan.
     * @param int $userid Approved Moodle account identifier.
     * @param array $counts Deletion totals.
     */
    private static function erase_operator(array $plan, int $userid, array &$counts): void {
        global $DB;
        foreach ($plan['irtkeys'] as $keyid) {
            $scope = ['id' => $keyid, 'mmogameid' => $plan['scope']['mmogameid'], 'userid' => $userid];
            if (!$DB->record_exists('mmogame_as_irt_key', $scope)) {
                throw new \LogicException('IRT report scope changed');
            }
            foreach (['mmogame_as_irt_queries', 'mmogame_as_irt_ausers'] as $table) {
                $childscope = ['keyid' => $keyid];
                $counts[$table] = ($counts[$table] ?? 0) + $DB->count_records($table, $childscope);
                $DB->delete_records($table, $childscope);
                if ($DB->record_exists($table, $childscope)) {
                    throw new \RuntimeException('IRT result erasure incomplete');
                }
            }
            $DB->delete_records('mmogame_as_irt_key', $scope);
            if ($DB->record_exists('mmogame_as_irt_key', ['id' => $keyid])) {
                throw new \RuntimeException('IRT report erasure incomplete');
            }
            $counts['mmogame_as_irt_key'] = ($counts['mmogame_as_irt_key'] ?? 0) + 1;
        }
    }

    /**
     * Internal prototype only. No production UI/CLI entry point. Dedicated isolated-fixture selftest only.
     * Maintenance mode alone does NOT exclude administrators, cron or other CLI workers.
     * An operator must stop all such concurrent writers before using this kernel.
     *
     * @param \context $context Moodle context for the operation.
     * @param int $userid Moodle user identifier.
     * @param int $testfailafter Test-only failure injection threshold.
     */
    public static function erase_offline(\context $context, int $userid, int $testfailafter = 0): array {
        global $DB, $CFG;
        if (
            PHP_SAPI !== 'cli' || !defined('MMOGAME_PRIVACY_ERASURE_OFFLINE_DEV') ||
                MMOGAME_PRIVACY_ERASURE_OFFLINE_DEV !== true || empty($CFG->maintenance_enabled)
        ) {
            throw new \LogicException('Offline development erasure disabled');
        }
        if (!$context instanceof module || $userid <= 0 || $DB->is_transaction_started()) {
            throw new \LogicException('Invalid erasure scope or enclosing transaction');
        }
        $cm = get_coursemodule_from_id('mmogame', $context->instanceid);
        if (!$cm) {
            throw new \LogicException('Invalid erasure context');
        }
        // Fault injection is forbidden outside the named, disabled synthetic fixture.
        if ($testfailafter !== 0) {
            if (
                $testfailafter < 1 || $testfailafter > 4 ||
                    !defined('MMOGAME_PRIVACY_ERASURE_SELFTEST') || MMOGAME_PRIVACY_ERASURE_SELFTEST !== true ||
                    !$DB->record_exists('mmogame', ['id' => $cm->instance, 'course' => $cm->course,
                        'name' => 'OLG PRIVACY ERASURE SELFTEST TARGET', 'enabled' => 0]) ||
                    !$DB->record_exists('user', ['id' => $userid, 'username' => 'olg_erasure_selftest_a',
                        'auth' => 'nologin', 'suspended' => 1, 'deleted' => 0])
            ) {
                throw new \LogicException('Erasure fault injection disabled');
            }
        }
        return self::execute_batch([[$context, $userid]], $testfailafter);
    }

    /**
     * Legacy offline approved-list adapter. Requires independently isolated site and approved scope.
     * All activity locks are acquired in ascending order before any transaction or deletion.
     * No fault injection through this entry point.
     *
     * @param array $requests Request data to process.
     */
    public static function erase_approved_offline(array $requests): void {
        global $CFG;
        $test = defined('PHPUNIT_TEST') && PHPUNIT_TEST;
        $enabled = defined('MMOGAME_PRIVACY_ERASURE_OFFLINE_DEV') && MMOGAME_PRIVACY_ERASURE_OFFLINE_DEV === true &&
            defined('MMOGAME_PRIVACY_APPROVED_ERASURE_DEV') && MMOGAME_PRIVACY_APPROVED_ERASURE_DEV === true;
        if (PHP_SAPI !== 'cli' || (!$test && !$enabled) || empty($CFG->maintenance_enabled) || !is_siteadmin()) {
            throw new \LogicException('Approved offline development erasure disabled');
        }
        self::erase_approved($requests);
    }

    /**
     * Internal adapter for Moodle-approved account scopes. Never expose as an external service.
     * All scopes are rechecked under ordered locks; the caller must supply genuine Moodle approval.
     *
     * @param array $requests Approved context and user pairs.
     */
    public static function erase_approved(array $requests): void {
        self::execute_batch($requests, 0, true);
    }

    /**
     * Execute the scoped account erasure requests as a batch.
     *
     * @param array $requests Scoped erasure requests.
     * @param int $testfailafter Test-only failure injection threshold.
     * @param bool $allowmissing Whether approved repeat requests may have no remaining account actor.
     * @return array Operation result or validated data.
     */
    private static function execute_batch(array $requests, int $testfailafter, bool $allowmissing = false): array {
        global $DB;
        if (!$requests || $DB->is_transaction_started()) {
            throw new \LogicException('Empty scope or enclosing transaction');
        }
        $scopes = [];
        $gameids = [];
        $approvedusers = [];
        foreach ($requests as [$context, $userid]) {
            if (!$context instanceof module || !is_int($userid) || $userid <= 0) {
                throw new \LogicException('Invalid approved scope');
            }
            $cm = get_coursemodule_from_id('mmogame', $context->instanceid);
            if (!$cm) {
                throw new \LogicException('Invalid erasure context');
            }
            $gid = (int)$cm->instance;
            $scopes[$gid . ':' . $userid] = [$context, $userid, $gid];
            $gameids[$gid] = $gid;
            $approvedusers[$gid][$userid] = $userid;
        }
        sort($gameids, SORT_NUMERIC);
        $locks = [];
        try {
            $factory = lock_config::get_lock_factory('mod_mmogame_collaboration');
            foreach ($gameids as $gid) {
                $lock = $factory->get_lock('game_' . $gid, 10);
                if (!$lock) {
                    throw new \RuntimeException('Erasure activity busy');
                }
                $locks[] = $lock;
            }
            $tx = $DB->start_delegated_transaction();
            try {
                $plans = [];
                $pairedplans = [];
                $unusedstations = [];
                // Resolve EVERY approved scope under locks before the first write.
                foreach ($scopes as [$context, $userid, $gid]) {
                    $cm = get_coursemodule_from_id('mmogame', $context->instanceid);
                    if (
                        !$cm || (int)$cm->instance !== $gid || !empty($cm->deletioninprogress) ||
                        !$DB->record_exists('mmogame', ['id' => $gid, 'course' => $cm->course])
                    ) {
                        throw new \LogicException('Erasure context changed');
                    }
                    $stored = $DB->get_record('mmogame', ['id' => $gid], '*', MUST_EXIST);
                    $accountscope = ['mmogameid' => $gid, 'kind' => 'moodle', 'instanceid' => $userid];
                    if (
                        $allowmissing && voting_erasure::supports($stored) && $stored->kinduser === 'moodle' &&
                        $DB->record_exists('mmogame_aa_users', $accountscope)
                    ) {
                        foreach (voting_erasure::unused_account_actors($stored, $context, $userid) as $identity) {
                            $unusedstations[] = $identity;
                        }
                        continue;
                    }
                    if (
                        $allowmissing && paired_account_erasure::supports($stored) &&
                        $DB->record_exists('mmogame_aa_users', $accountscope)
                    ) {
                        if (!isset($pairedplans[$gid])) {
                            $pairedplans[$gid] = paired_account_erasure::plan(
                                $stored,
                                $context,
                                array_values($approvedusers[$gid])
                            );
                        }
                        $plan = $pairedplans[$gid]['actors'][$userid] ?? null;
                        if (!$plan) {
                            throw new \LogicException('Pair actor not in approved plan');
                        }
                        $plans[] = [$plan, $userid];
                        continue;
                    }
                    $plan = self::resolve($context, $userid, $allowmissing);
                    // A repeated approved request with no remaining scoped actor is a no-op.
                    // Do not infer the owner of orphan rows or shared GUID identities.
                    if ($allowmissing && $plan['blockers'] === ['no_scoped_account_actor']) {
                        continue;
                    }
                    if ($plan['blockers'] || $gid !== $plan['scope']['mmogameid']) {
                        throw new \LogicException('Erasure scope blocked');
                    }
                    if (isset($plan['irtkeys']) && !$allowmissing) {
                        throw new \LogicException('IRT operator erasure requires an approved list');
                    }
                    type_registry::assert_data_boundary($stored);
                    $plans[] = [$plan, $userid];
                }
                $deletedkeys = [];
                foreach ($plans as [$plan, $userid]) {
                    foreach ($plan['irtkeys'] ?? [] as $keyid) {
                        $deletedkeys[$keyid] = true;
                    }
                }
                $redactedkeys = [];
                foreach ($plans as [$plan, $userid]) {
                    foreach ($plan['irtredactions'] ?? [] as $keyid => $personid) {
                        $redactedkeys[$keyid][$personid] = true;
                    }
                }
                foreach ($redactedkeys as $keyid => $persons) {
                    if (
                        !isset($deletedkeys[$keyid]) &&
                        $DB->count_records('mmogame_as_irt_ausers', ['keyid' => $keyid]) - count($persons) < 3
                    ) {
                        throw new \LogicException('Combined IRT erasure requires review');
                    }
                }
                $counts = [];
                foreach ($unusedstations as $identity) {
                    $DB->delete_records('mmogame_aa_users', $identity);
                    if ($DB->record_exists('mmogame_aa_users', ['id' => $identity['id']])) {
                        throw new \RuntimeException('Unused voting registration erasure incomplete');
                    }
                    $counts['mmogame_aa_users'] = ($counts['mmogame_aa_users'] ?? 0) + 1;
                }
                foreach ($pairedplans as $gid => $pairedplan) {
                    paired_account_erasure::detach_pairs($gid, $pairedplan['detached']);
                    $count = paired_account_erasure::erase_pairs($gid, $pairedplan['pairs']);
                    $counts['mmogame_am_aduel_pairs'] = ($counts['mmogame_am_aduel_pairs'] ?? 0) + $count;
                }
                foreach ($plans as [$plan, $userid]) {
                    foreach ($plan['irtredactions'] ?? [] as $keyid => $personid) {
                        if (isset($deletedkeys[$keyid])) {
                            continue;
                        }
                        self::erase_saved_person($plan, $keyid, $personid);
                        $counts['mmogame_as_irt_ausers'] = ($counts['mmogame_as_irt_ausers'] ?? 0) + 1;
                    }
                }
                foreach ($plans as [$plan, $userid]) {
                    if (isset($plan['irtkeys'])) {
                        self::erase_operator($plan, $userid, $counts);
                    }
                    if (!isset($plan['actor'])) {
                        continue;
                    }
                    if (isset($plan['heuristic'])) {
                        solo_derived_erasure::apply($plan['scope']['mmogameid'], $plan['heuristic']);
                    }
                    foreach ($plan['provider']->erase_actor_records($plan['scope']) as $table => $count) {
                        $counts[$table] = ($counts[$table] ?? 0) + $count;
                    }
                    $step = 1;
                    if ($step === $testfailafter) {
                        throw new \RuntimeException('Selftest rollback after step ' . $step);
                    }
                    foreach (self::TABLES as $table) {
                        $counts[$table] = ($counts[$table] ?? 0) + $DB->count_records($table, $plan['scope']);
                        $DB->delete_records($table, $plan['scope']);
                        if ($DB->record_exists($table, $plan['scope'])) {
                            throw new \RuntimeException('Erasure incomplete');
                        }
                        if (++$step === $testfailafter) {
                            throw new \RuntimeException('Selftest rollback after step ' . $step);
                        }
                    }
                    $identity = ['id' => $plan['actor'], 'mmogameid' => $plan['scope']['mmogameid'],
                        'kind' => 'moodle', 'instanceid' => $userid, 'splitnum' => 0];
                    $DB->delete_records('mmogame_aa_users', $identity);
                    if ($DB->record_exists('mmogame_aa_users', ['id' => $plan['actor']])) {
                        throw new \RuntimeException('Actor erasure incomplete');
                    }
                    $counts['mmogame_aa_users'] = ($counts['mmogame_aa_users'] ?? 0) + 1;
                    if (++$step === $testfailafter) {
                        throw new \RuntimeException('Selftest rollback after step ' . $step);
                    }
                }
                $tx->allow_commit();
                return $counts;
            } catch (\Throwable $e) {
                $tx->rollback($e);
                throw $e;
            }
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }
}
