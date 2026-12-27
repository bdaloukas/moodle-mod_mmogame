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
 * Optional report-only history contract; it does not restore playable state.
 * Implementations must reject foreign formats and never include credentials.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface type_history_provider {
    /**
     * Whether the stored activity supports the offline report archive.
     *
     * @param \stdClass $game Activity configuration.
     * @return bool
     */
    public function supports_report_history(\stdClass $game): bool;

    /**
     * Validate canonical archive bytes and the stricter transport policy when requested.
     *
     * @param string $json Archive bytes.
     * @param bool $transport Whether the archive is being transported in activity XML.
     * @return array Validated report data.
     */
    public function decode_report_history(string $json, bool $transport): array;

    /**
     * Maximum size of a stored report archive in bytes.
     *
     * @return int
     */
    public function report_history_max_bytes(): int;

    /**
     * Produce canonical report bytes without changing gameplay data.
     *
     * @param \stdClass $game Activity configuration.
     * @param array|null $saved Previously restored report, if any.
     * @return string
     */
    public function export_report_history(\stdClass $game, ?array $saved): string;
}
