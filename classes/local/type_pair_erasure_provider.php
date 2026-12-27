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

use mod_mmogame\local\backup\participant_mapping;

/**
 * Optional erasure validation contract for terminal legacy pair protocols.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface type_pair_erasure_provider extends type_erasure_provider, type_pair_participant_provider {
    /**
     * Validate all type-owned pair dependencies without requiring a current question bank.
     * No writes, locks or authorization decisions are allowed here.
     *
     * @param \stdClass $game Activity configuration.
     * @param participant_mapping $mapping Registered actors and terminal pairs.
     */
    public function validate_pair_erasure(\stdClass $game, participant_mapping $mapping): void;
}
