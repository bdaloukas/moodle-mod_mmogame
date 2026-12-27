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

namespace mmogametype_quiz\local;

use mod_mmogame\local\backup\participant_mapping;
use mod_mmogame\local\mmogame;

/**
 * Portable completed attempts for supported Moodle-account legacy modes.
 *
 * @package mmogametype_quiz
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class participant_backup {
    /**
     * @var string[] Attempt columns that are safe to transport.
     */
    private const FIELDS = ['auserid', 'numgame', 'numteam', 'numattempt', 'numqueryround', 'queryid',
        'useranswerid', 'useranswer', 'iscorrect', 'layout', 'timestart', 'timeclose', 'timeanswer',
        'grade', 'theta', 'difficulty', 'tools'];
    /**
     * @var string[] Explicit version and answer ordering for portable layouts.
     */
    private const EXTRA = ['questionversion', 'answerorder'];

    /**
     * Return the exact answer order used by the legacy question renderer.
     *
     * @param int $questionid Moodle question record ID.
     * @return int[]
     */
    private static function answer_order(int $questionid): array {
        global $DB;
        if (!$DB->record_exists('qtype_multichoice_options', ['questionid' => $questionid, 'single' => 1])) {
            throw new \LogicException('Unsupported participant question type');
        }
        $answers = $DB->get_records(
            'question_answers',
            ['question' => $questionid],
            'fraction DESC, id ASC',
            'id'
        );
        $ids = array_map('intval', array_keys($answers));
        if (count($ids) < 2) {
            throw new \LogicException('Incomplete participant question');
        }
        return $ids;
    }

    /**
     * Validate an archived attempt, mapping the bank entry, question version, answer and layout.
     *
     * @param mixed $row Archived attempt.
     * @param \stdClass $game Destination or source for validation.
     * @param participant_mapping $mapping Reference mapper.
     * @return array
     */
    private static function map_attempt(mixed $row, \stdClass $game, participant_mapping $mapping): array {
        $row = participant_mapping::record($row, array_merge(self::FIELDS, self::EXTRA), ['answerorder']);
        $row['numgame'] = $mapping->period($row['numgame']);
        $row['auserid'] = $mapping->actor($row['auserid']);
        $row['queryid'] = $mapping->question($row['queryid']);
        $version = $mapping->version($row['questionversion'], $row['queryid']);
        if (
            !in_array($row['useranswer'], [null, ''], true) ||
            participant_mapping::integer($row['timeanswer'], 1) <= 0
        ) {
            throw new \LogicException('Unfinished or shared quiz attempt requires review');
        }
        $sequence = participant_mapping::integer($row['numattempt'], 1);
        $round = participant_mapping::integer($row['numqueryround']);
        if (in_array($game->mode, ['aduel', 'split'], true)) {
            $row['numteam'] = $mapping->pair_attempt(
                $row['numteam'],
                $row['auserid'],
                $row['numgame'],
                $sequence,
                $round,
                $row['queryid']
            );
        } else if (participant_mapping::integer($row['numteam']) !== 0) {
            throw new \LogicException('Unexpected shared quiz attempt');
        }
        foreach (['timestart', 'timeclose', 'tools', 'iscorrect'] as $field) {
            if ($row[$field] !== null) {
                participant_mapping::integer($row[$field]);
            }
        }
        foreach (['grade', 'theta', 'difficulty'] as $field) {
            if ($row[$field] !== null && (!is_numeric($row[$field]) || !is_finite((float)$row[$field]))) {
                throw new \LogicException('Invalid participant attempt numeric field');
            }
        }
        $destorder = self::answer_order($version);
        $sourceorder = participant_mapping::records($row['answerorder']);
        if (count($sourceorder) !== count($destorder)) {
            throw new \LogicException('Question answer set changed');
        }
        $positions = array_flip($destorder);
        $converted = [];
        foreach ($sourceorder as $oldanswer) {
            $mapped = $mapping->answer($oldanswer, $version);
            if (!isset($positions[$mapped]) || in_array($mapped, $converted, true)) {
                throw new \LogicException('Question answer order is ambiguous');
            }
            $converted[] = $mapped;
        }
        if ($row['useranswerid'] !== null && participant_mapping::integer($row['useranswerid']) > 0) {
            $row['useranswerid'] = $mapping->answer($row['useranswerid'], $version);
        }
        // Layout is a permutation of one-based positions, not a list of database answer IDs.
        if ($game->mode === 'split' && in_array($row['layout'], [null, ''], true)) {
            // Legacy split renders its implicit natural order; make that order explicit before mapping.
            $row['layout'] = implode(',', range(1, count($converted)));
        }
        if (!is_string($row['layout']) || $row['layout'] === '') {
            throw new \LogicException('Missing attempt layout');
        }
        $layout = [];
        foreach (explode(',', $row['layout']) as $value) {
            $position = participant_mapping::integer($value, 1);
            if ($position > count($converted) || isset($layout[$position])) {
                throw new \LogicException('Invalid attempt layout');
            }
            $layout[$position] = $positions[$converted[$position - 1]] + 1;
        }
        if (count($layout) !== count($converted)) {
            throw new \LogicException('Incomplete attempt layout');
        }
        $row['layout'] = implode(',', $layout);
        unset($row['questionversion'], $row['answerorder']);
        return ['mmogameid' => (int)$game->id] + $row;
    }

    /**
     * Capture every attempt, rejecting any unsupported record before publishing the archive.
     *
     * @param \stdClass $game Source activity.
     * @param participant_mapping $mapping Source reference validator.
     * @return array
     */
    public static function export(\stdClass $game, participant_mapping $mapping): array {
        global $DB;
        $rows = [];
        $scope = ['mmogameid' => (int)$game->id];
        foreach ($DB->get_records('mmogame_quiz_attempts', $scope, 'id ASC', '*', 0, 20001) as $record) {
            $row = participant_mapping::project($record, self::FIELDS);
            $entryid = $mapping->question($row['queryid']);
            $row['questionversion'] = $mapping->latest_question($entryid);
            $row['answerorder'] = self::answer_order($row['questionversion']);
            self::map_attempt($row, $game, $mapping);
            $rows[] = $row;
        }
        return ['attempts' => participant_mapping::records($rows)];
    }

    /**
     * Restore all attempts with new keys; the caller owns the transaction and activity lock.
     *
     * @param \stdClass $game Destination activity.
     * @param array $data Type-specific payload.
     * @param participant_mapping $mapping Reference mapper.
     */
    public static function restore(\stdClass $game, array $data, participant_mapping $mapping): void {
        global $DB;
        participant_mapping::record($data, ['attempts'], ['attempts']);
        foreach (participant_mapping::records($data['attempts']) as $row) {
            $record = self::map_attempt($row, $game, $mapping);
            $record['attemptkey'] = mmogame::createkey();
            $DB->insert_record('mmogame_quiz_attempts', (object)$record);
        }
    }
}
