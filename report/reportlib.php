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
 * Helper functions for the current game reports.
 *
 * @package   mod_mmogame
 * @copyright 2024 Vasilis Daloukas
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/mmogame/lib.php');

/**
 * Returns an array of reports to which the current user has access to.
 * @param context_module $context
 * @return array reports are ordered as they should be for display in tabs.
 * @throws coding_exception
 * @throws dml_exception
 */
function mmogame_report_list(context_module $context): array {
    global $DB;
    require_capability('mod/mmogame:viewreports', $context);

    $cm = get_coursemodule_from_id('mmogame', $context->instanceid, 0, false, MUST_EXIST);
    $game = $DB->get_record('mmogame', ['id' => $cm->instance], '*', MUST_EXIST);
    $provider = \mod_mmogame\local\type_registry::get($game->type);
    return $provider instanceof \mod_mmogame\local\report_provider ? array_keys($provider->reports($game)) : [];
}
