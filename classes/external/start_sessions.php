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
 * Starts split-mode MMOGame play sessions through the REST external API.
 *
 * @package    mod_mmogame
 * @copyright 2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame\external;

use coding_exception;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use core_external\restricted_context_exception;
use invalid_parameter_exception;
use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\legacy_access;
use mod_mmogame\local\mmogame;
use required_capability_exception;

/**
 * External API endpoint for creating and returning multiple split sessions.
 */
class start_sessions extends external_api {
    /**
     * Returns description of method parameters
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'mmogameid' => new external_value(PARAM_INT, 'The ID of the mmogame'),
            'kinduser' => new external_value(PARAM_ALPHA, 'The kind of user'),
            'user' => new external_value(PARAM_ALPHANUMEXT, 'The user data'),
            'countsplit' => new external_value(PARAM_INT, 'The number of splits'),
            'countpalettes' => new external_value(PARAM_INT, 'The count of colorpalettes to return'),
            'countavatars' => new external_value(PARAM_INT, 'The count of avatars to return'),
            'pin' => new external_value(PARAM_INT, 'Activity PIN for GUID admission', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Implements the service logic.
     *
     * @param int $mmogameid
     * @param string $kinduser
     * @param string $user
     * @param int $countsplit
     * @param int $countpalettes
     * @param int $countavatars
     * @param int $pin Activity PIN for GUID admission.
     * @return array
     * @throws coding_exception
     * @throws invalid_parameter_exception
     * @throws required_capability_exception
     * @throws restricted_context_exception
     */
    public static function execute(
        int $mmogameid, // The id of game.
        string $kinduser, // The kind of user e.g. guid.
        string $user, // The user (depends on kinduser).
        int $countsplit, // The count of split.
        int $countpalettes = 0, // Count of paletted needed.
        int $countavatars = 0, // Count of avatars used.
        int $pin = 0
    ): array {
        // Validate the parameters.
        self::validate_parameters(self::execute_parameters(), [
            'mmogameid' => $mmogameid,
            'kinduser' => $kinduser,
            'user' => $user,
            'countsplit' => $countsplit,
            'countpalettes' => $countpalettes ?? 0,
            'countavatars' => $countavatars ?? 0,
            'pin' => $pin,
        ]);

        $user = trim($user);

        if ($mmogameid <= 0) {
            return self::error('invalid_mmogameid');
        }

        if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/', $user)) {
            return self::error('invalid_user');
        }

        $allowedkindusers = ['moodle', 'guid'];

        if (!in_array($kinduser, $allowedkindusers, true)) {
            return self::error('invalid_kinduser');
        }

        if ($countsplit <= 0 || $countsplit > 9) {
            return self::error('invalid_split_count');
        }

        if ($countpalettes < 0) {
            return self::error('invalid_palette_count');
        }

        if ($countpalettes > 64) {
            $countpalettes = 64;
        }

        if ($countavatars < 0) {
            return self::error('invalid_avatar_count');
        }

        if ($countavatars > 50) {
            $countavatars = 50;
        }

        return legacy_access::with_game_lock($mmogameid, static function () use (
            $mmogameid,
            $kinduser,
            $user,
            $pin,
            $countsplit,
            $countpalettes,
            $countavatars
        ): array {
            legacy_access::require_identity($mmogameid, $kinduser, $user, $pin);
            $db = new mmogame_database_moodle();
            $record = $db->get_record_select('mmogame', 'id=?', [$mmogameid]);
            if (!$record || !\mod_mmogame\local\type_registry::mode($record)->accepts_seats($countsplit)) {
                return self::error('invalid_split_count');
            }
            $mmogame = mmogame::create($db, $mmogameid);
            $retpalettes = $retavatars = [];
            $maxavatars = 0;
            $sessionkeys = [];
            $mmogame->start_sessions(
                $countsplit,
                $countpalettes,
                $countavatars,
                $sessionkeys,
                $retpalettes,
                $retavatars,
                $maxavatars,
                $kinduser,
                $user
            );
            $avatarids = $avatars = $paletteids = $palettes = [];
            foreach ($retpalettes as $key => $value) {
                $paletteids[] = $key;
                $palettes[] = implode(',', $value);
            }
            $numavatars = [];
            foreach ($retavatars as $map) {
                foreach ($map as $key => $value) {
                    $avatarids[] = $key;
                    $avatars[] = $value;
                }
                $numavatars[] = count($map);
            }
            return ['avatars' => $avatars,
                'avatarids' => $avatarids,
                'colorpalettes' => $palettes,
                'colorpaletteids' => $paletteids,
                'numavatars' => $numavatars,
                'sessionkeys' => $sessionkeys,
            ];
        });
    }

    /**
     * Describe the return types.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'avatars' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'An avatar filename'),
                'The list of avatar filenames',
                VALUE_OPTIONAL
            ),
            'avatarids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'An avatar ID'),
                'The list of avatar IDs',
                VALUE_OPTIONAL
            ),
            'colorpalettes' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'A color palette'),
                'The list of color palettes',
                VALUE_OPTIONAL
            ),
            'colorpaletteids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'A color palette ID'),
                'The list of color palette IDs',
                VALUE_OPTIONAL
            ),
            'numavatars' => new external_multiple_structure(
                new external_value(PARAM_INT, 'The number of avatars'),
                'The list of count of avatars',
                VALUE_OPTIONAL
            ),
            'sessionkeys' => new external_multiple_structure(
                new external_value(PARAM_ALPHANUM, 'A session key'),
                'The list of session keys',
                VALUE_OPTIONAL
            ),
        ]);
    }

    /**
     * Returns error code
     *
     * @param string $error
     *
     * @return array
     */
    private static function error(string $error): array {
        return ['errorcode' => $error];
    }
}
