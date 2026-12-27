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
 * Library of functions and constants for submodule Quiz
 *
 * @package    mmogametype_quiz
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Given an ID of an instance of this module, this function will permanently delete the instance and any data that depends on it.
 *
 * @param int $mmogameid (id of the module instance)
 * @throws dml_exception
 */
function mmogametype_quiz_delete_instance(int $mmogameid): void {
    global $DB;

    $a = ['mmogame_quiz_attempts'];
    foreach ($a as $table) {
        $DB->delete_records_select($table, 'mmogameid=?', [$mmogameid]);
    }
}

/**
 * Actual implementation of the reset course functionality, delete all the game responses for course $data->courseid.
 *
 * @param object $data (the data submitted from the reset course).
 * @param string $ids (id of all mmogame that have to be deleted).
 * @throws coding_exception
 * @throws dml_exception
 */
function mmogametype_quiz_reset_userdata(object $data, string $ids): void {
    global $DB;

    $a = ['mmogame_quiz_attempts', 'mmogame_aa_grades'];

    [$insql, $inparams] = $DB->get_in_or_equal(explode(',', $ids));

    if (!empty($data->reset_mmogame_all)) {
        foreach ($a as $table) {
            $DB->delete_records_select($table, "mmogameid $insql", $inparams);
        }
    }

    if (!empty($data->reset_mmogame_deleted_course)) {
        foreach ($a as $table) {
            // The activity ID is a non-null primary key. Include null orphan IDs explicitly.
            $DB->delete_records_select($table, 'mmogameid IS NULL OR mmogameid NOT IN (SELECT id FROM {mmogame})');
        }
    }
}

/**
 * Return the modes that this sub-plugin implements.
 *
 * @return array (mode => name)
 * @throws coding_exception
 */
function mmogametype_quiz_get_modes(): array {
    return array_map(static fn($mode) => $mode->name, (new \mmogametype_quiz\local\provider())->modes());
}

/**
 * New menu entry called IRT
 *
 * @param settings_navigation $settings
 * @param navigation_node $mmogamenode
 * @return void
 * @throws \core\exception\moodle_exception
 * @throws coding_exception
 * @throws dml_exception
 */
function mmogametype_quiz_extend_settings_navigation(settings_navigation $settings, navigation_node $mmogamenode): void {
    global $DB;

    $cm = $settings->get_page()->cm;
    $context = $cm->context;
    if (!has_capability('mod/mmogame:viewreports', $context)) {
        return;
    }

    $game = $DB->get_record('mmogame', ['id' => $cm->instance], 'id,type,mode,qbank');
    if (
        $game && $game->type === 'quiz' && $game->qbank === 'moodlequestion' &&
        in_array($game->mode, ['alone', 'aduel', 'split'], true) &&
        (groups_get_activity_groupmode($cm) == NOGROUPS || has_capability('moodle/site:accessallgroups', $context))
    ) {
        $url = new moodle_url('/mod/mmogame/irt.php', ['id' => $cm->id]);
        $mmogamenode->add_node(
            navigation_node::create(
                'IRT',
                $url,
                navigation_node::TYPE_SETTING,
                null,
                'mmogame_irt',
                new pix_icon('i/report', '')
            )
        );
    }
}

/**
 * Reads data from Database.
 *
 * @param \mod_mmogame\local\mmogame $mmogame
 * @param context $context
 * @param ?array $responses
 * @param ?array $mapqueries
 * @param ?array $mapusers
 * @param string $safewhere
 * @param array $filterparams
 * @return array
 * @throws coding_exception
 * @throws dml_exception
 */
function mmogametype_quiz_irt_read(
    \mod_mmogame\local\mmogame $mmogame,
    context $context,
    ?array &$responses,
    ?array &$mapqueries,
    ?array &$mapusers,
    string $safewhere = '',
    array $filterparams = []
): array {
    global $DB;

    $responses = [];

    $sql = "SELECT a.id, a.mmogameid, a.numgame, a.auserid, a.queryid, qv.questionid,
        a.iscorrect, i.difficulty, g.theta
        FROM  {mmogame_quiz_attempts} a
        JOIN {mmogame_aa_users} u ON u.id = a.auserid AND u.mmogameid = a.mmogameid
        JOIN {question_bank_entries} qbe ON qbe.id = a.queryid
        JOIN {question_versions} qv ON qbe.id=qv.questionbankentryid
        LEFT JOIN {mmogame_as_irt} i ON i.mmogameid=a.mmogameid AND i.numgame=a.numgame AND i.queryid=a.queryid
        LEFT JOIN {mmogame_aa_grades} g ON g.mmogameid=a.mmogameid AND g.numgame=a.numgame AND g.auserid=a.auserid
        WHERE
        a.timeanswer > 0
        AND qv.version = (
                SELECT MAX(subqv.version)
                FROM {question_versions} subqv
                WHERE subqv.questionbankentryid = qv.questionbankentryid
            )";

    // A user filter can narrow, but must never replace, the activity and period boundary.
    $sql .= ' AND a.mmogameid=? AND a.numgame=?';
    $params = [$mmogame->get_id(), $mmogame->get_numgame()];
    if ($safewhere !== '') {
        $sql .= " AND ($safewhere)";
        $params = array_merge($params, $filterparams);
    }

    $sql .= " ORDER BY a.mmogameid, a.numgame, a.auserid, a.queryid, a.id";
    $recs = $DB->get_records_sql($sql, $params);

    $mapqueries = [];
    $mapusers = [];

    // Batch prefetch all needed questions (single query, avoids JOIN and N+1).
    $questionids = [];
    foreach ($recs as $rec) {
        $questionids[$rec->questionid] = true;
    }
    $questions = empty($questionids)
        ? []
        : $DB->get_records_list(
            'question',
            'id',
            array_keys($questionids),
            '',
            'id,name,questiontext,questiontextformat'
        );

    foreach ($recs as $rec) {
        if (!array_key_exists($rec->queryid, $mapqueries)) {
            $q = $questions[$rec->questionid] ?? null;

            $infoq = new stdClass();
            $position = $infoq->position = count($mapqueries);
            $infoq->queryid = $rec->queryid;
            $infoq->name = $q->name ?? '';
            $infoq->b_online = $rec->difficulty;

            // Safely format question text with context.
            $rawtext = $q->questiontext ?? '';
            $rawfmt  = $q->questiontextformat ?? FORMAT_HTML;
            $infoq->querytext = html_to_text(format_text($rawtext, $rawfmt, ['context' => $context]), 0, false);

            $mapqueries[$rec->queryid] = $infoq;
        } else {
            $position = $mapqueries[$rec->queryid]->position;
        }

        $key = "{$rec->mmogameid}_{$rec->numgame}_{$rec->auserid}";
        if (array_key_exists($key, $mapusers)) {
            $info = $mapusers[$key];
        } else {
            $info = new stdClass();
            $info->position = count($mapusers); // Assign stable 0-based position.
            $info->mmogameid = $rec->mmogameid;
            $info->numgame = $rec->numgame;
            $info->auserid = $rec->auserid;
            $info->theta_online = $rec->theta;
            $info->corrects = $info->wrongs = $info->count = 0;
            $info->first = [];
            $mapusers[$key] = $info;
        }

        if (!array_key_exists($position, $info->first)) {
            $value = $rec->iscorrect === null ? null : (int)$rec->iscorrect;
            $info->first[$position] = in_array($value, [0, 1], true) ? $value : null;

            if ($value === 0) {
                $info->wrongs++;
                $info->count++;
            } else if ($value === 1) {
                $info->corrects++;
                $info->count++;
            }
        }
    }

    $numitems = count($mapqueries);
    $empty = [];
    for ($i = 0; $i < $numitems; $i++) {
        $empty[] = null;
    }
    foreach ($mapusers as $info) {
        $a = $empty;
        foreach ($info->first as $position => $value) {
            $a[$position] = $value;
        }
        $responses[] = $a;
    }

    return $mapusers;
}

/**
 * Shows controls spesific to each game.
 *
 * @param object $mform
 * @return void
 * @throws coding_exception
 */
function mmogametype_quiz_definition(object $mform): void {
    (new \mmogametype_quiz\local\provider())->define_form($mform);
}

/**
 * set_data for mod_form
 *
 * @param mixed $defaultvalues
 * @return void
 */
function mmogametype_quiz_set_data(mixed $defaultvalues): void {
    if (is_object($defaultvalues)) {
        (new \mmogametype_quiz\local\provider())->set_defaults($defaultvalues);
    }
}

/**
 * data_preprocessing for mod_form
 *
 * @param mixed $defaultvalues
 * @return void
 */
function mmogametype_quiz_data_preprocessing(mixed &$defaultvalues): void {
}
