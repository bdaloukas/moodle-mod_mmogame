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
     * Check CIDR, direct TLS, proxy rejection and loopback policy.
     */
    public function test_network_policy(): void {
        $root = 'https://192.168.10.2/moodle53';
        $server = ['HTTPS' => 'on', 'SERVER_ADDR' => '192.168.10.2', 'HTTP_HOST' => '192.168.10.2'];
        $cidrs = ['192.168.10.0/25', '192.168.11.0/25'];
        $allow = fn($ip, $s = null, $url = null, $lan = true, $ranges = null, $proxy = false) => Network::allowed(
            $url ?? $root,
            $ip,
            $s ?? $server,
            $lan,
            func_num_args() >= 5 ? $ranges : $cidrs,
            $proxy
        );
        $this->assertTrue(count(Network::ranges($cidrs)) === 256, 'bounded address budget');
        foreach (['192.168.10.1', '192.168.10.127', '192.168.11.9', '::ffff:192.168.10.4'] as $ip) {
            $this->assertTrue($allow($ip), 'allowed peer');
        }
        foreach (
            ['192.168.10.128', '192.168.11.128', '192.168.12.2', '127.0.0.1', '::1', '8.8.8.8', '100.64.0.1', '169.254.1.1',
            '2001:db8::1', '192.168.010.4', '192.168.10.4:80', ''] as $ip
        ) {
            $this->assertTrue(!$allow($ip), 'denied peer');
        }
        foreach (
            [[], null, '192.168.10.0/24', ['192.168.10.0/23'], ['192.168.10.1/24'], ['192.168.10.0/24', '192.168.11.0/32'],
            ['192.168.10.0/25', '192.168.10.0/26'], ['192.168.10.0/25', '192.168.10.0/25'], ['8.8.8.0/24'], ['127.0.0.0/24'],
            ['100.64.0.0/24'], ['169.254.0.0/24'], ['172.32.0.0/24'], ['192.168.10.00/24'], ['192.168.10.0/024'],
            ['::ffff:192.168.10.0/24'], ['192.168.10.0/24 '], ['named' => '192.168.10.0/24']] as $invalid
        ) {
            $this->assert_rejected(fn()=>Network::ranges($invalid), 'invalid configuration');
            $this->assertTrue(!$allow('192.168.10.4', $server, $root, true, $invalid), 'invalid configuration fail closed');
        }
        foreach (['10.1.2.0/24', '172.16.0.0/24', '172.31.255.0/24', '192.168.0.0/24'] as $cidr) {
            $this->assertTrue(count(Network::ranges([$cidr])) === 256, 'RFC1918 boundary');
        }
        $this->assertTrue(count(Network::ranges(['192.168.10.4/32'])) === 1, 'single station');
        $this->assertTrue(!$allow('192.168.10.4', $server, $root, false), 'default deny');
        $this->assertTrue(!$allow('192.168.10.4', $server, $root, true, $cidrs, true), 'proxy configuration denied');
        foreach (
            ['HTTP_FORWARDED', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_REAL_IP',
            'HTTP_CLIENT_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_CF_CONNECTING_IP'] as $key
        ) {
            $this->assertTrue(!$allow('192.168.10.4', $server + [$key => '192.168.10.5']), 'forwarding header rejected');
            $this->assertTrue(!$allow('8.8.8.8', $server + [$key => '192.168.10.5']), 'forged address rejected');
        }
        foreach (
            [['HTTPS' => 'off'], ['HTTPS' => ''], ['SERVER_ADDR' => '192.168.10.3'], ['HTTP_HOST' => 'evil.invalid'],
            ['HTTP_HOST' => '192.168.10.2:8443']] as $bad
        ) {
            $this->assertTrue(!$allow('192.168.10.4', $bad + $server), 'invalid direct TLS or authority');
        }
        $this->assertTrue(!$allow('192.168.10.4', array_diff_key($server, ['HTTPS' => true])), 'missing TLS');
        $this->assertTrue(!$allow('192.168.10.4', array_diff_key($server, ['HTTP_HOST' => true])), 'missing authority');
        $this->assertTrue(!$allow('192.168.10.4', array_diff_key($server, ['SERVER_ADDR' => true])), 'missing server address');
        foreach (
            ['http://192.168.10.2', 'https://example.org', 'https://8.8.8.8', 'https://u@192.168.10.2',
            'https://192.168.10.2/?a=b', 'https://192.168.10.2/#x'] as $url
        ) {
            $this->assertTrue(!$allow('192.168.10.4', $server, $url), 'invalid site URL');
        }
        $this->assertTrue($allow(
            '192.168.10.4',
            ['HTTP_HOST' => '192.168.10.2:8443'] + $server,
            'https://192.168.10.2:8443/moodle53'
        ), 'non-default TLS port');
        $this->assertTrue($allow('192.168.10.4', ['HTTP_HOST' => '192.168.10.2:443'] + $server), 'explicit default TLS port');
        $this->assertTrue($allow('192.168.10.4', ['SERVER_ADDR' => '::ffff:192.168.10.2'] + $server), 'mapped server address');
        foreach (['http://localhost/moodle53', 'http://127.0.0.1', 'https://[::1]'] as $url) {
            foreach (['127.0.0.1', '::1', '::ffff:127.0.0.1'] as $ip) {
                $this->assertTrue(Network::allowed($url, $ip), 'legacy loopback');
            }
            $this->assertTrue(!Network::allowed($url, '192.168.10.4'), 'no LAN against localhost');
            $this->assertTrue(
                !Network::allowed($url, '127.0.0.1', ['HTTP_X_FORWARDED_FOR' => '192.168.10.4']),
                'no proxy even on localhost'
            );
        }
    }

    /**
     * Verify rejection without ending a multi-case regression test.
     *
     * @param callable $operation Operation expected to fail.
     * @param string $label Failure context.
     */
    private function assert_rejected(callable $operation, string $label): void {
        try {
            $operation();
        } catch (LogicException $e) {
            $this->assertTrue(true, $label);
            return;
        }
        $this->fail($label . ': expected exception was not thrown');
    }
}
