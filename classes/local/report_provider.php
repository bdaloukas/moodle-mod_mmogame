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
 * Optional report capability; a type without this interface has no legacy reports.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface report_provider {
    /**
     * List supported report identifiers and translated titles.
     *
     * @param \stdClass $game Activity settings.
     * @return array
     */
    public function reports(\stdClass $game): array;

    /**
     * Display an authorised report.
     *
     * @param string $report Report identifier.
     */
    public function display_report(string $report): void;

    /**
     * Extend the navigation for this type only.
     *
     * @param \settings_navigation $settings Navigation settings.
     * @param \navigation_node $node Activity node.
     */
    public function report_navigation(\settings_navigation $settings, \navigation_node $node): void;
}
