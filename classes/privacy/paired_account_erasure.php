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
use mod_mmogame\local\backup\paired_backup;
use mod_mmogame\local\backup\participant_mapping;
use mod_mmogame\local\lifecycle\activity_deletion;
use mod_mmogame\local\type_pair_erasure_provider;
use mod_mmogame\local\type_registry;

/**
 * Plan approved erasure of individually attributable, terminal pair records.
 * The caller owns all approvals, the activity lock and the outer transaction.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class paired_account_erasure {
    /**
     * Determine whether a provider supports the paired erasure protocol.
     *
     * @param \stdClass $game Activity configuration.
     * @return bool
     */
    public static function supports(\stdClass $game): bool {
        return type_registry::get($game->type) instanceof type_pair_erasure_provider && paired_backup::policy($game) !== null;
    }

    /**
     * Validate the whole activity and return plans only for approved account actors.
     * Current duels need both approvals; terminal historical duels may be detached.
     *
     * @param \stdClass $game Activity configuration.
     * @param module $context Activity context.
     * @param int[] $approved Approved Moodle account IDs in this context.
     * @return array Actor plans, pair IDs to remove, and historical pairs to detach.
     */
    public static function plan(\stdClass $game, module $context, array $approved): array {
        global $DB;
        $gameid = (int)$game->id;
        $scope = ['mmogameid' => $gameid];
        $provider = type_registry::get($game->type);
        if (
            !$DB->is_transaction_started() || !$provider instanceof type_pair_erasure_provider || !self::supports($game) ||
            (int)$game->enabled !== 0 || $game->kinduser !== 'moodle' || !in_array($game->selection, ['heuristic', 'irt'], true)
        ) {
            throw new \LogicException('Unsupported paired erasure configuration');
        }
        activity_deletion::assert_activity_boundary($gameid);
        type_registry::assert_data_boundary($game);
        // Exclude other protocols, opaque reports and access-code identities.
        $allowed = [paired_backup::TABLE, 'mmogame_aa_users', 'mmogame_aa_grades', 'mmogame_aa_stats',
            'mmogame_as_heuristic', 'mmogame_aa_states', 'mmogame_as_irt_key', 'mmogame_as_irt_ausers'];
        if ($game->selection === 'irt') {
            $allowed[] = 'mmogame_as_irt';
        }
        foreach (array_merge(activity_deletion::DIRECT, activity_deletion::PARENTS) as $table) {
            if (!in_array($table, $allowed, true) && $DB->record_exists($table, $scope)) {
                throw new \LogicException('Mixed or derived pair data require review');
            }
        }
        if (get_file_storage()->get_area_files($context->id, 'mod_mmogame', 'restoredhistory', false, 'id', false)) {
            throw new \LogicException('Portable pair history requires review');
        }
        $mapping = new participant_mapping($game, static fn(string $kind, int $id): int => $id);
        $actors = $accounts = $targets = [];
        $rows = $DB->get_records('mmogame_aa_users', $scope, 'id ASC', '*', 0, 20001);
        if (count($rows) > 20000) {
            throw new \LogicException('Pair erasure review exceeds record limit');
        }
        foreach ($rows as $row) {
            $userid = (int)$row->instanceid;
            $actorid = (int)$row->id;
            if (
                $row->kind !== 'moodle' || (int)$row->splitnum !== 0 || isset($accounts[$userid]) ||
                $userid <= 0 || !$DB->record_exists('user', ['id' => $userid]) || isguestuser($userid)
            ) {
                throw new \LogicException('Ambiguous pair account or shared station');
            }
            $accounts[$userid] = $actorid;
            $actors[$actorid] = $userid;
            $mapping->register_actor($actorid, $actorid);
            if (in_array($userid, $approved, true)) {
                $targets[$actorid] = $userid;
            }
        }
        // Validate common record ownership even in the absence of aggregate rows.
        foreach (['mmogame_aa_stats', 'mmogame_aa_grades'] as $table) {
            foreach ($DB->get_records($table, $scope, 'id ASC') as $row) {
                if (
                    !isset($actors[(int)$row->auserid]) || (int)$row->numteam !== 0 ||
                    (int)$row->numgame < 0 || (int)$row->numgame > (int)$game->numgame
                ) {
                    throw new \LogicException('Unattributed or shared pair statistics');
                }
                if (
                    $table === 'mmogame_aa_grades' && ((int)$row->usercode !== 0 ||
                    !is_finite((float)$row->theta) || !is_finite((float)$row->thetafull) ||
                    ($game->selection !== 'irt' && ((float)$row->theta !== 0.0 || (float)$row->thetafull !== 0.0)))
                ) {
                    throw new \LogicException('Unsupported pair grade attribution');
                }
            }
        }
        $pairs = $detached = [];
        foreach (paired_backup::backup($game, $mapping) as $pair) {
            $members = [(int)$pair['auserid1']];
            if ($pair['auserid2'] !== null) {
                $members[] = (int)$pair['auserid2'];
            }
            $included = array_filter($members, static fn(int $id): bool => isset($targets[$id]));
            if ($included && count($included) !== count($members)) {
                if (paired_backup::policy($game) !== 'duel' || (int)$pair['numgame'] >= (int)$game->numgame) {
                    throw new \LogicException('Current duel requires approval for both participants');
                }
                $detached[] = self::detached_record($pair, (int)reset($included));
            } else if ($included) {
                $pairs[] = (int)$pair['id'];
            }
        }
        $provider->validate_pair_erasure($game, $mapping);
        $plans = [];
        foreach ($targets as $actorid => $userid) {
            $preflight = erasure_preflight::inspect($context, 'account', $userid);
            $handled = ['deletion_not_authorized_by_preflight', 'shared_or_unverified_attribution',
                'joint_records_require_review', 'current_epoch_references', 'derived_data_ownership_or_recalculation_required',
                'legacy_state_or_code_review_required'];
            if (!$preflight || $preflight['actor_count'] !== 1 || array_diff($preflight['blockers'], $handled)) {
                throw new \LogicException('Pair actor erasure preflight blocked');
            }
            $reports = account_erasure::plan_saved_irt($context, $game, $userid, $actorid);
            if ($reports['blockers']) {
                throw new \LogicException('Saved pair IRT reports require review');
            }
            $plans[$userid] = ['scope' => $scope + ['auserid' => $actorid], 'actor' => $actorid,
                'provider' => $provider, 'heuristic' => solo_derived_erasure::plan(
                    $gameid,
                    $actorid,
                    true,
                    $game->selection === 'irt'
                ),
            ] + $reports;
        }
        return ['actors' => $plans, 'pairs' => $pairs, 'detached' => $detached];
    }

    /**
     * Keep only the surviving participant's own pair fields, not the erased side or shared ranking.
     * The pair ID and historical period stay unchanged so surviving attempt references remain valid.
     *
     * @param array $pair Validated two-sided terminal pair.
     * @param int $erased Actor whose data are approved for erasure.
     * @return array Canonical historical single-survivor record.
     */
    private static function detached_record(array $pair, int $erased): array {
        $side = (int)$pair['auserid1'] === $erased ? 2 : 1;
        return [
            'id' => (int)$pair['id'], 'auserid1' => (int)$pair['auserid' . $side], 'auserid2' => null,
            'timestart1' => (int)$pair['timestart' . $side], 'timestart2' => 0, 'timeclose' => 0,
            'timelimit' => 0, 'isclosed1' => 1, 'isclosed2' => 1, 'tools1' => $pair['tools' . $side],
            'tools2' => 0, 'rankvalue1' => 0,
        ];
    }

    /**
     * Detach preflighted historical pairs under the parent activity lock and transaction.
     *
     * @param int $gameid Activity identifier.
     * @param array $records Validated single-survivor updates.
     */
    public static function detach_pairs(int $gameid, array $records): void {
        global $DB;
        if (!$DB->is_transaction_started()) {
            throw new \LogicException('Pair detachment requires the parent transaction');
        }
        foreach ($records as $record) {
            $scope = ['id' => $record['id'], 'mmogameid' => $gameid];
            if (!$DB->record_exists(paired_backup::TABLE, $scope)) {
                throw new \LogicException('Pair changed after preflight');
            }
            $DB->update_record(paired_backup::TABLE, (object)$record);
            $stored = $DB->get_record(paired_backup::TABLE, $scope, '*', MUST_EXIST);
            foreach ($record as $field => $value) {
                if ($value === null ? $stored->$field !== null : ($stored->$field === null || $stored->$field != $value)) {
                    throw new \RuntimeException('Pair detachment incomplete');
                }
            }
        }
    }

    /**
     * Remove only the preflighted terminal pairs under the parent lock and transaction.
     *
     * @param int $gameid Activity identifier.
     * @param int[] $pairs Preflighted pair IDs.
     * @return int Deleted count.
     */
    public static function erase_pairs(int $gameid, array $pairs): int {
        global $DB;
        if (!$DB->is_transaction_started()) {
            throw new \LogicException('Pair erasure requires the parent transaction');
        }
        foreach ($pairs as $id) {
            $scope = ['id' => $id, 'mmogameid' => $gameid];
            if (!$DB->record_exists(paired_backup::TABLE, $scope)) {
                throw new \LogicException('Pair changed after preflight');
            }
            $DB->delete_records(paired_backup::TABLE, $scope);
            if ($DB->record_exists(paired_backup::TABLE, $scope)) {
                throw new \RuntimeException('Pair erasure incomplete');
            }
        }
        return count($pairs);
    }
}
