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
//
// Sometimes, changes between versions involve
// alterations to database structures and other
// major things that may break installations.
//
// The upgrade function in this file will attempt
// to perform all the necessary actions to upgrade
// your older installation to the current version.
//
// If there's something it cannot do itself, it
// will tell you what you need to do.
//
// The commands in here will all be database-neutral,
// using the methods of database_manager class
//
// Please do not forget to use upgrade_set_timeout()
// before any action that may take longer time to finish.

/**
 * Web service for mod mmogame
 *
 * @package    mod_mmogame
 * @subpackage db
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'mod_mmogame_start_session' => [
        'classname'     => 'mod_mmogame\external\start_session',
        'description'   => 'Start usersession and gets the list of avatars and color palettes.',
        'type'          => 'read',
        'ajax'          => true,
        'loginrequired' => false,
    ],
    'mod_mmogame_start_sessions' => [
        'classname'     => 'mod_mmogame\external\start_sessions',
        'description'   => 'Start usersession for many users and gets the list of avatars and colorpalettes.',
        'type'          => 'read',
        'methodname'    => 'execute',
        'ajax'          => true,
        'loginrequired' => false,
    ],
    'mod_mmogame_collaboration_read' => [
        'classname' => 'mod_mmogame\external\collaboration_round',
        'methodname' => 'read',
        'description' => 'Read a collaborative round owned by the station.',
        'type' => 'read',
        'ajax' => true,
        'loginrequired' => true,
        'capabilities' => 'mod/mmogame:play',
    ],
    'mod_mmogame_collaboration_vote' => [
        'classname' => 'mod_mmogame\external\collaboration_round',
        'methodname' => 'vote',
        'description' => 'Submit a local collaborative vote.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'capabilities' => 'mod/mmogame:play',
    ],
    'mod_mmogame_collaboration_close' => [
        'classname' => 'mod_mmogame\external\collaboration_round',
        'methodname' => 'close',
        'description' => 'Close an unresolved collaborative round.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'capabilities' => 'mod/mmogame:manage',
    ],
    'mod_mmogame_collaboration_question' => [
        'classname' => 'mod_mmogame\external\collaboration_round',
        'methodname' => 'question',
        'description' => 'Read the frozen question and terminal scores for an owned collaborative round.',
        'type' => 'read',
        'ajax' => true,
        'loginrequired' => true,
        'capabilities' => 'mod/mmogame:play',
    ],
    'mod_mmogame_collaboration_advance' => [
        'classname' => 'mod_mmogame\external\collaboration_round',
        'methodname' => 'advance',
        'description' => 'Advance a terminal development round to the next eligible question.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'capabilities' => 'mod/mmogame:play',
    ],
    'mod_mmogame_collaboration_start' => [
        'classname' => 'mod_mmogame\external\collaboration_round',
        'methodname' => 'start',
        'description' => 'Start or resume an authenticated development station.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'capabilities' => 'mod/mmogame:play',
    ],
    'mod_mmogame_collaboration_profiles' => [
        'classname' => 'mod_mmogame\external\collaboration_round',
        'methodname' => 'profiles',
        'description' => 'Read own collaborative appearance.',
        'type' => 'read',
        'ajax' => true,
        'loginrequired' => true,
        'capabilities' => 'mod/mmogame:play',
    ],
    'mod_mmogame_collaboration_save_profiles' => [
        'classname' => 'mod_mmogame\external\collaboration_round',
        'methodname' => 'save_profiles',
        'description' => 'Save own collaborative appearance.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'capabilities' => 'mod/mmogame:play',
    ],
];
