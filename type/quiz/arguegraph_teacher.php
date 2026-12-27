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
 * Authenticated teacher controls for managing an experimental ArgueGraph session.
 *
 * @package mmogametype_quiz
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');
use mod_mmogame\local\mode\mmogame_arguegraph_browser as Browser;
use mod_mmogame\local\mode\mmogame_collaborative_guid as Guid;
use mod_mmogame\local\mode\mmogame_arguegraph_matching as Matching;
use mod_mmogame\local\mode\mmogame_arguegraph_csv as Csv;
use mod_mmogame\local\mode\mmogame_collaborative_strings as Strings;
use mod_mmogame\local\mode\mmogame_collaborative_http as Http;
use mod_mmogame\local\mode\mmogame_arguegraph_audit as Audit;

// Reject action-bearing URLs and unsupported methods before loading the activity.
try {
    Http::teacher_request($_SERVER, $_GET);
} catch (Throwable $e) {
    throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
}
$id = required_param('id', PARAM_INT);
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
$url = new moodle_url('/mod/mmogame/type/quiz/arguegraph_teacher.php', ['id' => $id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_cacheable(false);
$PAGE->set_title(get_string('collaborationmode_arguegraph', 'mod_mmogame'));
$PAGE->set_heading(format_string($course->fullname));
header('Cache-Control: no-store');
// Same-origin HTML POSTs must retain Origin for the strict CSRF boundary.
// Do not send referrer information to external origins.
header('Referrer-Policy: same-origin');
$error = '';
$recovery = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        Http::teacher_post($_SERVER, $CFG->wwwroot, $_GET, $_POST);
    } catch (Throwable $e) {
        throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
    }
    if (!confirm_sesskey($_POST['sesskey'])) {
        throw new moodle_exception('invalidsesskey', 'error');
    }
    require_sesskey();
    $action = required_param('command', PARAM_ALPHA);
    try {
        if ($action === 'export' || $action === 'exportinitial') {
            $epoch = required_param('epoch', PARAM_INT);
            if ($action === 'exportinitial') {
                $dataset = 'initial';
                $csv = Csv::render_initial(Browser::teacher($game, 'exportinitial', ['epoch' => $epoch]), $id, $epoch);
            } else {
                $dataset = required_param('dataset', PARAM_ALPHA);
                $scores = Browser::teacher($game, 'export', ['epoch' => $epoch]);
                $csv = Csv::render($scores, $dataset, $id, $epoch);
            }
            if (headers_sent()) {
                throw new RuntimeException('Response already started');
            }
            $event = Audit::export_event($context, (int)$game->id, $epoch, $dataset);
            if (!Audit::emit($event)) {
                header('X-MMOGAME-Audit: unavailable');
            }
            header('Content-Type: text/csv; charset=UTF-8');
            header('X-Content-Type-Options: nosniff');
            header('Content-Disposition: attachment; filename="arguegraph-' . $id . '-' . $epoch . '-' . $dataset . '.csv"');
            echo $csv;
            exit;
        }
        $args = match ($action) {
            'configure' => ['stations' => required_param('stations', PARAM_INT),
                'questions' => required_param('questions', PARAM_INT), 'strategy' => required_param('strategy', PARAM_ALPHANUMEXT)],
            'abort' => ['revision' => required_param('revision', PARAM_INT), 'reason' => required_param('reason', PARAM_ALPHA)],
            'withdraw' => ['revision' => required_param('revision', PARAM_INT), 'station' => required_param('station', PARAM_INT),
                'seat' => required_param('seat', PARAM_INT)],
            'recover' => ['revision' => required_param('revision', PARAM_INT), 'station' => required_param('station', PARAM_INT)],
            'unresolved' => ['revision' => required_param('revision', PARAM_INT),
                'station' => required_param('station', PARAM_INT), 'entryid' => required_param('entryid', PARAM_INT)],
            'freeze', 'match', 'release', 'collaborate', 'stop', 'stoplatest', 'restart' => [
                'revision' => required_param('revision', PARAM_INT)],
            default => throw new LogicException('Invalid command'),
        };
        if ($action === 'unresolved' && optional_param('confirmunresolved', 0, PARAM_INT) !== 1) {
            throw new LogicException('Explicit confirmation required');
        }
        if (in_array($action, ['abort', 'withdraw'], true) && optional_param('confirmexception', 0, PARAM_INT) !== 1) {
            throw new LogicException('Explicit confirmation required');
        }
        if (in_array($action, ['stop', 'stoplatest'], true) && optional_param('confirmstop', 0, PARAM_INT) !== 1) {
            throw new LogicException('Explicit confirmation required');
        }
        if ($action === 'restart' && optional_param('confirmrestart', 0, PARAM_INT) !== 1) {
            throw new LogicException('Explicit confirmation required');
        }
        $args['epoch'] = required_param('epoch', PARAM_INT);
        if ($action === 'recover' && optional_param('confirmrecover', 0, PARAM_INT) !== 1) {
            throw new LogicException('Explicit confirmation required');
        }
        $outcome = Audit::change($context, $game, $action, $args);
        if (!$outcome['auditok']) {
            \core\notification::warning(get_string('arguegraphauditwarning', 'mod_mmogame'));
        }
        if ($action === 'recover') {
            $recovery = $outcome['result'];
        } else {
            redirect($url);
        }
    } catch (Throwable $e) {
        $error = Strings::label(
            'Request not completed. Check the number of eligible questions, station count, phase and current revision.'
        );
    }
}
// Reload the current pointer after a rejected stale form or concurrent restart.
$game = $DB->get_record('mmogame', ['id' => $cm->instance, 'course' => $course->id], '*', MUST_EXIST);
$state = Browser::teacher($game, 'status', ['epoch' => (int)$game->numgame]);
// All values from the phase-one projection are numeric or fixed enum values.
/**
 * Render a teacher command form with the activity, epoch and session key.
 *
 * @param moodle_url $url Target URL.
 * @param int $id Course module ID.
 * @param string $command Teacher command name.
 * @param string $content Additional rendered form controls.
 * @param string $label Submit button label.
 * @param int $epoch Game session number.
 * @return string Rendered HTML form.
 */
function mmogame_arg_form(moodle_url $url, int $id, string $command, string $content, string $label, int $epoch): string {
    return html_writer::tag(
        'form',
        html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $id]) .
        html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]) .
        html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'command', 'value' => $command]) .
        html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'epoch', 'value' => $epoch]) . $content .
        html_writer::tag('button', s($label), ['type' => 'submit', 'class' => 'btn btn-primary']),
        ['method' => 'post', 'action' => $url->out(false), 'class' => 'mb-3']
    );
}
$PAGE->requires->css('/mod/mmogame/type/quiz/styles.css');
echo $OUTPUT->header();
echo $OUTPUT->heading(Strings::label('ArgueGraph — teacher control'));
echo html_writer::tag('p', Strings::label(
    'Experimental individual answers, supervised relocation and collaborative answers. Final scores ' .
    'and local pair feedback are available only after all pairs finish. Use test participants only.'
));
if ($error !== '') {
    echo $OUTPUT->notification($error, 'notifyproblem');
}
echo html_writer::link($url, Strings::label('Refresh progress'), ['class' => 'btn btn-secondary mb-3']);
echo html_writer::div(html_writer::link(
    new moodle_url('/mod/mmogame/type/quiz/arguegraph_history.php', ['id' => $id]),
    Strings::label('Session history'),
    ['class' => 'btn btn-secondary mb-3']
), 'd-print-none');
if (has_capability('report/log:view', $context)) {
    echo html_writer::div(html_writer::link(
        new moodle_url('/report/log/index.php', [
        'id' => $course->id, 'modid' => $id, 'isactivitypage' => 1, 'chooselog' => 1]),
        get_string('arguegraphauditlogs', 'mod_mmogame'),
        ['class' => 'btn btn-secondary mb-3']
    ), 'd-print-none');
}
echo html_writer::tag('p', s(Strings::label('Current session: ') . (int)$game->numgame));
if ($state['phase'] === 'unconfigured') {
    $fields = html_writer::tag('label', Strings::label('Number of stations (two players each)'), ['for' => 'arg-stations']) .
        html_writer::empty_tag('input', ['id' => 'arg-stations', 'name' => 'stations', 'type' => 'number', 'min' => 2, 'max' => 100,
            'value' => 2, 'required' => 'required', 'class' => 'form-control mb-2']) .
        html_writer::tag(
            'label',
            Strings::label('Question mode (0 = teacher ends phase one; positive = legacy fixed count)'),
            ['for' => 'arg-questions']
        ) .
        html_writer::empty_tag('input', ['id' => 'arg-questions', 'name' => 'questions', 'type' => 'number', 'min' => 0,
            'max' => 100, 'value' => 0, 'required' => 'required', 'class' => 'form-control mb-2']) .
        html_writer::tag('label', Strings::label('Matching strategy'), ['for' => 'arg-strategy']) .
        html_writer::select(
            [Matching::MIN_MOVES => Strings::label('Maximum disagreement, then minimum moves'),
            Matching::MAX_DISAGREEMENT => Strings::label('Maximum disagreement only')],
            'strategy',
            Matching::MIN_MOVES,
            false,
            ['id' => 'arg-strategy', 'class' => 'form-select mb-3']
        );
    echo mmogame_arg_form($url, $id, 'configure', $fields, Strings::label('Configure phase one'), (int)$game->numgame);
} else {
    $join = new moodle_url('/mod/mmogame/gate.php', ['id' => $id, 'pin' => $game->pin]);
    echo html_writer::tag('p', Strings::label(
        'Station entry link (use a separate browser profile or device identity for each station): '
    ) .
        html_writer::link($join, s($join->out(false)), ['rel' => 'noreferrer']), ['class' => 'd-print-none']);
    echo html_writer::tag('p', s(Strings::label('Phase: ') . Strings::enum_label('phase', $state['phase'])
        . Strings::label(' | Stations: ') . $state['enrolledstations'] . '/' . $state['expectedstations'] .
        Strings::label(' | Answers: ') . $state['answered'] . (!empty($state['flexible']) ? '' : '/' . $state['expectedanswers']
            . Strings::label(' | Completed players: ') . $state['completedplayers'] . '/' . (2 * $state['expectedstations']))));
    echo html_writer::tag('p', s(Strings::label('Strategy: ') . Strings::enum_label('strategy', $state['strategy'])));
    $table = new html_table();
    $table->head = [Strings::label('Station'), Strings::label('Left player'), Strings::label('Right player')];
    foreach ($state['stations'] as $station) {
        $table->data[] = [
            $station['number'],
            $station['answered'][0] . (!empty($state['flexible']) ? '' : '/' . $state['questions']),
            $station['answered'][1] . (!empty($state['flexible']) ? '' : '/' . $state['questions']),
        ];
    }
    echo html_writer::table($table);
    $rev = html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'revision', 'value' => $state['revision']]);
    if (in_array($state['phase'], ['collaborative_complete', 'initial_cancelled'], true)) {
        echo html_writer::start_div('d-print-none border rounded p-3 mb-3');
        echo $OUTPUT->heading(Strings::label('Start a new session'), 3);
        echo html_writer::tag('p', Strings::label(
            'Previous results remain available in Session history. Stations must reload and enrol again. The PIN stays the same.'
        ));
        $fields = $rev . html_writer::tag('label', html_writer::empty_tag(
            'input',
            ['type' => 'checkbox', 'name' => 'confirmrestart', 'value' => 1, 'required' => 'required']
        ) .
            Strings::label(' Confirm starting a new session.'), ['class' => 'd-block mb-2']);
        echo mmogame_arg_form($url, $id, 'restart', $fields, Strings::label('Start a new session'), (int)$game->numgame);
        echo html_writer::end_div();
    }
    if ($state['enrolledstations'] > 0) {
        echo html_writer::start_div('d-print-none border rounded p-3 mb-3');
        echo $OUTPUT->heading(Strings::label('Recover station access'), 3);
        echo html_writer::tag('p', Strings::label(
            'Use only for an existing station that lost its browser identity. Verify the station number in ' .
                'person. The old browser loses access only when the replacement redeems the code. Codes expire ' .
            'in ten minutes; issuing another code for the same station invalidates the previous unused code.'
        ));
        if ($recovery !== null) {
            echo html_writer::div(
                Strings::label('Station ') . (int)$recovery['station'] . Strings::label(' — one-use recovery code: ') .
                html_writer::tag('code', s($recovery['code'])) . Strings::label(
                    ' — keep private. Enter it on the replacement browser. Refreshing this page does not display the code again.'
                ),
                'alert alert-warning'
            );
        }
        $choices = [];
        foreach ($state['stations'] as $station) {
            $choices[$station['number']] = Strings::label('Station ') . $station['number'];
        }
        $fields = $rev . html_writer::tag('label', Strings::label('Station to recover'), ['for' => 'arg-recover-station']) .
            html_writer::select($choices, 'station', '', ['' => Strings::label('Choose station')], ['id' => 'arg-recover-station',
                'required' => 'required', 'class' => 'form-select mb-2']) .
            html_writer::tag(
                'label',
                html_writer::empty_tag('input', ['type' => 'checkbox', 'name' => 'confirmrecover',
                'value' => 1, 'required' => 'required']) .
                Strings::label(' I verified this station and intend to replace its browser credential.'),
                ['class' => 'd-block mb-2']
            );
        echo mmogame_arg_form($url, $id, 'recover', $fields, Strings::label('Issue recovery code'), (int)$game->numgame);
        echo html_writer::end_div();
    }
    if (in_array($state['phase'], ['enrolling', 'initial', 'matched', 'relocated'], true)) {
        echo html_writer::start_div('d-print-none border rounded p-3 mb-3');
        echo $OUTPUT->heading(Strings::label('Cancel session before collaboration'), 3);
        echo html_writer::tag('p', Strings::label(
            'This ends the entire session. All submitted initial answers are preserved, but no further ' .
                'matching or collaborative score will be produced. Use when a pupil leaves or time runs out. ' .
            'This cannot be undone.'
        ));
        $fields = $rev . html_writer::tag('label', Strings::label('Reason'), ['for' => 'arg-abort-reason']) .
            html_writer::select(
                ['time' => Strings::label('Time limit'), 'withdrawal' => Strings::label('Participant withdrawal'),
                'other' => Strings::label('Other interruption')],
                'reason',
                '',
                ['' => Strings::label('Choose reason')],
                ['id' => 'arg-abort-reason', 'class' => 'form-select mb-2',
                'required' => 'required']
            ) .
            html_writer::tag('label', html_writer::empty_tag('input', ['type' => 'checkbox', 'name' => 'confirmexception',
                'value' => 1, 'required' => 'required']) .
                Strings::label(' Confirm ending the entire session.'), ['class' => 'd-block mb-2']);
        echo mmogame_arg_form(
            $url,
            $id,
            'abort',
            $fields,
            Strings::label('Cancel session before collaboration'),
            (int)$game->numgame
        );
        echo html_writer::end_div();
    }
    if ($state['phase'] === 'initial_cancelled') {
        echo $OUTPUT->notification(
            Strings::label(
                'Session cancelled before collaboration. Initial responses are preserved. No final scores are available.'
            ),
            'notifyinfo'
        );
        echo html_writer::tag('p', s(Strings::label('Phase at cancellation: ') . Strings::enum_label(
            'phase',
            $state['termination']['phase']
        ) . Strings::label(' | Reason: ') . Strings::enum_label(
            'reason',
            $state['termination']['reason']
        )));
        echo html_writer::div(mmogame_arg_form(
            $url,
            $id,
            'exportinitial',
            '',
            Strings::label('Initial responses CSV'),
            (int)$game->numgame
        ), 'd-print-none');
    } else if ($state['phase'] === 'enrolling' && $state['enrolledstations'] === $state['expectedstations']) {
        echo mmogame_arg_form($url, $id, 'freeze', $rev, Strings::label('Start individual answers'), (int)$game->numgame);
    } else if ($state['phase'] === 'initial' && !empty($state['flexible'])) {
        echo html_writer::tag('p', Strings::label(
            'End individual answers whenever ready. Matching first maximises disagreements on shared ' .
            'answers, then the difference in correct-answer counts.'
        ));
        if ($state['canmatch']) {
            echo mmogame_arg_form(
                $url,
                $id,
                'match',
                $rev,
                Strings::label('End phase one and calculate new pairs'),
                (int)$game->numgame
            );
        } else {
            echo html_writer::tag('p', Strings::label(
                'At least one left and one right player must submit an answer before matching.'
            ));
        }
    } else if ($state['phase'] === 'initial' && $state['completedplayers'] === 2 * $state['expectedstations']) {
        echo mmogame_arg_form($url, $id, 'match', $rev, Strings::label('Calculate new pairs'), (int)$game->numgame);
    } else if (in_array($state['phase'], ['matched', 'relocated', 'collaborative', 'collaborative_complete'], true)) {
        echo html_writer::tag('p', s(Strings::label('Total disagreement: ') . $state['matching']['total_disagreement']
            . (isset($state['matching']['total_correct_gap']) ? Strings::label(' | Total correct-answer count difference: ')
            . $state['matching']['total_correct_gap'] : '') . Strings::label(' | Right-player moves: ')
            . $state['matching']['moves']));
        $moves = new html_table(); $moves->head = [Strings::label('Origin station (right player)'),
            Strings::label('Destination station')];
        foreach ($state['destinations'] as $i => $dest) {
            $moves->data[] = [$i + 1, $dest];
        }
        echo html_writer::table($moves);
        $relocation = $state['relocation'];
        $seats = new html_table();
        $seats->head = [Strings::label('Station'), Strings::label('Seating acknowledgement')];
        foreach ($relocation['confirmed'] as $i => $confirmed) {
            $seats->data[] = [$i + 1, $confirmed ? Strings::label('Confirmed') : Strings::label('Waiting')];
        }
        echo html_writer::tag(
            'p',
            s(Strings::label('Stations confirmed: ') . $relocation['count'] . '/' . $relocation['expected'])
        );
        echo html_writer::table($seats);
        if ($state['phase'] === 'matched') {
            echo html_writer::tag('p', Strings::label(
                'Check the actual seating in person, including stations whose right player stays. Each station ' .
                'must acknowledge its assigned pair.'
            ));
            if ($relocation['count'] === $relocation['expected']) {
                echo mmogame_arg_form(
                    $url,
                    $id,
                    'release',
                    $rev,
                    Strings::label('Verify seating and release new pairs'),
                    (int)$game->numgame
                );
            }
        } else if ($state['phase'] === 'relocated') {
            echo html_writer::tag('p', Strings::label('New pairs released. Current profiles follow the reassigned players.'));
            echo mmogame_arg_form(
                $url,
                $id,
                'collaborate',
                $rev,
                Strings::label('Start collaborative answers'),
                (int)$game->numgame
            );
        } else {
            $p = $state['phase2'];
            if (!empty($p['teacherstopped'])) {
                echo $OUTPUT->notification(Strings::label(
                    'Session ended early by the teacher. Remaining disagreements have no final answer.'
                ), 'notifyinfo');
            }
            echo html_writer::tag('p', s(Strings::label('Processed disagreements: ') . $p['completed'] . '/' . $p['required']
                . Strings::label(' | Agreements: ') . ($p['completed'] - $p['unresolved']) . Strings::label(' | Unresolved: ')
                . $p['unresolved'] . (!empty($p['teacherstopped']) ? Strings::label(' | Closed pairs: ') : Strings::label(
                    ' | Completed pairs: '
                )) . $p['completedstations'] . '/' . $state['expectedstations']));
            if ($state['phase'] === 'collaborative') {
                $fields = $rev . html_writer::tag(
                    'label',
                    html_writer::empty_tag(
                        'input',
                        ['type' => 'checkbox', 'name' => 'confirmstop', 'value' => 1, 'required' => 'required']
                    ) .
                    Strings::label(
                        ' Confirm ending collaboration now. All unanswered assigned questions remain unresolved; ' .
                        'existing agreements are preserved.'
                    ),
                    ['class' => 'me-2']
                );
                echo html_writer::div(mmogame_arg_form($url, $id, 'stoplatest', $fields, Strings::label(
                    'End collaboration and show results'
                ), (int)$game->numgame), 'd-print-none');
            }
            $discussion = new html_table();
            $discussion->head = [Strings::label('Station'), Strings::label('Agreements reached'),
                Strings::label('Initially agreed (skipped)'), Strings::label('Unresolved'),
                Strings::label('Additional questions'), Strings::label('Status')];
            foreach ($p['stations'] as $item) {
                if (!empty($item['withdrawnseat'])) {
                    $status = $item['withdrawnseat'] === 1 ? Strings::label('Closed — left player withdrew') :
                        Strings::label('Closed — right player withdrew');
                } else if ($item['stopped']) {
                    $status = Strings::label('Closed early');
                } else {
                    $status = $item['complete'] ? Strings::label('Complete') : Strings::label('Discussing');
                }
                $practice = isset($item['practice']) ? ($item['practice']['completed'] - $item['practice']['unresolved']) . '/' .
                    $item['practice']['required'] : '0/0';
                $discussion->data[] = [$item['number'], ($item['completed'] - $item['unresolved']) . '/' . $item['required'],
                    $item['skipped'], $item['unresolved'], $practice, $status];
            }
            echo html_writer::table($discussion);
            if ($state['phase'] === 'collaborative') {
                echo html_writer::tag(
                    'p',
                    Strings::label(
                        'Only use this action when a pair cannot reach agreement. No final answer will be recorded. ' .
                        'Completed ballots count; any pending vote is discarded. This cannot be undone. Refresh ' .
                        'progress before each action.'
                    ),
                    ['class' => 'd-print-none']
                );
                foreach ($p['stations'] as $item) {
                    if ($item['complete']) {
                        continue;
                    }
                    $number = $item['number'];
                    $fields = $rev . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'station',
                        'value' => $number]) .
                        html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'entryid', 'value' => $item['entryid']]) .
                        html_writer::tag(
                            'label',
                            html_writer::empty_tag('input', ['type' => 'checkbox',
                            'name' => 'confirmunresolved', 'value' => 1, 'required' => 'required']) .
                            Strings::label(' Confirm unresolved for station ') . $number . Strings::label(' (bank entry ')
                                . $item['entryid'] . Strings::label(', discussion attempt ') . $item['attempt'] . ')',
                            ['class' => 'me-2']
                        );
                    echo html_writer::div(mmogame_arg_form(
                        $url,
                        $id,
                        'unresolved',
                        $fields,
                        Strings::label('Close current question — station ') . $number,
                        (int)$game->numgame
                    ), 'd-print-none');
                    $withdrawfields = $rev . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'station',
                        'value' => $number]) .
                        html_writer::tag(
                            'label',
                            Strings::label('Departing current player — station ') . $number,
                            ['for' => 'arg-withdraw-' . $number]
                        ) .
                        html_writer::select(
                            [1 => Strings::label('Left player'), 2 => Strings::label('Right player')],
                            'seat',
                            '',
                            ['' => Strings::label('Choose seat')],
                            ['id' => 'arg-withdraw-' . $number, 'class' => 'form-select mb-2', 'required' => 'required']
                        ) .
                        html_writer::tag(
                            'label',
                            html_writer::empty_tag('input', ['type' => 'checkbox',
                            'name' => 'confirmexception', 'value' => 1, 'required' => 'required']) .
                            Strings::label(
                                ' Confirm player departure. Close this pair, preserve prior agreements, and leave remaining ' .
                                'disagreements unresolved.'
                            ),
                            ['class' => 'd-block mb-2']
                        );
                    echo html_writer::div(
                        mmogame_arg_form(
                            $url,
                            $id,
                            'withdraw',
                            $withdrawfields,
                            Strings::label('Close pair due to withdrawal — station ') . $number,
                            (int)$game->numgame
                        ),
                        'd-print-none border rounded p-2 mb-3'
                    );
                }
            }
            if ($state['phase'] === 'collaborative_complete') {
                try {
                    $scores = Browser::teacher($game, 'scores', ['epoch' => (int)$game->numgame]);
                    echo html_writer::start_div('mmogame-arguegraph-report');
                    echo $OUTPUT->heading(Strings::label('Final scores'), 3);
                    echo html_writer::start_div('d-print-none');
                    echo html_writer::start_div('d-flex flex-wrap gap-2');
                    $datasets = ['players' => Strings::label('Players CSV'), 'pairs' => Strings::label('Pairs CSV'),
                        'questions' => Strings::label('Questions CSV'), 'responses' => Strings::label('Responses CSV')];
                    if (!empty($scores['practice'])) {
                        $datasets['practice'] = Strings::label('Additional questions CSV');
                    }
                    foreach ($datasets as $dataset => $label) {
                        $field = html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'dataset', 'value' => $dataset]);
                        echo mmogame_arg_form($url, $id, 'export', $field, $label, (int)$game->numgame);
                    }
                    echo html_writer::end_div();
                    echo html_writer::tag('p', Strings::label(
                        'CSV exports use comma-separated UTF-8, origin-based player labels and frozen option positions. ' .
                        'Treat them as pseudonymised research data.'
                    ));
                    echo html_writer::end_div();
                    \mmogametype_quiz\output\mmogame_arguegraph_report::render($scores);
                    echo html_writer::end_div();
                } catch (Throwable $e) {
                    echo $OUTPUT->notification(Strings::label(
                        'Final scoring could not be calculated from the completed snapshot. No records changed.'
                    ), 'notifyproblem');
                }
            }
        }
    } else {
        echo html_writer::tag('p', Strings::label('Waiting for all stations or all individual responses. Refresh progress.'));
    }
}
echo $OUTPUT->footer();
