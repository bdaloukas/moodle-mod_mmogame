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

namespace mmogametype_crossword\local;

use mod_mmogame\local\backup\participant_mapping;
use mod_mmogame\local\mmogame;

/**
 * Format 3 transport for independent, disabled Moodle-account Crossword activities.
 *
 * @package mmogametype_crossword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class participant_backup {
    /** @var string[] Board fields excluding database IDs and credentials. */
    private const FIELDS = ['numgame', 'auserid', 'numattempt', 'layout', 'revision', 'grade',
        'timestart', 'timeanswer', 'roundid', 'finishpos', 'bonus'];

    /**
     * Fail closed for all other identity and mode policies.
     *
     * @param \stdClass $game Activity.
     */
    private static function check_game(\stdClass $game): void {
        if ((int)$game->enabled !== 0 || !(new provider())->supports_participant_backup($game)) {
            throw new \LogicException('Crossword participant backup requires a disabled private Alone activity');
        }
    }

    /**
     * Validate the saved placements, first-check history and version references without regenerating the grid.
     *
     * @param array $row Board fields.
     * @param array $pool Live vocabulary.
     * @param participant_mapping $mapping Reference mapper.
     * @param bool $export Convert local version fingerprints into portable question IDs.
     * @return array Mapped layout.
     */
    private static function layout(array $row, array $pool, participant_mapping $mapping, bool $export): array {
        $layout = participant_mapping::records(json_decode((string)$row['layout'], true, 16, JSON_THROW_ON_ERROR));
        if (count($layout) < 2 || count($layout) > 8) {
            throw new \LogicException('Invalid Crossword board size');
        }
        $seen = $cells = $starts = [];
        $last = null;
        $left = $top = word_bank::SIZE;
        $found = $resolved = $errors = 0;
        foreach ($layout as $index => &$entry) {
            $entry = participant_mapping::record(
                $entry,
                ['id', 'x', 'y', 'dir', 'length', 'number', 'version', 'result', 'errors']
            );
            $id = $entry['id'] = $mapping->question($entry['id']);
            if (isset($seen[$id]) || !isset($pool[$id])) {
                throw new \LogicException('Invalid Crossword word');
            }
            if ($export) {
                if ($entry['version'] !== $pool[$id]['version']) {
                    throw new \LogicException('Crossword question version changed');
                }
                $entry['version'] = $mapping->latest_question($id);
            } else {
                $mapping->version($entry['version'], $id);
                // The runtime fingerprint depends on the local Moodle question ID.
                $entry['version'] = $pool[$id]['version'];
            }
            $x = $entry['x'] = participant_mapping::integer($entry['x']);
            $y = $entry['y'] = participant_mapping::integer($entry['y']);
            $dir = $entry['dir'] = participant_mapping::integer($entry['dir'], 1);
            $length = $entry['length'] = participant_mapping::integer($entry['length'], 2);
            $number = $entry['number'] = participant_mapping::integer($entry['number'], 1);
            $misses = $entry['errors'] = participant_mapping::integer($entry['errors']);
            $status = $entry['result'];
            $letters = mb_str_split($pool[$id]['word'], 1, 'UTF-8');
            if (
                !in_array($dir, [1, 2], true) || !in_array($status, ['open', 'correct', 'revealed'], true) ||
                $length !== count($letters) || $x >= word_bank::SIZE || $y >= word_bank::SIZE ||
                ($dir === 1 ? $x : $y) + $length > word_bank::SIZE
            ) {
                throw new \LogicException('Invalid Crossword placement');
            }
            $position = [$y, $x, $dir];
            if ($last !== null && $position <= $last) {
                throw new \LogicException('Invalid Crossword clue order');
            }
            $last = $position;
            $start = $y * word_bank::SIZE + $x;
            $starts[$start] ??= count($starts) + 1;
            if ($number !== $starts[$start]) {
                throw new \LogicException('Invalid Crossword clue number');
            }
            $left = min($left, $x);
            $top = min($top, $y);
            foreach ($letters as $letter) {
                $key = $y * word_bank::SIZE + $x;
                if (isset($cells[$key]) && ($cells[$key]['letter'] !== $letter || isset($cells[$key][$dir]))) {
                    throw new \LogicException('Invalid Crossword crossing');
                }
                $cells[$key]['letter'] = $letter;
                $cells[$key][$dir] = $index;
                $x += (int)($dir === 1);
                $y += (int)($dir === 2);
            }
            $seen[$id] = true;
            $found += (int)($status === 'correct');
            $resolved += (int)($status !== 'open');
            $errors += $misses;
        }
        unset($entry);
        if ($left !== 0 || $top !== 0) {
            throw new \LogicException('Invalid Crossword crop');
        }
        self::assert_connected($cells, count($layout));
        $complete = $resolved === count($layout);
        if (
            $row['grade'] !== $found || $row['revision'] !== $errors + $resolved ||
            ($complete ? ($row['timeanswer'] < $row['timestart']) : $row['timeanswer'] !== 0)
        ) {
            throw new \LogicException('Invalid Crossword board result');
        }
        return $layout;
    }

    /**
     * Adjacent occupied cells must belong to a continuous word; every clue must connect to the others.
     *
     * @param array $cells Letter and owner index per direction and coordinate.
     * @param int $count Number of words.
     */
    private static function assert_connected(array $cells, int $count): void {
        $edges = array_fill(0, $count, []);
        foreach ($cells as $key => $cell) {
            $right = $key % word_bank::SIZE !== word_bank::SIZE - 1 ? ($cells[$key + 1] ?? null) : null;
            $down = $cells[$key + word_bank::SIZE] ?? null;
            foreach ([1 => $right, 2 => $down] as $dir => $neighbour) {
                if ($neighbour !== null && (!isset($cell[$dir]) || $cell[$dir] !== ($neighbour[$dir] ?? null))) {
                    throw new \LogicException('Invalid Crossword adjacent words');
                }
            }
            if (isset($cell[1], $cell[2])) {
                $edges[$cell[1]][$cell[2]] = true;
                $edges[$cell[2]][$cell[1]] = true;
            }
        }
        $reached = [];
        $queue = [0];
        while ($queue) {
            $index = array_pop($queue);
            if (!isset($reached[$index])) {
                $reached[$index] = true;
                foreach (array_keys($edges[$index]) as $peer) {
                    $queue[] = $peer;
                }
            }
        }
        if (count($reached) !== $count) {
            throw new \LogicException('Disconnected Crossword grid');
        }
    }

    /**
     * Validate all rows and their ownership before inserting anything.
     *
     * @param \stdClass $game Activity.
     * @param array $rows Local or portable board rows.
     * @param participant_mapping $mapping Reference mapper.
     * @param bool $export Project portable version IDs rather than local fingerprints.
     * @return array Mapped rows.
     */
    private static function mapped_rows(\stdClass $game, array $rows, participant_mapping $mapping, bool $export): array {
        $pool = word_bank::load($game);
        $result = $last = [];
        foreach (participant_mapping::records($rows) as $raw) {
            $row = participant_mapping::record($raw, self::FIELDS);
            $row['numgame'] = $mapping->period($row['numgame']);
            $row['auserid'] = $mapping->actor($row['auserid']);
            foreach (['revision', 'grade', 'timeanswer', 'roundid', 'finishpos', 'bonus'] as $field) {
                $row[$field] = participant_mapping::integer($row[$field]);
            }
            $row['timestart'] = participant_mapping::integer($row['timestart'], 1);
            $row['numattempt'] = participant_mapping::integer($row['numattempt'], 1);
            $scope = $row['numgame'] . ':' . $row['auserid'];
            if ($row['numattempt'] !== ($last[$scope] ?? 0) + 1 || $row['roundid'] || $row['finishpos'] || $row['bonus']) {
                throw new \LogicException('Invalid shared or out-of-order Crossword board');
            }
            $last[$scope] = $row['numattempt'];
            $row['layout'] = json_encode(
                self::layout($row, $pool, $mapping, $export),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
            );
            $result[] = ['mmogameid' => (int)$game->id] + $row;
        }
        self::assert_totals($game, $result);
        return $result;
    }

    /**
     * Check stored scores and response counts against boards without modifying or recalibrating anything.
     * Common data has already been validated and, during restore, inserted by the parent.
     *
     * @param \stdClass $game Activity.
     * @param array $rows Mapped boards.
     */
    private static function assert_totals(\stdClass $game, array $rows): void {
        global $DB;
        $scores = $counts = [];
        foreach ($rows as $row) {
            $scope = $row['numgame'] . ':' . $row['auserid'];
            $scores[$scope] = ($scores[$scope] ?? 0) + $row['grade'];
            $layout = json_decode($row['layout'], true, 16, JSON_THROW_ON_ERROR);
            foreach ($layout as $entry) {
                // A wrong first check counts once even when the word is later solved or remains open.
                if ($entry['result'] !== 'open' || $entry['errors'] > 0) {
                    $key = $scope . ':' . $entry['id'];
                    $firstcorrect = $entry['result'] === 'correct' && $entry['errors'] === 0;
                    $counts[$key][0] = ($counts[$key][0] ?? 0) + (int)$firstcorrect;
                    $counts[$key][1] = ($counts[$key][1] ?? 0) + 1;
                    $counts[$key][2] = ($counts[$key][2] ?? 0) + (int)!$firstcorrect;
                }
            }
        }
        $scope = ['mmogameid' => $game->id];
        $seen = [];
        foreach ($DB->get_records('mmogame_aa_grades', $scope, 'id ASC') as $grade) {
            $key = $grade->numgame . ':' . $grade->auserid;
            if (isset($seen[$key]) || !is_numeric($grade->grade) || (float)$grade->grade !== (float)($scores[$key] ?? 0)) {
                throw new \LogicException('Crossword participant score does not match the boards');
            }
            $seen[$key] = true;
            unset($scores[$key]);
        }
        $seen = [];
        foreach ($DB->get_records('mmogame_aa_stats', $scope, 'id ASC') as $stat) {
            $key = $stat->numgame . ':' . $stat->auserid . ':' . $stat->queryid;
            $totals = [
                participant_mapping::integer($stat->countcorrect),
                participant_mapping::integer($stat->countused),
                participant_mapping::integer($stat->counterror),
            ];
            if (isset($seen[$key]) || $totals !== ($counts[$key] ?? [0, 0, 0])) {
                throw new \LogicException('Crossword participant statistics do not match the boards');
            }
            $seen[$key] = true;
            unset($counts[$key]);
        }
        if ($scores || $counts) {
            throw new \LogicException('Missing Crossword participant totals');
        }
    }

    /**
     * Capture every board or reject the entire snapshot.
     *
     * @param \stdClass $game Source activity.
     * @param participant_mapping $mapping Source validator.
     * @return array
     */
    public static function export(\stdClass $game, participant_mapping $mapping): array {
        global $DB;
        self::check_game($game);
        $rows = [];
        foreach ($DB->get_records(provider::TABLE, ['mmogameid' => $game->id], 'id ASC', '*', 0, 20001) as $record) {
            $rows[] = participant_mapping::project($record, self::FIELDS);
        }
        $portable = self::mapped_rows($game, $rows, $mapping, true);
        foreach ($portable as &$row) {
            unset($row['mmogameid']);
        }
        unset($row);
        return ['boards' => $portable];
    }

    /**
     * Restore validated history with new board credentials under the parent transaction.
     *
     * @param \stdClass $game Destination activity.
     * @param array $data Type payload.
     * @param participant_mapping $mapping Destination mapper.
     */
    public static function restore(\stdClass $game, array $data, participant_mapping $mapping): void {
        global $DB;
        self::check_game($game);
        participant_mapping::record($data, ['boards'], ['boards']);
        foreach (self::mapped_rows($game, $data['boards'], $mapping, false) as $row) {
            $row['attemptkey'] = mmogame::createkey();
            $DB->insert_record(provider::TABLE, (object)$row);
        }
    }
}
