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
 * Fail-closed direct network policy for the experimental GUID pilot.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogame_collaborative_network {
    /**
     * Maximum number of addresses permitted by the network policy.
     */
    private const MAX_ADDRESSES = 256;

    /**
     * Canonical IPv4, including IPv4-mapped IPv6 sockets.
     *
     * @param string $address Client network address.
     */
    public static function ipv4(string $address): ?string {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $packed = substr($packed, 12);
        }
        return strlen($packed) === 4 ? inet_ntop($packed) : null;
    }

    /**
     * Check whether an address is a private IPv4 address.
     *
     * @param string $address Client network address.
     * @return bool Whether the check succeeds.
     */
    private static function private_ipv4(string $address): bool {
        $ip = self::ipv4($address);
        if ($ip === null) {
            return false;
        }
        $parts = array_map('intval', explode('.', $ip));
        return $parts[0] === 10 || ($parts[0] === 172 && $parts[1] >= 16 && $parts[1] <= 31) ||
            ($parts[0] === 192 && $parts[1] === 168);
    }

    /**
     * Canonical, nonoverlapping RFC1918 ranges; bounded even when the configuration is wrong.
     *
     * @param mixed $cidrs Allowed CIDR ranges.
     */
    public static function ranges(mixed $cidrs): array {
        if (!is_array($cidrs) || !array_is_list($cidrs) || !$cidrs || count($cidrs) > self::MAX_ADDRESSES) {
            throw new \LogicException('Invalid LAN configuration');
        }
        $result = [];
        $total = 0;
        foreach ($cidrs as $cidr) {
            if (
                !is_string($cidr) || !preg_match('~\A([0-9.]+)/(2[4-9]|3[0-2])\z~D', $cidr, $m) ||
                    self::ipv4($m[1]) !== $m[1] || !self::private_ipv4($m[1])
            ) {
                throw new \LogicException('Invalid LAN range');
            }
            // Prefixes of /24 or narrower: arithmetic only on the last octet, portable to 32-bit PHP.
            $size = 1 << (32 - (int)$m[2]);
            $parts = explode('.', $m[1]);
            $last = (int)array_pop($parts);
            $prefix = implode('.', $parts) . '.';
            if ($last % $size !== 0 || $total + $size > self::MAX_ADDRESSES) {
                throw new \LogicException('Noncanonical or oversized LAN configuration');
            }
            for ($n = $last; $n < $last + $size; ++$n) {
                $address = $prefix . $n;
                if (isset($result[$address])) {
                    throw new \LogicException('Overlapping LAN ranges');
                }
                $result[$address] = true;
            }
            $total += $size;
        }
        return $result;
    }

    /**
     * Do not trust proxy metadata; direct Apache/PHP TLS only.
     *
     * @param string $wwwroot Moodle site base URL.
     * @param string $address Client network address.
     * @param array $server Server request variables.
     * @param bool $lan Whether LAN access is enabled.
     * @param mixed $cidrs Allowed CIDR ranges.
     * @param bool $proxy Whether trusted proxy handling is enabled.
     */
    public static function allowed(
        string $wwwroot,
        string $address,
        array $server = [],
        bool $lan = false,
        mixed $cidrs = [],
        bool $proxy = false
    ): bool {
        if ($proxy) {
            return false;
        }
        foreach ($server as $key => $unused) {
            if (
                $key === 'HTTP_FORWARDED' || str_starts_with($key, 'HTTP_X_FORWARDED_') ||
                    in_array($key, ['HTTP_X_REAL_IP', 'HTTP_CLIENT_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_CF_CONNECTING_IP'], true)
            ) {
                return false;
            }
        }
        $url = parse_url($wwwroot);
        if (
            !$url || !isset($url['host'], $url['scheme']) ||
                isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment']) ||
                !in_array($url['scheme'], ['http', 'https'], true)
        ) {
            return false;
        }
        $host = strtolower($url['host']);
        $ip = self::ipv4($address);
        if (in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            return $ip === '127.0.0.1' || $address === '::1';
        }
        if (
            !$lan || $url['scheme'] !== 'https' || !self::private_ipv4($host) || self::ipv4($host) !== $host ||
                $ip === null || !self::private_ipv4($ip) ||
                !in_array(strtolower((string)($server['HTTPS'] ?? '')), ['on', '1'], true) ||
                self::ipv4((string)($server['SERVER_ADDR'] ?? '')) !== $host
        ) {
            return false;
        }
        $authority = $host . (isset($url['port']) && $url['port'] !== 443 ? ':' . $url['port'] : '');
        $actual = strtolower((string)($server['HTTP_HOST'] ?? ''));
        if ($actual !== $authority && !($authority === $host && $actual === $host . ':443')) {
            return false;
        }
        try {
            return isset(self::ranges($cidrs)[$ip]);
        } catch (\LogicException $e) {
            return false;
        }
    }

    /**
     * Check network access using the configured collaboration policy.
     *
     * @param string $wwwroot Moodle site URL.
     * @param string $address Client network address.
     * @param array $server Server request metadata.
     * @return bool Whether the check succeeds.
     */
    public static function configured(string $wwwroot, string $address, array $server = []): bool {
        global $CFG;
        return self::allowed(
            $wwwroot,
            $address,
            $server,
            defined('MMOGAME_COLLABORATION_LAN_DEV') && MMOGAME_COLLABORATION_LAN_DEV === true,
            defined('MMOGAME_COLLABORATION_LAN_CIDRS') ? MMOGAME_COLLABORATION_LAN_CIDRS : [],
            !empty($CFG->reverseproxy) || !empty($CFG->sslproxy)
        );
    }

    /**
     * Separate bounded buckets by direct peer; a hash of an IP is pseudonymous, not anonymous.
     *
     * @param string $base Base value for the operation.
     * @param string $wwwroot Moodle site base URL.
     * @param string $address Client network address.
     */
    public static function rate_directory(string $base, string $wwwroot, string $address): string {
        $host = strtolower((string)parse_url($wwwroot, PHP_URL_HOST));
        if (in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            return $base;
        }
        $ip = self::ipv4($address);
        if ($ip === null || !self::private_ipv4($ip)) {
            throw new \LogicException('Invalid LAN peer');
        }
        return $base . DIRECTORY_SEPARATOR . 'lan' . DIRECTORY_SEPARATOR . hash('sha256', $ip);
    }
}
