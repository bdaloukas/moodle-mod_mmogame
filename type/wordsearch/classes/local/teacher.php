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

namespace mmogametype_wordsearch\local;

use mod_mmogame\local\legacy_access;
use mod_mmogame\local\mmogame;

/**
 * WordSearch period and display controls.
 *
 * @package mmogametype_wordsearch
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class teacher {
    /**
     * Change one control under the parent lock. New periods start in waiting state.
     * @param int $cmid Course module ID.
     * @param string $action Requested control.
     * @param int $period Period shown on the submitting page.
     */
    public static function apply(int $cmid, string $action, int $period): void {
        global $DB;
        $context = \core\context\module::instance($cmid);
        require_capability('mod/mmogame:manage', $context);
        legacy_access::with_page_game($cmid, static function (mmogame $game) use ($action, $context, $period, $DB): void {
            require_capability('mod/mmogame:manage', $context);
            if (!$game instanceof mmogametype_wordsearch_split || $game->get_numgame() !== $period) {
                throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
            }
            if (in_array($action, ['state0', 'state1', 'state2'], true)) {
                if ($action === 'state1') {
                    $settings = (new provider())->options($game->get_rgame(), false);
                    $available = count(word_bank::load($game->get_rgame()));
                    if ($available < provider::minimum($game->get_mode(), $settings['seats'])) {
                        throw new \moodle_exception($available ? 'shortbank' : 'teacherempty', 'mmogametype_wordsearch');
                    }
                }
                $game->update_state((int)substr($action, -1));
                return;
            }
            if ($action === 'nextperiod' || ($action === 'previousperiod' && $period > 1)) {
                $next = $period + ($action === 'nextperiod' ? 1 : -1);
                $DB->set_field('mmogame', 'numgame', $next, ['id' => $game->get_id()]);
                return;
            }
            throw new \invalid_parameter_exception('Invalid WordSearch control');
        });
    }
}
