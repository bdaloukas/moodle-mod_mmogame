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
 * Opt-in to the existing shared collaboration engine and its stored mode semantics.
 * Other game types may implement their own collaborative services instead.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface type_collaboration_provider {
    /**
     * Shared voting protocol.
     */
    public const VOTING = 'voting-v1';
    /**
     * Shared ArgueGraph protocol.
     */
    public const ARGUEGRAPH = 'arguegraph-v1';
    /**
     * Isolated historical Split test protocol.
     */
    public const SPLIT_TEST = 'split-test-v1';

    /**
     * Declare the compatible shared protocol or null for a type-owned or legacy mode.
     *
     * @param \stdClass $game Stored activity.
     * @return string|null
     */
    public function collaboration_protocol(\stdClass $game): ?string;
}
