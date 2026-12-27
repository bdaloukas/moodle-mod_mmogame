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

/**
 * Authenticated teacher view of saved ArgueGraph sessions.
 *
 * @package mmogametype_quiz
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');
use mod_mmogame\local\mode\mmogame_collaborative_http as Http;
use mod_mmogame\local\mode\mmogame_arguegraph_browser as Browser;
use mod_mmogame\local\mode\mmogame_collaborative_guid as Guid;
use mod_mmogame\local\mode\mmogame_collaborative_store as Store;
use mod_mmogame\local\mode\mmogame_collaborative_strings as Strings;
try {
    $params = Http::history_request($_SERVER, $_GET, $_POST);
} catch (Throwable $e) {
    throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
}
$id = $params['id'];
$page = $params['page'];
$cm = get_coursemodule_from_id('mmogame', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
require_login($course, false, $cm);
$context = context_module::instance($id);
require_capability('mod/mmogame:view', $context);
require_capability('mod/mmogame:manage', $context);
if (isguestuser()) {
    throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
}
$game = $DB->get_record('mmogame', ['id' => $cm->instance, 'course' => $course->id], '*', MUST_EXIST);
try {
    Browser::require_game($game);
    Guid::activity($id, (int)$game->pin);
} catch (Throwable $e) {
    throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
}
$url = new moodle_url('/mod/mmogame/type/quiz/arguegraph_history.php', ['id' => $id, 'page' => $page]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_cacheable(false);
$PAGE->set_title(Strings::label('Session history'));
$PAGE->set_heading(format_string($course->fullname));
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$history = null;
try {
    $history = Store::arguegraph_history((int)$game->id, (int)$game->numgame, $page);
} catch (Throwable $e) {
    // Do not disclose corrupt snapshots or database details.
    $history = null;
}
echo $OUTPUT->header();
echo $OUTPUT->heading(Strings::label('Session history'));
echo html_writer::div(html_writer::link(
    new moodle_url('/mod/mmogame/type/quiz/arguegraph_teacher.php', ['id' => $id]),
    Strings::label('Back to teacher control'),
    ['class' => 'btn btn-secondary mb-3']
), 'd-print-none');
if ($history === null) {
    echo $OUTPUT->notification(Strings::label('Session history unavailable.'), 'notifyproblem');
} else {
    echo html_writer::tag('p', s(Strings::label(
        'Only saved session summaries are shown. Last modified is not the start or end time. No session ' .
        'is reopened or changed here.'
    )));
    echo html_writer::tag('p', s(Strings::label('Current session: ') . $history['currentepoch']));
    if (!$history['currentsaved']) {
        echo html_writer::tag('p', s(Strings::label('No roster has been saved for the current session.')));
    }
    echo html_writer::tag('p', s(Strings::label('Saved sessions: ') . $history['total']));
    if (!$history['sessions']) {
        echo html_writer::tag('p', s(Strings::label('No saved sessions.')));
    } else {
        $table = new html_table();
        $table->head = array_map(fn($label) => s(Strings::label($label)), ['Session number', 'Position relative to current',
            'Phase', 'Last modified', 'Enrolled / expected stations', 'Questions', 'Initial answers / expected', 'Unresolved',
                'Teacher stopped', 'Results']);
        foreach ($history['sessions'] as $row) {
            $relation = $row['epoch'] === $history['currentepoch'] ? 'Current' :
                ($row['epoch'] < $history['currentepoch'] ? 'Previous' : 'Higher than current');
            $results = '—';
            if (
                $row['epoch'] <= $history['currentepoch'] &&
                    in_array($row['phase'], ['collaborative_complete', 'initial_cancelled'], true)
            ) {
                $results = html_writer::link(new moodle_url(
                    '/mod/mmogame/type/quiz/arguegraph_results.php',
                    ['id' => $id, 'epoch' => $row['epoch']]
                ), Strings::label('View results'));
            }
            $table->data[] = [$row['epoch'], s(Strings::label($relation)), s(Strings::enum_label('phase', $row['phase'])),
                s(userdate($row['timemodified'])), $row['stations'] === null ? '—' : $row['enrolled'] . '/' . $row['stations'],
                $row['questions'] ?? '—', $row['answered'] === null ? '—' : $row['answered'] . '/' . $row['expectedanswers'],
                $row['unresolved'] ?? '—', $row['unresolved'] === null ? '—' : s(Strings::label(
                    $row['teacherstopped'] ? 'Yes' : 'No'
                )), $results];
        }
        echo html_writer::div(html_writer::table($table), 'table-responsive');
        if ($page > 0) {
            echo html_writer::link(
                new moodle_url('/mod/mmogame/type/quiz/arguegraph_history.php', ['id' => $id, 'page' => $page - 1]),
                Strings::label('Previous page'),
                ['class' => 'btn btn-secondary me-2']
            );
        }
        if ($page < $history['lastpage']) {
            echo html_writer::link(
                new moodle_url('/mod/mmogame/type/quiz/arguegraph_history.php', ['id' => $id, 'page' => $page + 1]),
                Strings::label('Next page'),
                ['class' => 'btn btn-secondary']
            );
        }
    }
}
echo $OUTPUT->footer();
