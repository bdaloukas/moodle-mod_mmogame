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

use mod_mmogame\local\type_collaboration_provider;

/**
 * Phase-one transport. Teacher commands require an authenticated manage capability at the page boundary.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogame_arguegraph_browser {
    /**
     * Reject an activity that does not meet the ArgueGraph browser access requirements.
     *
     * @param \stdClass $game Activity record.
     * @return void
     */
    public static function require_game(\stdClass $game): void {
        if (
            !defined('MMOGAME_COLLABORATION_DEV') || !MMOGAME_COLLABORATION_DEV ||
                !defined('MMOGAME_COLLABORATION_GUID_DEV') || !MMOGAME_COLLABORATION_GUID_DEV ||
                mmogame_collaborative_store::protocol($game) !== type_collaboration_provider::ARGUEGRAPH ||
                $game->kinduser !== 'guid' ||
                $game->qbank !== 'moodlequestion' || (int)$game->enabled !== 1 || (int)$game->numgame < 1 ||
                (int)$game->pin <= 0
        ) {
            throw new \LogicException('ArgueGraph is not enabled');
        }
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
     * Only station commands are exposed via the GUID endpoint; no teacher actions.
     *
     * @param \stdClass $game Activity record.
     * @param string $credential Participant or station credential.
     * @param string $action Operation identifier.
     * @param array $p Input or state record.
     */
    public static function station(\stdClass $game, string $credential, string $action, array $p): array {
        self::require_game($game);
        if (!preg_match('/\A[0-9a-f]{64}\z/D', $credential)) {
            throw new \LogicException('Invalid credential');
        }
        $gid = (int)$game->id;
        $epoch = (int)$game->numgame;
        if (self::integer($p, 'epoch', 1) !== $epoch) {
            throw new \LogicException('Stale game period');
        }
        $store = mmogame_collaborative_store::class;
        switch ($action) {
            case 'arg_recover':
                if (count($p) !== 2 || !isset($p['code']) || !is_string($p['code'])) {
                    throw new \LogicException('Invalid recovery');
                }
                return $store::recovery_redeem($gid, $epoch, $credential, $p['code']);
            case 'arg_status':
                return $store::phase1_browser($gid, $epoch, $credential);
            case 'arg_enrol':
                return $store::roster_enrol($gid, $epoch, $credential, true);
            case 'arg_vote':
                return $store::phase1_vote(
                    $gid,
                    $epoch,
                    $credential,
                    self::integer($p, 'slot'),
                    self::integer($p, 'entryid', 1),
                    self::integer($p, 'answerid', 1)
                );
            case 'arg_feedback':
                if (count($p) !== 1) {
                    throw new \InvalidArgumentException('Unexpected feedback arguments');
                }
                return $store::phase2_feedback($gid, $epoch, $credential);
            case 'arg_discuss':
                return $store::phase2_vote(
                    $gid,
                    $epoch,
                    $credential,
                    self::integer($p, 'slot'),
                    self::integer($p, 'entryid', 1),
                    self::integer($p, 'attempt', 1),
                    self::integer($p, 'answerid', 1)
                );
            case 'arg_confirm_seats':
                return $store::relocation_confirm($gid, $epoch, $credential, true);
            case 'arg_withdraw_seats':
                return $store::relocation_confirm($gid, $epoch, $credential, false);
            case 'arg_profiles':
                return $store::phase1_profiles($gid, $epoch, $credential);
            case 'arg_save_profiles':
                if (
                    !isset($p['token'], $p['profiles']) || !is_string($p['token']) ||
                        !preg_match('/\A[0-9a-f]{64}\z/D', $p['token']) || !is_array($p['profiles'])
                ) {
                    throw new \InvalidArgumentException('Invalid profiles');
                }
                return $store::phase1_profiles($gid, $epoch, $credential, $p['profiles'], $p['token']);
            default:
                throw new \LogicException('Unknown station command');
        }
    }

    /**
     * Trusted server caller must authenticate teacher, context, POST and sesskey before mutations.
     *
     * @param \stdClass $game Activity record.
     * @param string $action Operation identifier.
     * @param array $p Input or state record.
     */
    public static function teacher(\stdClass $game, string $action, array $p): array {
        self::require_game($game);
        $gid = (int)$game->id;
        $epoch = (int)$game->numgame;
        if (self::integer($p, 'epoch', 1) !== $epoch) {
            throw new \LogicException('Stale game period');
        }
        $store = mmogame_collaborative_store::class;
        switch ($action) {
            case 'restart':
                if (count($p) !== 2) {
                    throw new \LogicException('Unexpected restart arguments');
                }
                return $store::arguegraph_restart($gid, $epoch, self::integer($p, 'revision'));
            case 'recover':
                return $store::recovery_issue(
                    $gid,
                    $epoch,
                    self::integer($p, 'revision'),
                    self::integer($p, 'station', 1)
                );
            case 'status':
                return $store::phase1_browser($gid, $epoch, '', true);
            case 'scores':
                return $store::phase2_scores($gid, $epoch);
            case 'export':
                return $store::phase2_scores($gid, $epoch, true);
            case 'configure':
                if (!isset($p['strategy']) || !is_string($p['strategy'])) {
                    throw new \InvalidArgumentException('Invalid strategy');
                }
                return $store::phase1_configure(
                    $gid,
                    $epoch,
                    self::integer($p, 'stations', 2),
                    self::integer($p, 'questions', 0),
                    $p['strategy']
                );
            case 'freeze':
                return $store::phase1_freeze($gid, $epoch, self::integer($p, 'revision'));
            case 'match':
                return $store::phase1_match($gid, $epoch, self::integer($p, 'revision'));
            case 'collaborate':
                return $store::phase2_start($gid, $epoch, self::integer($p, 'revision'));
            case 'abort':
                if (!isset($p['reason']) || !is_string($p['reason'])) {
                    throw new \LogicException('Invalid reason');
                }
                return $store::phase1_abort($gid, $epoch, self::integer($p, 'revision'), $p['reason']);
            case 'exportinitial':
                return $store::phase1_partial($gid, $epoch);
            case 'withdraw':
                return $store::phase2_withdraw(
                    $gid,
                    $epoch,
                    self::integer($p, 'revision'),
                    self::integer($p, 'station', 1),
                    self::integer($p, 'seat', 1)
                );
            case 'stop':
            case 'stoplatest':
                return $store::phase2_stop($gid, $epoch, self::integer($p, 'revision'), $action === 'stoplatest');
            case 'unresolved':
                return $store::phase2_close(
                    $gid,
                    $epoch,
                    self::integer($p, 'revision'),
                    self::integer($p, 'station', 1),
                    self::integer($p, 'entryid', 1)
                );
            case 'release':
                return $store::relocation_release($gid, $epoch, self::integer($p, 'revision'));
            default:
                throw new \LogicException('Unknown teacher command');
        }
    }
}
