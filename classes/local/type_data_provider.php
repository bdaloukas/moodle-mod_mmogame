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

namespace mod_mmogame\local;

use mod_mmogame\local\database\mmogame_database;

/**
 * Explicit ownership contract for type-specific data, including types without own tables.
 * Common lifecycle callers own the lock and transaction; implementations must not commit.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface type_data_provider {
    /**
     * Refuse cross-activity references in the type's storage.
     * @param int $gameid Activity identifier.
     */
    public function assert_activity_boundary(int $gameid): void;

    /**
     * Whether any type-specific records belong to the activity.
     * @param int $gameid Activity identifier.
     * @return bool
     */
    public function has_activity_data(int $gameid): bool;

    /**
     * Delete only type-owned records for the activity after preflight.
     * @param int $gameid Activity identifier.
     */
    public function delete_activity_data(int $gameid): void;

    /**
     * Remove type-specific actor records using the existing database abstraction.
     * @param mmogame_database $db Database adapter.
     * @param \stdClass $game Activity.
     * @param int|null $actorid Actor identifier, or null for all activity actors.
     */
    public function delete_actor_data(mmogame_database $db, \stdClass $game, ?int $actorid): void;

    /**
     * Count orphan records without modifying storage.
     *
     * @return array Read-only orphan counts keyed by the type's storage names.
     */
    public function orphan_counts(): array;
}
