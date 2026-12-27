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

namespace mmogametype_hangman\local;

use mod_mmogame\local\backup\participant_mapping;
use mod_mmogame\local\mmogame;

/**
 * Portable independent Hangman history, including reserved words.
 *
 * @package mmogametype_hangman
 * @copyright 2026 Vasilis Daloukas
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class participant_backup {
    /** @var string[] Attempt fields without local IDs or credentials. */
    private const FIELDS = ['numgame', 'auserid', 'numattempt', 'numteam', 'positionnum', 'batchsize',
        'queryid', 'definition', 'concept', 'lang', 'letters', 'errors', 'timestart', 'timeanswer',
        'timeclose', 'iscorrect', 'score', 'bonus'];

    /**
     * Accept only disabled private-account Alone history with no shared rounds.
     *
     * @param \stdClass $game Activity.
     */
    private static function check_game(\stdClass $game): void {
        global $DB;
        if (
            (int)$game->enabled !== 0 || !(new provider())->supports_participant_backup($game) ||
            $DB->record_exists(mmogametype_hangman::ROUNDS, ['mmogameid' => $game->id])
        ) {
            throw new \LogicException('Hangman participant backup requires a disabled private Alone activity');
        }
    }

    /**
     * Verify the ordered guesses and terminal outcome without changing any history.
     *
     * @param array $row Attempt.
     */
    private static function check_guesses(array $row): void {
        if (!mb_check_encoding($row['letters'], 'UTF-8') || mb_strlen($row['letters'], 'UTF-8') > 26) {
            throw new \LogicException('Invalid Hangman guess sequence');
        }
        $used = '';
        $errors = 0;
        $won = false;
        $alphabet = $row['lang'] === 'el' ? rules::EL : rules::EN;
        foreach (mb_str_split($row['letters'], 1, 'UTF-8') as $letter) {
            if ($won || $errors >= rules::LIMIT || !str_contains($alphabet, $letter) || str_contains($used, $letter)) {
                throw new \LogicException('Invalid Hangman guess sequence');
            }
            $used .= $letter;
            $errors += (int)!str_contains(rules::fold($row['concept']), $letter);
            $won = !str_contains(rules::mask($row['concept'], $used), '_');
        }
        $done = $won || $errors >= rules::LIMIT;
        if (
            $errors !== $row['errors'] || $row['iscorrect'] !== (int)$won ||
            $row['score'] !== ($won ? rules::LIMIT - $errors : 0) ||
            $done !== ($row['timeanswer'] > 0) || ($done && $row['timeanswer'] < $row['timestart']) ||
            (!$row['timestart'] && ($row['letters'] !== '' || $done))
        ) {
            throw new \LogicException('Invalid Hangman attempt result');
        }
    }

    /**
     * Validate all words, order, reservations and references before inserting them.
     *
     * @param \stdClass $game Activity.
     * @param array $rows Attempt records.
     * @param participant_mapping $mapping Reference mapper.
     * @return array
     */
    private static function mapped_rows(\stdClass $game, array $rows, participant_mapping $mapping): array {
        $pool = bank::words($game);
        $result = $last = $seen = [];
        foreach (participant_mapping::records($rows) as $raw) {
            $row = participant_mapping::record($raw, self::FIELDS);
            $row['numgame'] = $mapping->period($row['numgame']);
            $row['auserid'] = $mapping->actor($row['auserid']);
            $row['queryid'] = $mapping->question($row['queryid']);
            foreach (['numattempt', 'positionnum', 'batchsize'] as $field) {
                $row[$field] = participant_mapping::integer($row[$field], 1);
            }
            foreach (['numteam', 'errors', 'timestart', 'timeanswer', 'timeclose', 'iscorrect', 'score', 'bonus'] as $field) {
                $row[$field] = participant_mapping::integer($row[$field]);
            }
            $word = $pool[$row['queryid']] ?? null;
            if (
                !$word || $row['definition'] !== $word->definition || $row['concept'] !== $word->concept ||
                $row['lang'] !== $word->lang || !is_string($row['letters'])
            ) {
                throw new \LogicException('Hangman word snapshot changed');
            }
            $scope = $row['numgame'] . ':' . $row['auserid'];
            $prior = $last[$scope] ?? null;
            $newbatch = $prior === null || $prior['positionnum'] === $prior['batchsize'];
            if (
                $row['numteam'] || $row['timeclose'] || $row['bonus'] || $row['batchsize'] > rules::BATCH ||
                $row['positionnum'] > $row['batchsize'] || $row['numattempt'] !== ($prior['numattempt'] ?? 0) + 1 ||
                $row['positionnum'] !== ($newbatch ? 1 : $prior['positionnum'] + 1) ||
                ($newbatch && (!$row['timestart'] || ($prior && !$prior['timeanswer']))) ||
                (!$newbatch && $row['batchsize'] !== $prior['batchsize']) ||
                ($prior && $row['timestart'] && (!$prior['timeanswer'] || $prior['timeanswer'] > $row['timestart']))
            ) {
                throw new \LogicException('Invalid Hangman batch sequence');
            }
            if ($newbatch) {
                $seen[$scope] = [];
            }
            if (isset($seen[$scope][$row['queryid']])) {
                throw new \LogicException('Duplicate Hangman batch word');
            }
            $seen[$scope][$row['queryid']] = true;
            self::check_guesses($row);
            $last[$scope] = $row;
            $result[] = ['mmogameid' => (int)$game->id] + $row;
        }
        foreach ($last as $row) {
            if ($row['positionnum'] !== $row['batchsize']) {
                throw new \LogicException('Incomplete Hangman batch');
            }
        }
        self::assert_totals($game, $result);
        return $result;
    }

    /**
     * Verify completed-word scores and per-question counts without recalculating IRT.
     *
     * @param \stdClass $game Activity.
     * @param array $rows Validated attempts.
     */
    private static function assert_totals(\stdClass $game, array $rows): void {
        global $DB;
        $scores = $counts = $mastered = [];
        foreach ($rows as $row) {
            $scope = $row['numgame'] . ':' . $row['auserid'];
            $scores[$scope] = ($scores[$scope] ?? 0) + $row['score'];
            if ($row['timeanswer']) {
                $key = $scope . ':' . $row['queryid'];
                $counts[$key][0] = ($counts[$key][0] ?? 0) + $row['iscorrect'];
                $counts[$key][1] = ($counts[$key][1] ?? 0) + 1;
                $counts[$key][2] = ($counts[$key][2] ?? 0) + 1 - $row['iscorrect'];
                $counts[$key][3] = $row['iscorrect'] ? ($counts[$key][3] ?? 0) + 1 : 0;
            }
        }
        foreach ($rows as $row) {
            $scope = $row['numgame'] . ':' . $row['auserid'];
            $key = $scope . ':' . $row['queryid'];
            if (isset($counts[$key])) {
                $mastered[$scope][$key] = (int)($counts[$key][3] > 0);
            }
        }
        $scope = ['mmogameid' => $game->id];
        $seen = [];
        foreach ($DB->get_records('mmogame_aa_grades', $scope, 'id ASC') as $grade) {
            $key = $grade->numgame . ':' . $grade->auserid;
            if (
                isset($seen[$key]) || (float)$grade->grade !== (float)($scores[$key] ?? 0) ||
                (int)$grade->countmastered !== array_sum($mastered[$key] ?? [])
            ) {
                throw new \LogicException('Hangman participant score does not match attempts');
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
                participant_mapping::integer($stat->serialcorrects),
            ];
            if (isset($seen[$key]) || $totals !== ($counts[$key] ?? [0, 0, 0, 0])) {
                throw new \LogicException('Hangman participant statistics do not match attempts');
            }
            $seen[$key] = true;
            unset($counts[$key]);
        }
        if ($scores || $counts) {
            throw new \LogicException('Missing Hangman participant totals');
        }
    }

    /**
     * Export history without any existing device identifiers or attempt keys.
     *
     * @param \stdClass $game Activity.
     * @param participant_mapping $mapping Source reference validator.
     * @return array
     */
    public static function export(\stdClass $game, participant_mapping $mapping): array {
        global $DB;
        self::check_game($game);
        $rows = [];
        $scope = ['mmogameid' => $game->id];
        foreach ($DB->get_records(mmogametype_hangman::ATTEMPTS, $scope, 'id ASC', '*', 0, 20001) as $record) {
            if ($record->devicehash !== '') {
                throw new \LogicException('Unexpected Hangman device identifier');
            }
            $rows[] = participant_mapping::project($record, self::FIELDS);
        }
        $portable = self::mapped_rows($game, $rows, $mapping);
        foreach ($portable as &$row) {
            unset($row['mmogameid']);
        }
        unset($row);
        return ['attempts' => $portable];
    }

    /**
     * Restore validated attempts using fresh credentials.
     *
     * @param \stdClass $game Destination activity.
     * @param array $data Type-specific transport.
     * @param participant_mapping $mapping Destination mapper.
     */
    public static function restore(\stdClass $game, array $data, participant_mapping $mapping): void {
        global $DB;
        self::check_game($game);
        participant_mapping::record($data, ['attempts'], ['attempts']);
        foreach (self::mapped_rows($game, $data['attempts'], $mapping) as $row) {
            $row['attemptkey'] = mmogame::createkey();
            $row['devicehash'] = '';
            $DB->insert_record(mmogametype_hangman::ATTEMPTS, (object)$row);
        }
    }
}
