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

namespace mod_mmogame\local\backup;

use core\context\module;
use mod_mmogame\local\legacy_access;
use mod_mmogame\local\lifecycle\activity_deletion;

/**
 * Permit a userinfo backup only when there is no activity-local participant data.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class empty_userinfo {
    /**
     * Capture the settings of an empty activity under the shared writer lock.
     * No participant data, historical codes, reports or opaque state may be omitted.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $cmid Course module identifier.
     * @return \stdClass The ordinary settings-format projection.
     */
    public static function project(int $gameid, int $cmid): \stdClass {
        global $DB;
        return legacy_access::with_game_lock($gameid, static function () use ($DB, $gameid, $cmid): \stdClass {
            $cm = get_coursemodule_from_id('mmogame', $cmid, 0, false, MUST_EXIST);
            $game = $DB->get_record('mmogame', ['id' => $gameid, 'course' => $cm->course], '*', MUST_EXIST);
            if ((int)$cm->instance !== $gameid) {
                throw new \LogicException('Invalid userinfo backup scope');
            }
            activity_deletion::assert_activity_boundary($gameid);
            \mod_mmogame\local\type_registry::get($game->type);
            foreach (\mod_mmogame\local\type_registry::all(true) as $candidate) {
                $candidate->assert_activity_boundary($gameid);
                if ($candidate->has_activity_data($gameid)) {
                    throw new \LogicException('Participant data require a supported userinfo format');
                }
            }
            $scope = ['mmogameid' => $gameid];
            foreach (array_merge(activity_deletion::DIRECT, activity_deletion::PARENTS) as $table) {
                if ($table !== 'mmogame_aa_states' && $DB->record_exists($table, $scope)) {
                    throw new \LogicException('Participant data require a supported userinfo format');
                }
            }
            // A teacher can initialize a game without any learner data. Only plain metadata is safe to omit.
            foreach ($DB->get_records('mmogame_aa_states', $scope, 'id ASC', 'id,info,param1') as $state) {
                if ((string)$state->info !== '' || (int)$state->param1 !== 0) {
                    throw new \LogicException('Opaque state requires a supported userinfo format');
                }
            }
            $context = module::instance($cmid);
            if (get_file_storage()->get_area_files($context->id, 'mod_mmogame', restored_history::AREA, false, 'id', false)) {
                throw new \LogicException('Archived history requires a supported userinfo format');
            }
            return settings::project($game, false);
        });
    }
}
