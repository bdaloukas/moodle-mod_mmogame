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
 * Behat fixture mapping for MMOGame.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Expose the common data generator to the Behat data steps.
 */
class behat_mod_mmogame_generator extends behat_generator_base {
    /**
     * Map supported Behat entities to their data generators.
     *
     * @return array Supported synthetic entities.
     */
    protected function get_creatable_entities(): array {
        return [
            'browser games' => [
                'datagenerator' => 'browser_game',
                'required' => ['course', 'name', 'mode'],
            ],
        ];
    }
}
