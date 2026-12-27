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

namespace mmogametype_syllable\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_value;
use mmogametype_syllable\local\mmogametype_syllable_split;
use mmogametype_syllable\local\provider;
use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\legacy_access;
use mod_mmogame\local\mmogame;

/**
 * Syllable station admission and transactional moves for both Moodle and PIN sessions.
 *
 * @package mmogametype_syllable
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class play extends external_api {
    /**
     * Input schema for one shared station.
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sessionkeys' => new external_value(PARAM_TEXT, 'Ordered station sessions'),
            'action' => new external_value(PARAM_ALPHA, 'open, sync, select, reveal or next'),
            'avatarids' => new external_value(PARAM_TEXT, 'Selected avatars on open', VALUE_DEFAULT, ''),
            'seat' => new external_value(PARAM_INT, 'Zero-based seat', VALUE_DEFAULT, 0),
            'attemptkey' => new external_value(PARAM_ALPHANUM, 'Current puzzle key', VALUE_DEFAULT, ''),
            'revision' => new external_value(PARAM_INT, 'Last seen board revision', VALUE_DEFAULT, 0),
            'clue' => new external_value(PARAM_INT, 'Zero-based clue index', VALUE_DEFAULT, -1),
            'order' => new external_value(PARAM_RAW, 'Ordered comma-separated tile indices', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Validate the entire station before any write, then commit a single snapshot.
     * @param string $sessionkeys Ordered station keys.
     * @param string $action Operation.
     * @param string $avatarids Avatar list for open.
     * @param int $seat Selected seat.
     * @param string $attemptkey Board credential.
     * @param int $revision Last observed revision.
     * @param int $clue Target clue for a submission or reveal.
     * @param string $order Comma-separated indices into the displayed pool.
     */
    public static function execute(
        string $sessionkeys,
        string $action,
        string $avatarids = '',
        int $seat = 0,
        string $attemptkey = '',
        int $revision = 0,
        int $clue = -1,
        string $order = ''
    ): string {
        $request = self::validate_parameters(self::execute_parameters(), compact(
            'sessionkeys',
            'action',
            'avatarids',
            'seat',
            'attemptkey',
            'revision',
            'clue',
            'order'
        ));
        if (
            !preg_match('/\A[a-f0-9]{64}(?:,[a-f0-9]{64}){0,8}\z/D', $sessionkeys)
            || !in_array($action, ['open', 'sync', 'select', 'reveal', 'next'], true)
        ) {
            throw new \invalid_parameter_exception('Invalid Syllable request');
        }
        if (
            ($action === 'select' && !preg_match('/\A(?:0|[1-9][0-9]?)(?:,(?:0|[1-9][0-9]?)){1,7}\z/D', $order))
            || ($action !== 'select' && $order !== '')
            || (in_array($action, ['select', 'reveal'], true) ? ($clue < 0 || $clue > 7) : $clue !== -1)
        ) {
            throw new \invalid_parameter_exception('Invalid syllable selection');
        }
        $request['order'] = $order === '' ? [] : array_map('intval', explode(',', $order));
        $keys = explode(',', $sessionkeys);
        if (!isset($keys[$seat]) || count($keys) !== count(array_unique($keys)) || $revision < 0) {
            throw new \invalid_parameter_exception('Invalid seat or revision');
        }
        $avatars = [];
        if ($avatarids !== '') {
            if ($action !== 'open' || !preg_match('/\A[1-9]\d{0,9}(?:,[1-9]\d{0,9}){0,8}\z/D', $avatarids)) {
                throw new \invalid_parameter_exception('Invalid avatar list');
            }
            $avatars = array_map('intval', explode(',', $avatarids));
            if (count($avatars) !== count($keys)) {
                throw new \invalid_parameter_exception('Mismatched avatar list');
            }
        }
        $response = legacy_access::with_session_lock(
            $keys[0],
            static function ($owner) use ($keys, $avatars, $request): string {
                global $DB;
                $db = new mmogame_database_moodle();
                $id = (int)$owner->mmogameid;
                legacy_access::require_type($id, 'syllable');
                $actors = [];
                foreach ($keys as $index => $key) {
                    $actor = $index === 0 ? $owner : mmogame::get_auser_from_sessionkey($db, $key);
                    if (
                        !$actor || (int)$actor->mmogameid !== $id || $actor->kind !== $owner->kind
                        || (int)$actor->instanceid !== (int)$owner->instanceid || (int)$actor->splitnum !== $index
                    ) {
                        throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
                    }
                    legacy_access::require_actor($actor);
                    $actors[] = $actor;
                }
                $unique = array_unique($avatars);
                if ($avatars && count($DB->get_records_list('mmogame_aa_avatars', 'id', $unique)) !== count($unique)) {
                    throw new \invalid_parameter_exception('Unknown avatar');
                }
                $transaction = $DB->start_delegated_transaction();
                try {
                    $game = mmogame::create($db, $id);
                    if (!$game instanceof mmogametype_syllable_split || !isset(provider::MODES[$game->get_mode()])) {
                        throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
                    }
                    $snapshot = $game->play($actors, $avatars, $request);
                    $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    $transaction->allow_commit();
                    return $json;
                } catch (\Throwable $e) {
                    $transaction->rollback($e);
                    throw $e;
                }
            },
            null
        );
        if ($response === null) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
        return $response;
    }

    /**
     * Serialized, explicitly projected board snapshot.
     */
    public static function execute_returns(): external_value {
        return new external_value(PARAM_RAW, 'Syllable station snapshot');
    }
}
