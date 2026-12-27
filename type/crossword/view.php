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
 * Teacher controls for Crossword. Loaded by the parent view page.
 *
 * @package mmogametype_crossword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mmogametype_crossword\local\grid;
use mmogametype_crossword\local\provider;
use mmogametype_crossword\local\teacher;
use mmogametype_crossword\local\word_bank;
use mod_mmogame\event\course_module_viewed;

global $DB, $PAGE, $OUTPUT, $course, $cm, $mmogame;
require_login($course, true, $cm);
$context = \core\context\module::instance($cm->id);
require_capability('mod/mmogame:manage', $context);
$view = new moodle_url('/mod/mmogame/view.php', ['id' => $cm->id]);
$PAGE->set_url($view);
$record = $mmogame->get_rgame();
$period = $mmogame->get_numgame();
if (!empty($_POST)) {
    require_sesskey();
    teacher::apply((int)$cm->id, required_param('control', PARAM_ALPHANUM), required_param('period', PARAM_INT));
    redirect($view);
}
course_module_viewed::viewed($record, $context)->trigger();
$PAGE->set_title(format_string($record->name));
$PAGE->set_heading(format_string($course->fullname));
$label = static fn(string $id) => get_string($id, provider::COMPONENT);
$bank = word_bank::load($record);
$words = array_map(static fn($item) => $item['word'], $bank);
$scope = ['mmogameid' => $record->id, 'numgame' => $period];
$started = $DB->count_records(provider::TABLE, $scope);
$finished = $started - $DB->count_records(provider::TABLE, $scope + ['timeanswer' => 0]);
$teamplay = $record->mode === 'cooperative';
if ($teamplay) {
    // Each shared grid has one row per direction.
    $started = intdiv($started, 2);
    $finished = intdiv($finished, 2);
}
echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($record->name));
echo $OUTPUT->heading($label('mode_' . $record->mode), 3);
if ($record->mode !== 'split') {
    echo html_writer::tag('p', $label('intro_' . $record->mode));
}
if (empty($record->enabled)) {
    echo $OUTPUT->notification($label('disabled'), 'warning');
}
if (!grid::build($words, 2)) {
    echo $OUTPUT->notification($label('emptybank'), 'warning');
}
$table = new html_table();
$table->data = [
    [$label('period'), $period],
    [$label('state'), $label('state' . $mmogame->get_state())],
    [$label('available'), count($words)],
    [$label('boards'), $started],
    [$label('finished'), $finished],
];
echo html_writer::table($table);
echo html_writer::start_tag('form', ['method' => 'post', 'action' => $view->out(false), 'class' => 'mb-3']);
foreach (['id' => $cm->id, 'sesskey' => sesskey(), 'period' => $period] as $name => $value) {
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
}
foreach (['prevnumgame', 'state0', 'state1', 'state2', 'nextnumgame'] as $action) {
    $attributes = ['type' => 'submit', 'name' => 'control', 'value' => $action, 'class' => 'btn btn-secondary me-2 mb-2'];
    if ($action === 'state' . $mmogame->get_state() || ($action === 'prevnumgame' && $period <= 1)) {
        $attributes['disabled'] = 'disabled';
    } else if ($action === 'state1') {
        $attributes['class'] = 'btn btn-primary me-2 mb-2';
    }
    echo html_writer::tag('button', $label($action), $attributes);
}
echo html_writer::end_tag('form');
if (!empty($record->enabled)) {
    $url = new moodle_url('/mod/mmogame/gate.php', ['id' => $cm->id, 'pin' => $record->pin]);
    echo html_writer::div(html_writer::link($url, $label('playlink'), ['target' => '_blank', 'rel' => 'noopener']), 'mb-2');
    echo html_writer::tag('code', s($url->out(false)));
}
$sql = 'SELECT g.id, g.grade, u.instanceid, u.splitnum, a.directory, a.filename
          FROM {mmogame_aa_grades} g
          JOIN {mmogame_aa_users} u ON u.id = g.auserid AND u.mmogameid = g.mmogameid
     LEFT JOIN {mmogame_aa_avatars} a ON a.id = g.avatarid
         WHERE g.mmogameid = ? AND g.numgame = ?
      ORDER BY g.grade DESC, g.id';
$rows = $DB->get_records_sql($sql, [$record->id, $period]);
if ($rows) {
    $table = new html_table();
    if ($teamplay) {
        $table->head = [$label('team'), $label('across'), $label('down'), $label('teamscore')];
    } else {
        $table->head = [$label('rank'), $label('player'), $label('points')];
    }
    $teams = [];
    $previous = null;
    $position = 0;
    foreach ($rows as $row) {
        $position++;
        if ($previous !== $row->grade) {
            $rank = $position;
            $previous = $row->grade;
        }
        $avatar = html_writer::empty_tag('img', [
            'src' => 'assets/avatars/' . $row->directory . '/' . $row->filename,
            'width' => 38, 'height' => 38, 'alt' => $row->filename,
        ]);
        if ($teamplay) {
            $teams[$row->instanceid] ??= ['', '', 0];
            $teams[$row->instanceid][(int)$row->splitnum] = $avatar . ' ' . (int)$row->grade;
            $teams[$row->instanceid][2] += (int)$row->grade;
        } else {
            $table->data[] = [$rank, $avatar . ' ' . $label('player') . ' ' . ((int)$row->splitnum + 1), (int)$row->grade];
        }
    }
    if ($teamplay) {
        ksort($teams);
        foreach (array_values($teams) as $index => $team) {
            $table->data[] = array_merge([$index + 1], $team);
        }
    }
    echo html_writer::table($table);
}
echo $OUTPUT->footer();
