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

use stdClass;

/**
 * Teacher-paced common word. State 0 = lobby, 1 = guessing, 2 = reveal.
 */
class mmogametype_hangman_step extends mmogametype_hangman {
    /**
     * Read the teacher-controlled round for the current period.
     * @return \stdClass|false
     */
    public function round() {
        global $DB;
        return $DB->get_record(self::ROUNDS, $this->scope() + ['roundnum' => (int)$this->rstate->param1]);
    }

    /**
     * Open at most one attempt per player for the current teacher round.
     *
     * @return stdClass|null
     */
    protected function current(): ?stdClass {
        global $DB;
        $round = $this->round();
        if (!$round) {
            return null;
        }
        $scope = $this->scope() + ['numteam' => $round->id, 'auserid' => $this->auserid];
        $row = $DB->get_record(self::ATTEMPTS, $scope);
        if (!$row && !$round->timeclose) {
            $next = $this->compute_next_numattempt(self::ATTEMPTS, $this->auserid);
            $this->insert_words([$round], $next, $round->id);
            $row = $DB->get_record(self::ATTEMPTS, $scope);
        }
        return $row ?: null;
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
        parent::append_json($ret, $attempt, $subcommand);
        $ret['round'] = (int)$this->rstate->param1;
        return $attempt;
    }

    /**
     * Apply a teacher action to the expected round.
     *
     * @param string $action Requested operation.
     * @param int $round Round shown to the teacher.
     */
    public function teacher(string $action, int $round): void {
        global $DB;
        if ($round !== (int)$this->rstate->param1) {
            return;
        }
        if ($action === 'close' && $this->get_state() === 1) {
            $current = $this->round();
            if (!$current || $current->timeclose) {
                return;
            }
            $now = time();
            $DB->set_field(self::ROUNDS, 'timeclose', $now, ['id' => $current->id]);
            $open = $DB->get_records(self::ATTEMPTS, $this->scope() + ['numteam' => $current->id, 'timeanswer' => 0]);
            foreach ($open as $row) {
                $row->timeclose = $now;
                $row->timeanswer = $now;
                $this->save($row);
            }
            $this->update_state(2);
            return;
        }
        if (!(($action === 'start' && $this->get_state() === 0) || ($action === 'next' && $this->get_state() === 2))) {
            return;
        }
        $pool = $this->word_pool();
        if (!$pool) {
            throw new \moodle_exception('emptybank', 'mmogametype_hangman');
        }
        $history = count($pool) < 2 ? [] : $DB->get_records(
            self::ROUNDS,
            $this->scope(),
            'roundnum DESC',
            'id,queryid',
            0,
            count($pool) - 1
        );
        foreach ($history as $past) {
            if (count($pool) > 1) {
                unset($pool[$past->queryid]);
            }
        }
        $word = $pool[array_rand($pool)];
        $DB->insert_record(self::ROUNDS, $this->scope() + ['roundnum' => $round + 1, 'queryid' => $word->queryid,
            'definition' => $word->definition, 'concept' => $word->concept, 'lang' => $word->lang, 'timestart' => time()]);
        $this->rstate->param1 = $round + 1;
        $DB->set_field('mmogame_aa_states', 'param1', $round + 1, ['id' => $this->rstate->id]);
        $this->update_state(1);
    }
}
