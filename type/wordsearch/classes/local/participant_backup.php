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

namespace mmogametype_wordsearch\local;

use mod_mmogame\local\backup\participant_mapping;
use mod_mmogame\local\mmogame;

/**
 * Format 3 transport for independent, disabled Moodle-account WordSearch activities.
 *
 * @package mmogametype_wordsearch
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class participant_backup {
    /** @var string[] Board fields excluding database IDs and credentials. */
    private const FIELDS = ['numgame', 'auserid', 'numattempt', 'layout', 'revision', 'mistakes', 'grade',
        'timestart', 'timeanswer', 'roundid', 'finishpos', 'bonus'];

    /**
     * Fail closed for all other identity and mode policies.
     *
     * @param \stdClass $game Activity.
     */
    private static function check_game(\stdClass $game): void {
        if ((int)$game->enabled !== 0 || !(new provider())->supports_participant_backup($game)) {
            throw new \LogicException('WordSearch participant backup requires a disabled private Alone activity');
        }
    }

    /**
     * Validate the grid and mapped question versions without regenerating the board.
     *
     * @param array $row Board fields.
     * @param array $pool Destination or source live vocabulary.
     * @param participant_mapping $mapping Reference mapper.
     * @return array Mapped layout.
     */
    private static function layout(array $row, array $pool, participant_mapping $mapping): array {
        $layout = participant_mapping::record(
            json_decode((string)$row['layout'], true, 16, JSON_THROW_ON_ERROR),
            ['size', 'cells', 'targets', 'directions'],
            ['cells', 'targets']
        );
        $size = $layout['size'] = participant_mapping::integer($layout['size'], 8);
        $directions = $layout['directions'] = participant_mapping::integer($layout['directions']);
        if (
            $size > 16 || !in_array($directions, [2, 3, 8], true) || !is_array($layout['cells']) ||
            !array_is_list($layout['cells']) || count($layout['cells']) !== $size * $size
        ) {
            throw new \LogicException('Invalid WordSearch grid');
        }
        foreach ($layout['cells'] as $cell) {
            if (!is_string($cell) || !preg_match('/\A[A-ZΑ-ΡΣ-Ω]\z/uD', $cell)) {
                throw new \LogicException('Invalid WordSearch cell');
            }
        }
        $targets = participant_mapping::records($layout['targets']);
        if (!$targets || count($targets) > 8 || $size < 6 + count($targets)) {
            throw new \LogicException('Invalid WordSearch target count');
        }
        $seen = [];
        $found = $resolved = $latest = 0;
        foreach ($targets as &$target) {
            $target = participant_mapping::record($target, ['id', 'version', 'start', 'end', 'length', 'resolved', 'time']);
            $id = $target['id'] = $mapping->question($target['id']);
            $version = $target['version'] = $mapping->version($target['version'], $id);
            $start = $target['start'] = participant_mapping::integer($target['start']);
            $end = $target['end'] = participant_mapping::integer($target['end']);
            $length = $target['length'] = participant_mapping::integer($target['length'], 3);
            $time = $target['time'] = participant_mapping::integer($target['time']);
            $status = $target['resolved'];
            if (
                isset($seen[$id]) || !isset($pool[$id]) || $pool[$id]['version'] !== $version ||
                !in_array($status, ['', 'found', 'shown'], true) || $length > 16
            ) {
                throw new \LogicException('Invalid WordSearch target');
            }
            $path = puzzle::path($size, $start, $end);
            if (count($path) !== $length || mb_strlen($pool[$id]['word']) !== $length) {
                throw new \LogicException('Invalid WordSearch target path');
            }
            $letters = array_map(static fn($pos) => $layout['cells'][$pos], $path);
            if (!in_array($pool[$id]['word'], [implode('', $letters), implode('', array_reverse($letters))], true)) {
                throw new \LogicException('WordSearch target does not match the mapped question');
            }
            if (($status === '' && $time !== 0) || ($status !== '' && $time < $row['timestart'])) {
                throw new \LogicException('Invalid WordSearch target time');
            }
            $seen[$id] = true;
            $found += (int)($status === 'found');
            $resolved += (int)($status !== '');
            $latest = max($latest, $time);
        }
        unset($target);
        $complete = $resolved === count($targets);
        if (
            $row['grade'] !== $found || $row['revision'] !== $row['mistakes'] + $resolved ||
            ($complete ? ($row['timeanswer'] < $latest) : $row['timeanswer'] !== 0)
        ) {
            throw new \LogicException('Invalid WordSearch board result');
        }
        $layout['targets'] = $targets;
        return $layout;
    }

    /**
     * Validate all rows and their ownership before inserting anything.
     *
     * @param \stdClass $game Activity.
     * @param array $rows Portable board rows.
     * @param participant_mapping $mapping Reference mapper.
     * @return array Mapped rows.
     */
    private static function mapped_rows(\stdClass $game, array $rows, participant_mapping $mapping): array {
        $pool = word_bank::load($game);
        $result = $last = [];
        foreach (participant_mapping::records($rows) as $raw) {
            $row = participant_mapping::record($raw, self::FIELDS);
            $row['numgame'] = $mapping->period($row['numgame']);
            $row['auserid'] = $mapping->actor($row['auserid']);
            foreach (['revision', 'mistakes', 'grade', 'timeanswer', 'roundid', 'finishpos', 'bonus'] as $field) {
                $row[$field] = participant_mapping::integer($row[$field]);
            }
            $row['timestart'] = participant_mapping::integer($row['timestart'], 1);
            $row['numattempt'] = participant_mapping::integer($row['numattempt'], 1);
            $scope = $row['numgame'] . ':' . $row['auserid'];
            if ($row['numattempt'] !== ($last[$scope] ?? 0) + 1 || $row['roundid'] || $row['finishpos'] || $row['bonus']) {
                throw new \LogicException('Invalid shared or out-of-order WordSearch board');
            }
            $last[$scope] = $row['numattempt'];
            $row['layout'] = json_encode(self::layout($row, $pool, $mapping), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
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
            foreach ($layout['targets'] as $target) {
                if ($target['resolved'] !== '') {
                    $key = $scope . ':' . $target['id'];
                    $counts[$key][0] = ($counts[$key][0] ?? 0) + (int)($target['resolved'] === 'found');
                    $counts[$key][1] = ($counts[$key][1] ?? 0) + 1;
                }
            }
        }
        $scope = ['mmogameid' => $game->id];
        $seen = [];
        foreach ($DB->get_records('mmogame_aa_grades', $scope, 'id ASC') as $grade) {
            $key = $grade->numgame . ':' . $grade->auserid;
            if (isset($seen[$key]) || !is_numeric($grade->grade) || (float)$grade->grade !== (float)($scores[$key] ?? 0)) {
                throw new \LogicException('WordSearch participant score does not match the boards');
            }
            $seen[$key] = true;
            unset($scores[$key]);
        }
        $seen = [];
        foreach ($DB->get_records('mmogame_aa_stats', $scope, 'id ASC') as $stat) {
            $key = $stat->numgame . ':' . $stat->auserid . ':' . $stat->queryid;
            $pair = [participant_mapping::integer($stat->countcorrect), participant_mapping::integer($stat->countused)];
            if (isset($seen[$key]) || $pair !== ($counts[$key] ?? [0, 0])) {
                throw new \LogicException('WordSearch participant statistics do not match the boards');
            }
            $seen[$key] = true;
            unset($counts[$key]);
        }
        if ($scores || $counts) {
            throw new \LogicException('Missing WordSearch participant totals');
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
        self::mapped_rows($game, $rows, $mapping);
        return ['boards' => $rows];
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
        foreach (self::mapped_rows($game, $data['boards'], $mapping) as $row) {
            $row['attemptkey'] = mmogame::createkey();
            $DB->insert_record(provider::TABLE, (object)$row);
        }
    }
}
