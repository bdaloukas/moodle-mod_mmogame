<?php
// This file is part of Moodle - https://moodle.org/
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

/**
 * Hangman for Octopus Learning Games.
 *
 * @package mmogametype_hangman
 * @copyright 2026 Vasilis Daloukas
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mmogametype_hangman\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use mmogametype_hangman\local\guard;
use mmogametype_hangman\local\hangman_database;
use mmogametype_hangman\local\mmogametype_hangman;
use mod_mmogame\local\mmogame;

/**
 * One authenticated move. No answer, score or player ID is accepted from a client.
 */
final class play extends external_api {
    /**
     * Describe the parameters accepted by the Hangman AJAX service.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'mmogameid' => new external_value(PARAM_INT, 'Activity instance'),
            'pin' => new external_value(PARAM_INT, 'Activity code'),
            'device' => new external_value(PARAM_ALPHANUMEXT, 'Local UUID'),
            'action' => new external_value(PARAM_ALPHA, 'intro, open, start, sync, guess or next'),
            'countsplit' => new external_value(PARAM_INT, 'Seats on this device'),
            'seat' => new external_value(PARAM_INT, 'Zero-based seat'),
            'sessionkey' => new external_value(PARAM_ALPHANUM, 'Hangman seat credential'),
            'attemptkey' => new external_value(PARAM_ALPHANUM, 'Current word key'),
            'letter' => new external_value(PARAM_RAW, 'One Greek or English letter'),
            'avatarid' => new external_value(PARAM_INT, 'Selected avatar'),
            'paletteid' => new external_value(PARAM_INT, 'Selected palette'),
        ]);
    }

    /**
     * Authenticate the player and dispatch a single Hangman action.
     *
     * @param int $mmogameid Activity identifier.
     * @param int $pin Activity PIN.
     * @param string $device Browser identifier.
     * @param string $action Requested operation.
     * @param int $countsplit Number of seats on this device.
     * @param int $seat Zero-based player slot.
     * @param string $sessionkey Seat credential.
     * @param string $attemptkey Current attempt key.
     * @param string $letter Proposed letter.
     * @param int $avatarid Selected avatar.
     * @param int $paletteid Selected colour palette.
     * @return array
     */
    public static function execute(
        int $mmogameid,
        int $pin,
        string $device,
        string $action,
        int $countsplit,
        int $seat,
        string $sessionkey,
        string $attemptkey,
        string $letter,
        int $avatarid,
        int $paletteid
    ): array {
        global $DB, $USER;
        $args = (object)self::validate_parameters(
            self::execute_parameters(),
            compact(
                'mmogameid',
                'pin',
                'device',
                'action',
                'countsplit',
                'seat',
                'sessionkey',
                'attemptkey',
                'letter',
                'avatarid',
                'paletteid'
            )
        );
        if (
            !in_array($action, ['intro', 'open', 'start', 'sync', 'guess', 'next'], true) ||
                !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $device) ||
                $seat < 0 || $seat >= $countsplit || strlen($letter) > 12
        ) {
            throw new \invalid_parameter_exception('Hangman request');
        }
        $r = $DB->get_record('mmogame', ['id' => $mmogameid, 'type' => 'hangman']);
        if (!$r || !$r->enabled || !\mod_mmogame\local\type_registry::mode($r)->accepts_seats($countsplit)) {
            throw new \moodle_exception('unavailable', 'mmogametype_hangman');
        }
        $user = $r->kinduser === 'moodle' ? (string)$USER->id : $device;
        if ($r->kinduser === 'moodle') {
            require_sesskey();
        }
        $admit = static function () use ($mmogameid, $r, $user, $pin): void {
            \mod_mmogame\local\legacy_access::require_identity($mmogameid, $r->kinduser, $user, $pin);
            if ((int)$r->pin !== $pin) {
                throw new \moodle_exception('unavailable', 'mmogametype_hangman');
            }
        };
        if ($action === 'intro') {
            $admit();
            $result = ['mode' => $r->mode, 'title' => strip_tags($r->name), 'strings' => []];
            $keys = 'choose one two left right player start back avatars palette wait emptybank insufficient '
                  . 'points rank errors solved lost next nextduel waitingreveal round paused retry reload '
                  . 'keyboard physical single duel tie opponent pending win lose more feedback setup nextleft nextright '
                  . 'aloneintro aduelintro stepintro storageerror';
            foreach (explode(' ', $keys) as $key) {
                $result['strings'][$key] = get_string($key, 'mmogametype_hangman');
            }
        } else {
            $result = guard::run($mmogameid, static function () use ($args, $user, $r, $admit) {
                $admit();
                \mod_mmogame\local\legacy_access::require_type($args->mmogameid, 'hangman');
                $game = mmogame::create(new hangman_database(), $args->mmogameid);
                if (
                    !$game instanceof mmogametype_hangman || $game->get_mode() !== $r->mode ||
                        $game->get_rgame()->kinduser !== $r->kinduser || !$game->get_rgame()->enabled ||
                        (int)$game->get_rgame()->pin !== (int)$args->pin
                ) {
                    throw new \moodle_exception('unavailable', 'mmogametype_hangman');
                }
                if ($args->action === 'open') {
                    return $game->open_seats($args->countsplit, $user);
                }
                $game->seat($user, $args->seat, $args->sessionkey, $args->device);
                if ($args->action === 'start') {
                    $game->appearance($args->avatarid, $args->paletteid);
                }
                return $game->move($args->action, $args->attemptkey, $args->letter);
            });
        }
        return ['payload' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
    }

    /**
     * Describe the JSON response envelope.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure(['payload' => new external_value(PARAM_RAW, 'Requested game state as JSON')]);
    }
}
