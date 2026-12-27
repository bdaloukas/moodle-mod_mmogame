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

namespace mmogametype_crossword\local;

use mod_mmogame\local\legacy_access;
use mod_mmogame\local\mmogame;
use mod_mmogame\local\mode\mmogame_mode_alone;

/**
 * Serialise state and period changes with player commands and enrolment.
 *
 * @package mmogametype_crossword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class teacher {
    /**
     * Apply a single control from the authenticated management page.
     *
     * @param int $cmid Course module ID.
     * @param string $action Button value.
     * @param int $period Period shown when the teacher opened the page.
     */
    public static function apply(int $cmid, string $action, int $period): void {
        $context = \core\context\module::instance($cmid);
        require_capability('mod/mmogame:manage', $context);
        legacy_access::with_page_game($cmid, static function (mmogame $game) use ($action, $period, $context): void {
            require_capability('mod/mmogame:manage', $context);
            if (!$game instanceof mmogametype_crossword_split || $game->get_numgame() !== $period) {
                throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
            }
            $data = match ($action) {
                'state0', 'state1', 'state2' => ['state' => (int)substr($action, -1)],
                'prevnumgame' => ['numgame' => max(1, $period - 1)],
                'nextnumgame' => ['numgame' => $period + 1],
                default => throw new \invalid_parameter_exception('Unknown crossword control'),
            };
            mmogame_mode_alone::setadmin((object)$data, $game);
        });
    }
}
