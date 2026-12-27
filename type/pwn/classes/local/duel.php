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

namespace mmogametype_pwn\local;

/**
 * Asynchronous challenges matched under the same game lock as board creation.
 *
 * @package mmogametype_pwn
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class duel {
    /**
     * Find the oldest unclaimed opponent who completed a round.
     * @param array $scope Period and actor.
     */
    public static function take(array $scope): ?array {
        global $DB;
        $sql = 'SELECT a.id, a.layout
                  FROM {mmogame_pwn_boards} a
                 WHERE a.mmogameid = ? AND a.numgame = ? AND a.auserid <> ?
                   AND a.roundid = a.id AND a.timeanswer > 0
                   AND NOT EXISTS (SELECT 1 FROM {mmogame_pwn_boards} b
                                    WHERE b.mmogameid = a.mmogameid AND b.numgame = a.numgame
                                      AND b.roundid = a.id AND b.id <> a.id)
              ORDER BY a.timeanswer, a.id';
        $args = [$scope['mmogameid'], $scope['numgame'], $scope['auserid']];
        $rows = $DB->get_records_sql($sql, $args, 0, 1);
        $candidate = reset($rows);
        if (!$candidate) {
            return null;
        }
        $seed = json_decode($candidate->layout, true, 16, JSON_THROW_ON_ERROR)['seed'];
        return [(int)$seed, (int)$candidate->id];
    }

    /**
     * Project only settled scores, without credentials or rival identity.
     * @param array $scope Period and actor.
     */
    public static function summary(array $scope): array {
        global $DB;
        $rows = $DB->get_records(provider::TABLE, $scope, 'numattempt DESC', 'id, roundid, timeanswer', 0, 1);
        $current = reset($rows);
        $status = 'duelnew';
        if ($current) {
            $status = $current->timeanswer ? 'duelwait' : ($current->roundid == $current->id ? 'duelnew' : 'duelplay');
            if (
                $current->timeanswer && $DB->count_records_select(
                    provider::TABLE,
                    'mmogameid = ? AND numgame = ? AND roundid = ? AND timeanswer > 0',
                    [$scope['mmogameid'], $scope['numgame'], $current->roundid]
                ) === 2
            ) {
                $status = '';
            }
        }
        $sql = 'SELECT a.id, a.numattempt, a.lost, a.steps, a.grade,
                       b.lost AS rivallost, b.steps AS rivalsteps, b.grade AS rivalgrade
                  FROM {mmogame_pwn_boards} a
                  JOIN {mmogame_pwn_boards} b ON a.mmogameid = b.mmogameid AND a.numgame = b.numgame
                       AND a.roundid = b.roundid AND a.auserid <> b.auserid
                 WHERE a.mmogameid = ? AND a.numgame = ? AND a.auserid = ? AND a.roundid > 0
                       AND a.timeanswer > 0 AND b.timeanswer > 0
              ORDER BY CASE WHEN b.timeanswer > a.timeanswer THEN b.timeanswer ELSE a.timeanswer END DESC, a.id DESC';
        $rows = $DB->get_records_sql($sql, [$scope['mmogameid'], $scope['numgame'], $scope['auserid']], 0, 1);
        if ($last = reset($rows)) {
            $mine = (int)$last->grade;
            $rival = (int)$last->rivalgrade;
            $a = [$mine, -(int)$last->lost];
            $b = [$rival, -(int)$last->rivallost];
            $outcome = $a === $b ? 'draw' : ($a > $b ? 'won' : 'lost');
            return compact('status', 'mine', 'rival', 'outcome') + ['number' => (int)$last->numattempt];
        }
        return ['status' => $status];
    }
}
