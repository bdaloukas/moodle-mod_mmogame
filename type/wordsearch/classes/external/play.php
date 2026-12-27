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

namespace mmogametype_wordsearch\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_value;
use mmogametype_wordsearch\local\mmogametype_wordsearch_split;
use mmogametype_wordsearch\local\provider;
use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\legacy_access;
use mod_mmogame\local\mmogame;

/**
 * WordSearch station admission and transactional moves for both Moodle and PIN sessions.
 *
 * @package mmogametype_wordsearch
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
            'first' => new external_value(PARAM_INT, 'First cell', VALUE_DEFAULT, -1),
            'last' => new external_value(PARAM_INT, 'Last cell', VALUE_DEFAULT, -1),
            'clue' => new external_value(PARAM_INT, 'Clue being revealed', VALUE_DEFAULT, -1),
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
     * @param int $first Selection start.
     * @param int $last Selection end.
     * @param int $clue Index for a confirmed reveal.
     */
    public static function execute(
        string $sessionkeys,
        string $action,
        string $avatarids = '',
        int $seat = 0,
        string $attemptkey = '',
        int $revision = 0,
        int $first = -1,
        int $last = -1,
        int $clue = -1
    ): string {
        $request = self::validate_parameters(self::execute_parameters(), compact(
            'sessionkeys',
            'action',
            'avatarids',
            'seat',
            'attemptkey',
            'revision',
            'first',
            'last',
            'clue'
        ));
        if (
            !preg_match('/\A[a-f0-9]{64}(?:,[a-f0-9]{64}){0,8}\z/D', $sessionkeys)
            || !in_array($action, ['open', 'sync', 'select', 'reveal', 'next'], true)
        ) {
            throw new \invalid_parameter_exception('Invalid WordSearch request');
        }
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
                legacy_access::require_type($id, 'wordsearch');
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
                    if (!$game instanceof mmogametype_wordsearch_split || !isset(provider::MODES[$game->get_mode()])) {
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
        return new external_value(PARAM_RAW, 'WordSearch station snapshot');
    }
}
