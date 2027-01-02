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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Distribution and browser configuration for the optional Windows multi-input companion.
 *
 * @package    mod_mmogame
 * @copyright  2027 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame\local;

/**
 * Shared distribution metadata for the optional multi-input companion.
 *
 * @package    mod_mmogame
 * @copyright  2027 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class multiinput {
    /** @var string Bundled companion release. */
    public const VERSION = '1.4.0';

    /**
     * Return the bundled source and installer archive URL.
     *
     * @return \moodle_url
     */
    public static function download_url(): \moodle_url {
        return new \moodle_url('/mod/mmogame/assets/multiinput/mmoGame_MultiInput_Windows_' . self::VERSION . '.zip');
    }

    /**
     * Initialize the optional adapter on a supported game page.
     *
     * @param \moodle_page $page Current page.
     */
    public static function init_page(\moodle_page $page): void {
        $labels = [
            'title', 'ready', 'mice', 'keyboards', 'both', 'start', 'stop', 'needseats', 'visible',
            'mouseassign', 'keyassign', 'active', 'stopped', 'error', 'disconnected', 'install',
            'download', 'notactivated', 'checking', 'verified', 'updateavailable', 'unknown', 'mousewaiting', 'mouseinfo',
            'touchpad', 'touchpadunsupported', 'touchpadinfo',
            'restore', 'restorenone', 'restoreunsupported', 'restoremissing', 'restored', 'saved', 'saveunavailable',
        ];
        // Register translations in Moodle's string cache, not in the limited AMD argument payload.
        $page->requires->strings_for_js(
            array_map(static fn(string $label): string => 'multiinput_' . $label, $labels),
            'mod_mmogame'
        );
        $page->requires->js_call_amd('mod_mmogame/multiinput', 'init', [
            $labels,
            ['downloadurl' => self::download_url()->out(false), 'version' => self::VERSION],
        ]);
    }
}
