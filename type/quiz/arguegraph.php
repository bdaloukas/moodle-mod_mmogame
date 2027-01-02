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
 * Browser entry point for an ArgueGraph station.
 *
 * @package mmogametype_quiz
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Station access is authorized by the PIN, network policy and rate limiter.
// phpcs:ignore moodle.Files.RequireLogin.Missing
require_once(__DIR__ . '/../../../../config.php');
use mod_mmogame\local\mode\mmogame_arguegraph_browser as Browser;
use mod_mmogame\local\mode\mmogame_collaborative_rate as Rate;
use mod_mmogame\local\mode\mmogame_collaborative_throttled as Throttled;
use mod_mmogame\local\mode\mmogame_collaborative_catalog as Catalog;
use mod_mmogame\local\mode\mmogame_collaborative_strings as Strings;
$id = required_param('id', PARAM_INT);
$pin = required_param('pin', PARAM_INT);
try {
    Rate::request();
    [$game] = Rate::activity($id, $pin);
    Browser::require_game($game);
} catch (Throttled $e) {
    Rate::page_limit($e);
} catch (Throwable $e) {
    throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
}
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/mod/mmogame/type/quiz/arguegraph.php', ['id' => $id]));
$PAGE->set_pagelayout('embedded');
$PAGE->set_title(get_string('collaborationmode_arguegraph', 'mod_mmogame'));
$config = Catalog::load();
$config['localization'] = Strings::client();
$config['pin'] = $pin;
$config['cmid'] = $id;
$config['epoch'] = (int)$game->numgame;
$config['url'] = (new moodle_url('/mod/mmogame/collaboration_guid_ajax.php'))->out(false);
$config['key'] = hash('sha256', $CFG->wwwroot . ':' . $id . ':' . $game->id);
$PAGE->requires->js_call_amd('mmogametype_quiz/arguegraph_phase1', 'init', ['mmogame-arguegraph']);
\mod_mmogame\local\multiinput::init_page($PAGE);

$PAGE->requires->css('/mod/mmogame/type/quiz/styles.css');
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('collaborationmode_arguegraph', 'mod_mmogame'));
echo html_writer::tag('p', get_string('collaborationguidnotice', 'mod_mmogame'));
echo html_writer::div(Strings::label('Loading ArgueGraph…'), '', ['id' => 'mmogame-arguegraph',
    'data-config' => json_encode($config, JSON_THROW_ON_ERROR | JSON_HEX_AMP)]);
echo $OUTPUT->footer();
