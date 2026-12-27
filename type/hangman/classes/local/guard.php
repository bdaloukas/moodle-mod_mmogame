<?php
// This file is part of Moodle - https://moodle.org/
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
 * Hangman for Octopus Learning Games.
 *
 * @package mmogametype_hangman
 * @copyright 2026 Vasilis Daloukas
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mmogametype_hangman\local;

/**
 * Serialize moves and teacher changes including matching and both bonus writes.
 */
final class guard {
    /**
     * Run a move atomically while holding the common activity lock.
     *
     * @param int $id Activity instance identifier.
     * @param callable $work Operation to perform under the lock.
     * @return mixed
     */
    public static function run(int $id, callable $work) {
        global $DB;
        return \mod_mmogame\local\legacy_access::with_game_lock($id, static function () use ($DB, $work) {
            $transaction = $DB->start_delegated_transaction();
            try {
                $result = $work();
                $transaction->allow_commit();
                return $result;
            } catch (\Throwable $e) {
                $transaction->rollback($e);
                throw $e;
            }
        });
    }
}
