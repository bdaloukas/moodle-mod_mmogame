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
 * Syllable dashboard included by the parent after capability checks.
 *
 * @package mmogametype_syllable
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mmogametype_syllable\local\provider;
use mmogametype_syllable\local\teacher;
use mmogametype_syllable\local\word_bank;
use mod_mmogame\event\course_module_viewed;
use mod_mmogame\local\qbank\question_pool_access;

defined('MOODLE_INTERNAL') || die();

global $DB, $PAGE, $OUTPUT, $course, $cm, $mmogame;
require_login($course, false, $cm);
$context = \core\context\module::instance($cm->id);
require_capability('mod/mmogame:manage', $context);
$url = new moodle_url('/mod/mmogame/view.php', ['id' => $cm->id]);
$PAGE->set_url($url);
if (!empty($_POST)) {
    require_sesskey();
    teacher::apply((int)$cm->id, required_param('sylaction', PARAM_ALPHANUM), required_param('period', PARAM_INT));
    redirect($url);
}

$record = $mmogame->get_rgame();
course_module_viewed::viewed($record, $context)->trigger();
$period = $mmogame->get_numgame();
$state = $mmogame->get_state();
$pool = word_bank::load($record);
$available = count($pool);
$options = (new provider())->options($record, false);
$minimum = provider::minimum($record->mode, $options['seats']);
$playable = $available >= $minimum;
$gameurl = new moodle_url('/mod/mmogame/gate.php', ['id' => $cm->id, 'pin' => (int)$record->pin]);
$label = static fn(string $id): string => get_string($id, 'mmogametype_syllable');
$PAGE->set_title(format_string($record->name));
$PAGE->set_heading(format_string($course->fullname));
echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($record->name));
$title = $label('mode_' . $record->mode) . ' · ' . $label('period') . ' ' . $period;
echo $OUTPUT->heading($title . ' · ' . $label('state' . $state), 3);
if ($record->mode !== 'split') {
    echo html_writer::tag('p', s($label('intro_' . $record->mode)));
}
if (!$playable) {
    $message = $available ? $label('shortbank') . ' (' . $available . ' / ' . $minimum . ')' : $label('teacherempty');
    echo $OUTPUT->notification($message . ' ' . $label('sourcehelp'), 'warning');
}
echo html_writer::start_div('d-flex flex-wrap gap-2 mb-3');
foreach (['previousperiod', 'nextperiod', 'state0', 'state1', 'state2'] as $action) {
    if (($period === 1 && $action === 'previousperiod') || $action === 'state' . $state || (!$playable && $action === 'state1')) {
        continue;
    }
    $control = new moodle_url($url, ['sylaction' => $action, 'period' => $period]);
    echo $OUTPUT->single_button($control, $label($action), 'post');
}
echo html_writer::end_div();
$table = new html_table();
$scope = ['mmogameid' => $record->id, 'numgame' => $period];
$summary = $DB->get_record_sql(
    'SELECT COUNT(DISTINCT auserid) AS players, COUNT(1) AS attempts,
            SUM(CASE WHEN timeanswer > 0 THEN 1 ELSE 0 END) AS finished, SUM(grade) AS foundtotal, SUM(mistakes) AS mistakes
       FROM {mmogame_syllable_boards} WHERE mmogameid = ? AND numgame = ?',
    array_values($scope)
);
$table->data = [[$label('available'), $available]];
if (provider::grouped($record->mode)) {
    $table->data[] = [$label('groupseats'), $options['seats']];
    $linked = $DB->get_record_sql(
        'SELECT COUNT(1) AS total, SUM(CASE WHEN r.closed > 0 THEN 1 ELSE 0 END) AS closed
           FROM (SELECT roundid, MIN(timeanswer) AS closed
                   FROM {mmogame_syllable_boards}
                  WHERE mmogameid = ? AND numgame = ? GROUP BY roundid) r',
        array_values($scope)
    );
    $summary->attempts = (int)$linked->total;
    $summary->finished = (int)$linked->closed;
} else if ($record->mode === 'aduel') {
    $counts = $DB->get_record_sql(
        'SELECT SUM(CASE WHEN r.participants = 1 AND r.closed > 0 THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN r.participants = 2 AND r.closed > 0 THEN 1 ELSE 0 END) AS finished
           FROM (SELECT roundid, COUNT(1) AS participants, MIN(timeanswer) AS closed
                   FROM {mmogame_syllable_boards}
                  WHERE mmogameid = ? AND numgame = ? GROUP BY roundid) r',
        array_values($scope)
    );
    $table->data[] = [$label('pendingduels'), (int)$counts->pending];
    $table->data[] = [$label('duels'), (int)$counts->finished];
}
foreach (['players', 'attempts', 'finished', 'foundtotal', 'mistakes'] as $field) {
    $fieldname = $field === 'attempts' && provider::grouped($record->mode) ? 'grouprounds' : $field;
    $table->data[] = [$label($fieldname), (int)$summary->$field];
}
echo html_writer::table($table);
if (!empty($record->enabled)) {
    echo html_writer::link($gameurl, $label('open'), ['class' => 'btn btn-primary', 'target' => '_blank', 'rel' => 'noreferrer']);
    echo html_writer::tag('p', s($gameurl->out(false)), ['class' => 'mt-2 text-break']);
} else {
    echo $OUTPUT->notification(get_string('disabled', 'core'), 'info');
}
// A teacher's access to this bank may have changed since the activity was configured.
$allowed = [];
$preview = new html_table();
$preview->head = [$label('clues'), $label('division'), $label('method')];
foreach ($pool as $entry) {
    $allowed[$entry['category']] ??= question_pool_access::can_use_category($entry['category']);
    if ($allowed[$entry['category']]) {
        $preview->data[] = [
            s($entry['clue']),
            s(implode(' · ', $entry['parts'])),
            $label($entry['manual'] ? 'manual' : 'automatic'),
        ];
    }
}
if ($preview->data) {
    echo html_writer::tag('details', html_writer::tag('summary', s($label('preview'))) .
        html_writer::tag('p', s($label('previewhelp'))) . html_writer::table($preview), ['class' => 'my-3']);
}
echo $OUTPUT->footer();
