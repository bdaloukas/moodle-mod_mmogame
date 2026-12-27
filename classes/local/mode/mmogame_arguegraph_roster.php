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
 * Pure ArgueGraph roster transition. Actor IDs are independent of current seats.
 * @package mod_mmogame
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @copyright 2026 Vasilis Daloukas
 */
final class mmogame_arguegraph_roster {
    /**
     * Maximum number of stations in a roster.
     */
    public const MAX_STATIONS = 100;

    /**
     * Validate ordered station pairs and an exact permutation of their right actors.
     *
     * @param array $origin Origin or source position.
     * @param array $permutation Player assignment permutation.
     */
    public static function relocate(array $origin, array $permutation): array {
        $n = count($origin);
        if (
            $n < 2 || $n > self::MAX_STATIONS || !array_is_list($origin) ||
                !array_is_list($permutation) || count($permutation) !== $n
        ) {
            throw new \InvalidArgumentException('Invalid roster size');
        }
        $stations = $actors = [];
        foreach ($origin as $pair) {
            if (
                !is_array($pair) || !isset($pair['station'], $pair['actors']) ||
                    !is_int($pair['station']) || $pair['station'] <= 0 || isset($stations[$pair['station']]) ||
                    !is_array($pair['actors']) || !array_is_list($pair['actors']) || count($pair['actors']) !== 2
            ) {
                throw new \InvalidArgumentException('Invalid station pair');
            }
            $stations[$pair['station']] = true;
            foreach ($pair['actors'] as $actor) {
                if (!is_int($actor) || $actor <= 0 || isset($actors[$actor])) {
                    throw new \InvalidArgumentException('Invalid or duplicate actor');
                }
                $actors[$actor] = true;
            }
        }
        $seen = [];
        foreach ($permutation as $j) {
            if (!is_int($j) || $j < 0 || $j >= $n || isset($seen[$j])) {
                throw new \InvalidArgumentException('Invalid right-player permutation');
            }
            $seen[$j] = true;
        }
        $current = $origin;
        foreach ($permutation as $i => $j) {
            $current[$i]['actors'][1] = $origin[$j]['actors'][1];
        }
        return $current;
    }

    /**
     * Match complete, server-validated initial vectors, indexed by logical actor ID.
     * Question order and answer ID semantics must be checked against a shared bank snapshot by the caller.
     *
     * @param array $origin Original ordered station pairs.
     * @param array $responses Initial responses indexed by logical actor ID.
     * @param string $strategy Matching strategy identifier.
     * @param bool $flexible Whether incomplete response vectors are permitted.
     * @param array $correct Correct answer IDs indexed by question ID.
     * @return array Relocated roster and matching solution.
     */
    public static function match(
        array $origin,
        array $responses,
        string $strategy,
        bool $flexible = false,
        array $correct = []
    ): array {
        $n = count($origin);
        self::relocate($origin, $n ? range(0, $n - 1) : []);
        if (count($responses) !== 2 * $n) {
            throw new \InvalidArgumentException('Incomplete initial responses');
        }
        $left = $right = [];
        foreach ($origin as $pair) {
            foreach ($pair['actors'] as $actor) {
                if (!isset($responses[$actor]) || !is_array($responses[$actor]) || (!$flexible && !$responses[$actor])) {
                    throw new \InvalidArgumentException('Missing actor responses');
                }
                foreach (array_keys($responses[$actor]) as $question) {
                    if (!is_int($question) || $question <= 0) {
                        throw new \InvalidArgumentException('Invalid question ID');
                    }
                }
            }
            $left[] = $responses[$pair['actors'][0]];
            $right[] = $responses[$pair['actors'][1]];
        }
        $solution = $flexible ? mmogame_arguegraph_matching::solve_partial($left, $right, $correct, $strategy) :
            mmogame_arguegraph_matching::solve(mmogame_arguegraph_matching::disagreements($left, $right), $strategy);
        return ['current' => self::relocate($origin, $solution['right_for_left']), 'solution' => $solution];
    }

    /**
     * Read the two actors currently assigned to an authenticated station.
     *
     * @param array $roster Roster state.
     * @param int $station Station number.
     */
    public static function actors(array $roster, int $station): array {
        foreach ($roster as $pair) {
            if ($pair['station'] === $station) {
                return $pair['actors'];
            }
        }
        throw new \LogicException('Station is not enrolled');
    }
}
