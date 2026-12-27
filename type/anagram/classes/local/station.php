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

namespace mmogametype_anagram\local;

use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\legacy_access;
use mod_mmogame\local\mmogame;
use stdClass;

/**
 * Resolve an entire station under the parent lock before changing any slot.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class station {
    /**
     * Run a read or a batch of submissions.
     *
     * @param string[] $keys Session keys.
     * @param int[] $avatars Optional chosen avatars.
     * @param array $moves Optional actions by position.
     * @param bool $split Whether this request used a shared-screen endpoint.
     * @param bool $begin Whether the player explicitly requested a new duel.
     * @param string $advance Completed word token for an explicit next word.
     * @return array
     */
    public static function run(
        array $keys,
        array $avatars,
        array $moves = [],
        bool $split = true,
        bool $begin = true,
        string $advance = ''
    ): array {
        if (!$keys || count($keys) > 9 || ($avatars && count($keys) !== count($avatars))) {
            throw new \invalid_parameter_exception('Invalid number of players or avatars');
        }
        $result = legacy_access::with_session_lock(
            $keys[0],
            static function (stdClass $first) use ($keys, $avatars, $moves, $split, $begin, $advance): array {
                global $DB;
                $db = new mmogame_database_moodle();
                legacy_access::require_type((int)$first->mmogameid, 'anagram');
                $mode = $DB->get_field('mmogame', 'mode', ['id' => $first->mmogameid], MUST_EXIST);
                $maxseats = $mode === 'split' ? 9 : 8;
                if (count($keys) > $maxseats) {
                    throw new \invalid_parameter_exception('Invalid number of players');
                }
                $actors = [];
                $slots = [];
                foreach ($keys as $pos => $key) {
                    $actor = mmogame::get_auser_from_sessionkey($db, $key);
                    if (
                        !$actor || !hash_equals($actor->sessionkey, $key) ||
                        (int)$actor->mmogameid !== (int)$first->mmogameid || $actor->kind !== $first->kind ||
                        (int)$actor->instanceid !== (int)$first->instanceid || isset($slots[$actor->splitnum]) ||
                        $actor->splitnum < 0 || $actor->splitnum >= $maxseats
                    ) {
                        throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
                    }
                    legacy_access::require_actor($actor);
                    if ($avatars && !$DB->record_exists('mmogame_aa_avatars', ['id' => $avatars[$pos]])) {
                        throw new \invalid_parameter_exception('Invalid avatar');
                    }
                    $slots[$actor->splitnum] = true;
                    $actors[] = $actor;
                }
                $transaction = $DB->start_delegated_transaction();
                try {
                    $game = mmogame::create($db, $first->mmogameid);
                    if (
                        !$game instanceof mmogametype_anagram ||
                        $split !== ($game->get_mode() === 'split' || $game instanceof shared_word) ||
                        ($moves && isset($moves['actions']) !== ($game instanceof dealt_word)) ||
                        ($advance !== '' && !($game instanceof shared_word)) ||
                        (!$split && (count($actors) !== 1 || (int)$first->splitnum !== 0))
                    ) {
                        throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
                    }
                    if ($game instanceof shared_word) {
                        $result = $game->get_attempts($actors, $avatars, $moves, $begin, $advance);
                    } else {
                        $result = $game->get_attempts($actors, $avatars, $moves, $begin);
                    }
                    $transaction->allow_commit();
                    return $result;
                } catch (\Throwable $e) {
                    $transaction->rollback($e);
                    throw $e;
                }
            },
            null
        );
        if ($result === null) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
        return $result;
    }
}
