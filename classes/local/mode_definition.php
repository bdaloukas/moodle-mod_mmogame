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

namespace mod_mmogame\local;

/**
 * Declared launch and admission contract for one stored mode.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mode_definition {
    /**
     * @var string Translated name.
     */
    public readonly string $name;
    /**
     * @var string|null Legacy game implementation, or null for a dedicated page.
     */
    public readonly ?string $gameclass;
    /**
     * @var string|null Client module.
     */
    public readonly ?string $amdmodule;
    /**
     * @var array Supported question types.
     */
    public readonly array $qtypes;
    /**
     * @var array Supported question sources.
     */
    public readonly array $sources;
    /**
     * @var array Supported participant identities.
     */
    public readonly array $identities;
    /**
     * @var int Maximum seats per device for legacy admission.
     */
    public readonly int $maxseats;
    /**
     * @var string|null Dedicated player page relative to the module root.
     */
    public readonly ?string $playerpage;
    /**
     * @var string|null Dedicated teacher page relative to the module root.
     */
    public readonly ?string $teacherpage;
    /**
     * @var bool Whether new activities may select this mode.
     */
    public readonly bool $selectable;
    /**
     * @var bool Require single-choice Moodle questions.
     */
    public readonly bool $singlechoiceonly;
    /**
     * @var bool Preserve historical inclusion of descendants.
     */
    public readonly bool $alwaysincludedescendants;

    /**
     * Describe a mode without constructing a game or writing state.
     *
     * @param string $name Translated name.
     * @param string|null $gameclass Legacy game implementation, or null for a dedicated page.
     * @param string|null $amdmodule Client module.
     * @param array $qtypes Supported question types.
     * @param array $sources Supported question sources.
     * @param array $identities Supported participant identities.
     * @param int $maxseats Maximum seats per device for legacy admission.
     * @param string|null $playerpage Dedicated player page relative to the module root.
     * @param string|null $teacherpage Dedicated teacher page relative to the module root.
     * @param bool $selectable Whether new activities may select this mode.
     * @param bool $singlechoiceonly Require single-choice Moodle questions.
     * @param bool $alwaysincludedescendants Preserve historical inclusion of descendants.
     */
    public function __construct(
        string $name,
        ?string $gameclass,
        ?string $amdmodule,
        array $qtypes,
        array $sources,
        array $identities,
        int $maxseats = 1,
        ?string $playerpage = null,
        ?string $teacherpage = null,
        bool $selectable = true,
        bool $singlechoiceonly = false,
        bool $alwaysincludedescendants = false,
    ) {
        if ($maxseats < 1 || $maxseats > 9 || ($gameclass === null && $playerpage === null)) {
            throw new \coding_exception('Invalid MMOGame mode declaration');
        }
        foreach ([$playerpage, $teacherpage] as $page) {
            if ($page !== null && !preg_match('~\A(?:[a-z][a-z0-9_]*/)*[a-z][a-z0-9_]*\.php\z~D', $page)) {
                throw new \coding_exception('Invalid MMOGame page route');
            }
        }
        $this->name = $name;
        $this->gameclass = $gameclass;
        $this->amdmodule = $amdmodule;
        $this->qtypes = $qtypes;
        $this->sources = $sources;
        $this->identities = $identities;
        $this->maxseats = $maxseats;
        $this->playerpage = $playerpage;
        $this->teacherpage = $teacherpage;
        $this->selectable = $selectable;
        $this->singlechoiceonly = $singlechoiceonly;
        $this->alwaysincludedescendants = $alwaysincludedescendants;
    }

    /**
     * Resolve the category expansion policy for a stored activity.
     *
     * @param \stdClass $game Activity settings.
     * @return bool
     */
    public function include_descendants(\stdClass $game): bool {
        return $this->alwaysincludedescendants || !empty($game->subcategories);
    }

    /**
     * Whether this legacy admission accepts the number of seats.
     *
     * @param int $count Number of seats.
     * @return bool
     */
    public function accepts_seats(int $count): bool {
        return $this->gameclass !== null && $count >= 1 && $count <= $this->maxseats;
    }
}
