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

use mod_mmogame\local\legacy_access;

/**
 * Capture a coherent activity configuration and supported backup projection.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class snapshot {
    /**
     * Re-read the module and its activity while the caller owns the activity lock.
     *
     * @param int $gameid Activity ID.
     * @param int $cmid Course module ID.
     * @return \stdClass Current source.
     */
    private static function source(int $gameid, int $cmid): \stdClass {
        global $DB;
        $cm = get_coursemodule_from_id('mmogame', $cmid, 0, false, MUST_EXIST);
        // Recycle-bin settings backups can run while deletion is pending.
        if ((int)$cm->instance !== $gameid) {
            throw new \LogicException('Invalid backup source');
        }
        return $DB->get_record('mmogame', ['id' => $gameid, 'course' => $cm->course], '*', MUST_EXIST);
    }

    /**
     * Select and capture a snapshot under one writer lock for ordinary formats 1 and 3.
     * Format 2 remains explicitly offline; its provider acquires its own locks and is not called nested.
     *
     * @param int $gameid Activity ID.
     * @param int $cmid Course module ID.
     * @param bool $userinfo Include user data if supported.
     * @return array Settings, captured account IDs and captured question IDs.
     */
    public static function capture(int $gameid, int $cmid, bool $userinfo): array {
        $result = legacy_access::with_game_lock($gameid, static function () use ($gameid, $cmid, $userinfo): ?array {
            $game = self::source($gameid, $cmid);
            if (!$userinfo) {
                try {
                    return [settings::project($game, false), [], []];
                } catch (\LogicException | \JsonException $e) {
                    throw new \moodle_exception('mmogamebackupconfigurationunsupported', 'mod_mmogame');
                }
            }
            try {
                return [empty_userinfo::project($gameid, $cmid), [], []];
            } catch (\LogicException | \JsonException $e) {
                if (participant_backup::supports($game)) {
                    try {
                        return participant_backup::backup($gameid, $cmid);
                    } catch (\LogicException | \JsonException $e) {
                        throw new \moodle_exception('mmogameuserinfobackupunsupported', 'mod_mmogame');
                    }
                }
                if (!history_transport::enabled()) {
                    throw new \moodle_exception('mmogameuserinfobackupunsupported', 'mod_mmogame');
                }
                return null;
            }
        });
        if ($result !== null) {
            return $result;
        }
        // Offline format 2 requires all writers to be stopped by the operator.
        try {
            return [history_transport::backup(self::source($gameid, $cmid), $cmid), [], []];
        } catch (\LogicException | \JsonException $e) {
            throw new \moodle_exception('mmogamehistorybackupunsupported', 'mod_mmogame');
        }
    }
}
