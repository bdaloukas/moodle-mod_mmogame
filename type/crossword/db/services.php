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
 * Crossword Split services. Session admission is shared with the parent activity.
 *
 * @package mmogametype_crossword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'mmogametype_crossword_get_attempts_split' => [
        'classname' => \mmogametype_crossword\external\get_attempts_split::class,
        'description' => 'Open or resume each authenticated seat on this station.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => false,
    ],
    'mmogametype_crossword_send_answers_split' => [
        'classname' => \mmogametype_crossword\external\send_answers_split::class,
        'description' => 'Check a word, reveal a word or start the next completed round.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => false,
    ],
];
