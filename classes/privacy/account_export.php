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
use mod_mmogame\local\legacy_access;

/**
 * Internal projection for a verified Moodle account in an approved activity context.
 * Account ownership is not proof of the identity of every learner using a shared screen.
 * No credential, raw shared JSON, partner identifier or partner response is exported.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class account_export {
    /**
     * Read only selected columns, never return the record's internal primary key.
     *
     * @param string $table Database table name.
     * @param array $scope Operation scope.
     * @param array $fields Fields to process.
     */
    private static function rows(string $table, array $scope, array $fields): array {
        global $DB;
        $out = [];
        foreach ($DB->get_records($table, $scope, 'id ASC', 'id,' . implode(',', $fields)) as $row) {
            $item = [];
            foreach ($fields as $field) {
                $item[$field] = $row->$field;
            }
            $out[] = $item;
        }
        return $out;
    }

    /**
     * Scope a round membership to both actor and activity. No group key or shared votes.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $actorid Participant actor identifier.
     */
    private static function rounds(int $gameid, int $actorid): array {
        global $DB;
        $out = [];
        $rs = $DB->get_records_sql("SELECT m.id, r.numgame, r.roundno, r.queryid
              FROM {mmogame_am_coll_members} m
              JOIN {mmogame_am_coll_rounds} r ON r.id = m.roundid
             WHERE r.mmogameid = :gameid AND m.auserid = :actorid
          ORDER BY r.numgame, r.roundno, m.id", ['gameid' => $gameid, 'actorid' => $actorid]);
        foreach ($rs as $r) {
            $out[] = ['numgame' => (int)$r->numgame, 'roundno' => (int)$r->roundno, 'queryid' => (int)$r->queryid];
        }
        return $out;
    }

    /**
     * Historical participation only: never return station/partner IDs or the stored roster.
     *
     * @param int $gameid Activity instance identifier.
     * @param array $ids Identifiers to process.
     */
    private static function roster_epochs(int $gameid, array $ids): array {
        global $DB;
        $out = [];
        $rs = $DB->get_recordset('mmogame_am_arg_roster', ['mmogameid' => $gameid], 'numgame ASC', 'id,numgame,rosterstate');
        try {
            foreach ($rs as $r) {
                // Invalid JSON must fail, not silently report a complete export.
                $state = json_decode($r->rosterstate, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($state) || !isset($state['origin']) || !is_array($state['origin'])) {
                    throw new \UnexpectedValueException('Invalid ArgueGraph roster');
                }
                foreach ($state['origin'] as $pair) {
                    if (!is_array($pair) || !isset($pair['actors']) || !is_array($pair['actors'])) {
                        throw new \UnexpectedValueException('Invalid ArgueGraph membership');
                    }
                    foreach ($pair['actors'] as $actorid) {
                        if (is_int($actorid) && isset($ids[$actorid])) {
                            $out[$actorid][] = (int)$r->numgame;
                        }
                    }
                }
            }
        } finally {
            $rs->close();
        }
        return $out;
    }

    /**
     * Own-side legacy duel fields only; no opponent ID, time, score or tools.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $actorid Participant actor identifier.
     */
    private static function duels(int $gameid, int $actorid): array {
        $out = [];
        for ($side = 1; $side <= 2; ++$side) {
            foreach (
                self::rows(
                    'mmogame_am_aduel_pairs',
                    ['mmogameid' => $gameid, 'auserid' . $side => $actorid],
                    ['numgame', 'timestart' . $side, 'isclosed' . $side, 'tools' . $side]
                ) as $r
            ) {
                $out[] = ['numgame' => $r['numgame'], 'timestart' => $r['timestart' . $side],
                    'isclosed' => $r['isclosed' . $side], 'tools' => $r['tools' . $side]];
            }
        }
        return $out;
    }

    /**
     * Export only person estimates with an attributable completed report in the same activity and period.
     *
     * @param array $scope Activity and actor identifiers.
     * @return array Approved person estimates, without report or operator identifiers.
     */
    private static function irt_estimates(array $scope): array {
        global $DB;
        $sql = "SELECT r.id, r.numgame, r.theta, r.theta_online, r.corrects, r.wrongs, r.nulls, r.queries, r.percent
                  FROM {mmogame_as_irt_ausers} r
                  JOIN {mmogame_as_irt_key} k ON k.id = r.keyid AND k.mmogameid = r.mmogameid AND k.numgame = r.numgame
                 WHERE r.mmogameid = ? AND r.auserid = ? AND k.timecomputed > 0
              ORDER BY r.id";
        $out = [];
        foreach ($DB->get_records_sql($sql, [$scope['mmogameid'], $scope['auserid']]) as $record) {
            unset($record->id);
            $out[] = (array)$record;
        }
        return $out;
    }

    /**
     * Historical shared markers can remain after a mode change or removal of another slot.
     * Do not interpret a current solo mode as proof of individual ownership.
     *
     * @param array $scope Activity and actor identifiers.
     * @return bool Whether shared history requires withholding individual records.
     */
    private static function has_shared_markers(array $scope): bool {
        global $DB;
        foreach (['mmogame_aa_grades', 'mmogame_aa_stats'] as $table) {
            $sql = 'mmogameid = ? AND auserid = ? AND (numteam IS NOT NULL AND numteam <> 0)';
            if ($DB->record_exists_select($table, $sql, [$scope['mmogameid'], $scope['auserid']])) {
                return true;
            }
        }
        return $DB->record_exists_select(
            'mmogame_aa_grades',
            'mmogameid = ? AND auserid = ? AND usercode <> 0',
            [$scope['mmogameid'], $scope['auserid']]
        );
    }

    /**
     * Only approved module context + exact account kinds + game scope. Internal, not an external API.
     *
     * @param \context $context Moodle context for the operation.
     * @param int $userid Moodle user identifier.
     */
    public static function collect(\context $context, int $userid): ?array {
        if (!$context instanceof module || $userid <= 0) {
            return null;
        }
        $cm = get_coursemodule_from_id('mmogame', $context->instanceid);
        if (!$cm) {
            return null;
        }
        $gameid = (int)$cm->instance;
        return legacy_access::with_game_lock($gameid, static function () use ($context, $cm, $userid): ?array {
            $freshcm = get_coursemodule_from_id('mmogame', $context->instanceid);
            if (
                !$freshcm || (int)$freshcm->instance !== (int)$cm->instance || (int)$freshcm->course !== (int)$cm->course ||
                !empty($freshcm->deletioninprogress)
            ) {
                throw new \LogicException('Export context changed');
            }
            return self::collect_locked($freshcm, $userid);
        });
    }

    /**
     * Project one account while writers for this activity are excluded.
     *
     * @param \stdClass $cm Revalidated course module.
     * @param int $userid Approved Moodle user ID.
     * @return array|null Scoped export.
     */
    private static function collect_locked(\stdClass $cm, int $userid): ?array {
        global $DB;
        if (!$DB->record_exists('user', ['id' => $userid])) {
            return null;
        }
        $game = $DB->get_record('mmogame', ['id' => $cm->instance, 'course' => $cm->course]);
        if (!$game) {
            return null;
        }
        $gameid = (int)$game->id;
        $provider = \mod_mmogame\local\type_registry::get($game->type);
        $actors = [];
        foreach (['moodle', 'arguegraph_u'] as $kind) {
            foreach (
                $DB->get_records(
                    'mmogame_aa_users',
                    ['mmogameid' => $gameid, 'kind' => $kind, 'instanceid' => $userid],
                    'id ASC',
                    'id,kind,splitnum,lastlogin'
                ) as $a
            ) {
                $actors[(int)$a->id] = $a;
            }
        }
        // The report operator is a Moodle account, not necessarily a participant.
        // Never export filters, item/person estimates or invalidated legacy report metadata here.
        $computations = [];
        $reports = $DB->get_records_select(
            'mmogame_as_irt_key',
            'mmogameid = ? AND userid = ? AND timecomputed > 0',
            [$gameid, $userid],
            'id ASC',
            'id,numgame,timecomputed'
        );
        foreach ($reports as $report) {
            $computations[] = ['numgame' => (int)$report->numgame, 'timecomputed' => (int)$report->timecomputed];
        }
        if (!$actors && !$computations) {
            return null;
        }
        $epochs = $actors ? self::roster_epochs($gameid, $actors) : [];
        $out = ['format_version' => 1, 'current_mode' => $game->mode,
            'notice' => get_string('privacy:export:notice', 'mod_mmogame'),
            'shared_notice' => get_string('privacy:export:shared', 'mod_mmogame'), 'actors' => []];
        if ($computations) {
            $out['irt_computations'] = $computations;
        }
        foreach ($actors as $actorid => $a) {
            $scope = ['mmogameid' => $gameid, 'auserid' => $actorid];
            $rounds = self::rounds($gameid, $actorid);
            $argueepochs = $epochs[$actorid] ?? [];
            // Legacy single-player account link. Multiple slots, collaborative records, or a shared mode
            // are ambiguous: withhold learner-specific content, even for slot zero.
            $private = count($actors) === 1 && $a->kind === 'moodle' && (int)$a->splitnum === 0 &&
                !$rounds && !$argueepochs &&
                !$DB->record_exists('mmogame_am_coll_profiles', $scope) && !self::has_shared_markers($scope) &&
                $provider instanceof \mod_mmogame\local\type_privacy_provider &&
                $provider->permits_individual_projection($game) && !$provider->has_shared_markers($scope);
            $entry = ['kind' => $a->kind, 'slot' => (int)$a->splitnum, 'lastlogin' => (int)$a->lastlogin,
                'attribution' => $private ? 'account_linked_individual' : 'shared_or_ambiguous',
                'round_membership' => $rounds, 'arguegraph_epochs' => array_values(array_unique($argueepochs))];
            // Counts describe the records associated with the account, not the identity or answers of a pupil.
            foreach (
                ['mmogame_aa_grades' => 'grades', 'mmogame_aa_stats' => 'statistics',
                'mmogame_as_irt_ausers' => 'irt_estimates',
                    'mmogame_am_coll_profiles' => 'collaborative_profiles'] as $table => $label
            ) {
                $entry['record_counts'][$label] = $DB->count_records($table, $scope);
            }
            if ($provider instanceof \mod_mmogame\local\type_privacy_provider) {
                $entry['record_counts'] += $provider->actor_counts($scope);
            }
            if ($private) {
                $entry['grades'] = self::rows(
                    'mmogame_aa_grades',
                    $scope,
                    ['numgame', 'timemodified', 'avatarid', 'nickname', 'colorpaletteid', 'grade', 'countmastered', 'theta',
                    'countalone',
                    'thetafull']
                );
                $entry['statistics'] = self::rows(
                    'mmogame_aa_stats',
                    $scope,
                    ['numgame', 'queryid', 'counterror', 'timeerror', 'countcorrect', 'countused', 'percent', 'serialcorrects',
                    'nextattempt',
                    'isvalid']
                );
                $entry['irt_estimates'] = self::irt_estimates($scope);
                $entry['duels'] = self::duels($gameid, $actorid);
                $entry += $provider->project_actor($scope);
            }
            $out['actors'][] = $entry;
        }
        return $out;
    }
}
