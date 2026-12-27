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

namespace mmogametype_anagram\local;

use mod_mmogame\local\mode\mmogame_mode_aduel;
use stdClass;

/**
 * A recorded round and its asynchronous replay share exactly the same boards.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogametype_anagram_aduel extends mmogametype_anagram {
    /** @var bool Each side commits one answer per word. */
    protected const RETRY = false;

    /** @var bool Polling never claims a new opponent. */
    protected const EXPLICIT_ROUND = true;

    /** @var string Shared Moodle duel store. */
    private const PAIRS = 'mmogame_am_aduel_pairs';

    /**
     * Match a completed challenge or make one available for a future opponent.
     *
     * @param int[] $selected Questions selected if there is no available challenge.
     * @param int $number Next personal attempt number.
     */
    protected function open_round(array $selected, int $number): void {
        // A new player may accept an existing challenge immediately, including on the first visit.
        $pair = $this->match_challenge();
        if ($pair) {
            foreach ($this->round_attempts($pair->id, $pair->auserid1) as $source) {
                $this->insert_puzzle($source->queryid, $pair->id, $source->numqueryround, $number++, $source->layout);
            }
            return;
        }
        $pair = mmogame_mode_aduel::get_aduel_new($this);
        $position = 0;
        foreach ($selected as $queryid) {
            $this->insert_puzzle($queryid, $pair->id, ++$position, $number++);
        }
    }

    /**
     * Claim the closest valid challenge from the oldest five, under the parent activity lock.
     *
     * @return stdClass|null
     */
    private function match_challenge(): ?stdClass {
        $pairs = $this->db->get_records_select(
            self::PAIRS,
            'mmogameid = ? AND numgame = ? AND auserid1 <> ? AND isclosed1 = 1 AND isclosed2 = 0 AND auserid2 IS NULL',
            [$this->get_id(), $this->get_numgame(), $this->auserid],
            'id',
            '*',
            0,
            5
        );
        $grade = $this->get_rgrade($this->auserid);
        $field = $this->selection->get_field_rankvalue1();
        $rank = (float)$grade->$field;
        uasort($pairs, static fn($a, $b) => abs($a->rankvalue1 - $rank) <=> abs($b->rankvalue1 - $rank));
        foreach ($pairs as $pair) {
            if (!$this->can_replay($this->round_attempts($pair->id, $pair->auserid1))) {
                $this->retire($pair->id);
                continue;
            }
            $this->db->update_record(self::PAIRS, [
                'id' => $pair->id,
                'auserid2' => $this->auserid,
                'timestart2' => time(),
            ]);
            if ($grade->countalone > 0) {
                $this->db->update_record('mmogame_aa_grades', ['id' => $grade->id, 'countalone' => --$grade->countalone]);
            }
            return $pair;
        }
        return null;
    }

    /**
     * Return a single side of a round, limited to this activity and period.
     *
     * @param int $pairid Pair identifier.
     * @param int $actorid Player identifier.
     * @return array
     */
    private function round_attempts(int $pairid, int $actorid): array {
        return $this->db->get_records_select(
            self::get_table_attempts(),
            'mmogameid = ? AND numgame = ? AND numteam = ? AND auserid = ?',
            [$this->get_id(), $this->get_numgame(), $pairid, $actorid],
            'numqueryround, id'
        );
    }

    /**
     * Only complete, version-matched rounds may be replayed.
     *
     * @param array $rows First player's attempts.
     * @return bool
     */
    private function can_replay(array $rows): bool {
        if (!$rows || count($rows) > self::BATCH_SIZE) {
            return false;
        }
        $position = 0;
        foreach ($rows as $source) {
            $word = $this->words[$source->queryid] ?? null;
            $layout = json_decode((string)$source->layout);
            if (
                !$source->timeanswer || !$word || (int)$source->numqueryround !== ++$position ||
                ($layout->version ?? null) !== $word->version || !is_array($layout->letters ?? null)
            ) {
                return false;
            }
            $expected = $word->letters;
            sort($expected);
            sort($layout->letters);
            if ($expected !== $layout->letters) {
                return false;
            }
        }
        return true;
    }

    /**
     * Retire a pair without counting it as a completed contest. Preserve answered attempts.
     *
     * @param int $pairid Identifier of a pair obtained under the activity lock.
     */
    private function retire(int $pairid): void {
        $this->db->update_record(self::PAIRS, [
            'id' => $pairid, 'isclosed1' => 1, 'isclosed2' => 1, 'timeclose' => 0,
        ]);
        $this->db->delete_records_select(
            self::get_table_attempts(),
            'mmogameid = ? AND numgame = ? AND numteam = ? AND timeanswer = 0',
            [$this->get_id(), $this->get_numgame(), $pairid]
        );
    }

    /**
     * Cancel the whole contest if a pending question has changed.
     *
     * @param stdClass $attempt Outdated puzzle.
     * @return bool
     */
    protected function retire_obsolete_round(stdClass $attempt): bool {
        $pair = $this->current_pair($attempt->numteam);
        if ($pair) {
            $this->retire($pair->id);
        }
        return $pair !== null;
    }

    /**
     * Retrieve a contest belonging to the current player only.
     *
     * @param int $id Pair identifier.
     * @return stdClass|null
     */
    private function current_pair(int $id): ?stdClass {
        return $this->db->get_record_select(
            self::PAIRS,
            'mmogameid = ? AND numgame = ? AND id = ? AND (auserid1 = ? OR auserid2 = ?)',
            [$this->get_id(), $this->get_numgame(), $id, $this->auserid, $this->auserid]
        );
    }

    /**
     * Award one additional point to the sole solver after the second submission.
     * The pair lock and the consumed attempt key prevent duplicate awards.
     *
     * @param stdClass $attempt Just-graded attempt.
     * @param stdClass $grade Updated grade.
     * @param bool $correct Whether this player solved the word.
     * @param array $player Feedback for this player only.
     */
    protected function finish_move(stdClass $attempt, stdClass $grade, bool $correct, array &$player): void {
        $pair = $this->current_pair($attempt->numteam);
        if (!$pair || $pair->isclosed2) {
            throw new \invalid_parameter_exception('Inactive duel');
        }
        if ((int)$pair->auserid1 === (int)$this->auserid) {
            if (!$this->pending()) {
                mmogame_mode_aduel::close_user1($this, $pair->id, $grade);
            }
            return;
        }
        $other = $this->db->get_record_select(
            self::get_table_attempts(),
            'mmogameid = ? AND numgame = ? AND numteam = ? AND auserid = ? AND numqueryround = ?
                AND queryid = ? AND timeanswer > 0',
            [$this->get_id(), $this->get_numgame(), $pair->id, $pair->auserid1, $attempt->numqueryround, $attempt->queryid]
        );
        if (!$other || !$pair->isclosed1 || $other->layout !== $attempt->layout) {
            throw new \invalid_parameter_exception('No matching challenge');
        }
        if ($correct !== (bool)$other->iscorrect) {
            $winner = $correct ? $attempt : $other;
            $this->db->update_record(self::get_table_attempts(), ['id' => $winner->id, 'grade' => 2]);
            $this->qbank->update_grades($winner->auserid, 1, 0, ['timemodified' => time()]);
            if ($correct) {
                $player['result'] = 'bonus';
            }
        }
        if (!$this->pending()) {
            $this->db->update_record(self::PAIRS, ['id' => $pair->id, 'isclosed2' => 1, 'timeclose' => time()]);
        }
    }

    /**
     * Compute the two scores, withholding opponent results for all unplayed positions.
     *
     * @param stdClass $pair Current or previously completed contest.
     * @return array
     */
    private function scores(stdClass $pair): array {
        $first = (int)$pair->auserid1 === (int)$this->auserid;
        $otherid = $first ? (int)$pair->auserid2 : (int)$pair->auserid1;
        $matched = $otherid && (!$first || $pair->isclosed2);
        $mine = $this->round_attempts($pair->id, $this->auserid);
        $played = array_filter($mine, static fn($row) => $row->timeanswer > 0);
        $other = -1;
        $avatar = '';
        if ($matched) {
            $positions = array_column($played, 'numqueryround');
            $other = 0;
            foreach ($this->round_attempts($pair->id, $otherid) as $row) {
                if ($row->timeanswer && in_array($row->numqueryround, $positions, true)) {
                    $other += (int)$row->grade;
                }
            }
            $avatar = $this->get_avatar_info($otherid, false)->avatar ?? '';
        }
        return [
            'total' => count($mine),
            'done' => count($played),
            'mine' => (int)array_sum(array_column($played, 'grade')),
            'other' => $other,
            'avatar' => $avatar,
        ];
    }

    /**
     * A returning challenger can see the outcome even while playing another round.
     *
     * @param array $player Player response.
     */
    protected function describe_round(array &$player): void {
        $rows = $this->db->get_records_select(
            self::get_table_attempts(),
            'mmogameid = ? AND numgame = ? AND auserid = ?',
            [$this->get_id(), $this->get_numgame(), $this->auserid],
            'id DESC',
            'id,numteam',
            0,
            1
        );
        $pair = $rows ? $this->current_pair(reset($rows)->numteam) : null;
        if ($pair && (!$pair->isclosed2 || $pair->timeclose)) {
            $player['duel'] = $this->scores($pair);
        }
        $latest = $this->db->get_records_select(
            self::PAIRS,
            'mmogameid = ? AND numgame = ? AND (auserid1 = ? OR auserid2 = ?) AND isclosed2 = 1 AND timeclose > 0',
            [$this->get_id(), $this->get_numgame(), $this->auserid, $this->auserid],
            'timeclose DESC, id DESC',
            '*',
            0,
            1
        );
        if ($latest && (int)reset($latest)->id !== (int)($pair->id ?? 0)) {
            $player['recent'] = $this->scores(reset($latest));
        }
    }
}
