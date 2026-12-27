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
 * Authenticated, deliberately isolated collaborative browser prototype.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use mod_mmogame\local\mode\mmogame_collaborative_store as Store;
use mod_mmogame\local\mode\mmogame_collaborative_catalog as Catalog;
use mod_mmogame\local\mode\mmogame_collaborative_strings as Strings;
use mod_mmogame\local\mode\mmogame_collaborative_rate as Rate;
use mod_mmogame\local\mode\mmogame_collaborative_throttled as Throttled;

$id = required_param('id', PARAM_INT);
$cm = get_coursemodule_from_id('mmogame', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$game = $DB->get_record('mmogame', ['id' => $cm->instance, 'course' => $course->id], '*', MUST_EXIST);
if ($game->mode === 'arguegraph') {
    throw new moodle_exception('collaborationlegacynotsupported', 'mod_mmogame');
}
$guid = Store::is_configured_game($game) && $game->kinduser === 'guid';
$context = context_module::instance($cm->id);
if ($guid) {
    $pin = required_param('pin', PARAM_INT);
    try {
        Rate::request();
        Rate::activity($id, $pin);
    } catch (Throttled $e) {
        Rate::page_limit($e);
    } catch (\Throwable $e) {
        throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
    }
    $PAGE->set_pagelayout('embedded');
    // Avoid sending the PIN in referrers from this page.
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
} else {
    require_login($course, false, $cm);
    require_capability('mod/mmogame:view', $context);
    require_capability('mod/mmogame:play', $context);
    if (isguestuser()) {
        throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
    }
    try {
        Store::require_browser_game($game);
    } catch (LogicException $e) {
        throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
    }
}
$configured = Store::is_configured_game($game);
$PAGE->set_url(new moodle_url('/mod/mmogame/collaboration.php', ['id' => $id]));
$PAGE->set_context($guid ? context_system::instance() : $context);
$title = $configured ? get_string('collaborationmode_' . $game->mode, 'mod_mmogame') :
    Strings::label('Majority / Unanimity – development test');
$PAGE->set_title($title);
$PAGE->set_heading(format_string($course->fullname));
$appearance = Catalog::load();
$appearance['localization'] = Strings::client();
// Persistent profiles are enabled only for configured experimental modes.
$appearance['persistent'] = $configured;
$appearance['scope'] = hash('sha256', $id . ':' . $game->id . ':' . $game->numgame . ':' . ($guid ? 'guid' : $USER->id));
if ($guid) {
    $appearance['guid'] = ['pin' => $pin, 'url' => (new moodle_url('/mod/mmogame/collaboration_guid_ajax.php'))->out(false),
        'key' => hash('sha256', $CFG->wwwroot . ':' . $id . ':' . $game->id)];
}
foreach (
    ['customize', 'nickname', 'avatar', 'palette', 'none', 'localnotice', 'reset', 'player', 'save', 'reload', 'servernotice',
    'saved', 'conflict', 'failed', 'unsaved'] as $label
) {
    $appearance['labels'][$label] = get_string('collaborationappearance_' . $label, 'mod_mmogame');
}
$PAGE->requires->js_call_amd(
    'mod_mmogame/collaboration_dev',
    'init',
    [$id, 'mmogame-collaboration-dev', $configured ? $game->mode : '']
);
echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo html_writer::tag('p', get_string($guid ? 'collaborationguidnotice' : 'collaborationpilotnotice', 'mod_mmogame'));
// The html_writer escapes the JSON for the HTML attribute. Do not pre-escape it.
echo html_writer::div(Strings::label('Loading collaborative test interface…'), '', [
    'id' => 'mmogame-collaboration-dev',
    'data-appearance' => json_encode($appearance, JSON_THROW_ON_ERROR | JSON_HEX_AMP),
]);
echo $OUTPUT->footer();
