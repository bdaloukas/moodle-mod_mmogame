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
 * Base quiz game type implementation for MMOGame.
 *
 * @package    mmogametype_quiz
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mmogametype_quiz\local;

use mod_mmogame\local\mmogame;
use mod_mmogame\local\database\mmogame_database;
use stdClass;

/**
 * Identifier the state for "play"
 */
const MMOGAME_QUIZ_STATE_PLAY = 1;
/**
 * Identifier the button "skip"
 */
const MMOGAME_QUIZ_TOOL_SKIP = 2;
/**
 * Identifier the button "wizard"
 */
const MMOGAME_QUIZ_TOOL_WIZARD = 4;
/**
 * Identifier the button "cut"
 */
const MMOGAME_QUIZ_TOOL_5050 = 8;

/**
 * Provides shared quiz attempt table, scoring and cleanup helpers.
 */
abstract class mmogametype_quiz extends mmogame {
    /**
     * Return the name of table attempts.
     */
    public static function get_table_attempts(): string {
        return 'mmogame_quiz_attempts';
    }

    /**
     * Saves to array $ret information about the $attempt.
     *
     * @param array $ret            : Returns info about the current attempt.
     * @param ?stdClass $attempt    : The row of mmogame_quiz_attempts.
     * @param string $subcommand    : The subcommand eg tool1.
     * @return ?stdClass            : The array of json.
     */
    public function append_json(array &$ret, ?stdClass $attempt, string $subcommand = ''): ?stdClass {
        $auserid = $this->get_auserid();

        $info = $this->get_avatar_info($auserid);
        $ret['avatar'] = $info->avatar;
        $ret['nickname'] = $info->nickname;
        $ret['colors'] = implode(',', $info->colors);
        $ret['name'] = $this->rgame->name;
        $ret['state'] = $this->rstate->state;
        $ret['rank'] = $this->get_rank($info->grade, 'grade');
        $ret['grade'] = $info->grade;
        $ret['countmastered'] = $info->countmastered;
        $ret['rankmastered'] = $this->get_rank($info->countmastered, 'countmastered');
        $ret['countqueries'] = $this->get_rstate()->countqueries;

        if (null === $attempt) {
            $attempt = new stdClass();
            $attempt->id = 0;
            $attempt->timestart = 0;
            $attempt->timeclose = 0;
            $attempt->queryid = 0;
            $attempt->useranswer = '';
        }
        $ret['attemptkey'] = 0 !== $attempt->id ? $attempt->attemptkey : '';
        $recquery = null;
        if (0 !== $attempt->queryid) {
            $recquery = $this->get_qbank()->load_json($ret, '', $attempt->queryid, $attempt->layout, false);
        }
        $ret['rankquery'] = null !== $attempt->queryid ? $this->get_selection()->get_rankquery($attempt->queryid) : null;

        $ret['timestart'] = $attempt->timestart;
        $ret['timeclose'] = $attempt->timeclose;

        return $recquery;
    }

    /**
     * Returns negative-marking score for a multiple-choice answer.
     *
     * Correct answers return number_of_answers - 1.
     * Incorrect answers return -1.
     *
     * @param bool $iscorrect   : True if is correct answer.
     * @param stdClass $query   : The query record.
     * @return int
     */
    protected function get_score_query_negative(bool $iscorrect, stdClass $query): int {
        if (!$this->qbank->is_multichoice($query)) {
            return $iscorrect ? 1 : 0;
        }

        return $iscorrect ? count($query->answers) - 1 : -1;
    }

    /**
     * Deletes info for a given mmogame and auser
     *
     * @param mmogame_database $db  : The database.
     * @param stdClass $rgame       : The record of table mmogame.
     * @param ?int $auserid         : The user.
     */
    public static function delete_auser(mmogame_database $db, stdClass $rgame, ?int $auserid): void {
        $select = 'mmogameid=?';
        $params = [$rgame->id];

        if (null !== $auserid) {
            $select .= ' AND auserid=?';
            $params[] = $auserid;
        }

        $db->delete_records_select('mmogame_quiz_attempts', $select, $params);
    }
}
