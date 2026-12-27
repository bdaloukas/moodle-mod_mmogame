<?php
// This file is part of Moodle - https://moodle.org/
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

/**
 * Hangman for Octopus Learning Games.
 *
 * @package mmogametype_hangman
 * @copyright 2026 Vasilis Daloukas
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mmogametype_hangman\local;

use mod_mmogame\local\mode\mmogame_mode_aduel;
use stdClass;

/**
 * Asynchronous four-word duel. The first player can move on immediately.
 */
class mmogametype_hangman_aduel extends mmogametype_hangman {
    /**
     * Match an eligible completed duel, or start a fresh four-word set.
     *
     * @param int $next Ordinal of the first new attempt.
     */
    protected function batch(int $next): void {
        global $DB;
        $rankfield = $this->selection->get_field_rankvalue1();
        $rank = (float)$this->get_rgrade($this->auserid, true)->$rankfield;
        // Match a completed set, excluding the other seat of this account and device.
        $sql = "SELECT p.id, p.auserid1, ABS(p.rankvalue1 - ?) AS distance
                  FROM {mmogame_am_aduel_pairs} p
                  JOIN {mmogame_aa_users} u ON u.id = p.auserid1
                  JOIN {mmogame_hangman_attempts} a ON a.numteam = p.id AND a.auserid = p.auserid1
                       AND a.mmogameid = p.mmogameid AND a.numgame = p.numgame AND a.positionnum = 1
                 WHERE p.mmogameid = ? AND p.numgame = ? AND p.isclosed1 = 1 AND p.isclosed2 = 0
                   AND p.auserid2 IS NULL AND a.devicehash <> ? AND p.auserid1 <> ?
                   AND NOT (u.kind = ? AND u.instanceid = ?)
              ORDER BY distance, p.id";
        $pairs = $DB->get_records_sql($sql, [$rank, $this->get_id(), $this->get_numgame(), $this->devicehash,
            $this->auserid, $this->auser->kind, $this->auser->instanceid], 0, 1);
        if ($pairs) {
            $pair = reset($pairs);
            $words = $DB->get_records(self::ATTEMPTS, $this->scope() +
                ['numteam' => $pair->id, 'auserid' => $pair->auserid1], 'positionnum');
            if (count($words) === rules::BATCH) {
                $DB->update_record(self::PAIRS, ['id' => $pair->id, 'auserid2' => $this->auserid, 'timestart2' => time()]);
                $this->insert_words($words, $next, $pair->id);
                return;
            }
        }
        $words = $this->select_words($next);
        if (count($words) === rules::BATCH) {
            $pair = mmogame_mode_aduel::get_aduel_new($this);
            $this->insert_words($words, $next, $pair->id);
        }
    }

    /**
     * Look up the finished opposing attempt for the same word.
     *
     * @param stdClass $row Attempt state.
     * @return \stdClass|false
     */
    private function opponent(stdClass $row) {
        global $DB;
        return $DB->get_record_select(
            self::ATTEMPTS,
            'mmogameid = ? AND numgame = ? AND numteam = ? AND positionnum = ? AND auserid <> ? AND timeanswer > 0',
            [$this->get_id(), $this->get_numgame(), $row->numteam, $row->positionnum, $row->auserid]
        );
    }

    /**
     * Close the pair or credit the winning player once for each word.
     *
     * @param stdClass $row Attempt state.
     */
    protected function after_score(stdClass $row): void {
        global $DB;
        $pair = $DB->get_record(self::PAIRS, $this->scope() + ['id' => $row->numteam]);
        if (!$pair) {
            return;
        }
        $last = (int)$row->positionnum === rules::BATCH;
        if ((int)$pair->auserid1 === $this->auserid) {
            if ($last) {
                mmogame_mode_aduel::close_user1($this, $pair->id, $this->get_rgrade($this->auserid));
            }
            return;
        }
        $first = $this->opponent($row);
        if ($first && !$first->bonus && !$row->bonus) {
            $row->bonus = rules::bonus((int)$row->score, (int)$first->score);
            $first->bonus = rules::bonus((int)$first->score, (int)$row->score);
            foreach ([$row, $first] as $entry) {
                if ($entry->bonus) {
                    $DB->set_field(self::ATTEMPTS, 'bonus', $entry->bonus, ['id' => $entry->id]);
                    $this->qbank->update_grades($entry->auserid, $entry->bonus, 0, ['timemodified' => time()]);
                }
            }
        }
        if ($last) {
            $DB->update_record(self::PAIRS, ['id' => $pair->id, 'isclosed2' => 1, 'timeclose' => time()]);
        }
    }

    /**
     * Append only the fields visible to the current player.
     *
     * @param array $ret Response being built.
     * @param stdClass|null $attempt Active word, if available.
     * @param string $subcommand Optional legacy command.
     * @return stdClass|null
     */
    public function append_json(array &$ret, ?stdClass $attempt, string $subcommand = ''): ?stdClass {
        global $DB;
        parent::append_json($ret, $attempt, $subcommand);
        if ($attempt) {
            $totals = $DB->get_record_sql(
                'SELECT SUM(score + bonus) AS points
                   FROM {mmogame_hangman_attempts}
                  WHERE mmogameid = ? AND numgame = ? AND auserid = ? AND numteam = ?',
                [$this->get_id(), $this->get_numgame(), $this->auserid, $attempt->numteam]
            );
            $ret['duelpoints'] = (int)$totals->points;
            if ($attempt->timeanswer) {
                $other = $this->opponent($attempt);
                $ret['other'] = $other ? (int)$other->errors : null;
            }
        }
        return $attempt;
    }
}
