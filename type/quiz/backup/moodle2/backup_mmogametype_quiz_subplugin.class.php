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
 * This file contains the class for backup of this type plugin
 *
 * @package mmogametype_quiz
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Provides the information to backup quiz type
 *
 * This just adds quiz info
 *
 * @package mmogametype_quiz
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_mmogametype_quiz_subplugin extends backup_subplugin {
    /**
     * Returns the subplugin information to attach to game element
     *
     * @return backup_subplugin_element
     * @throws base_element_struct_exception
     */
    protected function define_type_subplugin_structure(): backup_subplugin_element {
        // The parent format does not attach this subplugin. Keep a second, independent
        // guard against a future caller exposing attempts without an archival policy.
        $subplugin = $this->get_subplugin_element();

        return $subplugin;
    }
}
