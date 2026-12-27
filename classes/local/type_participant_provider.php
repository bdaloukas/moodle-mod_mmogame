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
 * Optional participant backup contract. The parent owns locking, consent and the transaction.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface type_participant_provider {
    /**
     * Whether this activity configuration supports the participant format.
     *
     * @param \stdClass $game Activity configuration.
     * @return bool
     */
    public function supports_participant_backup(\stdClass $game): bool;

    /**
     * Export all type-owned rows, or refuse the entire activity. No credentials or writes.
     *
     * @param \stdClass $game Source activity.
     * @param participant_mapping $mapping Source reference validator.
     * @return array
     */
    public function export_participants(\stdClass $game, participant_mapping $mapping): array;

    /**
     * Restore validated type-owned data to the fresh activity under the parent transaction.
     *
     * @param \stdClass $game Destination activity.
     * @param array $data Type-specific payload.
     * @param participant_mapping $mapping Reference mapper.
     */
    public function restore_participants(\stdClass $game, array $data, participant_mapping $mapping): void;
}
