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

namespace mmogametype_snakes\local;

use mod_mmogame\local\backup\participant_mapping;
use mod_mmogame\local\mmogame;

/**
 * Portable independent Snakes boards with pinned question versions.
 *
 * @package mmogametype_snakes
 * @copyright 2026 Vasilis Daloukas
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class participant_backup {
    /** @var string[] Board fields excluding IDs, round links and credentials. */
    private const FIELDS = ['numgame', 'auserid', 'numattempt', 'layout', 'revision', 'mistakes', 'grade',
        'timestart', 'timeanswer', 'square', 'steps'];

    /**
     * Refuse active games and shared modes.
     *
     * @param \stdClass $game Activity.
     */
    private static function check_game(\stdClass $game): void {
        global $DB;
        if ((int)$game->enabled !== 0 || !(new provider())->supports_participant_backup($game)) {
            throw new \LogicException('Snakes participant backup requires a disabled private Alone activity');
        }
        $sql = 'SELECT 1 FROM {mmogame_snakes_boards} b
                  JOIN {mmogame_snakes_boards} h ON h.id = b.roundid
                 WHERE (b.mmogameid = ? OR h.mmogameid = ?) AND b.mmogameid <> h.mmogameid';
        if ($DB->record_exists_sql($sql, [$game->id, $game->id])) {
            throw new \LogicException('Cross-activity round reference');
        }
    }

    /**
     * Validate the source deck, or map its native version references.
     *
     * @param mixed $raw Deck and deterministic seed.
     * @param array $pool Live bank.
     * @param participant_mapping $mapping Reference mapper.
     * @param bool $export Whether source IDs are already local.
     * @return array
     */
    private static function plan(mixed $raw, array $pool, participant_mapping $mapping, bool $export): array {
        $plan = participant_mapping::record($raw, ['deck', 'seed'], ['deck']);
        $deck = participant_mapping::records($plan['deck']);
        if (!$deck || count($deck) > 100 || !is_string($plan['seed']) || !preg_match('/^[0-9a-f]{64}$/D', $plan['seed'])) {
            throw new \LogicException('Invalid Snakes plan');
        }
        $seen = [];
        foreach ($deck as &$card) {
            $card = participant_mapping::record($card, $export ? ['id', 'version'] : ['id', 'version', 'content']);
            $id = $card['id'] = $mapping->question($card['id']);
            if (isset($seen[$id]) || !isset($pool[$id])) {
                throw new \LogicException('Invalid Snakes deck question');
            }
            $version = $export ? participant_mapping::integer($card['version'], 1) : $mapping->version($card['version'], $id);
            if ($version !== $pool[$id]['version'] || $version !== $mapping->latest_question($id)) {
                throw new \LogicException('Snakes question version changed');
            }
            // The answer permutation is based on ordered choice indices, not database answer IDs.
            // Verify that restore retains that exact order and grading semantics.
            $item = $pool[$id];
            $content = hash('sha256', json_encode([
                $item['prompt'], $item['choices'], $item['solutions'], $item['correct'],
                $item['type'], $item['shuffle'], $item['usecase'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            if (!$export && $card['content'] !== $content) {
                throw new \LogicException('Snakes question response order changed');
            }
            $card['version'] = $version;
            if ($export) {
                $card['content'] = $content;
            } else {
                unset($card['content']);
            }
            $seen[$id] = true;
        }
        unset($card);
        $plan['deck'] = $deck;
        return $plan;
    }

    /**
     * Check the current review, last move, points and round state.
     * Previous responses are not stored individually, so only their counts can be checked.
     *
     * @param array $row Board fields.
     * @param array $layout Validated layout.
     * @param array $options Activity options.
     * @param array $pool Live bank.
     * @param array $map Board geometry.
     */
    private static function check_state(array $row, array $layout, array $options, array $pool, array $map): void {
        global $DB;
        $review = $layout['review'];
        if (
            !is_bool($review) || $row['steps'] !== $row['grade'] + $row['mistakes'] ||
            $row['revision'] !== 2 * $row['steps'] - (int)$review ||
            $row['square'] < 1 || $row['square'] > $map['end'] ||
            ($options['limit'] && $row['steps'] > $options['limit']) ||
            ($row['timeanswer'] && $row['timeanswer'] < $row['timestart'])
        ) {
            throw new \LogicException('Invalid Snakes board state');
        }
        if (!$review) {
            if (
                $layout['pending'] !== null || $layout['move'] !== null || $row['timeanswer'] ||
                (!$row['steps'] && $row['square'] !== 1) || ($options['limit'] && $row['steps'] >= $options['limit'])
            ) {
                throw new \LogicException('Invalid Snakes open board');
            }
            return;
        }
        if (!$row['steps']) {
            throw new \LogicException('Invalid Snakes review');
        }
        $fields = ['correct', 'choice'];
        if (is_array($layout['pending']) && array_key_exists('matchedanswer', $layout['pending'])) {
            $fields[] = 'matchedanswer';
        }
        $answer = participant_mapping::record($layout['pending'], $fields, ['correct']);
        $move = participant_mapping::record(
            $layout['move'],
            ['from', 'land', 'to', 'event', 'finished', 'advanced'],
            ['finished', 'advanced']
        );
        $draw = round_rules::draw($layout['plan'], $row['steps'] - 1, $pool);
        $item = $pool[$draw['id']];
        $correct = $answer['correct'];
        if (array_key_exists('matchedanswer', $answer)) {
            if (
                $item['type'] !== 'shortanswer' || $correct ||
                !$DB->record_exists_select(
                    'question_answers',
                    'id = ? AND question = ? AND fraction < 1',
                    [participant_mapping::integer($answer['matchedanswer'], 1), $item['version']]
                )
            ) {
                throw new \LogicException('Invalid Snakes matched answer');
            }
        }
        if (
            !is_bool($correct) || !is_int($answer['choice']) ||
            ($item['type'] === 'shortanswer' ? $answer['choice'] !== -1 :
                (!isset($draw['order'][$answer['choice']]) ||
                    $correct !== ($draw['order'][$answer['choice']] === $item['correct']))) ||
            ($correct ? !$row['grade'] : !$row['mistakes'])
        ) {
            throw new \LogicException('Invalid Snakes review response');
        }
        $from = participant_mapping::integer($move['from'], 1);
        $expected = board::move($map, $options['rules'], $from, $draw['die'], $correct) + ['advanced' => $correct];
        $done = $expected['finished'] || ($options['limit'] && $row['steps'] >= $options['limit']);
        if (
            $move !== $expected || $row['square'] !== $expected['to'] ||
            ($row['steps'] === 1 && $from !== 1) || $done !== ($row['timeanswer'] > 0)
        ) {
            throw new \LogicException('Invalid Snakes last move');
        }
    }

    /**
     * Map all rows, preserving the deterministic seed and deck order.
     *
     * @param \stdClass $game Activity.
     * @param array $rows Boards.
     * @param participant_mapping $mapping Reference mapper.
     * @param bool $export Source direction.
     * @return array
     */
    private static function mapped_rows(\stdClass $game, array $rows, participant_mapping $mapping, bool $export): array {
        $pool = question_bank::load($game);
        $options = (new provider())->options($game, false);
        $map = board::describe($options);
        $last = $totals = $counts = $out = [];
        foreach (participant_mapping::records($rows) as $raw) {
            $row = participant_mapping::record($raw, self::FIELDS);
            $row['numgame'] = $mapping->period($row['numgame']);
            $row['auserid'] = $mapping->actor($row['auserid']);
            foreach (['numattempt', 'timestart', 'square'] as $field) {
                $row[$field] = participant_mapping::integer($row[$field], 1);
            }
            foreach (['revision', 'mistakes', 'grade', 'timeanswer', 'steps'] as $field) {
                $row[$field] = participant_mapping::integer($row[$field]);
            }
            $scope = $row['numgame'] . ':' . $row['auserid'];
            $prior = $last[$scope] ?? null;
            if (
                $row['numattempt'] !== ($prior['numattempt'] ?? 0) + 1 ||
                ($prior && (!$prior['timeanswer'] || $prior['timeanswer'] > $row['timestart'])) ||
                !is_string($row['layout']) || $row['steps'] > 100000
            ) {
                throw new \LogicException('Invalid Snakes board sequence');
            }
            $layout = participant_mapping::record(
                json_decode($row['layout'], true, 16, JSON_THROW_ON_ERROR),
                ['plan', 'review', 'pending', 'move', 'previous'],
                ['plan', 'review', 'pending', 'move']
            );
            $previous = participant_mapping::integer($layout['previous']);
            if ($previous !== ($totals[$scope][1] ?? 0)) {
                throw new \LogicException('Invalid Snakes response offset');
            }
            $layout['plan'] = self::plan($layout['plan'], $pool, $mapping, $export);
            if (is_array($layout['pending']) && array_key_exists('matchedanswer', $layout['pending'])) {
                if (!$layout['review'] || !$row['steps']) {
                    throw new \LogicException('Invalid Snakes matched answer without review');
                }
                $draw = round_rules::draw($layout['plan'], $row['steps'] - 1, $pool);
                $layout['pending']['matchedanswer'] = $mapping->answer(
                    $layout['pending']['matchedanswer'],
                    $pool[$draw['id']]['version']
                );
            }
            self::check_state($row, $layout, $options, $pool, $map);
            $deck = $layout['plan']['deck'];
            foreach ($deck as $index => $card) {
                // Count complete cycles plus the prefix without iterating untrusted step counts.
                $n = intdiv($row['steps'], count($deck)) + (int)($index < $row['steps'] % count($deck));
                if ($n) {
                    $key = $scope . ':' . $card['id'];
                    $counts[$key] = ($counts[$key] ?? 0) + $n;
                }
            }
            $row['layout'] = json_encode($layout, JSON_THROW_ON_ERROR);
            $last[$scope] = $row;
            $totals[$scope][0] = ($totals[$scope][0] ?? 0) + $row['grade'];
            $totals[$scope][1] = $previous + $row['steps'];
            $out[] = ['mmogameid' => (int)$game->id] + $row;
        }
        self::assert_totals($game, $totals, $counts);
        return $out;
    }

    /**
     * Check question exposures and total correct responses against the board contributions.
     *
     * @param \stdClass $game Activity.
     * @param array $totals Per-actor period score and completed turns.
     * @param array $counts Per-question exposure counts.
     */
    private static function assert_totals(\stdClass $game, array $totals, array $counts): void {
        global $DB;
        $scope = ['mmogameid' => $game->id];
        $right = $seen = [];
        foreach ($DB->get_records('mmogame_aa_stats', $scope, 'id ASC') as $stat) {
            $actor = $stat->numgame . ':' . $stat->auserid;
            $key = $actor . ':' . $stat->queryid;
            $used = participant_mapping::integer($stat->countused);
            $correct = participant_mapping::integer($stat->countcorrect);
            if (
                isset($seen[$key]) || $used !== ($counts[$key] ?? 0) ||
                $correct > $used || (int)$stat->counterror !== $used - $correct
            ) {
                throw new \LogicException('Snakes participant statistics do not match boards');
            }
            $seen[$key] = true;
            unset($counts[$key]);
            $right[$actor] = ($right[$actor] ?? 0) + $correct;
        }
        if ($counts) {
            throw new \LogicException('Missing Snakes question statistics');
        }
        $seen = [];
        foreach ($DB->get_records('mmogame_aa_grades', $scope, 'id ASC') as $grade) {
            $key = $grade->numgame . ':' . $grade->auserid;
            if (
                isset($seen[$key]) || (float)$grade->grade !== (float)($totals[$key][0] ?? 0) ||
                ($right[$key] ?? 0) !== ($totals[$key][0] ?? 0)
            ) {
                throw new \LogicException('Snakes participant score does not match boards');
            }
            $seen[$key] = true;
            unset($totals[$key], $right[$key]);
        }
        if ($totals || $right) {
            throw new \LogicException('Missing Snakes participant grade');
        }
    }

    /**
     * Export self-linked individual boards, excluding local round IDs.
     *
     * @param \stdClass $game Source.
     * @param participant_mapping $mapping Source validator.
     * @return array
     */
    public static function export(\stdClass $game, participant_mapping $mapping): array {
        global $DB;
        self::check_game($game);
        $rows = [];
        foreach ($DB->get_records(provider::TABLE, ['mmogameid' => $game->id], 'id ASC', '*', 0, 20001) as $record) {
            if ((int)$record->roundid !== (int)$record->id) {
                throw new \LogicException('Unexpected shared Snakes round');
            }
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
     * Restore with new keys and mapped self-links.
     *
     * @param \stdClass $game Destination.
     * @param array $data Type-specific history.
     * @param participant_mapping $mapping Destination mapper.
     */
    public static function restore(\stdClass $game, array $data, participant_mapping $mapping): void {
        global $DB;
        self::check_game($game);
        participant_mapping::record($data, ['boards'], ['boards']);
        foreach (self::mapped_rows($game, $data['boards'], $mapping, false) as $row) {
            $row['attemptkey'] = mmogame::createkey();
            $row['roundid'] = 0;
            $id = $DB->insert_record(provider::TABLE, (object)$row);
            $DB->set_field(provider::TABLE, 'roundid', $id, ['id' => $id]);
        }
    }
}
