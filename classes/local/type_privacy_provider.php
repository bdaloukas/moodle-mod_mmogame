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

/**
 * Optional type-specific attempt projection used after the parent verifies account ownership.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface type_privacy_provider {
    /**
     * Whether the mode can support an individual projection after common ownership checks.
     *
     * @param \stdClass $game Activity settings.
     * @return bool
     */
    public function permits_individual_projection(\stdClass $game): bool;

    /**
     * Detect historical type-specific shared markers for this actor.
     * @param array $scope Activity and actor identifiers.
     * @return bool
     */
    public function has_shared_markers(array $scope): bool;

    /**
     * Return non-sensitive counts for the scoped actor.
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public function actor_counts(array $scope): array;

    /**
     * Return the explicitly allowlisted projection for an approved private actor.
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public function project_actor(array $scope): array;
}
