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
use mod_mmogame\local\type_erasure_provider;
use mod_mmogame\local\type_registry;

/**
 * Development-only, read-only dependency inventory. Not an authorization or deletion API.
 * No credential, actor ID, account ID, response, or raw JSON is returned.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class erasure_preflight {
    /**
     * Participant kinds linked to Moodle user accounts.
     */
    private const ACCOUNT_KINDS = ['moodle', 'arguegraph_u'];
    /**
     * Participant kinds linked to GUID identities.
     */
    private const GUID_KINDS = ['guid', 'collabguid', 'arguegraph_g'];
    /**
     * Tables containing directly associated participant data.
     */
    private const DIRECT = ['mmogame_aa_grades', 'mmogame_aa_stats', 'mmogame_as_irt_ausers',
        'mmogame_am_coll_profiles'];

    /**
     * Exact context and identity namespace. GUID ID is a database row ID, never a browser token.
     * Caller must establish identity/authority separately. This diagnostic is not exposed via HTTP.
     *
     * @param \context $context Moodle context for the operation.
     * @param string $namespace Identity namespace.
     * @param int $identityid Participant identity identifier.
     */
    public static function inspect(\context $context, string $namespace, int $identityid): ?array {
        global $DB;
        if (!$context instanceof module || $identityid <= 0 || !in_array($namespace, ['account', 'guid'], true)) {
            return null;
        }
        $cm = get_coursemodule_from_id('mmogame', $context->instanceid);
        if (!$cm) {
            return null;
        }
        $game = $DB->get_record('mmogame', ['id' => $cm->instance, 'course' => $cm->course]);
        if (!$game) {
            return null;
        }
        $gameid = (int)$game->id;
        $kinds = $namespace === 'account' ? self::ACCOUNT_KINDS : self::GUID_KINDS;
        $identitytable = $namespace === 'account' ? 'user' : 'mmogame_aa_users_guid';
        $exists = $DB->record_exists($identitytable, ['id' => $identityid]);
        $actors = [];
        $globalcount = 0;
        foreach ($kinds as $kind) {
            $scope = ['kind' => $kind, 'instanceid' => $identityid];
            $globalcount += $DB->count_records('mmogame_aa_users', $scope);
            foreach (
                $DB->get_records(
                    'mmogame_aa_users',
                    $scope + ['mmogameid' => $gameid],
                    'id ASC',
                    'id,kind,splitnum'
                ) as $actor
            ) {
                $actors[(int)$actor->id] = $actor;
            }
        }
        if (!$actors) {
            return null;
        }
        $blockers = ['deletion_not_authorized_by_preflight' => true];
        if (!$exists) {
            $blockers['missing_identity_row'] = true;
        }
        if ($namespace === 'guid') {
            $blockers['verified_guid_request_and_revocation_policy_required'] = true;
        }
        if ($globalcount > count($actors) && $namespace === 'guid') {
            $blockers['guid_referenced_outside_activity'] = true;
        }
        if ((int)$game->enabled !== 0) {
            $blockers['activity_enabled'] = true;
        }
        $provider = type_registry::get($game->type);
        type_registry::mode($game);
        if (!$provider instanceof type_erasure_provider || !$provider->permits_solo_erasure($game) || count($actors) !== 1) {
            $blockers['shared_or_unverified_attribution'] = true;
        }
        $counts = array_fill_keys(self::DIRECT, 0);
        $current = $foreign = $pairs = $members = $events = 0;
        foreach ($actors as $id => $a) {
            if ((int)$a->splitnum !== 0 || $a->kind === 'arguegraph_u' || $namespace === 'guid') {
                $blockers['shared_or_unverified_attribution'] = true;
            }
            foreach (self::DIRECT as $table) {
                $scope = ['auserid' => $id, 'mmogameid' => $gameid];
                $n = $DB->count_records($table, $scope);
                $counts[$table] += $n;
                $current += $DB->count_records($table, $scope + ['numgame' => (int)$game->numgame]);
                $foreign += $DB->count_records($table, ['auserid' => $id]) - $n;
            }
            if ($provider instanceof type_erasure_provider) {
                $typecounts = $provider->actor_reference_counts(
                    ['mmogameid' => $gameid, 'auserid' => $id],
                    (int)$game->numgame
                );
                foreach ($typecounts['counts'] as $table => $count) {
                    $counts[$table] = ($counts[$table] ?? 0) + $count;
                }
                $current += $typecounts['current'];
                $foreign += $typecounts['foreign'];
            }
            // Deduplicate duel rows separately below; both sides can refer to an approved actor.
            foreach (['mmogame_am_coll_members' => 'members', 'mmogame_am_coll_events' => 'events'] as $table => $counter) {
                foreach ($DB->get_records($table, ['auserid' => $id], 'id ASC', 'id,roundid') as $row) {
                    $r = $DB->get_record('mmogame_am_coll_rounds', ['id' => $row->roundid], 'id,mmogameid,numgame');
                    if (!$r || (int)$r->mmogameid !== $gameid) {
                        ++$foreign;
                        continue;
                    }
                    if ($counter === 'members') {
                        ++$members;
                    } else {
                        ++$events;
                    }
                    if ((int)$r->numgame === (int)$game->numgame) {
                        ++$current;
                    }
                }
            }
        }
        $seen = [];
        foreach ($actors as $id => $a) {
            foreach (['auserid1', 'auserid2'] as $side) {
                foreach ($DB->get_records('mmogame_am_aduel_pairs', [$side => $id], 'id ASC', 'id,mmogameid,numgame') as $r) {
                    if (isset($seen[$r->id])) {
                        continue;
                    }
                    $seen[$r->id] = true;
                    if ((int)$r->mmogameid !== $gameid) {
                        ++$foreign;
                        continue;
                    }
                    ++$pairs;
                    if ((int)$r->numgame === (int)$game->numgame) {
                        ++$current;
                    }
                }
            }
        }
        // Opaque shared documents/derived statistics are deliberately not parsed or declared safe.
        $gamecounts = [];
        foreach (
            ['mmogame_am_arg_roster', 'mmogame_am_coll_rounds', 'mmogame_as_irt_key',
            'mmogame_as_heuristic', 'mmogame_as_irt', 'mmogame_aa_states', 'mmogame_aa_users_code'] as $table
        ) {
            $gamecounts[$table] = $DB->count_records($table, ['mmogameid' => $gameid]);
        }
        if (
            $pairs || $members || $events || $counts['mmogame_am_coll_profiles'] ||
                $gamecounts['mmogame_am_arg_roster'] || $gamecounts['mmogame_am_coll_rounds']
        ) {
            $blockers['joint_records_require_review'] = true;
        }
        if (
            $gamecounts['mmogame_as_irt_key'] || $counts['mmogame_as_irt_ausers'] ||
                $gamecounts['mmogame_as_heuristic'] || $gamecounts['mmogame_as_irt']
        ) {
            $blockers['derived_data_ownership_or_recalculation_required'] = true;
        }
        if ($gamecounts['mmogame_aa_states'] || $gamecounts['mmogame_aa_users_code']) {
            $blockers['legacy_state_or_code_review_required'] = true;
        }
        if (get_file_storage()->get_area_files($context->id, 'mod_mmogame', 'restoredhistory', false, 'id', false)) {
            $blockers['portable_history_requires_review'] = true;
        }
        if ($foreign) {
            $blockers['cross_activity_or_orphan_reference'] = true;
        }
        if ($current) {
            $blockers['current_epoch_references'] = true;
        }
        return ['namespace' => $namespace, 'actor_count' => count($actors), 'outside_activity_actor_count' => $globalcount - count(
            $actors
        ),
            'direct_counts' => $counts, 'current_epoch_reference_count' => $current, 'foreign_or_orphan_reference_count' =>
                $foreign,
            'duel_pair_count' => $pairs, 'membership_count' => $members, 'event_count' => $events,
            'activity_counts' => $gamecounts, 'blockers' => array_keys($blockers), 'deletion_permitted' => false];
    }
}
