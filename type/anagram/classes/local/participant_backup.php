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

namespace mmogametype_anagram\local;

use mod_mmogame\local\backup\participant_mapping;
use mod_mmogame\local\mmogame;

/**
 * Format 3 participant data for private, disabled Moodle Alone activities.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class participant_backup {
    /** @var string[] Attempt fields, excluding database IDs and credentials. */
    private const FIELDS = ['auserid', 'numgame', 'numteam', 'numattempt', 'numqueryround', 'queryid',
        'useranswerid', 'useranswer', 'iscorrect', 'layout', 'timestart', 'timeclose', 'timeanswer',
        'grade', 'theta', 'difficulty', 'tools'];

    /**
     * Check the activity independently of the caller.
     *
     * @param \stdClass $game Source or destination activity.
     */
    private static function check_game(\stdClass $game): void {
        if ((int)$game->enabled !== 0 || !(new provider())->supports_participant_backup($game)) {
            throw new \LogicException('Anagram participant backup requires a disabled private Alone activity');
        }
    }

    /**
     * Validate the puzzle against the mapped version, including alternative full-credit answers.
     *
     * @param int $version Moodle question ID.
     * @return array
     */
    private static function question(int $version): array {
        global $DB;
        $options = $DB->get_record('qtype_shortanswer_options', ['questionid' => $version], 'usecase');
        if (!$options || !$DB->record_exists('question_versions', ['questionid' => $version, 'status' => 'ready'])) {
            throw new \LogicException('Missing ready short-answer question');
        }
        $answers = [];
        $letters = [];
        $full = $DB->get_records('question_answers', ['question' => $version, 'fraction' => 1], 'id ASC', 'id,answer');
        foreach ($full as $row) {
            $tiles = puzzle::letters($row->answer);
            if ($tiles) {
                $letters = $letters ?: $tiles;
                $answers[] = implode('', $tiles);
            }
        }
        if (!$letters) {
            throw new \LogicException('Missing Anagram target');
        }
        sort($letters, SORT_STRING);
        return [$letters, $answers, (bool)$options->usecase];
    }

    /**
     * Validate an entire stream before restoring the rows. A new board is dealt automatically
     * after every move. Only an untouched final board can be open for each actor and period.
     *
     * @param \stdClass $game Activity record.
     * @param array $rows Portable attempt rows.
     * @param participant_mapping $mapping Platform identifier mapper.
     * @return array
     */
    private static function mapped_rows(\stdClass $game, array $rows, participant_mapping $mapping): array {
        $questions = $last = $open = $result = [];
        foreach (participant_mapping::records($rows) as $raw) {
            $row = participant_mapping::record($raw, self::FIELDS);
            $row['numgame'] = $mapping->period($row['numgame']);
            $row['auserid'] = $mapping->actor($row['auserid']);
            $row['queryid'] = $mapping->question($row['queryid']);
            $scope = $row['numgame'] . '-' . $row['auserid'];
            $number = participant_mapping::integer($row['numattempt'], 1);
            if (
                !empty($open[$scope]) || ($last[$scope] ?? 0) >= $number ||
                participant_mapping::integer($row['numteam']) !== 0 || participant_mapping::integer($row['numqueryround']) !== 1 ||
                $row['useranswerid'] !== null || participant_mapping::integer($row['timeclose']) !== 0
            ) {
                throw new \LogicException('Invalid shared, duplicate or out-of-order Anagram attempt');
            }
            $last[$scope] = $number;
            $layout = json_decode((string)$row['layout'], true, 8, JSON_THROW_ON_ERROR);
            $layout = participant_mapping::record($layout, ['version', 'letters'], ['letters']);
            $version = $layout['version'] = $mapping->version($layout['version'], $row['queryid']);
            $questions[$version] ??= self::question($version);
            [$tiles, $answers, $usecase] = $questions[$version];
            $letters = $layout['letters'];
            if (
                !is_array($letters) || !array_is_list($letters) || count($letters) !== count($tiles) ||
                count(array_filter($letters, 'is_string')) !== count($tiles)
            ) {
                throw new \LogicException('Invalid Anagram tiles');
            }
            sort($letters, SORT_STRING);
            if ($letters !== $tiles) {
                throw new \LogicException('Anagram source letters changed');
            }
            $row['layout'] = json_encode($layout, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $start = participant_mapping::integer($row['timestart']);
            $time = participant_mapping::integer($row['timeanswer']);
            $tools = participant_mapping::integer($row['tools']);
            if ($time === 0) {
                if (
                    $tools !== 0 || $row['useranswer'] !== null || $row['grade'] !== null ||
                    $row['iscorrect'] !== null || $row['theta'] !== null || $row['difficulty'] !== null
                ) {
                    throw new \LogicException('Unfinished participant answer');
                }
                $open[$scope] = true;
            } else {
                if ($time < $start || $start < 1 || !in_array($tools, [0, 2], true)) {
                    throw new \LogicException('Invalid Anagram submission');
                }
                self::check_answer($row, $tools === 2, $tiles, $answers, $usecase);
            }
            $result[] = ['mmogameid' => (int)$game->id] + $row;
        }
        return $result;
    }

    /**
     * Confirm correctness and score from the mapped answer rather than accepting arbitrary values.
     *
     * @param array $row Archived move.
     * @param bool $skip Whether the player passed.
     * @param array $tiles Sorted source tiles.
     * @param array $answers Full-credit answers.
     * @param bool $usecase Whether case matters.
     */
    private static function check_answer(array $row, bool $skip, array $tiles, array $answers, bool $usecase): void {
        $answer = $row['useranswer'];
        $correct = false;
        if (!is_string($answer) || mb_strlen($answer) > 100 || ($skip && $answer !== '')) {
            throw new \LogicException('Invalid Anagram answer');
        }
        if (!$skip) {
            preg_match_all('/\X/u', $answer, $parts);
            sort($parts[0], SORT_STRING);
            if ($parts[0] !== $tiles) {
                throw new \LogicException('Answer does not use the available letters');
            }
            $correct = puzzle::matches($answers, $usecase, $answer);
        }
        if (
            participant_mapping::integer($row['iscorrect']) !== (int)$correct ||
            !is_numeric($row['grade']) || (float)$row['grade'] !== (float)$correct
        ) {
            throw new \LogicException('Unexpected Anagram result');
        }
        foreach (['theta', 'difficulty'] as $name) {
            if ($row[$name] !== null && (!is_numeric($row[$name]) || !is_finite((float)$row[$name]))) {
                throw new \LogicException('Invalid Anagram estimate');
            }
        }
    }

    /**
     * Export verified personal attempts, never session or attempt keys.
     *
     * @param \stdClass $game Source game.
     * @param participant_mapping $mapping Source mapper.
     * @return array
     */
    public static function export(\stdClass $game, participant_mapping $mapping): array {
        global $DB;
        self::check_game($game);
        $scope = ['mmogameid' => $game->id];
        $rows = [];
        foreach ($DB->get_records('mmogame_anagram_attempts', $scope, 'id ASC', '*', 0, 20001) as $record) {
            $row = participant_mapping::project($record, self::FIELDS);
            $layout = json_decode($row['layout'], true, 8, JSON_THROW_ON_ERROR);
            $row['layout'] = json_encode($layout, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $rows[] = $row;
        }
        self::mapped_rows($game, $rows, $mapping);
        return ['attempts' => $rows];
    }

    /**
     * Restore only revalidated rows with fresh attempt keys in the parent's transaction.
     *
     * @param \stdClass $game Destination game.
     * @param array $data Type-specific payload.
     * @param participant_mapping $mapping Destination mapper.
     */
    public static function restore(\stdClass $game, array $data, participant_mapping $mapping): void {
        global $DB;
        self::check_game($game);
        participant_mapping::record($data, ['attempts'], ['attempts']);
        foreach (self::mapped_rows($game, $data['attempts'], $mapping) as $record) {
            $record['attemptkey'] = mmogame::createkey();
            $DB->insert_record('mmogame_anagram_attempts', (object)$record);
        }
    }
}
