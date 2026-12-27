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

namespace mod_mmogame\local\backup;

use core\context\module;
use mod_mmogame\local\type_history_provider;
use mod_mmogame\local\type_registry;

/**
 * Experimental report-only transport in activity XML, NOT a complete user-data backup.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class history_transport {
    /**
     * Version of the serialised data format.
     */
    public const FORMAT = 2;
    // Deliberately lower than the private archive limit: XML is parsed by Moodle core.
    /**
     * Maximum JSON payload size in bytes.
     */
    public const MAX_JSON_BYTES = 1048576;

    /**
     * Check whether offline history transport is explicitly enabled.
     *
     * @return bool Whether the check succeeds.
     */
    public static function enabled(): bool {
        global $CFG, $DB;
        return PHP_SAPI === 'cli' && defined('MMOGAME_HISTORY_BACKUP_OFFLINE_DEV') &&
            MMOGAME_HISTORY_BACKUP_OFFLINE_DEV === true && defined('MMOGAME_RESTORED_HISTORY_OFFLINE_DEV') &&
            MMOGAME_RESTORED_HISTORY_OFFLINE_DEV === true && !empty($CFG->maintenance_enabled) &&
            !$DB->is_transaction_started();
    }

    /**
     * Canonical base64 prevents XML whitespace and content-link transformations of report text.
     *
     * @param string $json JSON-encoded payload.
     * @param \stdClass $game Activity configuration, not a type inferred from the payload.
     * @return string
     */
    public static function pack(string $json, \stdClass $game): string {
        if (strlen($json) > self::MAX_JSON_BYTES) {
            throw new \LogicException('Report exceeds experimental transport limit');
        }
        $provider = self::provider($game);
        if ($json === '' || strlen($json) > $provider->report_history_max_bytes()) {
            throw new \LogicException('Invalid report size for this provider');
        }
        $provider->decode_report_history($json, true);
        return base64_encode($json);
    }

    /**
     * Decode and validate the encoded history transport payload.
     *
     * @param mixed $payload Encoded history transport payload.
     * @param \stdClass $game Activity configuration.
     * @return string The resulting string.
     */
    public static function unpack($payload, \stdClass $game): string {
        if (!is_string($payload) || $payload === '' || strlen($payload) > 4 * (int)ceil(self::MAX_JSON_BYTES / 3)) {
            throw new \LogicException('Invalid report transport');
        }
        $json = base64_decode($payload, true);
        if ($json === false || self::pack($json, $game) !== $payload) {
            throw new \LogicException('Invalid report transport');
        }
        return $json;
    }

    /**
     * Resolve the installed type's optional history handler. Never infer it from untrusted JSON.
     *
     * @param \stdClass $game Activity record.
     * @return type_history_provider
     */
    public static function provider(\stdClass $game): type_history_provider {
        try {
            $provider = type_registry::get((string)($game->type ?? ''));
            type_registry::mode($game);
        } catch (\moodle_exception $e) {
            throw new \LogicException('Unsupported history provider', 0, $e);
        }
        if (!$provider instanceof type_history_provider || !$provider->supports_report_history($game)) {
            throw new \LogicException('Unsupported history provider');
        }
        return $provider;
    }

    /**
     * Offline operator must stop other writers. Do not merge native and previously restored reports.
     *
     * @param \stdClass $game Activity record.
     * @param int $cmid Course module identifier.
     */
    public static function backup(\stdClass $game, int $cmid): \stdClass {
        global $DB;
        if (!self::enabled() || (int)$game->enabled !== 0 || $cmid <= 0) {
            throw new \LogicException('Report backup not enabled or source not supported');
        }
        $cm = get_coursemodule_from_id('mmogame', $cmid);
        if (
            !$cm || (int)$cm->id !== $cmid || (int)$cm->instance !== (int)$game->id ||
                (int)$cm->course !== (int)$game->course
        ) {
            throw new \LogicException('Invalid report backup source');
        }
        $context = module::instance($cmid);
        require_capability('moodle/backup:userinfo', $context);
        require_capability('mod/mmogame:viewreports', $context);
        // The offline operator must have stopped all writers; re-read the actual activity, not caller settings.
        $game = $DB->get_record('mmogame', ['id' => $cm->instance, 'course' => $cm->course], '*', MUST_EXIST);
        if ((int)$game->enabled !== 0) {
            throw new \LogicException('Report source is no longer disabled');
        }
        $provider = self::provider($game);
        type_registry::assert_data_boundary($game);
        $settings = settings::project($game, false);
        $saved = restored_history::read($cmid);
        $settings->backupformat = self::FORMAT;
        $settings->historypayload = self::pack($provider->export_report_history($game, $saved), $game);
        return $settings;
    }

    /**
     * Reject before inserting a new activity. Never restore report data without userinfo consent.
     *
     * @param \stdClass $data Input data for the operation.
     * @param bool $userinfo Whether user information is included.
     * @param int $courseid Course identifier.
     */
    public static function prepare_restore(\stdClass $data, bool $userinfo, int $courseid): string {
        if (
            !self::enabled() || !$userinfo || $courseid <= 0 ||
                (string)($data->backupformat ?? '') !== (string)self::FORMAT
        ) {
            throw new \LogicException('Report restore not enabled or source not supported');
        }
        require_capability('moodle/restore:userinfo', \core\context\course::instance($courseid));
        return self::unpack($data->historypayload ?? null, $data);
    }
}
