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

namespace mmogametype_snakes\local;

/**
 * Asynchronous challenges matched under the same game lock as board creation.
 *
 * @package mmogametype_snakes
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class duel {
    /**
     * Find the oldest unclaimed opponent whose deck can still be played.
     * @param array $scope Period and actor.
     * @param array $pool Current questions.
     */
    public static function take(array $scope, array $pool): ?array {
        global $DB;
        $sql = 'SELECT a.id, a.layout
                  FROM {mmogame_snakes_boards} a
                 WHERE a.mmogameid = ? AND a.numgame = ? AND a.auserid <> ?
                   AND a.roundid = a.id AND a.timeanswer > 0
                   AND NOT EXISTS (SELECT 1 FROM {mmogame_snakes_boards} b
                                    WHERE b.mmogameid = a.mmogameid AND b.numgame = a.numgame
                                      AND b.roundid = a.id AND b.id <> a.id)
              ORDER BY a.timeanswer, a.id';
        $rows = $DB->get_recordset_sql($sql, [$scope['mmogameid'], $scope['numgame'], $scope['auserid']]);
        try {
            foreach ($rows as $candidate) {
                $plan = json_decode($candidate->layout, true, 16, JSON_THROW_ON_ERROR)['plan'];
                if (round_rules::valid($plan, $pool)) {
                    return [$plan, (int)$candidate->id];
                }
            }
        } finally {
            $rows->close();
        }
        return null;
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
        $sql = 'SELECT a.id, a.numattempt, a.square, a.steps, a.grade, a.layout, b.layout AS rivallayout,
                       b.square AS rivalpos, b.steps AS rivalsteps, b.grade AS rivalgrade
                  FROM {mmogame_snakes_boards} a
                  JOIN {mmogame_snakes_boards} b ON a.mmogameid = b.mmogameid AND a.numgame = b.numgame
                       AND a.roundid = b.roundid AND a.auserid <> b.auserid
                 WHERE a.mmogameid = ? AND a.numgame = ? AND a.auserid = ? AND a.roundid > 0
                       AND a.timeanswer > 0 AND b.timeanswer > 0
              ORDER BY CASE WHEN b.timeanswer > a.timeanswer THEN b.timeanswer ELSE a.timeanswer END DESC, a.id DESC';
        $rows = $DB->get_records_sql($sql, [$scope['mmogameid'], $scope['numgame'], $scope['auserid']], 0, 1);
        if ($last = reset($rows)) {
            $mine = ['square' => (int)$last->square, 'steps' => (int)$last->steps, 'score' => (int)$last->grade];
            $rival = ['square' => (int)$last->rivalpos, 'steps' => (int)$last->rivalsteps, 'score' => (int)$last->rivalgrade];
            $places = round_rules::places([
                $mine + ['move' => json_decode($last->layout, true, 16, JSON_THROW_ON_ERROR)['move']],
                $rival + ['move' => json_decode($last->rivallayout, true, 16, JSON_THROW_ON_ERROR)['move']],
            ]);
            $outcome = $places[0] === $places[1] ? 'draw' : ($places[0] === 1 ? 'won' : 'lost');
            return compact('status', 'mine', 'rival', 'outcome') + ['number' => (int)$last->numattempt];
        }
        return ['status' => $status];
    }
}
