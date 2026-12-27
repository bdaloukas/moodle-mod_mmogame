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

use mod_mmogame\local\irt_provider;
use mod_mmogame\local\type_erasure_provider;
use mod_mmogame\local\type_online_irt_erasure_provider;
use mod_mmogame\local\type_registry;

/**
 * Reconcile attributable heuristic statistics for a disabled, individually attributable activity.
 * Called only under the parent erasure transaction and activity lock.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class solo_derived_erasure {
    /**
     * Validate all heuristic aggregates against individual statistics before any deletion.
     * Reject opaque game state, unreviewed IRT, user codes, foreign actors and ambiguous counters.
     *
     * @param int $gameid Activity identifier.
     * @param int $actorid Approved actor identifier.
     * @param bool $paired Pair history has been fully validated by the approved paired-erasure planner.
     * @param bool $preserveirt Allow reviewed online IRT estimates to remain unchanged.
     * @return array Exact contributions to existing aggregate rows.
     */
    public static function plan(int $gameid, int $actorid, bool $paired = false, bool $preserveirt = false): array {
        global $DB;
        $scope = ['mmogameid' => $gameid];
        if ($DB->record_exists('mmogame_aa_users_code', $scope)) {
            throw new \LogicException('Access-code data require review');
        }
        if (!$preserveirt && $DB->record_exists('mmogame_as_irt', $scope)) {
            throw new \LogicException('Online IRT data require review');
        }
        foreach ($DB->get_records('mmogame_aa_states', $scope, 'id ASC', 'id,info,param1') as $state) {
            if ((string)$state->info !== '' || (int)$state->param1 !== 0) {
                throw new \LogicException('Opaque game state requires review');
            }
        }
        $game = $DB->get_record('mmogame', ['id' => $gameid], '*', MUST_EXIST);
        $provider = type_registry::get($game->type);
        if (!$provider instanceof type_erasure_provider) {
            throw new \LogicException('Type erasure requires review');
        }
        if ($preserveirt) {
            $reportirt = $provider instanceof irt_provider && $provider->supports_irt($game);
            $onlineirt = $provider instanceof type_online_irt_erasure_provider && $provider->permits_online_irt_erasure($game);
            if ($game->selection !== 'irt' || (!$reportirt && !$onlineirt)) {
                throw new \LogicException('Unsupported IRT erasure configuration');
            }
            if (!$reportirt && $DB->record_exists('mmogame_as_irt_key', $scope)) {
                throw new \LogicException('Saved IRT reports require independent review');
            }
            self::validate_irt($game);
        }
        if (!$paired) {
            $provider->assert_unshared_history($gameid);
        }
        foreach (['mmogame_aa_stats', 'mmogame_aa_grades'] as $table) {
            if ($DB->record_exists_select($table, 'mmogameid = ? AND numteam <> 0', [$gameid])) {
                throw new \LogicException('Historical team data require review');
            }
        }
        if ($DB->record_exists_select('mmogame_aa_grades', 'mmogameid = ? AND usercode <> 0', [$gameid])) {
            throw new \LogicException('Historical access-code data require review');
        }
        $aggregates = [];
        foreach ($DB->get_records('mmogame_as_heuristic', $scope, 'id ASC') as $row) {
            $key = $row->numgame . ':' . $row->queryid;
            if (isset($aggregates[$key]) || (int)$row->numgame < 0 || (int)$row->queryid <= 0) {
                throw new \LogicException('Ambiguous heuristic aggregate');
            }
            $aggregates[$key] = $row;
        }
        if (!$aggregates) {
            return [];
        }
        $totals = [];
        $owned = [];
        $seen = [];
        $sql = "SELECT s.id, s.numgame, s.queryid, s.auserid, s.numteam, s.countused, s.countcorrect,
                       a.id AS ownerid, a.mmogameid AS ownergame
                  FROM {mmogame_aa_stats} s
             LEFT JOIN {mmogame_aa_users} a ON a.id = s.auserid
                 WHERE s.mmogameid = ?";
        $records = $DB->get_recordset_sql($sql, [$gameid]);
        try {
            foreach ($records as $row) {
                $key = $row->numgame . ':' . $row->queryid;
                $used = (int)$row->countused;
                $correct = (int)$row->countcorrect;
                $unique = $key . ':' . $row->auserid;
                if (
                    !$row->ownerid || (int)$row->ownergame !== $gameid || (int)$row->numteam !== 0 ||
                    (int)$row->numgame < 0 || (int)$row->queryid <= 0 || $used < 0 || $correct < 0 ||
                    $correct > $used || isset($seen[$unique])
                ) {
                    throw new \LogicException('Ambiguous participant statistics');
                }
                $seen[$unique] = true;
                if (!isset($aggregates[$key])) {
                    continue;
                }
                $totals[$key][0] = ($totals[$key][0] ?? 0) + $used;
                $totals[$key][1] = ($totals[$key][1] ?? 0) + $correct;
                if ((int)$row->auserid === $actorid) {
                    $owned[$key] = [$used, $correct];
                }
            }
        } finally {
            $records->close();
        }
        $plan = [];
        foreach ($aggregates as $key => $row) {
            [$used, $correct] = $totals[$key] ?? [0, 0];
            if ((int)$row->countused !== $used || (int)$row->countcorrect !== $correct) {
                throw new \LogicException('Heuristic aggregate differs from participant statistics');
            }
            if (isset($owned[$key])) {
                $plan[(int)$row->id] = $owned[$key];
            }
        }
        return $plan;
    }

    /**
     * Review item estimates without changing calibration, rank, timestamps or surviving abilities.
     *
     * @param \stdClass $game Stored activity.
     */
    private static function validate_irt(\stdClass $game): void {
        global $DB;
        $seen = [];
        foreach ($DB->get_records('mmogame_as_irt', ['mmogameid' => $game->id], 'id ASC') as $row) {
            $key = $row->numgame . ':' . $row->queryid;
            if (
                isset($seen[$key]) || (int)$row->numgame < 0 || (int)$row->numgame > (int)$game->numgame ||
                (int)$row->queryid <= 0 || !in_array((int)$row->isvalid, [0, 1], true) ||
                !is_finite((float)$row->difficulty) || !is_finite((float)$row->difficultyfull) || (int)$row->irtrank < 0
            ) {
                throw new \LogicException('Invalid online IRT estimate');
            }
            $seen[$key] = true;
        }
    }

    /**
     * Subtract only validated contributions; multiple approved actors can share the same aggregate.
     * Re-read the aggregate so earlier approved deletions in the same transaction are respected.
     *
     * @param int $gameid Activity identifier.
     * @param array $plan Aggregate IDs and exact count contributions.
     */
    public static function apply(int $gameid, array $plan): void {
        global $DB;
        foreach ($plan as $id => [$used, $correct]) {
            $row = $DB->get_record('mmogame_as_heuristic', ['id' => $id, 'mmogameid' => $gameid], '*', MUST_EXIST);
            $remaining = (int)$row->countused - $used;
            $remainingcorrect = (int)$row->countcorrect - $correct;
            if ($remaining < 0 || $remainingcorrect < 0 || $remainingcorrect > $remaining) {
                throw new \LogicException('Heuristic contribution changed');
            }
            $DB->update_record('mmogame_as_heuristic', (object)[
                'id' => $id, 'countused' => $remaining, 'countcorrect' => $remainingcorrect,
                'percent' => $remaining ? ($remaining - $remainingcorrect) / $remaining : 0,
            ]);
        }
    }
}
