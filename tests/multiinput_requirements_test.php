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

namespace mod_mmogame;

use mod_mmogame\local\multiinput;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(multiinput::class)]
/**
 * Regression coverage for the Moodle AMD argument size limit.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2027 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \mod_mmogame\local\multiinput
 */
final class multiinput_requirements_test extends \advanced_testcase {
    /**
     * The real requirements manager must accept the initialization without debugging notices.
     */
    public function test_init_page_respects_amd_argument_limit(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->debugdeveloper = true;
        $page = new \moodle_page();
        multiinput::init_page($page);
        $this->assertDebuggingNotCalled();
    }
}
