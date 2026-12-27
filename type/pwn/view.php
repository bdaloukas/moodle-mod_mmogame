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
 * PWN dashboard included by the parent after capability checks.
 *
 * @package mmogametype_pwn
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mmogametype_pwn\local\teacher;
use mmogametype_pwn\local\provider;
use mmogametype_pwn\local\engine;
use mod_mmogame\event\course_module_viewed;

defined('MOODLE_INTERNAL') || die();

global $CFG, $DB, $PAGE, $OUTPUT, $course, $cm, $mmogame;
require_login($course, false, $cm);
$context = \core\context\module::instance($cm->id);
require_capability('mod/mmogame:manage', $context);
$url = new moodle_url('/mod/mmogame/view.php', ['id' => $cm->id]);
$PAGE->set_url($url);
if (!empty($_POST)) {
    require_sesskey();
    $action = required_param('pwnaction', PARAM_ALPHANUM);
    teacher::apply((int)$cm->id, $action, required_param('period', PARAM_INT));
    redirect($url);
}

$record = $mmogame->get_rgame();
course_module_viewed::viewed($record, $context)->trigger();
$period = $mmogame->get_numgame();
$state = $mmogame->get_state();
$options = (new provider())->options($record, false);
$gameurl = new moodle_url('/mod/mmogame/gate.php', ['id' => $cm->id, 'pin' => (int)$record->pin]);
$label = static fn(string $id): string => get_string($id, 'mmogametype_pwn');
$PAGE->set_title(format_string($record->name));
$PAGE->set_heading(format_string($course->fullname));
echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($record->name));
$title = $label('mode_' . $record->mode) . ' · ' . $label('period') . ' ' . $period;
echo $OUTPUT->heading($title . ' · ' . $label('state' . $state), 3);
echo html_writer::tag('p', s($label('intro_' . $record->mode)));
echo html_writer::tag('p', s($label('rules')));
echo html_writer::start_div('d-flex flex-wrap gap-2 mb-3');
foreach (['previousperiod', 'nextperiod', 'state0', 'state1', 'state2'] as $action) {
    if (($period === 1 && $action === 'previousperiod') || $action === 'state' . $state) {
        continue;
    }
    $control = new moodle_url($url, ['pwnaction' => $action, 'period' => $period]);
    echo $OUTPUT->single_button($control, $label($action), 'post');
}
echo html_writer::end_div();
$table = new html_table();
$scope = [$record->id, $period];
$summary = $DB->get_record_sql(
    'SELECT COUNT(DISTINCT auserid) AS players, MAX(grade) AS best
       FROM {mmogame_pwn_boards} WHERE mmogameid = ? AND numgame = ?',
    $scope
);
$rounds = $DB->get_record_sql(
    'SELECT COUNT(1) AS attempts,
            SUM(CASE WHEN r.closed > 0 THEN 1 ELSE 0 END) AS finished,
            SUM(CASE WHEN r.members = 1 AND r.closed > 0 THEN 1 ELSE 0 END) AS pendingduels,
            SUM(CASE WHEN r.members = 2 AND r.closed > 0 THEN 1 ELSE 0 END) AS duels
       FROM (SELECT roundid, COUNT(1) AS members, MIN(timeanswer) AS closed
               FROM {mmogame_pwn_boards}
              WHERE mmogameid = ? AND numgame = ? GROUP BY roundid) r',
    $scope
);
$initial = engine::start($record->mode, $options, range(0, $options['seats'] - 1), 1);
$manual = in_array($record->mode, engine::MANUAL, true);
$table->data = [
    [$label('sum'), $options['sum']],
    [$label('height'), $options['height']],
    [$label('limit'), $initial['limit'] ?: $label('unlimited')],
    [$label('speed'), $manual ? $label('manual') : format_float($options['speed'] / 1000, 1) . ' s'],
];
if ($initial['goal']) {
    $table->data[] = [$label('goal'), $initial['goal']];
}
if ($options['seats'] > 1 || $record->mode === 'split') {
    $table->data[] = [$label($record->mode === 'split' ? 'seats' : 'groupseats'), $options['seats']];
}
$table->data[] = [$label('sequence'), $label($options['sequence'] ? 'legacy' : 'fresh')];
$table->data[] = [$label('players'), (int)$summary->players];
$table->data[] = [$label('attempts'), (int)$rounds->attempts];
if ($record->mode === 'aduel') {
    $table->data[] = [$label('duels'), (int)$rounds->duels];
    $table->data[] = [$label('pendingduels'), (int)$rounds->pendingduels];
} else {
    $table->data[] = [$label('finished'), (int)$rounds->finished];
}
$table->data[] = [$label('best'), (int)$summary->best];
echo html_writer::tag('p', s($label('teacherinfo')));
if (!empty($record->enabled)) {
    echo html_writer::link($gameurl, $label('open'), ['class' => 'btn btn-primary', 'target' => '_blank', 'rel' => 'noreferrer']);
    echo html_writer::tag('p', s($gameurl->out(false)), ['class' => 'mt-2 text-break']);
} else {
    echo $OUTPUT->notification(get_string('disabled', 'core'), 'info');
}
echo html_writer::table($table);
echo $OUTPUT->footer();
