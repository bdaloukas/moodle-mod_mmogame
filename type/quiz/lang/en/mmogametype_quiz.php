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

/**
 * Strings for component 'game', language 'en', branch 'MOODLE_20_STABLE'
 *
 * Privacy storage inventory (stage 2G5D2).
 *
 * @package    mmogametype_quiz
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['aduel_state1'] = 'Playing the game';
$string['algorithm'] = 'Algorithm for selecting questions';
$string['alone_state1'] = 'Playing the game';
$string['idea'] = 'Idea';
$string['js_add_grade'] = 'Grades from last question';
$string['js_aduel_cut'] = 'It only shows two answers to choose from.';
$string['js_aduel_example1'] = 'The player answered incorrectly while his opponent answered correctly.';
$string['js_aduel_example2'] = 'The player has Rank 1 in the game with 14 points and a correct answer rate of 27%.';
$string['js_aduel_help'] = 'Each player initially answers 4 questions of increasing difficulty and earns 3 points if his answer is correct and loses 1 point for each wrong answer.<br>
Another player then answers the same questions.<br>
If only one of the two answered a question correctly, he gets an extra 3 points.';
$string['js_aduel_skip'] = 'Skips the question.';
$string['js_aduel_wait_opponent'] = 'Waiting to find an opponent.';
$string['js_aduel_wizard'] = 'It shows the correct answer but the player will earn 1 point less.';
$string['js_alone_help'] = 'For a question with n possible answers, a correct answer gives n−1 points, while a wrong answer deducts 1 point. For example, with 4 answers, a correct answer gives 3 points and a wrong answer deducts 1 point.';
$string['js_correct_answer'] = 'Correct answer';
$string['js_feedback_unavailable'] = 'Answer saved locally. Explanation unavailable; the game will retry saving the answer.';
$string['js_help_5050'] = 'Shows only 2 possible answers';
$string['js_help_skip'] = 'Skip the question';
$string['js_next_question'] = 'Next question';
$string['js_percent_opponent'] = "Opponent's percentage of correct answers";
$string['js_position_opponent'] = 'Opponent\'s position';
$string['js_quizsplit_help'] = 'Each player earns 3 points if his answer is correct and loses 1 point for each wrong answer.';
$string['js_ranking_order'] = 'Ranking order';
$string['js_wizard'] = 'Revealing the correct answer will cost you 1 mark';
$string['js_wrong_answer'] = 'Wrong answer';
$string['menulabel_irt'] = 'IRT';
$string['mode_aduel'] = 'Quiz - ADuel';
$string['mode_alone'] = 'Quiz - Alone';
$string['mode_split'] = 'Quiz - Split';
$string['pluginname'] = 'MMOGame Quiz';
$string['privacy:metadata:mmogame_quiz_attempt:iscorrect'] = 'iscorrect';
$string['privacy:metadata:mmogame_quiz_attempt:layout'] = 'layout';
$string['privacy:metadata:mmogame_quiz_attempt:numattempt'] = 'numattempt';
$string['privacy:metadata:mmogame_quiz_attempt:numteam'] = 'numteam';
$string['privacy:metadata:mmogame_quiz_attempt:queryid'] = 'queryid';
$string['privacy:metadata:mmogame_quiz_attempt:timeanswer'] = 'timeanswer';
$string['privacy:metadata:mmogame_quiz_attempt:timeclose'] = 'timeclose';
$string['privacy:metadata:mmogame_quiz_attempt:timestart'] = 'timestart';
$string['privacy:metadata:mmogame_quiz_attempt:useranswer'] = 'useranswer';
$string['privacy:metadata:mmogame_quiz_attempt:useranswerid'] = 'useranswerid';
$string['privacy:metadata:mmogame_quiz_attempts'] = 'Quiz attempts';
$string['privacy:metadata:storage:mmogame_quiz_attempts'] = 'Individual quiz responses, attempts, timing, grades and internal access keys.';
$string['privacy:metadata:storage:mmogame_quiz_attempts:attemptkey'] = 'Internal attempt access key (secret)';
$string['privacy:metadata:storage:mmogame_quiz_attempts:auserid'] = 'Logical player identifier';
$string['privacy:metadata:storage:mmogame_quiz_attempts:difficulty'] = 'Estimated question difficulty';
$string['privacy:metadata:storage:mmogame_quiz_attempts:grade'] = 'Recorded grade';
$string['privacy:metadata:storage:mmogame_quiz_attempts:id'] = 'Internal record identifier';
$string['privacy:metadata:storage:mmogame_quiz_attempts:iscorrect'] = 'Answer correctness indicator';
$string['privacy:metadata:storage:mmogame_quiz_attempts:layout'] = 'Question or answer layout';
$string['privacy:metadata:storage:mmogame_quiz_attempts:mmogameid'] = 'Activity instance identifier';
$string['privacy:metadata:storage:mmogame_quiz_attempts:numattempt'] = 'Attempt number';
$string['privacy:metadata:storage:mmogame_quiz_attempts:numgame'] = 'Game session number';
$string['privacy:metadata:storage:mmogame_quiz_attempts:numqueryround'] = 'Question position within round';
$string['privacy:metadata:storage:mmogame_quiz_attempts:numteam'] = 'Team or round number';
$string['privacy:metadata:storage:mmogame_quiz_attempts:queryid'] = 'Question reference';
$string['privacy:metadata:storage:mmogame_quiz_attempts:theta'] = 'Estimated ability';
$string['privacy:metadata:storage:mmogame_quiz_attempts:timeanswer'] = 'Answer time';
$string['privacy:metadata:storage:mmogame_quiz_attempts:timeclose'] = 'Closing time';
$string['privacy:metadata:storage:mmogame_quiz_attempts:timestart'] = 'Attempt start time';
$string['privacy:metadata:storage:mmogame_quiz_attempts:tools'] = 'Tools used during the attempt';
$string['privacy:metadata:storage:mmogame_quiz_attempts:useranswer'] = 'Stored player answer text';
$string['privacy:metadata:storage:mmogame_quiz_attempts:useranswerid'] = 'Player selected answer identifier';
$string['report_overview'] = 'Quiz overview';
$string['showcorrect'] = 'Show correct answer';
$string['split_state1'] = 'Playing the game';
$string['split_state2'] = 'Show stats';
$string['state0'] = 'Wait to start';
$string['waittostart'] = 'Waiting for game to start';
