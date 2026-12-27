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

namespace mod_mmogame\local;

use core\context\module;
use core\lock\lock_config;
use core_external\external_api;
use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\mode\mmogame_collaborative_rate as Rate;
use mod_mmogame\local\mode\mmogame_collaborative_throttled as Throttled;

/**
 * Moodle-specific identity boundary for the legacy quiz external services.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class legacy_access {
    /**
     * @var ?int Activity locked by the current request, including internal split calls.
     */
    private static ?int $lockedgameid = null;

    /**
     * Serialize legacy service operations with collaborative operations and erasure.
     * A nested split read may reuse only the same activity lock.
     * The external operation must not run inside an enclosing transaction.
     *
     * @param int $gameid Activity instance identifier.
     * @param callable $operation Operation to execute while holding the lock.
     * @return mixed Operation result.
     */
    public static function with_game_lock(int $gameid, callable $operation): mixed {
        global $DB;
        if ($gameid <= 0 || $DB->is_transaction_started()) {
            throw new \LogicException('Invalid legacy operation scope or enclosing transaction');
        }
        if (self::$lockedgameid !== null) {
            if (self::$lockedgameid !== $gameid) {
                throw new \LogicException('Nested legacy operation changed activity');
            }
            return $operation();
        }
        $lock = lock_config::get_lock_factory('mod_mmogame_collaboration')->get_lock('game_' . $gameid, 10);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        self::$lockedgameid = $gameid;
        try {
            return $operation();
        } finally {
            self::$lockedgameid = null;
            $lock->release();
        }
    }

    /**
     * Load a legacy page's game under the shared lock. The constructor can write state rows.
     * The caller must enforce login and the page-specific capability before calling.
     *
     * @param int $cmid Course module identifier.
     * @param callable $operation Operation receiving the fresh game object.
     * @return mixed Operation result.
     */
    public static function with_page_game(int $cmid, callable $operation): mixed {
        global $DB;
        $cm = get_coursemodule_from_id('mmogame', $cmid, 0, false, MUST_EXIST);
        $gameid = (int)$cm->instance;
        return self::with_game_lock($gameid, static function () use ($DB, $cmid, $gameid, $cm, $operation) {
            $freshcm = get_coursemodule_from_id('mmogame', $cmid, 0, false, MUST_EXIST);
            $record = $DB->get_record('mmogame', ['id' => $gameid, 'course' => $cm->course], '*', MUST_EXIST);
            if (
                (int)$freshcm->instance !== $gameid || (int)$freshcm->course !== (int)$cm->course ||
                !empty($freshcm->deletioninprogress) || type_registry::mode($record)->gameclass === null
            ) {
                throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
            }
            $game = mmogame::create(new mmogame_database_moodle(), $gameid);
            if (!$game) {
                throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
            }
            return $operation($game);
        });
    }

    /**
     * Authorize a report in its actual module context, not in the viewer's personal context.
     * The caller must have called require_login for this module. Reports are not group-filtered.
     *
     * @param \stdClass $cm Course module record.
     * @return module Authorized context.
     */
    public static function require_report_context(\stdClass $cm): module {
        $context = module::instance($cm->id);
        require_capability('mod/mmogame:viewreports', $context);
        if (groups_get_activity_groupmode($cm) != NOGROUPS) {
            require_capability('moodle/site:accessallgroups', $context);
        }
        return $context;
    }

    /**
     * Locate the activity, acquire its lock, then resolve the credential again.
     * Never use a pre-lock actor row for authorization or writes.
     *
     * @param string $sessionkey Presented credential.
     * @param callable $operation Operation receiving the fresh actor record.
     * @param mixed $missing Result for a missing or expired credential.
     * @return mixed Operation result.
     */
    public static function with_session_lock(string $sessionkey, callable $operation, mixed $missing): mixed {
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $sessionkey)) {
            return $missing;
        }
        $db = new mmogame_database_moodle();
        $actor = mmogame::get_auser_from_sessionkey($db, $sessionkey);
        if ($actor === null) {
            return $missing;
        }
        $gameid = (int)$actor->mmogameid;
        return self::with_game_lock($gameid, static function () use ($db, $sessionkey, $gameid, $operation, $missing) {
            $fresh = mmogame::get_auser_from_sessionkey($db, $sessionkey);
            if ($fresh === null || (int)$fresh->mmogameid !== $gameid) {
                return $missing;
            }
            return $operation($fresh);
        });
    }

    /**
     * Resolve the activity and reject disabled or collaborative games before legacy mutations.
     *
     * @param int $gameid Activity instance identifier.
     * @param string $kind Identity kind.
     * @param bool $dedicated Require a dedicated page rather than the legacy game class.
     * @return array Activity and course module records.
     */
    private static function resolve(int $gameid, string $kind, bool $dedicated = false): array {
        global $DB;
        $game = $DB->get_record('mmogame', ['id' => $gameid]);
        if (
            !$game || $game->kinduser !== $kind || !in_array($kind, ['moodle', 'guid'], true) ||
            (int)$game->enabled !== 1
        ) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
        $mode = type_registry::mode($game);
        if (
            !in_array($kind, $mode->identities, true) ||
            ($dedicated ? ($mode->playerpage === null || $mode->gameclass !== null) : $mode->gameclass === null)
        ) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
        $cm = get_coursemodule_from_instance('mmogame', $gameid, $game->course);
        if (!$cm || !empty($cm->deletioninprogress)) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
        return [$game, $cm];
    }

    /**
     * PIN access must not bypass login policy, course visibility or availability restrictions.
     * Non-loopback use requires the configured Moodle HTTPS origin.
     *
     * @param \stdClass $game Activity record.
     * @param \stdClass $cm Course module record.
     */
    private static function require_guid_scope(\stdClass $game, \stdClass $cm): void {
        global $DB, $CFG;
        $course = get_course($cm->course);
        $section = $DB->get_record('course_sections', ['id' => $cm->section, 'course' => $cm->course]);
        $scheme = strtolower((string)parse_url($CFG->wwwroot, PHP_URL_SCHEME));
        $host = strtolower((string)parse_url($CFG->wwwroot, PHP_URL_HOST));
        $loopback = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) &&
            in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true);
        if (
            !empty($CFG->forcelogin) || (!$loopback && $scheme !== 'https') || (int)$game->pin <= 0 ||
            !$section || empty($cm->visible) || empty($course->visible) || empty($section->visible) ||
            !empty($cm->availability) || !empty($section->availability) ||
            !empty($cm->groupmode) || !empty($course->groupmode)
        ) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
    }

    /**
     * Share bounded admission counters between the gate and session services.
     * No IP address, GUID, PIN or session key is written to the counter files.
     *
     * @param \stdClass $game Activity record.
     * @param \stdClass $cm Course module record.
     * @param int $pin Requested activity PIN.
     */
    private static function require_guid_pin(\stdClass $game, \stdClass $cm, int $pin): void {
        global $CFG;
        self::require_guid_scope($game, $cm);
        $directory = rtrim($CFG->dataroot, '/\\') . DIRECTORY_SEPARATOR . 'mmogame_legacy_guid_limits' .
            DIRECTORY_SEPARATOR . (int)$game->id;
        Rate::run($directory, 'traffic', static fn() => null);
        Rate::run($directory, 'pin', static function () use ($game, $pin): void {
            if ($pin <= 0 || (int)$game->pin !== $pin) {
                throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
            }
        });
    }

    /**
     * Validate public entry using the same PIN policy as session issuance.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $pin Requested activity PIN.
     */
    public static function require_guid_gate(int $gameid, int $pin): void {
        [$game, $cm] = self::resolve($gameid, 'guid');
        self::require_guid_pin($game, $cm, $pin);
    }

    /**
     * Validate entry to a non-shared dedicated GUID page without issuing legacy credentials.
     * The destination must repeat this guard and authenticate its own subsequent requests.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $pin Requested activity PIN.
     * @return mode_definition
     */
    public static function require_dedicated_guid_gate(int $gameid, int $pin): mode_definition {
        [$game, $cm] = self::resolve($gameid, 'guid', true);
        if (\mod_mmogame\local\mode\mmogame_collaborative_store::is_configured_game($game)) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
        self::require_guid_pin($game, $cm, $pin);
        return type_registry::mode($game);
    }

    /**
     * Bind account sessions to Moodle users and require PIN admission for guest sessions.
     * GUIDs are bearer identifiers, not verified pupil identities.
     *
     * @param int $gameid Activity instance identifier.
     * @param string $kind Identity kind.
     * @param string $user Requested Moodle account ID or guest UUID.
     * @param int $pin Activity PIN for GUID admission (not used for Moodle accounts).
     */
    public static function require_identity(int $gameid, string $kind, string $user, int $pin = 0): void {
        global $USER;
        [$game, $cm] = self::resolve($gameid, $kind);
        if ($kind === 'moodle') {
            if (!isloggedin() || isguestuser() || $user !== (string)$USER->id) {
                throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
            }
            $context = module::instance($cm->id);
            external_api::validate_context($context);
            require_capability('mod/mmogame:play', $context);
            return;
        }
        try {
            self::require_guid_pin($game, $cm, $pin);
        } catch (Throttled $e) {
            throw new \moodle_exception('collaborationratelimited', 'mod_mmogame');
        }
        if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $user)) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
    }

    /**
     * Bind a type-specific endpoint to the stored activity type before constructing a game.
     * The caller still needs to authenticate the actor and hold the activity lock.
     *
     * @param int $gameid Activity identifier.
     * @param string $type Expected type of the calling endpoint.
     */
    public static function require_type(int $gameid, string $type): void {
        global $DB;
        if (!$DB->record_exists('mmogame', ['id' => $gameid, 'type' => $type])) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
    }

    /**
     * Revalidate a stored session on each external request, before any mutation.
     * Guest session keys remain bearer credentials; the PIN is checked at issuance.
     * Changes through the activity update callback expire existing legacy GUID keys.
     *
     * @param \stdClass $actor Session owner row.
     */
    public static function require_actor(\stdClass $actor): void {
        global $DB;
        if ($actor->kind === 'moodle') {
            self::require_identity((int)$actor->mmogameid, 'moodle', (string)$actor->instanceid);
            return;
        }
        [$game, $cm] = self::resolve((int)$actor->mmogameid, 'guid');
        self::require_guid_scope($game, $cm);
        if ($actor->kind !== 'guid' || !$DB->record_exists('mmogame_aa_users_guid', ['id' => $actor->instanceid])) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
    }
}
