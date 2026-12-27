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
 * Explicit localhost or restricted LAN experimental GUID station transport. No Moodle login or legacy session keys.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogame_collaborative_guid {
    /**
     * Explicitly limit the unauthenticated pilot to a local test server.
     *
     * @param string $wwwroot Moodle site base URL.
     * @param string $address Client network address.
     */
    public static function local_site(string $wwwroot, string $address): bool {
        $host = strtolower((string)parse_url($wwwroot, PHP_URL_HOST));
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) &&
            in_array($address, ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true);
    }

    /**
     * Deny hidden/restricted modules and respect a site's forced-login policy.
     *
     * @param \stdClass $game Activity record.
     * @param \stdClass $cm Course module record.
     * @param \stdClass $course Course record.
     * @param \stdClass $section Course section number.
     * @param int $pin Activity access PIN.
     * @param bool $forcelogin Whether site login is required.
     * @param string $wwwroot Moodle site base URL.
     * @param string $address Client network address.
     * @param array $server Server request variables.
     */
    public static function check_activity(
        \stdClass $game,
        \stdClass $cm,
        \stdClass $course,
        \stdClass $section,
        int $pin,
        bool $forcelogin,
        string $wwwroot,
        string $address,
        array $server = []
    ): void {
        if ($game->mode === 'arguegraph') {
            mmogame_arguegraph_browser::require_game($game);
        } else {
            mmogame_collaborative_store::require_browser_game($game, null, 'guid');
        }
        if (
            !mmogame_collaborative_network::configured($wwwroot, $address, $server)
            || $forcelogin
            || $pin <= 0
            || (int)$game->pin !== $pin
                || (int)$game->id !== (int)$cm->instance
                || (int)$game->course !== (int)$course->id
                || (int)$cm->course !== (int)$course->id
                || (int)$cm->section !== (int)$section->id
                || (int)$section->course !== (int)$course->id
                || empty($cm->visible)
                || empty($course->visible)
                || empty($section->visible)
                || !empty($cm->availability)
                || !empty($section->availability)
                || !empty($cm->deletioninprogress)
                || !empty($cm->groupmode)
                || !empty($course->groupmode)
        ) {
            throw new \LogicException('GUID access denied');
        }
    }

    /**
     * Load a fresh PIN and activity configuration on every request.
     *
     * @param int $cmid Course module identifier.
     * @param int $pin Activity access PIN.
     */
    public static function activity(int $cmid, int $pin): array {
        global $DB, $CFG;
        if (
            !defined('MMOGAME_COLLABORATION_GUID_DEV') || !MMOGAME_COLLABORATION_GUID_DEV ||
                !mmogame_collaborative_network::configured(
                    $CFG->wwwroot,
                    $_SERVER['REMOTE_ADDR'] ?? '',
                    $_SERVER
                ) || !empty($CFG->forcelogin) ||
                $cmid <= 0 || $pin <= 0
        ) {
            throw new \LogicException('GUID access denied');
        }
        $cm = get_coursemodule_from_id('mmogame', $cmid, 0, false, MUST_EXIST);
        $course = get_course($cm->course);
        $section = $DB->get_record('course_sections', ['id' => $cm->section], '*', MUST_EXIST);
        $game = $DB->get_record('mmogame', ['id' => $cm->instance, 'course' => $course->id], '*', MUST_EXIST);
        self::check_activity(
            $game,
            $cm,
            $course,
            $section,
            $pin,
            !empty($CFG->forcelogin),
            $CFG->wwwroot,
            $_SERVER['REMOTE_ADDR'] ?? '',
            $_SERVER
        );
        return [$game, $cm, $course];
    }

    /**
     * Require an integer input field at or above the minimum.
     *
     * @param array $p Input record.
     * @param string $key Field name.
     * @param int $minimum Minimum accepted integer.
     * @return int The resulting integer.
     */
    private static function integer(array $p, string $key, int $minimum = 0): int {
        if (!isset($p[$key]) || !is_int($p[$key]) || $p[$key] < $minimum) {
            throw new \InvalidArgumentException('Invalid integer');
        }
        return $p[$key];
    }

    /**
     * All commands operate on the authenticated station, never client-supplied actors.
     *
     * @param \stdClass $game Activity record.
     * @param string $credential Participant or station credential.
     * @param string $action Operation identifier.
     * @param array $p Input or state record.
     */
    public static function dispatch(\stdClass $game, string $credential, string $action, array $p): array {
        global $DB;
        $store = mmogame_collaborative_store::class;
        if ($game->mode === 'arguegraph') {
            return mmogame_arguegraph_browser::station($game, $credential, $action, $p);
        }
        $store::require_browser_game($game, null, 'guid');
        $gid = (int)$game->id;
        $epoch = (int)$game->numgame;
        if ($action === 'start') {
            $count = self::integer($p, 'count');
            if (($p['mode'] ?? null) !== $game->mode || ($count !== 0 && ($count < 2 || $count > 4))) {
                throw new \InvalidArgumentException('Invalid start');
            }
            return ['roundid' => $store::start_browser_round($gid, $epoch, 0, $count, $game->mode, 'guid', $credential)];
        }
        $station = $store::guid_instance($gid, $credential);
        $rid = self::integer($p, 'roundid', 1);
        if (!$station) {
            throw new \LogicException('Unknown station');
        }
        $record = $DB->get_record($store::ROUNDS, ['id' => $rid, 'mmogameid' => $gid, 'numgame' => $epoch,
            'groupkey' => $store::station_key('guid', $station)]);
        if (!$record) {
            throw new \LogicException('Foreign round');
        }
        $state = json_decode($record->roundstate, true, 512, JSON_THROW_ON_ERROR);
        $members = array_values($DB->get_records($store::MEMBERS, ['roundid' => $rid], 'slotnum ASC'));
        $players = [];
        foreach ($members as $member) {
            $player = $DB->get_record('mmogame_aa_users', ['id' => $member->auserid, 'sessionexpires' => 0]);
            if (!$player) {
                throw new \LogicException('Invalid actor');
            }
            $players[(int)$player->id] = $player;
        }
        $actors = mmogame_collaborative_access::station_actors($members, $players, $gid, $station, 'collabguid');
        if ($actors !== $state['players'] || $state['mode'] !== $game->mode) {
            throw new \LogicException('Invalid round');
        }
        switch ($action) {
            case 'read':
                return mmogame_collaborative_access::project(
                    $store::read($gid, $epoch, $rid, $actors[0]),
                    $actors,
                    $rid,
                    $epoch,
                    'ok'
                );
            case 'question':
                $question = $store::bank_details($gid, $epoch, $rid, $actors[0]);
                $question['progress'] = $store::progress($gid, $epoch, $rid, $actors[0]);
                return $question;
            case 'vote':
                $slot = self::integer($p, 'slot');
                $answer = self::integer($p, 'answerid', 1);
                $revision = self::integer($p, 'expectedrevision');
                $key = $p['requestkey'] ?? null;
                if (!isset($actors[$slot]) || !is_string($key) || !preg_match('/\A[a-z0-9_-]{1,64}\z/D', $key)) {
                    throw new \InvalidArgumentException('Invalid vote');
                }
                $result = $store::submit($gid, $epoch, $rid, $actors[$slot], $answer, $revision, $key);
                return mmogame_collaborative_access::project($result['state'], $actors, $rid, $epoch, $result['status']);
            case 'advance':
                $next = $store::advance_bank_round($gid, $epoch, $rid, $actors[0]);
                return ['roundid' => $next, 'finished' => $next === 0];
            case 'profiles':
                return $store::profiles($gid, $epoch, $rid, $station, $actors, null, '', 'guid');
            case 'save_profiles':
                if (
                    !isset($p['token'], $p['profiles']) || !is_string($p['token']) ||
                        !preg_match('/\A[0-9a-f]{64}\z/D', $p['token']) || !is_array($p['profiles'])
                ) {
                    throw new \InvalidArgumentException('Invalid profiles');
                }
                return $store::profiles($gid, $epoch, $rid, $station, $actors, $p['profiles'], $p['token'], 'guid');
            default:
                throw new \InvalidArgumentException('Unknown command');
        }
    }
}
