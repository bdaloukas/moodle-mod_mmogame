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

namespace mod_mmogame\local\backup;

use mod_mmogame\local\mode\mmogame_arguegraph_csv as Csv;
use mod_mmogame\local\mode\mmogame_arguegraph_matching as Matching;
use mod_mmogame\local\mode\mmogame_arguegraph_roster as Roster;
use mod_mmogame\local\mode\mmogame_arguegraph_scoring as Scoring;

/**
 * Internal report archive, NOT a restorable game state or a public export endpoint.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class arguegraph_history {
    /**
     * Version of the serialised data format.
     */
    public const FORMAT = 1;
    /**
     * Maximum number of sessions in a history archive.
     */
    public const MAX_SESSIONS = 100;
    /**
     * Maximum history archive size in bytes.
     */
    public const MAX_BYTES = 16777216;
    /**
     * Scoring count fields stored in history records.
     */
    private const COUNTS = ['initialcorrect', 'finalcorrect', 'finalanswered', 'unresolved', 'wrong_to_correct',
        'correct_to_wrong', 'correct_to_correct', 'wrong_to_wrong'];

    /**
     * Reject an invalid source for a historical archive.
     *
     * @param bool $valid Whether the required condition holds.
     * @return void
     */
    private static function require(bool $valid): void {
        if (!$valid) {
            throw new \LogicException('Invalid historical ArgueGraph archive source');
        }
    }

    /**
     * Validate and return a non-empty UTF-8 archive text value.
     *
     * @param mixed $value Value to validate.
     * @return string The resulting string.
     */
    private static function text($value): string {
        self::require(is_string($value) && strlen($value) <= 16000 && trim($value) !== '' && preg_match('//u', $value) === 1);
        return $value;
    }

    /**
     * Strict projection of generated report fields, with no arbitrary strings or source IDs.
     *
     * @param array $row Database record.
     * @param array $fields Fields to process.
     */
    private static function row(array $row, array $fields): array {
        $result = [];
        foreach ($fields as $key) {
            self::require(array_key_exists($key, $row));
            $v = $row[$key];
            if (in_array($key, ['player', 'left', 'right'], true)) {
                self::require(is_string($v) && preg_match('/\AS[1-9][0-9]{0,2}-[LR]\z/D', $v) === 1);
            } else if ($key === 'seat') {
                self::require(in_array($v, ['L', 'R'], true));
            } else if ($key === 'transition') {
                self::require(in_array($v, ['unresolved', 'not_comparable', 'wrong_to_correct', 'correct_to_wrong',
                    'correct_to_correct', 'wrong_to_wrong'], true));
            } else if ($key === 'resolution') {
                self::require(in_array($v, ['agreed', 'initial_agreement', 'not_comparable', 'teacher_unresolved', 'stop_current',
                    'stop_not_reached',
                    'withdrawal_current', 'withdrawal_not_reached'], true));
            } else if ($key === 'change') {
                self::require($v === null || is_int($v));
            } else if ($v === null) {
                self::require(in_array(
                    $key,
                    ['initial_choice', 'final_choice', 'initialcorrect', 'finalcorrect', 'changed_choice'],
                    true
                ));
            } else {
                self::require(is_int($v) && $v >= 0);
            }
            $result[$key] = $v;
        }
        return $result;
    }

    /**
     * Project one terminal roster. Actor scope is checked by the caller inside the activity lock.
     *
     * @param array $state Current game or round state.
     * @param int $epoch Game session number.
     */
    public static function project(array $state, int $epoch): array {
        $phase = $state['phase'] ?? null;
        self::require($epoch > 0 && in_array($phase, ['collaborative_complete', 'initial_cancelled'], true));
        $config = $state['phase1'] ?? [];
        $strategy = $config['strategy'] ?? null;
        $expected = $config['stations'] ?? null;
        $bank = $config['bank'] ?? null;
        self::require(in_array($strategy, [Matching::MIN_MOVES, Matching::MAX_DISAGREEMENT], true) &&
            is_int($expected) && $expected >= 2 && $expected <= Roster::MAX_STATIONS &&
            is_array($bank) && array_is_list($bank) && count($bank) >= 1 && count($bank) <= 100);
        $questions = $entryids = $questionids = $choices = [];
        foreach ($bank as $i => $q) {
            self::require(is_array($q) && is_int($q['entryid'] ?? null) && $q['entryid'] > 0 &&
                is_int($q['questionid'] ?? null) && $q['questionid'] > 0 &&
                !isset($entryids[$q['entryid']]) && !isset($questionids[$q['questionid']]));
            $entryids[$q['entryid']] = $i + 1;
            $questionids[$q['questionid']] = true;
            $opts = $q['options'] ?? null;
            self::require(is_array($opts) && array_is_list($opts) && count($opts) >= 2 && count($opts) <= 9);
            $optiontexts = $ids = [];
            foreach ($opts as $j => $opt) {
                self::require(is_array($opt) && is_int($opt['id'] ?? null) && $opt['id'] > 0 && !isset($ids[$opt['id']]));
                $ids[$opt['id']] = $j + 1;
                $optiontexts[] = ['choice' => $j + 1, 'text' => self::text($opt['text'] ?? null)];
            }
            self::require(is_int($q['correctid'] ?? null) && isset($ids[$q['correctid']]));
            $choices[$q['entryid']] = $ids;
            $questions[] = ['question' => $i + 1, 'text' => self::text($q['text'] ?? null),
                'options' => $optiontexts, 'correct_choice' => $ids[$q['correctid']]];
        }
        $origin = $state['origin'] ?? null;
        $initial = $state['initial'] ?? null;
        self::require(is_array($origin) && array_is_list($origin) && count($origin) <= $expected && is_array($initial));
        $actors = $stations = [];
        foreach ($origin as $pair) {
            self::require(is_array($pair) && is_int($pair['station'] ?? null) && $pair['station'] > 0 &&
                !isset($stations[$pair['station']]) && is_array($pair['actors'] ?? null) &&
                array_is_list($pair['actors']) && count($pair['actors']) === 2);
            $stations[$pair['station']] = true;
            foreach ($pair['actors'] as $actor) {
                self::require(is_int($actor) && $actor > 0 && !isset($actors[$actor]));
                $actors[$actor] = true;
            }
        }
        foreach ($initial as $actor => $answers) {
            self::require(isset($actors[$actor]) && is_array($answers));
            foreach ($answers as $entry => $answer) {
                self::require(is_int($answer) && isset($choices[$entry][$answer]));
            }
        }
        $report = ['strategy' => $strategy, 'questions' => count($bank), 'expectedstations' => $expected,
            'enrolledstations' => count($origin)];
        $flexible = !empty($config['flexible']);
        $extra = $flexible ? ['initialanswered', 'comparable'] : [];
        if ($flexible) {
            $report['flexible'] = true;
        }
        if ($phase === 'initial_cancelled') {
            $data = Csv::initial_data($state);
            self::require(count($data['rows']) === 2 * count($origin) * count($bank));
            $report['termination'] = ['phase' => $data['termination']['phase'], 'reason' => $data['termination']['reason']];
            $report['initial'] = array_map(fn($r)=>self::row($r, ['player', 'origin', 'seat', 'question',
                'initialanswered', 'initial_choice', 'initialcorrect']), $data['rows']);
        } else {
            self::require(count($origin) === $expected);
            $data = Scoring::calculate($state, true);
            // Validate every rectangular dataset with existing report contract before removing raw question IDs.
            foreach (['players', 'pairs', 'questions', 'responses'] as $dataset) {
                Csv::render($data, $dataset, 1, $epoch);
            }
            self::require(is_int($data['totals']['moves'] ?? null) && $data['totals']['moves'] >= 0 &&
                $data['totals']['moves'] <= $expected);
            $report['teacherstopped'] = $data['teacherstopped'];
            $report['players'] = array_map(fn($r)=>self::row($r, array_merge(['player', 'origin', 'station', 'seat', 'withdrawn',
                'change'], self::COUNTS, $extra)), $data['players']);
            $report['pairs'] = array_map(
                fn($r)=>self::row($r, array_merge(['station', 'left', 'right', 'initialcorrect',
                'finalcorrect',
                'finalanswered', 'unresolved', 'disagreements', 'attempts', 'retries', 'withdrawn_seat', 'skipped'], $extra)),
                $data['pairs']
            );
            $report['items'] = array_map(fn($r)=>self::row($r, array_merge(['question', 'disagreements', 'groupcorrect',
                'groupanswered', 'attempts'], self::COUNTS, $extra)), $data['items']);
            $report['responses'] = array_map(fn($r)=>self::row($r, ['player', 'origin', 'station', 'seat', 'question',
                'initial_choice',
                'final_choice', 'initialcorrect', 'finalcorrect', 'changed_choice', 'unresolved', 'resolution', 'withdrawn',
                    'disagreement', 'skipped',
                'attempts', 'retries', 'transition']), $data['responses']);
            $report['totals'] = self::row($data['totals'], array_merge(self::COUNTS, ['disagreements', 'attempts', 'groupcorrect',
                'groupanswered', 'retries', 'change', 'moves', 'skipped'], $extra));
        }
        if (!empty($data['practice'])) {
            $report['practice'] = $data['practice'];
        }
        return ['epoch' => $epoch, 'phase' => $phase, 'bank' => $questions, 'report' => $report];
    }
}
