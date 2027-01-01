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

use mod_mmogame\local\mode\mmogame_collaborative_rate as Rate;
use mod_mmogame\local\mode\mmogame_collaborative_throttled as Throttled;
use LogicException;
use RuntimeException;
use JsonException;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\mode\mmogame_collaborative_rate::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\mode\mmogame_collaborative_throttled::class)]
/**
 * Regression coverage for mmogame collaborative rate.
 *
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_rate
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_throttled
 */
final class mmogame_collaborative_rate_test extends \advanced_testcase {
    /**
     * Check expiry, failure accounting, independent scopes and corrupted files.
     */
    public function test_rate_limits(): void {
        $this->resetAfterTest(true);
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mmogame-rate-test-' . bin2hex(random_bytes(12));
        $ok = static fn()=>42;
        $bad = static function () {
            throw new LogicException('Rejected');
        };
        $reject = function (string $scope, int $at) use ($dir, $bad): void {
            try {
                Rate::run($dir, $scope, $bad, $at);
            } catch (LogicException $e) {
                $this->assertTrue($e->getMessage() === 'Rejected', 'under limit');
                return;
            }
            $this->fail('Expected original failure');
        };
        $limited = function (string $scope, int $at, int $retry) use ($dir): void {
            try {
                Rate::run($dir, $scope, static function () {
                    throw new RuntimeException('Callback executed');
                }, $at);
            } catch (Throttled $e) {
                $this->assertTrue($e->retryafter === $retry, 'retry-after');
                return;
            }
            $this->fail('Expected throttle');
        };
        try {
            for ($i = 0; $i < 20; $i++) {
                $reject('pin', 1000);
                if ($i < 19) {
                    $this->assertTrue(Rate::run($dir, 'pin', $ok, 1000) === 42, 'success does not erase failure');
                }
            }
            $limited('pin', 1000, 60);
            $limited('pin', 1059, 1);
            $limited('pin', 990, 60); // Clock moves backwards; fail conservatively.
            $this->assertTrue(Rate::run($dir, 'pin', $ok, 1060) === 42, 'window expiry');
            $reject('pin', 1060);
            for ($i = 0; $i < 8; $i++) {
                $reject('recovery', 1060);
            }
            $limited('recovery', 1060, 60);
            $this->assertTrue(Rate::run($dir, 'pin', $ok, 1060) === 42, 'recovery does not block PIN');
            $this->assertTrue(Rate::run($dir, 'recovery', $ok, 1120) === 42, 'recovery expires');
            for ($i = 0; $i < 300; $i++) {
                $this->assertTrue(Rate::run($dir, 'traffic', $ok, 2000) === 42, 'traffic admitted');
            }
            $limited('traffic', 2000, 10);
            $limited('traffic', 2009, 1);
            $this->assertTrue(Rate::run($dir, 'traffic', $ok, 2010) === 42, 'traffic expires');
            $this->assertTrue(Rate::run($dir, 'pin', $ok, 2010) === 42, 'independent scopes');
            foreach (glob($dir . '/*.json') as $path) {
                $this->assertTrue(is_array(json_decode(file_get_contents($path), true)), 'only timestamp state');
                $this->assertTrue(filesize($path) < 8192, 'bounded storage');
            }
            $this->assertTrue(count(glob($dir . '/*.json')) === 3, 'fixed buckets');
            foreach (['{"unexpected":1}', '["1000"]', '[null]', 'broken', str_repeat('x', 8193)] as $raw) {
                file_put_contents($dir . '/pin.json', $raw);
                $denied = false;
                try {
                    Rate::run($dir, 'pin', $ok, 3000);
                } catch (RuntimeException | JsonException $e) {
                    $denied = true;
                }
                $this->assertTrue($denied, 'corrupt state fails closed');
            }
            try {
                Rate::run($dir, '../other', $ok, 3000);
                throw new RuntimeException('Invalid scope accepted');
            } catch (LogicException $e) {
                $this->assertTrue(true, 'scope fixed');
            }
        } finally {
            foreach (glob($dir . '/*') ?: [] as $path) {
                unlink($path);
            }
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    /**
     * Distributed failures cannot bypass the activity limiter.
     */
    public function test_nested_activity_limit(): void {
        $this->resetAfterTest(true);
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mmogame-rate-test-' . bin2hex(random_bytes(12));
        $activity = $base . DIRECTORY_SEPARATOR . 'activity';
        $bad = static function () {
            throw new LogicException('Rejected');
        };
        try {
            for ($i = 0; $i < 40; $i++) {
                $peer = $base . DIRECTORY_SEPARATOR . 'peer' . $i;
                try {
                    Rate::run($peer, 'pin', static fn() => Rate::run($activity, 'pinactivity', $bad, 1000), 1000);
                    $this->fail('Invalid credentials accepted');
                } catch (LogicException $e) {
                    $this->assertSame('Rejected', $e->getMessage());
                }
            }
            $peer = $base . DIRECTORY_SEPARATOR . 'fresh';
            try {
                Rate::run($peer, 'pin', static fn() => Rate::run($activity, 'pinactivity', static fn() => 42, 1000), 1000);
                $this->fail('Activity limit bypassed');
            } catch (Throttled $e) {
                $this->assertSame(60, $e->retryafter);
            }
            $this->assertSame('', file_get_contents($peer . '/pin.json'));
            $this->assertSame(42, Rate::run($peer, 'pin', static fn() => Rate::run(
                $activity,
                'pinactivity',
                static fn() => 42,
                1060
            ), 1060));
        } finally {
            foreach (glob($base . '/*') ?: [] as $dir) {
                foreach (glob($dir . '/*') ?: [] as $file) {
                    unlink($file);
                }
                rmdir($dir);
            }
            if (is_dir($base)) {
                rmdir($base);
            }
        }
    }
}
