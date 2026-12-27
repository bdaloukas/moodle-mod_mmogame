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

use context;
use mod_mmogame\local\mmogame;
use stdClass;

/**
 * Per-period Anagram responses for the common IRT operator.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class irt_reader {
    /**
     * Read the first graded answer per player and entry, excluding unfinished races.
     *
     * @param mmogame $mmogame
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
    public static function read(
        mmogame $mmogame,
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
            FROM  {mmogame_anagram_attempts} a
            JOIN {mmogame_aa_users} u ON u.id = a.auserid AND u.mmogameid = a.mmogameid
            JOIN {question_bank_entries} qbe ON qbe.id = a.queryid
            JOIN {question_versions} qv ON qbe.id=qv.questionbankentryid
            LEFT JOIN {mmogame_as_irt} i ON i.mmogameid=a.mmogameid AND i.numgame=a.numgame AND i.queryid=a.queryid
            LEFT JOIN {mmogame_aa_grades} g ON g.mmogameid=a.mmogameid AND g.numgame=a.numgame AND g.auserid=a.auserid
            WHERE
            a.timeanswer > 0 AND a.iscorrect IS NOT NULL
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
}
