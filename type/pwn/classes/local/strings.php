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

namespace mmogametype_pwn\local;

/**
 * String keys required by the PWN client.
 *
 * @package mmogametype_pwn
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class strings {
    /** @var string[] Keys registered for the player. */
    public const CLIENT = [
        'intro_alone', 'intro_aduel', 'intro_classchallenge', 'intro_cooperative', 'intro_majority', 'intro_marathon',
        'intro_puzzle', 'intro_split', 'intro_splitcoop', 'intro_splitrace', 'intro_splitrelay', 'intro_splitsurvival',
        'intro_splitteamrace', 'intro_sprint', 'intro_step', 'intro_unanimity', 'how', 'rules', 'keys', 'pads',
        'player', 'players', 'team', 'teama', 'teamb', 'choose', 'palette', 'start', 'wait', 'loading', 'results',
        'score', 'rank', 'periodpoints', 'round', 'turn', 'next', 'target', 'pointsgoal', 'again', 'left', 'right',
        'drop', 'column', 'columns', 'move', 'waitothers', 'voted', 'vote', 'revote', 'tally', 'stale', 'failed',
        'retry', 'help', 'close', 'lost', 'overflow', 'limitreached', 'solved', 'unsolved', 'reached', 'survival',
        'winner', 'draw', 'won', 'defeat', 'duelnew', 'duelplay', 'duelwait', 'duellast', 'hint', 'nohint', 'hintcols',
        'bestturns', 'complete', 'manual', 'total', 'danger', 'end', 'mode', 'settings', 'back', 'pause', 'resume',
    ];
}
