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

/**
 * This file is the entry point to the mmogame module. All pages are rendered from here
 *
 * @package    mod_mmogame
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_mmogame\local\mmogame;
use mod_mmogame\local\legacy_access;

require_once(dirname(__FILE__) . '/../../config.php');

global $CFG, $DB;

require_once($CFG->libdir . '/gradelib.php');

$id = required_param('id', PARAM_INT); // Is mmoGame Module ID.

if (! $cm = get_coursemodule_from_id('mmogame', $id)) {
    throw new moodle_exception('invalidcoursemoduleid', 'error', '', null, $id);
}
if (! $course = $DB->get_record('course', ['id' => $cm->course])) {
    throw new moodle_exception('coursemisconf', 'error', '', $cm->course);
}
if (! $mmogame = $DB->get_record('mmogame', ['id' => $cm->instance])) {
    throw new moodle_exception('invalidcoursemoduleid', 'error', '', $cm->instance);
}

// Check login and get context.
require_login($course->id, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mmogame:view', $context);

if (($definition = \mod_mmogame\local\type_registry::mode($mmogame))->playerpage !== null) {
    if ($definition->teacherpage !== null && has_capability('mod/mmogame:manage', $context)) {
        redirect(new moodle_url('/mod/mmogame/' . $definition->teacherpage, ['id' => $cm->id]));
    }
    require_capability('mod/mmogame:play', $context);
    if ($mmogame->kinduser === 'guid') {
        redirect(new moodle_url('/mod/mmogame/gate.php', ['id' => $cm->id, 'pin' => $mmogame->pin]));
    }
    redirect(new moodle_url('/mod/mmogame/' . $definition->playerpage, ['id' => $cm->id]));
}

// A learner redirect does not need to instantiate the game or create a state row.
if (!has_capability('mod/mmogame:manage', $context)) {
    require_capability('mod/mmogame:play', $context);
    redirect(new moodle_url('/mod/mmogame/gate.php', ['id' => $cm->id, 'pin' => $mmogame->pin]));
}
if (!empty($_POST)) {
    require_sesskey();
}
$mmogame = legacy_access::with_page_game((int)$cm->id, static fn(mmogame $game): mmogame => $game);
require_once($CFG->dirroot . '/mod/mmogame/type/' . $mmogame->get_type() . '/view.php');
