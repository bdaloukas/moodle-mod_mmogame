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

/**
 * Session-bound Anagram services for Moodle and PIN guests.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'mmogametype_anagram_get_attempt' => [
        'classname' => \mmogametype_anagram\external\get_attempt::class,
        'description' => 'Resume individual practice or open an asynchronous challenge.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => false,
    ],
    'mmogametype_anagram_set_answer' => [
        'classname' => \mmogametype_anagram\external\set_answer::class,
        'description' => 'Grade an individual Anagram submission and update the round.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => false,
    ],
    'mmogametype_anagram_get_attempts_split' => [
        'classname' => \mmogametype_anagram\external\get_attempts_split::class,
        'description' => 'Open or resume a batch of anagrams for each local player.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => false,
    ],
    'mmogametype_anagram_send_moves_coop' => [
        'classname' => \mmogametype_anagram\external\send_moves_coop::class,
        'description' => 'Place or undo owned letters and vote to pass a shared word.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => false,
    ],
    'mmogametype_anagram_send_answers_split' => [
        'classname' => \mmogametype_anagram\external\send_answers_split::class,
        'description' => 'Check letter order and return the updated anagram boards.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => false,
    ],
];
