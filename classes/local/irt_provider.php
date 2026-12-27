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
 * Optional adapter for the common IRT analysis engine.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface irt_provider {
    /**
     * Whether IRT is supported for a stored activity.
     *
     * @param \stdClass $game Activity settings.
     * @return bool
     */
    public function supports_irt(\stdClass $game): bool;

    /**
     * Read IRT input within the authorised activity and period.
     *
     * @param mmogame $game Game instance.
     * @param \context $context Activity context.
     * @param array|null $responses Responses.
     * @param array|null $mapqueries Questions.
     * @param array|null $mapusers Users.
     * @param string $filter Compiled safe filter.
     * @param array $params Bound filter values.
     * @return array
     */
    public function read_irt(
        mmogame $game,
        \context $context,
        ?array &$responses,
        ?array &$mapqueries,
        ?array &$mapusers,
        string $filter,
        array $params
    ): array;
}
