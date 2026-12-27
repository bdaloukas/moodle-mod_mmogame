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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Heuristic question selection implementation for MMOGame.
 *
 * @package    mod_mmogame
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame\local\selection;

/**
 * Selects questions using rule-based ranking and usage statistics.
 */
class mmogame_selection_heuristic extends mmogame_selection {
    /** @var array Primary ranking order shared by database and snapshot selectors. */
    public const RANK_ORDER = ['serialcorrects' => 1, 'countused' => 1, 'countcorrect' => 1, 'timeerror' => 1,
        'randkey' => 1];

    /**
     * * Get queries.
     *
     * @param array $ids
     * @param int $count
     * @param int $numattempt
     * @return array
     */
    public function get_queries(array $ids, int $count, int $numattempt): array {
        $mmogame = $this->get_mmogame();
        $db = $this->mmogame->get_db();
        $mmogameid = $mmogame->get_id();
        $auser = $mmogame->get_auser();
        $numgame = $mmogame->get_numgame();
        $this->check_stats($auser, $ids);

        $sortnum = 1;
        $sort1 = self::rank_sql(self::RANK_ORDER);
        $sort2 = 'serialcorrects, countused, countcorrect, timeerror, nextattempt, randkey';
        $sort = 2 === $sortnum ? $sort2 : $sort1;
        $found = [];
        $recs = $db->get_records_select(
            'mmogame_aa_stats',
            'mmogameid=? AND numgame=? AND auserid=? AND nextattempt <= ?',
            [$mmogameid, $numgame, $auser->id, $numattempt],
            $sort,
            'id,queryid',
            0,
            2 * $count
        );
        foreach ($recs as $rec) {
            $found[$rec->queryid] = $rec->queryid;
        }
        if (count($found) < $count) {
            $recs = $db->get_records_select(
                'mmogame_aa_stats',
                'mmogameid=? AND numgame=? AND auserid=?',
                [$mmogameid, $numgame, $auser->id],
                $sort,
                'id,queryid',
                0,
                $count - count($found)
            );
            foreach ($recs as $rec) {
                $found[$rec->queryid] = $rec->queryid;
            }
        }

        return self::balance_categories($found, $count);
    }

    /**
     * Create missing records in mmogame_as_heuristic
     *
     * @param int $queryid
     * @param bool $iscorrect
     */
    public function update_stats(int $queryid, bool $iscorrect) {
        $mmogame = $this->mmogame;
        $db = $mmogame->get_db();
        $rgame = $mmogame->get_rgame();

        $rec = $db->get_record_select(
            'mmogame_as_heuristic',
            'mmogameid=? AND numgame=? AND queryid=?',
            [$rgame->id, $rgame->numgame, $queryid]
        );
        if ($rec !== null) {
            $a = ['id' => $rec->id, 'countused' => ++$rec->countused];
            if ($iscorrect) {
                $a['countcorrect'] = ++$rec->countcorrect;
            }
            // Percent of wrong answers.
            $a['percent'] = ($rec->countused - $rec->countcorrect) / $rec->countused;
            $db->update_record(
                'mmogame_as_heuristic',
                $a
            );
        } else {
            $a = [
                'mmogameid' => $rgame->id,
                'numgame' => $rgame->numgame,
                'queryid' => $queryid,
                'countcorrect' => $iscorrect ? 1 : 0,
                'countused' => 1,
                'percent' => $iscorrect ? 0 : 1,
            ];
            $db->insert_record('mmogame_as_heuristic', $a);
        }
    }

    /**
     * Computes how to wait before reshowing one query
     *
     * @param int $queryid
     * @param int $iscorrect
     * @return int
     */
    public function compute_addnextattempt(int $queryid, int $iscorrect): int {
        return self::repeat_delay((bool)$iscorrect);
    }

    /**
     * Delay before the next presentation, also used by session-local pair practice.
     *
     * @param bool $correct Whether the answer was correct.
     * @return int Number of attempts before eligibility.
     */
    public static function repeat_delay(bool $correct): int {
        return $correct ? 10 : 5;
    }

    /**
     * Computes the ranking of query $queryid
     *
     * @param int $queryid
     * @return ?int
     */
    public function get_rankquery(int $queryid): ?int {
        return $this->get_rankquery_table('mmogame_as_heuristic', 'percent', $queryid);
    }

    /**
     * Called before updating field countqueries in table mmogame_aa_states
     *
     * @param array $ids
     * @return void
     */
    protected function before_repair_state(array $ids) {
        $mmogame = $this->mmogame;
        $numgame = $mmogame->get_numgame();
        $db = $mmogame->get_db();

        $mapids = [];
        foreach ($ids as $queryid => $categoryid) {
            $mapids[$queryid] = $queryid;
        }

        $recs = $db->get_records_select(
            'mmogame_as_heuristic',
            'mmogameid=? AND numgame=?',
            [$mmogame->get_id(), $numgame],
            '',
            'id,queryid,isvalid'
        );
        // 1. Deletes records from mmogame_aa_stats belonging to the invalid queries.
        foreach ($recs as $rec) {
            $queryid = $rec->queryid;
            if (!array_key_exists($queryid, $mapids)) {
                if ($rec->isvalid !== 0) {
                    $db->update_record('mmogame_as_heuristic', ['id' => $rec->id, 'isvalid' => 0]);
                }
                continue;
            }

            unset($mapids[$queryid]);
            if ($rec->isvalid === 0) {
                $db->update_record('mmogame_as_heuristic', ['id' => $rec->id, 'isvalid' => 1]);
            }
        }

        // 2. Insert new records mmogame_aa_stats.
        foreach ($mapids as $queryid) {
            $db->insert_record(
                'mmogame_as_heuristic',
                [
                    'mmogameid' => $mmogame->get_id(),
                    'numgame' => $numgame,
                    'queryid' => $queryid,
                    'isvalid' => 1,
                ]
            );
        }
    }
}
