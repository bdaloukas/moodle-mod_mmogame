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
 * Access boundary for co-located groups, using a Moodle station account.
 * This is not a per-pupil authentication mechanism. All slots on a station
 * are operated from one authenticated browser. ArgueGraph relocation is
 * deliberately not supported by this controller.
 *
 * @package mod_mmogame
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @copyright 2026 Vasilis Daloukas
 */
final class mmogame_collaborative_access {
    /**
     * Resolve slot actors only for a station wholly owned by the Moodle user.
     *
     * @param array $members Round membership data.
     * @param array $players Player count or player data, as required by the operation.
     * @param int $gameid Activity instance identifier.
     * @param int $userid Moodle user identifier.
     * @param string $kind Participant identity kind.
     */
    public static function station_actors(
        array $members,
        array $players,
        int $gameid,
        int $userid,
        string $kind = 'moodle'
    ): array {
        if ($userid <= 0 || count($members) < 2 || count($members) > 4 || count($members) !== count($players)) {
            throw new \InvalidArgumentException('Invalid station');
        }
        $actors = [];
        foreach ($members as $member) {
            $slot = (int)$member->slotnum;
            $actor = (int)$member->auserid;
            $player = $players[$actor] ?? null;
            if (
                $slot < 0 || $slot >= count($members) || isset($actors[$slot]) || !$player ||
                    (int)$player->id !== $actor || (int)$player->mmogameid !== $gameid ||
                    $player->kind !== $kind || (int)$player->instanceid !== $userid ||
                    (int)$player->splitnum !== $slot || in_array($actor, $actors, true)
            ) {
                throw new \InvalidArgumentException('Invalid station');
            }
            $actors[$slot] = $actor;
        }
        ksort($actors);
        return array_values($actors);
    }

    /**
     * Project only slot numbers, never user IDs or hidden choices.
     *
     * @param array $state Current game or round state.
     * @param array $actors Participant actor identifiers.
     * @param int $roundid Collaborative round identifier.
     * @param int $epoch Game session number.
     * @param string $status Requested or current status.
     */
    public static function project(array $state, array $actors, int $roundid, int $epoch, string $status): array {
        $visible = $state['current'] !== null;
        $slots = [];
        foreach ($actors as $slot => $actor) {
            $slots[] = ['slot' => $slot, 'submitted' => (bool)$state['submitted'][$actor],
                'answerid' => $visible ? (int)$state['current'][$actor] : 0];
        }
        return ['status' => $status, 'roundid' => $roundid, 'numgame' => $epoch,
            'revision' => $state['revision'], 'phase' => $state['phase'],
            'choicesvisible' => $visible, 'slots' => $slots, 'resultanswerid' => (int)($state['result'] ?? 0)];
    }
}
