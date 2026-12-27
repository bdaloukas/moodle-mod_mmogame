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
 * Optional contract for reviewed participant erasure. The parent owns approval, locks and transactions.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface type_erasure_provider {
    /**
     * Whether the mode can enter the conservative individual-erasure pipeline.
     *
     * @param \stdClass $game Stored activity.
     * @return bool
     */
    public function permits_solo_erasure(\stdClass $game): bool;

    /**
     * Whether the type supports the parent context-erasure operation.
     *
     * @param \stdClass $game Stored activity.
     * @param bool $offline Whether all site writers are isolated.
     * @return bool
     */
    public function permits_context_erasure(\stdClass $game, bool $offline): bool;

    /**
     * Count direct type-owned references, including foreign and current-period references.
     *
     * @param array $scope Activity and actor identifiers.
     * @param int $period Current activity period.
     * @return array Counts keyed by storage name, plus current and foreign totals.
     */
    public function actor_reference_counts(array $scope, int $period): array;

    /**
     * Review owned actor records for the requested period and individual attribution.
     *
     * @param \stdClass $game Stored activity.
     * @param array $scope Activity and actor identifiers.
     * @param bool $allowcurrent Whether approved erasure may include the current period.
     * @param bool $guid Whether this is the stricter historical GUID policy.
     * @return array Blocker identifiers.
     */
    public function actor_erasure_blockers(\stdClass $game, array $scope, bool $allowcurrent, bool $guid = false): array;

    /**
     * Refuse type-specific historical shared data before recalculating individual statistics.
     *
     * @param int $gameid Activity identifier.
     */
    public function assert_unshared_history(int $gameid): void;

    /**
     * Delete preflighted actor records only, under the parent lock and transaction.
     *
     * @param array $scope Activity and actor identifiers.
     * @return array Deleted counts keyed by storage name.
     */
    public function erase_actor_records(array $scope): array;

    /**
     * Trusted SQL predicate for the compatibility discovery query, using aliases g and au.
     *
     * @return string SQL predicate with no request-derived values.
     */
    public function attempt_exists_sql(): string;
}
