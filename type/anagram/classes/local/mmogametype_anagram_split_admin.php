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

namespace mmogametype_anagram\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Period and state controls shared by all Anagram modes.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogametype_anagram_split_admin extends \moodleform {
    /**
     * Display the current counts and only the permitted state transitions.
     */
    public function definition(): void {
        global $DB;
        $form = $this->_form;
        $game = $this->_customdata['game'];
        $component = 'mmogametype_anagram';
        $scope = ['mmogameid' => $game->get_id(), 'numgame' => $game->get_numgame()];
        $state = $game->get_state();
        $form->addElement('hidden', 'id', $this->_customdata['cmid']);
        $form->setType('id', PARAM_INT);
        $form->addElement('header', 'control', get_string('mode_' . $game->get_mode(), $component));
        $form->addElement('static', 'period', get_string('numgame', 'mod_mmogame'), $game->get_numgame());
        $buttons = [];
        if ($game->get_numgame() > 1) {
            $buttons[] = $form->createElement('submit', 'prevnumgame', get_string('prevperiod', $component));
        }
        $buttons[] = $form->createElement('submit', 'nextnumgame', get_string('nextperiod', $component));
        $form->addGroup($buttons, 'periodcontrols', '', ' ', false);
        $form->addElement('static', 'state', get_string('state', 'mod_mmogame'), get_string('state' . $state, $component));
        $buttons = [];
        if ($state > 0) {
            $buttons[] = $form->createElement('submit', 'prevstate', get_string($state === 1 ? 'pause' : 'resume', $component));
        }
        if ($state < 2) {
            $buttons[] = $form->createElement('submit', 'nextstate', get_string($state === 0 ? 'start' : 'results', $component));
        }
        $form->addGroup($buttons, 'statecontrols', '', ' ', false);
        $count = $DB->count_records('mmogame_aa_grades', $scope);
        $form->addElement('static', 'players', get_string('players', $component), $count);
        if ($game instanceof team_word) {
            $sql = "SELECT COUNT(1)
                      FROM {mmogame_anagram_attempts} a
                      JOIN {mmogame_aa_users} u ON u.id = a.auserid AND u.mmogameid = a.mmogameid
                     WHERE a.mmogameid = ? AND a.numgame = ? AND u.splitnum = 0 AND a.timeanswer > 0";
            $total = $DB->count_records_sql($sql, array_values($scope));
            $solved = $DB->count_records_sql($sql . " AND a.tools = 0", array_values($scope));
            $label = $game->get_mode() === 'splitteamrace' ? 'teamracesolved' : 'coopsolved';
            $form->addElement('static', 'coopsolved', get_string($label, $component), $solved . ' / ' . $total);
            $help = match ($game->get_mode()) {
                'splitrelay' => 'relayhelp',
                'splitteamrace' => 'teamracehelp',
                'unanimity' => 'unanimityhelp',
                'majority' => 'majorityhelp',
                default => 'coophelp',
            };
            $form->addElement('static', $help, '', get_string($help, $component));
            $form->addElement('static', 'bankhelp', '', get_string('bankhelp', $component));
            return;
        }
        $answers = $DB->count_records_select(
            $game::get_table_attempts(),
            'mmogameid = ? AND numgame = ? AND timeanswer > 0',
            array_values($scope)
        );
        $form->addElement('static', 'answered', get_string('answered', $component), $answers);
        if ($game->get_mode() === 'aduel') {
            $completed = $DB->count_records_select(
                'mmogame_am_aduel_pairs',
                'mmogameid = ? AND numgame = ? AND isclosed2 = 1 AND timeclose > 0',
                array_values($scope)
            );
            $waiting = $DB->count_records('mmogame_am_aduel_pairs', $scope + ['isclosed1' => 1, 'isclosed2' => 0,
                'auserid2' => null]);
            $form->addElement('static', 'completed', get_string('completed', $component), $completed);
            $form->addElement('static', 'openrounds', get_string('openrounds', $component), $waiting);
            $form->addElement('static', 'duelhelp', '', get_string('duelhelp', $component));
        }
        if ($game->get_mode() === 'splitrace') {
            $form->addElement('static', 'racehelp', '', get_string('racehelp', $component));
        }
        $form->addElement('static', 'bankhelp', '', get_string('bankhelp', $component));
    }
}
