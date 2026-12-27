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
 * Authenticated teacher endpoint for deleting an ArgueGraph session archive.
 *
 * @package mmogametype_quiz
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');
use mod_mmogame\local\mode\mmogame_collaborative_http as Http;
use mod_mmogame\local\mode\mmogame_arguegraph_browser as Browser;
use mod_mmogame\local\mode\mmogame_collaborative_guid as Guid;
use mod_mmogame\local\mode\mmogame_collaborative_strings as Strings;
use mod_mmogame\local\mode\mmogame_arguegraph_audit as Audit;
try {
    $params = Http::delete_session_request($_SERVER, $CFG->wwwroot, $_GET, $_POST);
} catch (Throwable $e) {
    throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
}
$id = $params['id'];
$cm = get_coursemodule_from_id('mmogame', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
require_login($course, false, $cm);
$context = context_module::instance($id);
require_capability('mod/mmogame:view', $context);
require_capability('mod/mmogame:manage', $context);
if (isguestuser()) {
    throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
}
if (!confirm_sesskey($_POST['sesskey'])) {
    throw new moodle_exception('invalidsesskey', 'error');
}
require_sesskey();
$game = $DB->get_record('mmogame', ['id' => $cm->instance, 'course' => $course->id], '*', MUST_EXIST);
$PAGE->set_url(new moodle_url('/mod/mmogame/type/quiz/arguegraph_delete.php', ['id' => $id]));
$PAGE->set_context($context);
$PAGE->set_cacheable(false);
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
try {
    Browser::require_game($game);
    Guid::activity($id, (int)$game->pin);
    $outcome = Audit::delete_session($context, (int)$game->id, $params['epoch'], $params['currentepoch']);
} catch (Throwable $e) {
    throw new moodle_exception('collaborationaccessdenied', 'mod_mmogame');
}
if (!$outcome['auditok']) {
    \core\notification::warning(get_string('arguegraphauditwarning', 'mod_mmogame'));
}
\core\notification::success(Strings::label('Saved session deleted.'));
redirect(new moodle_url('/mod/mmogame/type/quiz/arguegraph_history.php', ['id' => $id]));
