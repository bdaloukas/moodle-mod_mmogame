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
 * Regression tests migrated from the standalone selftests.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame\local\mode;

use mod_mmogame\local\mode\mmogame_collaborative_catalog as Catalog;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\mode\mmogame_collaborative_catalog::class)]
/**
 * Regression coverage for collaborative catalog integration.
 *
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_catalog
 */
final class collaborative_catalog_integration_test extends \advanced_testcase {
    /**
     * Check the installed avatar, palette and language inventories.
     */
    public function test_installed_catalog_and_language(): void {
        $actual = Catalog::load();
        $this->assertTrue(count($actual['avatars']) >= 4, 'at least four available avatars in Moodle');
        $this->assertTrue(count($actual['palettes']) >= 1, 'at least one palette in Moodle');
        $manager = get_string_manager();
        foreach (['customize', 'nickname', 'avatar', 'palette', 'none', 'localnotice', 'reset', 'player'] as $label) {
            $this->assertTrue(
                $manager->string_exists('collaborationappearance_' . $label, 'mod_mmogame'),
                'language key ' . $label
            );
        }
        foreach (['majority', 'unanimity'] as $rule) {
            $this->assertTrue($manager->string_exists('collaborationmode_' . $rule, 'mod_mmogame'), 'mode language key ' . $rule);
        }
    }
}
