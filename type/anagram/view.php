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
 * Anagram teacher controls, included after the parent activity access checks.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mmogametype_anagram\local\mmogametype_anagram_split_admin;
use mmogametype_anagram\local\legacy_teacher;
use mod_mmogame\event\course_module_viewed;

defined('MOODLE_INTERNAL') || die();

global $cm, $course, $mmogame, $PAGE, $OUTPUT;

require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mmogame:manage', $context);
$url = new moodle_url('/mod/mmogame/view.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($mmogame->get_rgame()->name));
$PAGE->set_heading(format_string($course->fullname));

if (data_submitted()) {
    require_sesskey();
    legacy_teacher::apply((int)$cm->id, array_keys($_POST));
    redirect($url);
}
course_module_viewed::viewed($mmogame->get_rgame(), $context)->trigger();
$form = new mmogametype_anagram_split_admin($url, ['game' => $mmogame, 'cmid' => $cm->id]);
echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($mmogame->get_rgame()->name));
$form->display();
$play = new moodle_url('/mod/mmogame/gate.php', ['id' => $cm->id, 'pin' => $mmogame->get_rgame()->pin]);
$link = html_writer::link($play, s($play->out(false)), ['target' => '_blank', 'rel' => 'noopener noreferrer']);
echo html_writer::tag('p', get_string('url_for_playing', 'mod_mmogame', $link));

if (
    !($mmogame instanceof \mmogametype_anagram\local\team_word) &&
    has_capability('mod/mmogame:viewreports', $context) &&
    (groups_get_activity_groupmode($cm) == NOGROUPS || has_capability('moodle/site:accessallgroups', $context))
) {
    $irt = new moodle_url('/mod/mmogame/irt.php', ['id' => $cm->id]);
    echo html_writer::tag('p', html_writer::link($irt, 'IRT'));
}
echo $OUTPUT->footer();
