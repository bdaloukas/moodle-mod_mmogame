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
 * Regression coverage for mmogame collaborative catalog.
 *
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_catalog
 */
final class mmogame_collaborative_catalog_test extends \basic_testcase {
    /**
     * Check path validation, colour conversion and every bundled avatar.
     */
    public function test_catalog_and_inventory(): void {
        $avatars = [
            (object)['id' => '1', 'directory' => 'animals', 'filename' => 'octopus.svg'],
            (object)['id' => '2', 'directory' => 'cartoon', 'filename' => 'robot.svg'],
            (object)['id' => 3, 'directory' => '..', 'filename' => 'octopus.svg'],
            (object)['id' => 4, 'directory' => 'animals', 'filename' => '../cartoon/robot.svg'],
            (object)['id' => 5, 'directory' => 'animals', 'filename' => 'missing.svg'],
            (object)['id' => 0, 'directory' => 'animals', 'filename' => 'octopus.svg'],
            (object)['id' => 6, 'directory' => 'animals', 'filename' => 'octopus.php'],
            (object)['id' => 7, 'directory' => 'animals', 'filename' => 'octopus.svg?x=1'],
        ];
        $palette = (object)['id' => '12', 'name' => 'Example', 'colorsort1' => '0', 'colorsort2' => '255',
            'colorsort3' => '16777215', 'colorsort4' => '65536', 'colorsort5' => '1'];
        $palettes = [$palette];
        foreach ([-1, 16777216, 'bad', null, '1.2'] as $i => $value) {
            $bad = clone $palette;
            $bad->id = 20 + $i;
            $bad->colorsort3 = $value;
            $palettes[] = $bad;
        }
        $result = Catalog::build(
            $avatars,
            $palettes,
            dirname(__DIR__, 3) . '/assets/avatars',
            'http://localhost/moodle53/mod/mmogame/assets/avatars'
        );
        $this->assertTrue(array_column($result['avatars'], 'id') === [1, 2], 'only valid local avatar records');
        $this->assertTrue(
            $result['avatars'][0]['url'] === 'http://localhost/moodle53/mod/mmogame/assets/avatars/animals/octopus.svg',
            'Moodle base path preserved'
        );
        $this->assertTrue($result['avatars'][1]['label'] === 'cartoon / robot', 'label');
        $this->assertTrue(array_column($result['palettes'], 'id') === [12], 'reject invalid colours');
        $this->assertTrue(
            $result['palettes'][0]['colors'] === ['#000000', '#0000ff', '#ffffff', '#010000', '#000001'],
            'five sorted colour values'
        );
        $this->assertTrue(Catalog::build([], [], '', '') === ['avatars' => [], 'palettes' => []], 'empty catalogs');
        // Verify the bundled SVG inventory against the same validation used for the DB catalog.
        $inventory = [];
        foreach (glob(dirname(__DIR__, 3) . '/assets/avatars/*/*.svg') as $path) {
            $inventory[] = (object)['id' => count($inventory) + 1, 'directory' => basename(dirname($path)),
                'filename' => basename($path)];
        }
        $all = Catalog::build($inventory, [], dirname(__DIR__, 3) . '/assets/avatars', '/mod/mmogame/assets/avatars');
        $this->assertTrue(count($inventory) > 4, 'bundled avatar inventory');
        $this->assertTrue(count($all['avatars']) === count($inventory), 'all bundled SVGs pass path validation');
    }
}
