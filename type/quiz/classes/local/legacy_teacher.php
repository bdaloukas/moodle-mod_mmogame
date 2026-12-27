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

namespace mmogametype_quiz\local;

use mod_mmogame\local\backup\paired_backup;
use mod_mmogame\local\legacy_access;
use mod_mmogame\local\mmogame;
use mod_mmogame\local\mode\mmogame_mode_aduel;
use mod_mmogame\local\mode\mmogame_mode_alone;

/**
 * Serializes legacy teacher controls with gameplay, settings updates and erasure.
 *
 * @package mmogametype_quiz
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class legacy_teacher {
    /**
     * Apply one teacher control to the current game state.
     * The HTTP caller must validate login and sesskey before invoking this service.
     *
     * @param int $cmid Course module identifier.
     * @param array $actions Submitted control names.
     */
    public static function apply(int $cmid, array $actions): void {
        global $DB;
        require_capability('mod/mmogame:manage', \core\context\module::instance($cmid));
        $selected = array_values(array_intersect(['prevstate', 'nextstate', 'prevnumgame', 'nextnumgame'], $actions));
        if (!$selected) {
            return;
        }
        if (count($selected) !== 1) {
            throw new \invalid_parameter_exception('Choose one teacher control');
        }
        legacy_access::with_page_game($cmid, static function (mmogame $game) use ($DB, $selected, $cmid): void {
            require_capability('mod/mmogame:manage', \core\context\module::instance($cmid));
            $state = $game->get_state();
            $numgame = $game->get_numgame();
            $mode = $game->get_mode();
            $maxstate = $mode === 'split' ? 2 : 1;
            $data = new \stdClass();
            if ($selected[0] === 'prevstate' && $state > 0) {
                $data->state = $state - 1;
            } else if ($selected[0] === 'nextstate' && $state < $maxstate) {
                $data->state = $state + 1;
            } else if ($selected[0] === 'prevnumgame' && $numgame > 1) {
                $data->numgame = $numgame - 1;
            } else if ($selected[0] === 'nextnumgame') {
                $data->numgame = $numgame + 1;
            }
            if (!isset($data->state) && !isset($data->numgame)) {
                return;
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                if (isset($data->numgame)) {
                    $current = $game->get_rgame();
                    $proposed = clone $current;
                    $proposed->numgame = $data->numgame;
                    paired_backup::assert_history_configuration($current, $proposed);
                }
                if ($mode === 'aduel') {
                    mmogame_mode_aduel::setadmin($data, $game);
                } else {
                    mmogame_mode_alone::setadmin($data, $game);
                }
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        });
    }
}
