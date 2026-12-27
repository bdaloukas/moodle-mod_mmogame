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

/**
 * Internal, read-only review of joint containers. No deletion or anonymisation authority.
 * Unknown/invalid state is held even when relational membership does not name the subject.
 * A terminal historical container is a unit for controller review, NOT a deletion candidate.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class shared_erasure_review {
    /**
     * Participant kinds grouped by identity type.
     */
    private const KINDS = ['account' => ['moodle', 'arguegraph_u'], 'guid' => ['guid', 'collabguid', 'arguegraph_g']];
    /**
     * Types of shared records examined for erasure.
     */
    private const TYPES = ['duel', 'round', 'roster'];
    /**
     * Classification labels for shared record review.
     */
    private const CLASSES = ['invalid_or_opaque', 'current_or_future', 'historical_nonterminal', 'historical_terminal_label'];

    /**
     * Strict JSON actor list; do not mistake question IDs or station IDs for actor IDs.
     *
     * @param mixed $list Candidate actor identifier list to validate.
     * @param int $min Minimum permitted value or count.
     * @param int $max Maximum permitted value or count.
     */
    private static function ids($list, int $min = 0, int $max = PHP_INT_MAX): array {
        if (!is_array($list) || !array_is_list($list) || count($list) < $min || count($list) > $max) {
            throw new \UnexpectedValueException('Invalid actor list');
        }
        $ids = [];
        foreach ($list as $id) {
            if (!is_int($id) || $id <= 0 || isset($ids[$id])) {
                throw new \UnexpectedValueException('Invalid actor');
            }
            $ids[$id] = true;
        }
        ksort($ids);
        return $ids;
    }

    /**
     * Extract actor and station identifiers from validated roster pairs.
     *
     * @param mixed $pairs Historical roster pairs.
     * @return array Operation result or validated data.
     */
    private static function roster_ids($pairs): array {
        if (!is_array($pairs) || !array_is_list($pairs) || count($pairs) > 100) {
            throw new \UnexpectedValueException('Invalid roster');
        }
        $actors = $stations = [];
        foreach ($pairs as $pair) {
            $station = $pair['station'] ?? null;
            if (!is_int($station) || $station <= 0 || isset($stations[$station])) {
                throw new \UnexpectedValueException('Invalid station');
            }
            $stations[$station] = true;
            foreach (self::ids($pair['actors'] ?? null, 2, 2) as $id => $unused) {
                if (isset($actors[$id])) {
                    throw new \UnexpectedValueException('Duplicate roster actor');
                }
                $actors[$id] = true;
            }
        }
        ksort($actors);
        ksort($stations);
        return [$actors, $stations];
    }

    /**
     * Validate and normalise a historical session number.
     *
     * @param mixed $value Value to validate.
     * @return int The resulting integer.
     */
    private static function epoch($value): int {
        if ($value === null || !preg_match('/\A[0-9]+\z/D', (string)$value) || (int)$value < 0) {
            throw new \UnexpectedValueException('Invalid epoch');
        }
        return (int)$value;
    }

    /**
     * Inspect exact namespace within one module. No IDs, group keys, answers or state leave this method.
     *
     * @param \context $context Moodle context for the operation.
     * @param string $namespace Identity namespace.
     * @param int $identity Participant identity.
     */
    public static function inspect(\context $context, string $namespace, int $identity): ?array {
        global $DB;
        if (!$context instanceof module || $identity <= 0 || !isset(self::KINDS[$namespace])) {
            return null;
        }
        $preflight = erasure_preflight::inspect($context, $namespace, $identity);
        if (!$preflight) {
            return null;
        }
        $cm = get_coursemodule_from_id('mmogame', $context->instanceid);
        if (!$cm) {
            return null;
        }
        $game = $DB->get_record('mmogame', ['id' => $cm->instance, 'course' => $cm->course], 'id,numgame');
        if (!$game) {
            return null;
        }
        $scope = ['mmogameid' => (int)$game->id];
        $all = $target = [];
        foreach ($DB->get_records('mmogame_aa_users', $scope, 'id ASC', 'id,kind,instanceid') as $a) {
            $all[(int)$a->id] = true;
            if (in_array($a->kind, self::KINDS[$namespace], true) && (int)$a->instanceid === $identity) {
                $target[(int)$a->id] = true;
            }
        }
        if (!$target) {
            return null;
        }
        $counts = [];
        foreach (self::TYPES as $type) {
            $counts[$type] = array_fill_keys(self::CLASSES, 0) + ['other_or_unattributed' => 0, 'subject_linked' => 0];
        }
        $current = self::epoch($game->numgame);
        $classify = static function (
            string $type,
            $epoch,
            array $actors,
            bool $terminal,
            bool $valid
        ) use (
            &$counts,
            $all,
            $target,
            $current
): void {
            $linked = (bool)array_intersect_key($actors, $target);
            ++$counts[$type][$linked ? 'subject_linked' : 'other_or_unattributed'];
            try {
                $number = self::epoch($epoch);
            } catch (\UnexpectedValueException $e) {
                $valid = false;
            }
            if (!$valid || array_diff_key($actors, $all)) {
                $class = 'invalid_or_opaque';
            } else if ($number >= $current) {
                $class = 'current_or_future';
            } else {
                $class = $terminal ? 'historical_terminal_label' : 'historical_nonterminal';
            }
            ++$counts[$type][$class];
        };
        $rs = $DB->get_recordset('mmogame_am_aduel_pairs', $scope, 'id ASC', 'id,numgame,auserid1,auserid2,isclosed1,isclosed2');
        try {
            foreach ($rs as $r) {
                // Legacy pairs can be incomplete. Never infer ownership of the other side.
                $actors = [];
                $valid = true;
                foreach ([$r->auserid1, $r->auserid2] as $i => $id) {
                    if ($i === 1 && ($id === null || (string)$id === '0')) {
                        continue;
                    }
                    if ($id === null || (int)$id <= 0 || isset($actors[(int)$id])) {
                        $valid = false;
                        continue;
                    }
                    $actors[(int)$id] = true;
                }
                $terminal = count($actors) === 2 && (string)$r->isclosed1 === '1' && (string)$r->isclosed2 === '1';
                $classify('duel', $r->numgame, $actors, $terminal, $valid);
            }
        } finally {
            $rs->close();
        }
        // Fetch IDs first; avoid nested database queries on an open recordset.
        foreach ($DB->get_records('mmogame_am_coll_rounds', $scope, 'id ASC', 'id') as $ref) {
            $r = $DB->get_record('mmogame_am_coll_rounds', $scope + ['id' => (int)$ref->id], 'id,numgame,roundstate');
            if (!$r) {
                throw new \RuntimeException('Round changed during review');
            }
            $actors = [];
            $members = [];
            $valid = true;
            $terminal = false;
            foreach ($DB->get_records('mmogame_am_coll_members', ['roundid' => (int)$r->id], 'id ASC', 'id,auserid') as $m) {
                $id = (int)$m->auserid;
                if ($id <= 0 || isset($members[$id])) {
                    $valid = false;
                }
                $members[$id] = true;
            }
            $actors = $members;
            ksort($members);
            foreach ($DB->get_records('mmogame_am_coll_events', ['roundid' => (int)$r->id], 'id ASC', 'id,auserid') as $e) {
                $id = (int)$e->auserid;
                $actors[$id] = true;
                if (!isset($members[$id])) {
                    $valid = false;
                }
            }
            try {
                $s = json_decode($r->roundstate, true, 512, JSON_THROW_ON_ERROR);
                $players = self::ids($s['players'] ?? null, 2, 4);
                $actors += $players;
                if (
                    $players !== $members || !in_array($s['mode'] ?? null, ['majority', 'unanimity'], true) ||
                        !in_array($s['phase'] ?? null, ['initial', 'discussion', 'agreed', 'closed'], true)
                ) {
                    $valid = false;
                }
                foreach (['initial', 'current'] as $field) {
                    $votes = $s[$field] ?? null;
                    if (!is_array($votes)) {
                        $valid = false;
                        continue;
                    }
                    $v = self::ids(array_keys($votes));
                    $actors += $v;
                    if ($v !== $players) {
                        $valid = false;
                    }
                }
                $terminal = in_array($s['phase'] ?? null, ['agreed', 'closed'], true);
            } catch (\JsonException | \UnexpectedValueException | \TypeError $e) {
                $valid = false;
            }
            $classify('round', $r->numgame, $actors, $terminal, $valid);
        }
        $rs = $DB->get_recordset('mmogame_am_arg_roster', $scope, 'id ASC', 'id,numgame,rosterstate');
        try {
            foreach ($rs as $r) {
                $actors = [];
                $valid = true;
                $terminal = false;
                try {
                    $s = json_decode($r->rosterstate, true, 512, JSON_THROW_ON_ERROR);
                    [$origin, $stations] = self::roster_ids($s['origin'] ?? null);
                    $actors += $origin;
                    [$now, $nowstations] = self::roster_ids($s['current'] ?? null);
                    $actors += $now;
                    $phase = $s['phase'] ?? null;
                    if (
                        $origin !== $now || $stations !== $nowstations || !in_array(
                            $phase,
                            ['enrolling', 'initial', 'matched', 'relocated', 'collaborative', 'collaborative_complete',
                            'initial_cancelled'],
                            true
                        )
                    ) {
                        $valid = false;
                    }
                    $initial = $s['initial'] ?? null;
                    if (!is_array($initial)) {
                        $valid = false;
                    } else {
                        $v = self::ids(array_keys($initial));
                        $actors += $v; if (array_diff_key($v, $origin)) {
                            $valid = false;
                        }
                    }
                    // Terminal label only. Full report/phase2 consistency must still be verified by existing validators.
                    $terminal = in_array($phase, ['collaborative_complete', 'initial_cancelled'], true);
                    if ($terminal && !isset($s['phase1'])) {
                        $valid = false;
                    }
                } catch (\JsonException | \UnexpectedValueException | \TypeError $e) {
                    $valid = false;
                }
                $classify('roster', $r->numgame, $actors, $terminal, $valid);
            }
        } finally {
            $rs->close();
        }
        return ['containers' => $counts, 'preflight_blockers' => $preflight['blockers'],
            'disposition' => 'retain_pending_controller_review', 'deletion_permitted' => false];
    }
}
