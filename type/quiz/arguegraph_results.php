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
 * Authenticated teacher view of ArgueGraph results.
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
use mod_mmogame\local\mode\mmogame_arguegraph_results as Results;
use mmogametype_quiz\output\mmogame_arguegraph_report as Report;
use mod_mmogame\local\mode\mmogame_arguegraph_audit as Audit;
try {
    $params = Http::results_request($_SERVER, $CFG->wwwroot, $_GET, $_POST);
} catch (Throwable $e) {
    throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
}
$id = $params['id'];
$epoch = $params['epoch'];
$dataset = $params['dataset'];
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
if ($dataset !== null) {
    if (!confirm_sesskey($_POST['sesskey'])) {
        throw new moodle_exception('invalidsesskey', 'error');
    }
    require_sesskey();
}
$url = new moodle_url('/mod/mmogame/type/quiz/arguegraph_results.php', ['id' => $id, 'epoch' => $epoch]);
$posturl = new moodle_url('/mod/mmogame/type/quiz/arguegraph_results.php', ['id' => $id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_cacheable(false);
$PAGE->set_title(Strings::label('Session results'));
$PAGE->set_heading(format_string($course->fullname));
header('Cache-Control: no-store');
// Same-origin HTML POSTs must retain Origin for the strict CSRF boundary.
// Do not send referrer information to external origins.
header('Referrer-Policy: same-origin');
try {
    $report = Store::arguegraph_results((int)$game->id, $epoch, $dataset !== null);
    if ($dataset !== null) {
        $csv = Results::csv($report, $id, $dataset);
        if (headers_sent()) {
            throw new RuntimeException('Response already started');
        }
        if (!Audit::emit(Audit::export_event($context, (int)$game->id, $epoch, $dataset))) {
            header('X-MMOGAME-Audit: unavailable');
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="arguegraph-' . $id . '-' . $epoch . '-' . $dataset . '.csv"');
        echo $csv;
        exit;
    }
} catch (Throwable $e) {
    // Never return internal state, invalid CSV, or a success audit for a rejected export.
    if ($dataset !== null) {
        throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
    }
    $report = null;
}
$PAGE->requires->css('/mod/mmogame/type/quiz/styles.css');
echo $OUTPUT->header();
echo $OUTPUT->heading(Strings::label('Session results') . ' — ' . $epoch);
echo html_writer::div(html_writer::link(
    new moodle_url('/mod/mmogame/type/quiz/arguegraph_history.php', ['id' => $id]),
    Strings::label('Back to session history'),
    ['class' => 'btn btn-secondary mb-3']
), 'd-print-none');
if ($report === null) {
    echo $OUTPUT->notification(Strings::label('Session results unavailable.'), 'notifyproblem');
} else {
    echo html_writer::tag('p', s(Strings::label('Read-only report from the saved session.')));
    echo html_writer::tag('p', s(Strings::label('Current session: ') . $report['currentepoch'] . ' — ' . Strings::label('Phase: ')
        . Strings::enum_label('phase', $report['phase'])));
    $datasets = $report['phase'] === 'initial_cancelled' ? ['initial' => 'Initial responses CSV'] :
        ['players' => 'Players CSV', 'pairs' => 'Pairs CSV', 'questions' => 'Questions CSV', 'responses' => 'Responses CSV'];
    if (!empty($report['data']['practice'])) {
        $datasets['practice'] = 'Additional questions CSV';
    }
    echo html_writer::start_div('d-print-none d-flex flex-wrap gap-2');
    foreach ($datasets as $key => $label) {
        $fields = ['id' => $id, 'epoch' => $epoch, 'sesskey' => sesskey(), 'command' =>
            $key === 'initial' ? 'exportinitial' : 'export'];
        if ($key !== 'initial') {
            $fields['dataset'] = $key;
        }
        $form = '';
        foreach ($fields as $name => $value) {
            $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }
        $form .= html_writer::tag('button', s(Strings::label($label)), ['type' => 'submit', 'class' => 'btn btn-primary']);
        echo html_writer::tag('form', $form, ['method' => 'post', 'action' => $posturl->out(false), 'class' => 'mb-3']);
    }
    echo html_writer::end_div();
    echo html_writer::tag('p', s(Strings::label(
        'CSV exports use comma-separated UTF-8, origin-based player labels and frozen option positions. ' .
        'Treat them as pseudonymised research data.'
    )));
    if ($report['phase'] === 'initial_cancelled') {
        $d = $report['data'];
        echo $OUTPUT->notification(
            Strings::label(
                'Session cancelled before collaboration. Initial responses are preserved. No final scores are available.'
            ),
            'notifyinfo'
        );
        echo html_writer::tag('p', s(Strings::label('Enrolled / expected stations') . ': ' . $d['enrolledstations'] . '/'
            . $d['expectedstations'] . ' — ' . Strings::label('Questions') . ': ' . $d['questions']));
        $table = new html_table();
        $table->head = array_map(fn($x)=>s(Strings::label($x)), ['Player (origin)', 'Initial answers / expected', 'Initial']);
        $players = [];
        foreach ($d['rows'] as $row) {
            $p = $row['player'];
            $players[$p] ??= ['answered' => 0, 'correct' => 0];
            $players[$p]['answered'] += $row['initialanswered'];
            $players[$p]['correct'] += $row['initialcorrect'] ?? 0;
        }
        foreach ($players as $p => $v) {
            $table->data[] = [s($p), $v['answered'] . '/' . $d['questions'], $v['answered'] ? $v['correct'] . '/'
                . $v['answered'] : s(Strings::label('N/A'))];
        }
        if ($players) {
            echo html_writer::table($table);
        }
    } else {
        echo html_writer::start_div('mmogame-arguegraph-report');
        Report::render($report['data']);
        echo html_writer::end_div();
    }
    if ($epoch < $report['currentepoch']) {
        echo html_writer::start_div('d-print-none border rounded p-3 mt-4');
        echo $OUTPUT->heading(Strings::label('Delete saved session'), 3);
        echo html_writer::tag('p', s(Strings::label(
            'This permanently deletes the selected session responses, question snapshot and profiles. ' .
            'Export the results first. Station identities, Moodle logs and existing backups are not deleted.'
        )));
        $fields = ['id' => $id, 'epoch' => $epoch, 'currentepoch' => $report['currentepoch'],
            'sesskey' => sesskey(), 'command' => 'delete_session'];
        $form = '';
        foreach ($fields as $name => $value) {
            $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }
        $form .= html_writer::tag(
            'label',
            html_writer::empty_tag('input', ['type' => 'checkbox', 'name' => 'confirmdelete',
            'value' => '1', 'required' => 'required']) . ' ' .
                s(Strings::label('I confirm permanent deletion of session') . ' ' . $epoch),
            ['class' => 'd-block mb-2']
        );
        $form .= html_writer::tag('button', s(Strings::label('Delete saved session')), ['type' => 'submit',
            'class' => 'btn btn-danger']);
        echo html_writer::tag('form', $form, ['method' => 'post', 'action' => (new moodle_url(
            '/mod/mmogame/type/quiz/arguegraph_delete.php',
            ['id' => $id]
        ))->out(false)]);
        echo html_writer::end_div();
    }
}
echo $OUTPUT->footer();
