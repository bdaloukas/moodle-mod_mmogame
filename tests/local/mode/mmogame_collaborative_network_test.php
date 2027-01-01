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

use mod_mmogame\local\mode\mmogame_collaborative_network as Network;
use LogicException;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\mode\mmogame_collaborative_network::class)]
/**
 * Regression coverage for mmogame collaborative network.
 *
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_network
 */
final class mmogame_collaborative_network_test extends \basic_testcase {
    /**
     * Public HTTPS works without development configuration, but transport and authority are fail-closed.
     */
    public function test_network_policy(): void {
        $root = 'https://moodle.example.org/moodle';
        $server = ['HTTPS' => 'on', 'SERVER_ADDR' => '192.0.2.10', 'HTTP_HOST' => 'moodle.example.org'];
        foreach (['192.0.2.20', '192.168.10.4', '2001:db8::1', '::ffff:192.0.2.20'] as $peer) {
            $this->assertTrue(Network::allowed($root, $peer, $server));
        }
        foreach (['', 'not-an-ip', '192.168.010.4', '192.0.2.20:80', '2001:db8::1%eth0'] as $peer) {
            $this->assertFalse(Network::allowed($root, $peer, $server));
        }
        foreach (
            ['HTTP_FORWARDED', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_HOST',
                'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_CF_CONNECTING_IP'] as $key
        ) {
            $this->assertFalse(Network::allowed($root, '192.0.2.20', $server + [$key => '192.0.2.21']));
        }
        $this->assertFalse(Network::allowed($root, '192.0.2.20', $server, true));
        foreach (
            [['HTTPS' => 'off'], ['HTTPS' => ''], ['SERVER_ADDR' => 'invalid'], ['HTTP_HOST' => 'evil.invalid'],
                ['HTTP_HOST' => 'moodle.example.org:8443']] as $bad
        ) {
            $this->assertFalse(Network::allowed($root, '192.0.2.20', $bad + $server));
        }
        foreach (['HTTPS', 'HTTP_HOST', 'SERVER_ADDR'] as $key) {
            $this->assertFalse(Network::allowed($root, '192.0.2.20', array_diff_key($server, [$key => true])));
        }
        foreach (
            ['http://moodle.example.org', 'https://user@moodle.example.org', 'https://moodle.example.org/?a=b',
                'https://moodle.example.org/#x', 'https://moodle-.example.org', 'https://moodle.example.org.evil'] as $url
        ) {
            $this->assertFalse(Network::allowed($url, '192.0.2.20', $server));
        }
        $this->assertTrue(Network::allowed(
            'https://moodle.example.org:8443/moodle',
            '192.0.2.20',
            ['HTTP_HOST' => 'moodle.example.org:8443'] + $server
        ));
        $this->assertTrue(Network::allowed($root, '192.0.2.20', ['HTTP_HOST' => 'moodle.example.org:443'] + $server));
        $this->assertTrue(Network::allowed(
            'https://192.0.2.10',
            '198.51.100.1',
            ['HTTP_HOST' => '192.0.2.10'] + $server
        ));
        $this->assertFalse(Network::allowed(
            'https://192.0.2.11',
            '198.51.100.1',
            ['HTTP_HOST' => '192.0.2.11'] + $server
        ));
        $this->assertTrue(Network::allowed(
            'https://[2001:db8::10]',
            '2001:db8::2',
            ['HTTP_HOST' => '[2001:db8::10]', 'SERVER_ADDR' => '2001:db8::10'] + $server
        ));
        foreach (['http://localhost/moodle', 'http://127.0.0.1', 'https://[::1]'] as $url) {
            foreach (['127.0.0.1', '::1', '::ffff:127.0.0.1'] as $peer) {
                $this->assertTrue(Network::allowed($url, $peer));
            }
            $this->assertFalse(Network::allowed($url, '192.168.10.4'));
            $this->assertFalse(Network::allowed($url, '127.0.0.1', ['HTTP_X_FORWARDED_FOR' => '192.168.10.4']));
        }
    }

    /**
     * Bucket scheme is fixed and normalises mapped IPv4 and IPv6 prefixes.
     */
    public function test_bounded_peer_buckets(): void {
        $root = 'https://moodle.example.org';
        $base = '/rate';
        $bucket = fn($ip) => Network::rate_directory($base, $root, $ip);
        $this->assertSame($bucket('192.0.2.1'), $bucket('::ffff:192.0.2.1'));
        $this->assertSame($bucket('2001:db8:1:2::1'), $bucket('2001:db8:1:2:ffff::4'));
        $this->assertSame($base, Network::rate_directory($base, 'http://localhost', '127.0.0.1'));
        $dirs = [];
        for ($i = 0; $i < 5000; $i++) {
            $dir = $bucket('2001:db8:' . dechex($i) . '::1');
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{3}\z/D', basename($dir));
            $dirs[$dir] = true;
        }
        $this->assertLessThanOrEqual(4096, count($dirs));
        $this->expectException(LogicException::class);
        $bucket('not-an-ip');
    }
}
