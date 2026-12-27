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
 * Contract implemented by each installed game type.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface type_provider extends type_data_provider {
    /**
     * List declared modes.
     *
     * @return mode_definition[] Modes keyed by stored identifier.
     */
    public function modes(): array;

    /**
     * Validate mode-specific configuration without modifying data.
     *
     * @param \stdClass $game Proposed configuration.
     * @return array Form field names mapped to language string identifiers.
     */
    public function validate(\stdClass $game): array;

    /**
     * Add type-specific form fields.
     *
     * @param object $form Moodle form.
     */
    public function define_form(object $form): void;

    /**
     * Restore type-specific form defaults.
     *
     * @param object $data Default values.
     */
    public function set_defaults(object $data): void;

    /**
     * Prepare type-specific fields for persistence.
     *
     * @param \stdClass $game Proposed configuration.
     */
    public function prepare(\stdClass $game): void;

    /**
     * Allowlist portable mode parameters; reject unsupported values.
     *
     * @param \stdClass $game Activity settings.
     * @return string|null
     */
    public function portable_params(\stdClass $game): ?string;

    /**
     * Register type-specific client strings.
     *
     * @param \moodle_page $page Current page.
     * @param mode_definition $mode Selected mode.
     */
    public function client_strings(\moodle_page $page, mode_definition $mode): void;
}
