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
 * Single-server rate limiter with bounded peer and activity buckets.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogame_collaborative_rate {
    /**
     * Rate limit policies indexed by operation.
     */
    public const POLICIES = [
        'traffic' => [300, 10], // All requests, including malformed AJAX envelopes.
        'pinactivity' => [40, 60], // Failed PINs across all peers for one activity bucket.
        'recoveryactivity' => [24, 60], // Failed recovery across peers.
        'pin' => [20, 60], // Failed public activity authorizations across page and AJAX routes.
        'recovery' => [8, 60], // Failed recovery commands; does not block ordinary gameplay.
    ];
    /**
     * Maximum size of a stored rate-limit record in bytes.
     */
    private const MAX_BYTES = 8192;

    /**
     * Use persistent, non-web-accessible Moodle data storage, not a PHP session or purgeable cache.
     */
    private static function directory(): string {
        global $CFG;
        return mmogame_collaborative_network::rate_directory(
            rtrim($CFG->dataroot, '/\\') . DIRECTORY_SEPARATOR . 'mmogame_collaboration_limits',
            $CFG->wwwroot,
            $_SERVER['REMOTE_ADDR'] ?? ''
        );
    }

    /**
     * Bounded 4096 activity buckets; invalid IDs cannot create unbounded files.
     * @param int $cmid Course module identifier.
     * @return string Rate directory.
     */
    private static function activity_directory(int $cmid): string {
        global $CFG;
        return rtrim($CFG->dataroot, '/\\') . DIRECTORY_SEPARATOR . 'mmogame_collaboration_limits' .
            DIRECTORY_SEPARATOR . 'activity' . DIRECTORY_SEPARATOR . substr(hash('sha256', (string)$cmid), 0, 3);
    }

    /**
     * Enforce HTTPS and the site login policy before rate limiting.
     *
     * @return void
     */
    private static function check_network(): void {
        global $CFG;
        if (
            !mmogame_collaborative_network::configured($CFG->wwwroot, $_SERVER['REMOTE_ADDR'] ?? '', $_SERVER) ||
                !empty($CFG->forcelogin)
        ) {
            throw new \LogicException('GUID access denied');
        }
    }

    /**
     * Apply the traffic rate limit to the current request.
     *
     * @return void
     */
    public static function request(): void {
        self::check_network();
        self::run(self::directory(), 'traffic', static fn() => null);
    }

    /**
     * Shared across all public PIN entry points. Teacher capability checks use Guid::activity directly.
     *
     * @param int $cmid Course module identifier.
     * @param int $pin Activity access PIN.
     */
    public static function activity(int $cmid, int $pin): array {
        self::check_network();
        return self::run(self::directory(), 'pin', static fn() => self::run(
            self::activity_directory($cmid),
            'pinactivity',
            static fn() => mmogame_collaborative_guid::activity($cmid, $pin)
        ));
    }

    /**
     * Run the recovery operation subject to the recovery rate limit.
     *
     * @param int $cmid Course module identifier.
     * @param callable $operation Recovery operation callback.
     * @return array Operation result or validated data.
     */
    public static function recovery(int $cmid, callable $operation): array {
        self::check_network();
        return self::run(self::directory(), 'recovery', static fn() => self::run(
            self::activity_directory($cmid),
            'recoveryactivity',
            $operation
        ));
    }

    /**
     * HTML entry points use a simple localized, non-cacheable 429 response.
     *
     * @param mmogame_collaborative_throttled $e Exception to handle.
     */
    public static function page_limit(mmogame_collaborative_throttled $e): void {
        http_response_code(429);
        header('Retry-After: ' . $e->retryafter);
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: text/plain; charset=utf-8');
        echo get_string('collaborationratelimited', 'mod_mmogame');
        exit;
    }

    /**
     * Serialize admission and outcome accounting across PHP workers using a fixed file per scope.
     * Traffic counts at admission; PIN/recovery count failures only. Successful calls never reset failures.
     * Keep the lock across authentication, not across ordinary gameplay dispatch. No reverse lock acquisition.
     * Optional clock is only for standalone deterministic tests; never supplied by an HTTP client.
     *
     * @param string $dir Target directory.
     * @param string $scope Operation scope.
     * @param callable $operation Operation callback.
     * @param int|null $clock Clock or time source for the operation.
     */
    public static function run(string $dir, string $scope, callable $operation, ?int $clock = null): mixed {
        if (!isset(self::POLICIES[$scope])) {
            throw new \LogicException('Unknown rate scope');
        }
        [$limit, $window] = self::POLICIES[$scope];
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Rate storage unavailable');
        }
        $path = $dir . DIRECTORY_SEPARATOR . $scope . '.json';
        $file = @fopen($path, 'c+b');
        if (!$file) {
            throw new \RuntimeException('Rate storage unavailable');
        }
        try {
            if (!flock($file, LOCK_EX)) {
                throw new \RuntimeException('Rate lock unavailable');
            }
            $now = $clock ?? time();
            $raw = stream_get_contents($file, self::MAX_BYTES + 1);
            if ($raw === false || strlen($raw) > self::MAX_BYTES) {
                throw new \RuntimeException('Invalid rate state');
            }
            $times = $raw === '' ? [] : json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
            if (!is_array($times) || !array_is_list($times) || count($times) > $limit) {
                throw new \RuntimeException('Invalid rate state');
            }
            foreach ($times as $stamp) {
                if (!is_int($stamp) || $stamp < 0) {
                    throw new \RuntimeException('Invalid rate timestamp');
                }
            }
            // Future timestamps are retained if the server clock moves backwards.
            $live = array_values(array_filter($times, static fn(int $stamp): bool => $stamp > $now - $window));
            if (count($live) >= $limit) {
                throw new mmogame_collaborative_throttled(max(1, min($window, min($live) - $now + $window)));
            }
            if ($scope === 'traffic') {
                $live[] = $now;
                self::write($file, $live);
                return $operation();
            }
            if ($live !== $times) {
                self::write($file, $live);
            }
            try {
                $result = $operation();
            } catch (mmogame_collaborative_throttled $e) {
                // A denial by a nested limiter is not a new failed credential attempt.
                throw $e;
            } catch (\Throwable $e) {
                $live[] = $clock ?? time();
                self::write($file, $live);
                throw $e;
            }
            return $result;
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }

    /**
     * Write the rate-limit timestamps to the open storage file.
     *
     * @param resource $file Open rate-limit file handle.
     * @param array $times Stored request timestamps.
     * @return void
     */
    private static function write($file, array $times): void {
        $data = json_encode($times, JSON_THROW_ON_ERROR);
        if (!rewind($file) || !ftruncate($file, 0) || fwrite($file, $data) !== strlen($data) || !fflush($file)) {
            throw new \RuntimeException('Rate state write failed');
        }
    }
}
