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
 * Read-only presentation catalog for local collaborative slots.
 * @package mod_mmogame
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @copyright 2026 Vasilis Daloukas
 */
final class mmogame_collaborative_catalog {
    /**
     * Convert the existing avatar and palette rows to a safe UI catalog.
     *
     * @param array $avatars Available avatar data.
     * @param array $palettes Available colour palette data.
     * @param string $assetroot Filesystem root for appearance assets.
     * @param string $asseturl Base URL for appearance assets.
     */
    public static function build(array $avatars, array $palettes, string $assetroot, string $asseturl): array {
        $result = ['avatars' => [], 'palettes' => []];
        foreach ($avatars as $row) {
            $id = (int)$row->id;
            $dir = (string)$row->directory;
            $file = (string)$row->filename;
            if (
                $id <= 0 || !preg_match('/\A[a-zA-Z0-9_-]+\z/', $dir) ||
                    !preg_match('/\A[a-zA-Z0-9_-]+\.(?:svg|png|jpg|jpeg|webp)\z/i', $file) ||
                    !is_file($assetroot . '/' . $dir . '/' . $file)
            ) {
                continue;
            }
            $result['avatars'][] = ['id' => $id, 'label' => $dir . ' / ' . pathinfo($file, PATHINFO_FILENAME),
                'url' => rtrim($asseturl, '/') . '/' . rawurlencode($dir) . '/' . rawurlencode($file)];
        }
        foreach ($palettes as $row) {
            $id = (int)$row->id;
            $colors = [];
            for ($i = 1; $i <= 5; $i++) {
                $value = filter_var(
                    $row->{'colorsort' . $i} ?? null,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 0, 'max_range' => 0xffffff]]
                );
                if ($value === false) {
                    break;
                }
                $colors[] = sprintf('#%06x', $value);
            }
            if ($id > 0 && count($colors) === 5) {
                $result['palettes'][] = ['id' => $id, 'label' => (string)$row->name, 'colors' => $colors];
            }
        }
        return $result;
    }

    /**
     * Read the same catalogs as QuizSplit, without creating legacy grades or players.
     */
    public static function load(): array {
        global $DB, $CFG;
        return self::build(
            $DB->get_records('mmogame_aa_avatars', [], 'directory ASC, filename ASC', 'id,directory,filename'),
            $DB->get_records(
                'mmogame_aa_colorpalettes',
                [],
                'hue ASC, id ASC',
                'id,name,colorsort1,colorsort2,colorsort3,colorsort4,colorsort5'
            ),
            $CFG->dirroot . '/mod/mmogame/assets/avatars',
            (new \moodle_url('/mod/mmogame/assets/avatars'))->out(false)
        );
    }
}
