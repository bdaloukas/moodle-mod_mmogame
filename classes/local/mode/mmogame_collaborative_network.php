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
 * Direct HTTPS (or local loopback) policy for GUID stations.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogame_collaborative_network {
    /**
     * Canonical binary address; collapse IPv4-mapped IPv6.
     * @param string $address Direct network address.
     * @return string|null Canonical packed address.
     */
    private static function packed(string $address): ?string {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            return substr($packed, 12);
        }
        return $packed;
    }

    /**
     * Reject forwarded metadata and require direct HTTPS with matching site authority.
     * Loopback HTTP is allowed only on a loopback Moodle site.
     * @param string $wwwroot Moodle site base URL.
     * @param string $address Client network address.
     * @param array $server Server request variables.
     * @param bool $proxy Whether Moodle is configured for proxy handling.
     * @return bool Whether access is allowed.
     */
    public static function allowed(string $wwwroot, string $address, array $server = [], bool $proxy = false): bool {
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
        $peer = self::packed($address);
        if (
            !$url || !isset($url['host'], $url['scheme']) || $peer === null ||
                isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment']) ||
                !in_array($url['scheme'], ['http', 'https'], true)
        ) {
            return false;
        }
        $host = strtolower($url['host']);
        if (in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            return $peer === inet_pton('127.0.0.1') || $peer === inet_pton('::1');
        }
        // Never allow cleartext credentials, spoofed Host headers or TLS termination inferred from headers.
        $serverip = self::packed((string)($server['SERVER_ADDR'] ?? ''));
        if (
            $url['scheme'] !== 'https' || $serverip === null ||
                !in_array(strtolower((string)($server['HTTPS'] ?? '')), ['on', '1'], true)
        ) {
            return false;
        }
        $hostip = self::packed(trim($host, '[]'));
        if ($hostip !== null) {
            if ($hostip !== $serverip) {
                return false;
            }
        } else if (
            strlen($host) > 253 ||
                !preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $host)
        ) {
            return false;
        }
        $authority = $host . (isset($url['port']) && $url['port'] !== 443 ? ':' . $url['port'] : '');
        $actual = strtolower((string)($server['HTTP_HOST'] ?? ''));
        return $actual === $authority || ($authority === $host && $actual === $host . ':443');
    }

    /**
     * Respect the site's configured network topology; proxies remain unsupported.
     * @param string $wwwroot Moodle site URL.
     * @param string $address Client network address.
     * @param array $server Server request metadata.
     * @return bool Whether access is allowed.
     */
    public static function configured(string $wwwroot, string $address, array $server = []): bool {
        global $CFG;
        return self::allowed($wwwroot, $address, $server, !empty($CFG->reverseproxy) || !empty($CFG->sslproxy));
    }

    /**
     * Bounded 4096 peer buckets, with IPv6 grouped by /64.
     * No raw address is written to disk; collisions share limits.
     * @param string $base Base value for the operation.
     * @param string $wwwroot Moodle site base URL.
     * @param string $address Direct network address.
     * @return string Rate directory.
     */
    public static function rate_directory(string $base, string $wwwroot, string $address): string {
        $peer = self::packed($address);
        if ($peer === null) {
            throw new \LogicException('Invalid direct peer');
        }
        $host = strtolower((string)parse_url($wwwroot, PHP_URL_HOST));
        if (in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            return $base;
        }
        $identity = strlen($peer) === 16 ? "6" . substr($peer, 0, 8) : "4" . $peer;
        return $base . DIRECTORY_SEPARATOR . 'peer' . DIRECTORY_SEPARATOR . substr(hash('sha256', $identity), 0, 3);
    }
}
