<?php
// This file is part of Moodle - https://moodle.org/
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
 * Hangman for Octopus Learning Games.
 *
 * @package mmogametype_hangman
 * @copyright 2026 Vasilis Daloukas
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mmogametype_hangman\local\bank;
use mmogametype_hangman\local\guard;
use mmogametype_hangman\local\hangman_database;
use mmogametype_hangman\local\mmogametype_hangman as hangman;
use mod_mmogame\local\mmogame;

defined('MOODLE_INTERNAL') || die();

global $DB, $PAGE, $OUTPUT;
$context = context_module::instance($cm->id);
require_capability('mod/mmogame:view', $context);
$r = $mmogame->get_rgame();
$url = new moodle_url('/mod/mmogame/view.php', ['id' => $cm->id]);
$gate = new moodle_url('/mod/mmogame/gate.php', ['id' => $cm->id, 'pin' => (int)$r->pin]);
$text = static fn($key, $a = null) => get_string($key, 'mmogametype_hangman', $a);
if (!has_capability('mod/mmogame:manage', $context)) {
    if (!$r->enabled) {
        throw new moodle_exception('unavailable', 'mmogametype_hangman');
    }
    require_capability('mod/mmogame:play', $context);
    redirect($gate);
}

$action = optional_param('hangmanaction', '', PARAM_ALPHA);
if ($action !== '' && data_submitted()) {
    require_sesskey();
    $round = required_param('round', PARAM_INT);
    $numgame = required_param('numgame', PARAM_INT);
    guard::run($r->id, static function () use ($r, $action, $round, $numgame) {
        $fresh = mmogame::create(new hangman_database(), $r->id);
        if ($fresh instanceof hangman && $fresh->get_numgame() === $numgame && $fresh->get_mode() === $r->mode) {
            $fresh->teacher($action, $round);
        }
    });
    redirect($url);
}

$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_title(format_string($r->name));
$PAGE->set_heading(format_string($course->fullname));
echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($r->name));
echo html_writer::tag('p', $text('mode_' . $r->mode) . ' · ' . $text($r->mode . 'intro'));
$pool = bank::words($r);
$needed = $r->mode === 'aduel' ? 4 : 1;
echo html_writer::tag('p', $text('wordcount', count($pool)));
if (!$r->enabled) {
    echo $OUTPUT->notification($text('unavailable'), 'warning');
}
if (count($pool) < $needed) {
    echo $OUTPUT->notification($text($needed === 4 ? 'insufficient' : 'emptybank'), 'warning');
}
$state = $mmogame->get_state();
$round = (int)$mmogame->get_rstate()->param1;
$step = $r->mode === 'step';
$command = !$state ? 'start' : ($step ? ($state === 1 ? 'close' : 'next') : 'pause');
if ($step && $state && ($current = $mmogame->round())) {
    $filter = $mmogame->scope() + ['numteam' => $current->id];
    $all = $DB->count_records(hangman::ATTEMPTS, $filter);
    $pending = $DB->count_records(hangman::ATTEMPTS, $filter + ['timeanswer' => 0]);
    $won = $DB->count_records(hangman::ATTEMPTS, $filter + ['iscorrect' => 1]);
    echo $OUTPUT->heading($text('round') . ' ' . $round . ' · ' . s($current->definition), 3);
    if ($state === 2) {
        echo html_writer::tag('h4', s($current->concept));
    }
    echo html_writer::tag('p', $text('counters', (object)['won' => $won, 'lost' => $all - $won - $pending, 'live' => $pending]));
}
echo html_writer::start_div('d-flex flex-wrap gap-2 mb-3');
if ($command === 'pause' || $command === 'close' || ($r->enabled && count($pool) >= $needed)) {
    $post = new moodle_url($url, ['hangmanaction' => $command, 'round' => $round,
        'numgame' => $r->numgame, 'sesskey' => sesskey()]);
    echo $OUTPUT->single_button($post, $text('control_' . $command), 'post');
}
echo html_writer::link($url, $text('refresh'), ['class' => 'btn btn-secondary']);
if ($r->enabled) {
    echo html_writer::link($gate, $text('playlink'), ['class' => 'btn btn-primary', 'target' => '_blank', 'rel' => 'noopener']);
}
echo html_writer::end_div();
if ($r->enabled && $r->kinduser === 'guid') {
    echo html_writer::tag('p', $text('share') . ' ' . html_writer::tag('code', s($gate->out(false))));
}
// Use the report permission and honour separated course groups for the per-player table.
if (
    !has_capability('mod/mmogame:viewreports', $context) ||
        (groups_get_activity_groupmode($cm) != NOGROUPS && !has_capability('moodle/site:accessallgroups', $context))
) {
    echo $OUTPUT->footer();
    return;
}
$grades = $DB->get_records_sql(
    'SELECT g.id, g.grade, g.countmastered, a.directory, a.filename, u.splitnum
       FROM {mmogame_aa_grades} g
       JOIN {mmogame_aa_users} u ON u.id = g.auserid
       LEFT JOIN {mmogame_aa_avatars} a ON a.id = g.avatarid
      WHERE g.mmogameid = ? AND g.numgame = ?
   ORDER BY g.grade DESC, g.id',
    [$r->id, $r->numgame]
);
if ($grades) {
    $table = new html_table();
    $table->head = [$text('player'), $text('seat'), $text('points'), $text('mastered')];
    foreach ($grades as $g) {
        $file = new moodle_url('/mod/mmogame/assets/avatars/' . $g->directory . '/' . $g->filename);
        $img = html_writer::empty_tag('img', ['src' => $file->out(false), 'alt' => '', 'width' => 36, 'height' => 36]);
        $table->data[] = [$img . ' ' . s(pathinfo((string)$g->filename, PATHINFO_FILENAME)),
            (int)$g->splitnum + 1, (int)$g->grade, (int)$g->countmastered];
    }
    echo html_writer::table($table);
}
echo $OUTPUT->footer();
