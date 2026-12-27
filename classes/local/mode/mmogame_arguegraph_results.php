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

namespace mod_mmogame\local\mode;

/**
 * Read-only report export; authentication belongs to the calling page.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogame_arguegraph_results {
    /**
     * Render the requested CSV dataset for a supported session report.
     *
     * @param array $report Session report.
     * @param int $cmid Course module identifier.
     * @param string $dataset Requested export dataset identifier.
     * @return string The resulting string.
     */
    public static function csv(array $report, int $cmid, string $dataset): string {
        if ($report['phase'] === 'initial_cancelled' && $dataset === 'initial') {
            return mmogame_arguegraph_csv::render_initial($report['data'], $cmid, $report['epoch']);
        }
        if (
            $report['phase'] === 'collaborative_complete' &&
                in_array($dataset, ['players', 'pairs', 'questions', 'responses', 'practice'], true)
        ) {
            return mmogame_arguegraph_csv::render($report['data'], $dataset, $cmid, $report['epoch']);
        }
        throw new \LogicException('Dataset unavailable for this session');
    }
}
