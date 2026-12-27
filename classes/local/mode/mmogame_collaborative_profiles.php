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
 * Validation and optimistic concurrency for collaborative appearance only.
 * @package mod_mmogame
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @copyright 2026 Vasilis Daloukas
 */
final class mmogame_collaborative_profiles {
    /**
     * Validate a complete ordered group; the client never supplies actor IDs.
     *
     * @param array $profiles Participant profile data.
     * @param int $count Expected or requested count.
     * @param array $catalog Available catalog data.
     */
    public static function validate(array $profiles, int $count, array $catalog): array {
        if ($count < 2 || $count > 4 || !array_is_list($profiles) || count($profiles) !== $count) {
            throw new \InvalidArgumentException('Invalid profile count');
        }
        $avatars = array_column($catalog['avatars'], 'id');
        $palettes = array_column($catalog['palettes'], 'id');
        $used = [];
        $result = [];
        foreach ($profiles as $p) {
            if (
                !is_array($p) || !isset($p['nickname'], $p['avatar'], $p['palette']) ||
                    !is_string($p['nickname']) || !is_int($p['avatar']) || !is_int($p['palette']) ||
                    !preg_match('/\A[^\p{Cc}]{0,50}\z/u', $p['nickname']) ||
                    ($p['avatar'] !== 0 && (!in_array($p['avatar'], $avatars, true) || isset($used[$p['avatar']]))) ||
                    ($p['palette'] !== 0 && !in_array($p['palette'], $palettes, true))
            ) {
                throw new \InvalidArgumentException('Invalid player appearance');
            }
            $used[$p['avatar']] = true;
            $result[] = ['nickname' => trim($p['nickname']), 'avatar' => $p['avatar'], 'palette' => $p['palette']];
        }
        return $result;
    }

    /**
     * The token is a concurrency precondition, not an authentication credential.
     *
     * @param array $profiles Participant profile data.
     */
    public static function token(array $profiles): string {
        return hash('sha256', json_encode($profiles, JSON_THROW_ON_ERROR));
    }
}
