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
 * Form for creating and modifying a game
 *
 * @package    mod_mmogame
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die;

if ($ADMIN->fulltree) {
    require_once(dirname(__FILE__) . '/lib.php');

    // Offer the same optional source archive on the administration page.
    $settings->add(new admin_setting_heading(
        'mod_mmogame/multiinput',
        get_string('multiinput_title', 'mod_mmogame'),
        html_writer::link(
            \mod_mmogame\local\multiinput::download_url(),
            get_string('multiinput_download', 'mod_mmogame') . ' ' . \mod_mmogame\local\multiinput::VERSION,
            ['download' => '']
        ) . html_writer::tag('p', get_string('multiinput_install', 'mod_mmogame'))
    ));

    // General settings.
    $names = core_component::get_plugin_list('mmogametype');
    foreach ($names as $name => $path) {
        if (is_file($path . '/settings.php')) {
            require_once($path . '/settings.php');
        }
    }
}
