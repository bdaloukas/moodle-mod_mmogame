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

use mod_mmogame\local\mode\mmogame_collaborative_bank as Bank;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\mode\mmogame_collaborative_bank::class)]
/**
 * Regression coverage for mmogame collaborative bank.
 *
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_bank
 */
final class mmogame_collaborative_bank_test extends \basic_testcase {
    /**
     * Check acceptance of HTML and plain text only.
     */
    public function test_supported_formats(): void {
        foreach ([0 => false, 1 => true, 2 => true, 3 => false, 4 => false] as $format => $allowed) {
            $this->assertTrue(Bank::supports_format($format) === $allowed, 'format ' . $format);
        }
    }
}
