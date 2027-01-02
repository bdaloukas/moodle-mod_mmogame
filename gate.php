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
 * MMOGame class.
 *
 * @package    mod_mmogame
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Both account-based and guest access are supported.
// Account-based access calls require_login later.

use mod_mmogame\event\course_module_played;
use mod_mmogame\local\legacy_access;
use mod_mmogame\local\type_registry;
use mod_mmogame\local\mode\mmogame_collaborative_store as Store;
use mod_mmogame\local\mode\mmogame_collaborative_rate as Rate;
use mod_mmogame\local\mode\mmogame_collaborative_throttled as Throttled;

// Moodle accounts require login and capability below; PIN access is intentional.
// phpcs:ignore moodle.Files.RequireLogin.Missing
require("../../config.php");

global $CFG, $DB, $USER, $OUTPUT, $PAGE;

$PAGE->set_url(new moodle_url('/mod/mmogame/gate2.php'));
$PAGE->set_pagelayout('embedded'); // Layout χωρίς header και footer.
$PAGE->set_context(context_system::instance());

// Load the JavaScript module.
$id = required_param('id', PARAM_INT);
$pin = required_param('pin', PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'mmogame');

// A configured GUID game must not expose a separate unthrottled PIN check through the legacy gate.
$candidate = $DB->get_record('mmogame', ['id' => $cm->instance, 'course' => $course->id]);
if ($candidate && Store::is_configured_game($candidate) && $candidate->kinduser === 'guid') {
    try {
        Rate::request();
        Rate::activity($id, $pin);
    } catch (Throttled $e) {
        Rate::page_limit($e);
    } catch (Throwable $e) {
        throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
    }
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    $page = type_registry::mode($candidate)->playerpage;
    redirect(new moodle_url('/mod/mmogame/' . $page, ['id' => $id, 'pin' => $pin]));
}

if ($candidate && $candidate->kinduser === 'guid') {
    try {
        if (type_registry::mode($candidate)->playerpage !== null) {
            $mode = legacy_access::require_dedicated_guid_gate((int)$candidate->id, $pin);
            header('Referrer-Policy: no-referrer');
            header('Cache-Control: no-store');
            redirect(new moodle_url('/mod/mmogame/' . $mode->playerpage, ['id' => $id, 'pin' => $pin]));
        }
        legacy_access::require_guid_gate((int)$candidate->id, $pin);
    } catch (Throttled $e) {
        Rate::page_limit($e);
    }
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
}

$color = $DB->get_record_select('mmogame_aa_colorpalettes', 'id=?', [2]);
$colors = json_encode([(int)$color->color1, (int)$color->color2, (int)$color->color3,
    (int)$color->color4, (int)$color->color5], JSON_THROW_ON_ERROR);

if (! $rgame = $DB->get_record('mmogame', ['id' => $cm->instance, 'pin' => $pin])) {
    throw new moodle_exception('invalid_mmogame_or_pin', 'mmogame', '', $cm->instance);
}
$context = context_module::instance($cm->id);
if ($rgame->kinduser == 'moodle') {
    require_login($course, true, $cm);
}

if ($rgame->kinduser == 'moodle') {
    require_capability('mod/mmogame:play', $context);
}

$definition = type_registry::mode($rgame);
if ($definition->playerpage !== null) {
    if ($rgame->kinduser === 'guid') {
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
    }
    $page = $definition->playerpage;
    redirect(new moodle_url('/mod/mmogame/' . $page, ['id' => $cm->id] +
        ($rgame->kinduser === 'guid' ? ['pin' => $pin] : [])));
}

course_module_played::played($rgame, $context)->trigger();

$user = $rgame->kinduser == 'moodle' ? $USER->id : '';

$PAGE->requires->strings_for_js(
    ['js_avatars', 'js_code', 'js_help', 'js_name', 'js_palette', 'js_grade',
        'js_grade_last_question', 'js_grade_opponent', 'js_opponent', 'js_palette', 'js_percent',
        'js_question_time', 'js_wait_to_start',
        'js_ranking_grade', 'js_ranking_percent', 'js_sound'],
    'mmogame'
);
type_registry::get($rgame->type)->client_strings($PAGE, $definition);
$module = $definition->amdmodule;
if ($module === null) {
    throw new moodle_exception('unknowngametype', 'mod_mmogame');
}
$modeparams = $rgame->modeparams === null || $rgame->modeparams === [] ? null : (string)$rgame->modeparams;
$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;
$modulejson = json_encode($module, $flags);
// Only legacy Quiz uses the isolated container; other types own their player surfaces.
$mountquizroot = json_encode($rgame->type === 'quiz', $flags);
$argsjson = json_encode([(int)$rgame->id, (int)$rgame->pin, (string)$rgame->kinduser, (string)$user, $modeparams], $flags);
$PAGE->requires->js_call_amd($module);
if (
    in_array($rgame->type, ['quiz', 'anagram', 'crossword', 'pwn', 'snakes', 'syllable', 'wordsearch'], true) &&
        $rgame->mode === 'split'
) {
    \mod_mmogame\local\multiinput::init_page($PAGE);
}

$PAGE->requires->js_init_code("
    require([$modulejson], function(Game) {
        if ($mountquizroot && typeof Game.mountGameRoot === 'function') {
            Game.mountGameRoot();
        }
        const obj = new Game();
        obj.maxSeats = {$definition->maxseats};
        obj.setColors(obj.sortColors($colors));
        obj.gateOpen(...$argsjson);
    });
");

// Output the page.
$PAGE->set_title($rgame->name);
echo $OUTPUT->header();
echo $OUTPUT->footer();
