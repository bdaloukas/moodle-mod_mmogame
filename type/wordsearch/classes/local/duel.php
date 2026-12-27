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

namespace mmogametype_wordsearch\local;

use stdClass;

/**
 * An asynchronous pairing is two linked attempts, scoped to a single activity and period.
 * All changes are made under the parent game lock and the play transaction.
 *
 * @package mmogametype_wordsearch
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class duel {
    /**
     * Pick a finished, unclaimed challenge by another player. Ignore retired question versions.
     * @param array $scope Validated activity, period and actor.
     * @param array $pool Live bank.
     * @return array|null Template and the round identifier.
     */
    public static function take(array $scope, array $pool): ?array {
        global $DB;
        $sql = 'SELECT a.id, a.layout
                  FROM {mmogame_wordsearch_attempts} a
                 WHERE a.mmogameid = ? AND a.numgame = ? AND a.auserid <> ?
                   AND a.roundid = a.id AND a.timeanswer > 0
                   AND NOT EXISTS (SELECT 1 FROM {mmogame_wordsearch_attempts} b
                                    WHERE b.mmogameid = a.mmogameid AND b.numgame = a.numgame
                                      AND b.roundid = a.id AND b.id <> a.id)
              ORDER BY a.timeanswer, a.id';
        $rows = $DB->get_recordset_sql($sql, [$scope['mmogameid'], $scope['numgame'], $scope['auserid']]);
        try {
            foreach ($rows as $candidate) {
                $layout = json_decode($candidate->layout, true, 16, JSON_THROW_ON_ERROR);
                if (!puzzle::valid($layout, $pool)) {
                    continue;
                }
                foreach ($layout['targets'] as &$target) {
                    if (isset($target['placed'])) {
                        [$target['start'], $target['end']] = $target['placed'];
                    }
                    unset($target['placed']);
                    $target['resolved'] = '';
                    $target['time'] = 0;
                }
                unset($target);
                return [$layout, (int)$candidate->id];
            }
        } finally {
            $rows->close();
        }
        return null;
    }

    /**
     * Award exclusive-word points on the sole transition that finishes the challenger.
     * @param mmogametype_wordsearch_split $game Locked game.
     * @param stdClass $board Second player's completed board.
     * @param array $layout Solved board.
     */
    public static function settle(mmogametype_wordsearch_split $game, stdClass $board, array $layout): void {
        global $DB;
        if ((int)$board->roundid === (int)$board->id) {
            return;
        }
        $first = $DB->get_record(provider::TABLE, [
            'id' => $board->roundid, 'roundid' => $board->roundid,
            'mmogameid' => $game->get_id(), 'numgame' => $game->get_numgame(),
        ], '*', MUST_EXIST);
        $source = json_decode($first->layout, true, 16, JSON_THROW_ON_ERROR);
        if (
            !$first->timeanswer || $first->auserid === $board->auserid || $first->bonus || $board->bonus ||
            $source['cells'] !== $layout['cells'] ||
            array_column($source['targets'], 'id') !== array_column($layout['targets'], 'id')
        ) {
            throw new \LogicException('Mismatched WordSearch duel');
        }
        foreach ($source['targets'] as $i => $item) {
            $a = $item['resolved'] === 'found';
            $b = $layout['targets'][$i]['resolved'] === 'found';
            $first->bonus += (int)($a && !$b);
            $board->bonus += (int)($b && !$a);
        }
        foreach ([$first, $board] as $entry) {
            if ($entry->bonus) {
                $DB->set_field(provider::TABLE, 'bonus', $entry->bonus, ['id' => $entry->id]);
                $game->get_qbank()->update_grades((int)$entry->auserid, (int)$entry->bonus, 0, ['timemodified' => time()]);
            }
        }
    }

    /**
     * Return only public scores. The last result follows the player onto their next board.
     * @param array $scope Activity, period and actor.
     */
    public static function summary(array $scope): array {
        global $DB;
        $rows = $DB->get_records(provider::TABLE, $scope, 'numattempt DESC', 'id, roundid, timeanswer', 0, 1);
        $current = reset($rows);
        $status = 'duelnew';
        if ($current) {
            $status = $current->timeanswer ? 'duelwait' : ($current->roundid == $current->id ? 'duelnew' : 'duelplay');
        }
        $sql = 'SELECT a.id, a.numattempt, a.grade, a.bonus, b.grade + b.bonus AS rival
                  FROM {mmogame_wordsearch_attempts} a
                  JOIN {mmogame_wordsearch_attempts} b ON a.mmogameid = b.mmogameid AND a.numgame = b.numgame
                       AND a.roundid = b.roundid AND a.auserid <> b.auserid
                 WHERE a.mmogameid = ? AND a.numgame = ? AND a.auserid = ? AND a.roundid > 0
                       AND a.timeanswer > 0 AND b.timeanswer > 0
              ORDER BY CASE WHEN a.timeanswer > b.timeanswer THEN a.timeanswer ELSE b.timeanswer END DESC,
                       a.numattempt DESC, b.id DESC';
        $rows = $DB->get_records_sql($sql, [$scope['mmogameid'], $scope['numgame'], $scope['auserid']], 0, 1);
        if ($last = reset($rows)) {
            if ($current && $current->timeanswer) {
                // Older challenges can be completed while the player is already on a later puzzle.
                if ($current->id == $last->id || $current->id != $current->roundid) {
                    $status = '';
                } else {
                    $opponent = 'mmogameid = ? AND numgame = ? AND roundid = ? AND auserid <> ? AND timeanswer > 0';
                    $args = [$scope['mmogameid'], $scope['numgame'], $current->roundid, $scope['auserid']];
                    if ($DB->record_exists_select(provider::TABLE, $opponent, $args)) {
                        $status = '';
                    }
                }
            }
            return [
                'status' => $status,
                'number' => (int)$last->numattempt,
                'score' => (int)$last->grade + (int)$last->bonus,
                'bonus' => (int)$last->bonus,
                'rival' => (int)$last->rival,
            ];
        }
        return ['status' => $status];
    }
}
