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
 * Browser navigation for WordSearch acceptance tests.
 *
 * @package mmogametype_wordsearch
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Behat may load the context before Moodle config.php.
require_once(__DIR__ . '/../../../../../../lib/behat/behat_base.php');

/**
 * Open the actual player gate without requiring a second browser window.
 */
class behat_mmogametype_wordsearch extends behat_base {
    /**
     * Navigate to the enabled fixture through the same gate as the teacher's play link.
     *
     * @When /^I open the WordSearch player gate for "([^"]*)"$/
     * @param string $name Unique fixture activity name.
     */
    public function open_player_gate(string $name): void {
        global $DB;
        $game = $DB->get_record('mmogame', ['name' => $name, 'type' => 'wordsearch'], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('mmogame', $game->id, $game->course, false, MUST_EXIST);
        $url = new moodle_url('/mod/mmogame/gate.php', ['id' => $cm->id, 'pin' => $game->pin]);
        $this->getSession()->visit($url->out(false));
    }
}
