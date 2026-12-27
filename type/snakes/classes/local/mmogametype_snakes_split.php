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

use mod_mmogame\local\mmogame;
use stdClass;

/**
 * Snakes board engine for solo, asynchronous, shared and competitive play.
 *
 * @package mmogametype_snakes
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogametype_snakes_split extends mmogame {
    /**
     * Name of the per-board table.
     */
    public static function get_table_attempts(): string {
        return provider::TABLE;
    }

    /**
     * The legacy single-question serializer is not used by Split.
     * @param array $ret Output.
     * @param stdClass|null $attempt Attempt.
     * @param string $subcommand Command.
     */
    public function append_json(array &$ret, ?stdClass $attempt, string $subcommand = ''): ?stdClass {
        return null;
    }

    /**
     * All admissions, grades and moves use the parent activity lock and one transaction.
     * @param array $actors Ordered verified station actors.
     * @param array $avatars Selected avatar identifiers on admission.
     * @param array $request Validated external parameters.
     */
    public function play(array $actors, array $avatars, array $request): array {
        global $DB;
        $mode = $this->get_mode();
        $options = (new provider())->options($this->rgame, false);
        if ($mode !== 'split' && count($actors) !== $options['seats']) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
        $action = $request['action'];
        $state = $this->get_state();
        $result = ['state' => $state, 'period' => $this->get_numgame(), 'boards' => [], 'feedback' => '', 'mode' => $mode];
        if ($action !== 'sync') {
            foreach ($actors as $index => $actor) {
                $grade = $this->get_rgrade($actor->id, true);
                if (isset($avatars[$index]) && (int)$grade->avatarid !== $avatars[$index]) {
                    $DB->set_field('mmogame_aa_grades', 'avatarid', $avatars[$index], ['id' => $grade->id]);
                }
            }
        }
        if ($state === 1 && $action !== 'sync') {
            $pool = question_bank::load($this->rgame);
            $map = board::describe($options);
            $result['map'] = $map;
            if (!$pool) {
                $result['feedback'] = 'emptybank';
            } else {
                $sets = $mode === 'split' ? array_map(static fn($i) => [$i], array_keys($actors)) : [array_keys($actors)];
                foreach ($sets as $seats) {
                    if ($action === 'open' || in_array($request['seat'], $seats, true)) {
                        $this->station($actors, $seats, $pool, $options, $map, $request, $result);
                    }
                }
            }
        }
        if ($mode === 'aduel') {
            $result['duel'] = duel::summary($this->scope((int)$actors[0]->id));
        }
        [$grades, $ranks, $files] = $this->get_selection()->compute_ranks(array_column($actors, 'id'));
        return $result + ['grades' => array_map('intval', $grades), 'ranks' => array_map('intval', $ranks), 'avatars' => $files];
    }

    /**
     * Activity, period and actor are immutable for this board.
     * @param int $actor Actor id.
     */
    private function scope(int $actor): array {
        return ['mmogameid' => $this->get_id(), 'numgame' => $this->get_numgame(), 'auserid' => $actor];
    }

    /**
     * Start, resume or advance one independent board or an entire linked group.
     * @param array $actors Verified identities.
     * @param array $seats Participating seat indices.
     * @param array $pool Live questions.
     * @param array $options Activity settings.
     * @param array $map Board configuration.
     * @param array $request Station request.
     * @param array $result Response.
     */
    private function station(
        array $actors,
        array $seats,
        array $pool,
        array $options,
        array $map,
        array $request,
        array &$result
    ): void {
        global $DB;
        $rows = [];
        $number = 0;
        $valid = true;
        $leader = $seats[0];
        foreach ($seats as $i) {
            $records = $DB->get_records(provider::TABLE, $this->scope($actors[$i]->id), 'numattempt DESC', '*', 0, 1);
            $row = reset($records);
            if (!$row) {
                $valid = false;
                continue;
            }
            $row->layout = json_decode($row->layout, true, 16, JSON_THROW_ON_ERROR);
            $rows[$i] = $row;
            $number = max($number, (int)$row->numattempt);
            $valid = $valid && round_rules::valid($row->layout['plan'], $pool);
            if ($valid && provider::grouped($this->get_mode())) {
                $first = $rows[$leader];
                $valid = (int)$row->roundid === (int)$first->id && (int)$row->numattempt === (int)$first->numattempt &&
                    (int)$row->steps === (int)$first->steps && $row->layout['plan'] === $first->layout['plan'] &&
                    $row->layout['review'] === $first->layout['review'];
            }
        }
        $seat = $request['seat'];
        if ($request['action'] !== 'open') {
            if (!isset($rows[$seat]) || !hash_equals($rows[$seat]->attemptkey, $request['attemptkey'])) {
                throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
            }
            $current = $rows[$seat];
            if (!$valid || (int)$current->revision !== $request['revision']) {
                $result['feedback'] = 'stale';
            } else if ($request['action'] === 'next') {
                if (!$current->layout['review']) {
                    throw new \invalid_parameter_exception('Answer the current question first');
                }
                if ($current->timeanswer) {
                    $valid = false;
                } else {
                    foreach ($rows as $row) {
                        $row->layout['review'] = false;
                        $row->layout['pending'] = null;
                        $row->layout['move'] = null;
                        $this->save($row);
                    }
                }
            } else {
                $result['feedback'] = $this->answer($rows, $actors, $pool, $options, $map, $request);
            }
        } else if (!$valid && $number) {
            $result['feedback'] = 'stale';
        }
        if (!$valid) {
            $rows = $this->start_board($actors, $seats, $pool, $number + 1, $options);
        }
        $this->project($rows, $pool, $result);
    }

    /**
     * Initialise statistics for all participating actors and rotate the lead selector.
     * @param array $actors Verified identities.
     * @param array $seats Members.
     * @param array $pool Current questions.
     * @param int $number Board sequence.
     * @param array $options Rules.
     */
    private function start_board(array $actors, array $seats, array $pool, int $number, array $options): array {
        global $DB;
        $lead = $seats[($number - 1) % count($seats)];
        $categories = array_map(static fn($item) => $item['category'], $pool);
        $count = min(count($pool), $options['limit'] ?: 100);
        $previous = [];
        foreach ($seats as $i) {
            $actor = $actors[$i];
            $this->login_user($actor);
            // The common hash is per actor whereas statistics are per period.
            if (!$DB->record_exists('mmogame_aa_stats', $this->scope($actor->id))) {
                $DB->set_field('mmogame_aa_users', 'hashcompute', '', ['id' => $actor->id]);
            }
            $previous[$i] = (int)$DB->get_field_sql(
                'SELECT SUM(grade + mistakes)
                   FROM {mmogame_snakes_boards}
                  WHERE mmogameid = ? AND numgame = ? AND auserid = ?',
                [$this->get_id(), $this->get_numgame(), $actor->id]
            );
            $order = $this->get_selection()->get_queries($categories, $count, $previous[$i] + 1);
            if ($i === $lead) {
                $deck = [];
                foreach (array_merge($order, array_keys($pool)) as $id) {
                    if (isset($pool[$id])) {
                        $deck[$id] = ['id' => (int)$id, 'version' => $pool[$id]['version']];
                    }
                    if (count($deck) === $count) {
                        break;
                    }
                }
                $plan = ['deck' => array_values($deck), 'seed' => self::createkey()];
            }
        }
        $roundid = 0;
        if ($this->get_mode() === 'aduel') {
            [$plan, $roundid] = duel::take($this->scope($actors[$lead]->id), $pool) ?? [$plan, 0];
        }
        $layout = ['plan' => $plan, 'review' => false, 'pending' => null, 'move' => null];
        $rows = [];
        $start = time();
        foreach ($seats as $i) {
            $layout['previous'] = $previous[$i];
            $row = (object)($this->scope($actors[$i]->id) + [
                'numattempt' => $number, 'attemptkey' => self::createkey(), 'timestart' => $start,
                'layout' => json_encode($layout, JSON_THROW_ON_ERROR), 'revision' => 0, 'grade' => 0,
                'timeanswer' => 0, 'mistakes' => 0, 'roundid' => $roundid, 'steps' => 0, 'square' => 1,
            ]);
            $row->id = $DB->insert_record(provider::TABLE, $row);
            if (!$roundid) {
                $row->roundid = $roundid = $row->id;
                $DB->set_field(provider::TABLE, 'roundid', $roundid, ['id' => $row->id]);
            }
            $row->layout = $layout;
            $rows[$i] = $row;
        }
        return $rows;
    }

    /**
     * Persist a single revision without turning the working copy back into a JSON string.
     * @param stdClass $row Board.
     */
    private function save(stdClass $row): void {
        global $DB;
        $row->revision++;
        $saved = clone $row;
        $saved->layout = json_encode($row->layout, JSON_THROW_ON_ERROR);
        $DB->update_record(provider::TABLE, $saved);
    }

    /**
     * Commit feedback, points and movement together once all responding seats have locked in.
     * @param array $rows Linked boards.
     * @param array $actors Session owners.
     * @param array $pool Live bank.
     * @param array $options Settings.
     * @param array $map Geometry.
     * @param array $request Seat response.
     */
    private function answer(array $rows, array $actors, array $pool, array $options, array $map, array $request): string {
        $seat = $request['seat'];
        $current = $rows[$seat];
        $index = (int)$current->steps;
        $groups = round_rules::groups($this->get_mode(), array_keys($rows), (int)$current->numattempt, $index);
        $active = array_merge(...array_column($groups, 'active'));
        if (!in_array($seat, $active, true)) {
            return 'turnwait';
        }
        if ($current->layout['review'] || $current->layout['pending'] !== null || $current->timeanswer) {
            return 'stale';
        }
        $draw = round_rules::draw($current->layout['plan'], $index, $pool);
        $id = $draw['id'];
        $matchedanswer = null;
        $correct = question_bank::check(
            $pool[$id],
            $draw['order'],
            $request,
            !empty($this->get_rgame()->specificfeedback),
            $matchedanswer
        );
        $current->layout['pending'] = ['correct' => $correct, 'choice' => $request['choice']];
        if ($matchedanswer !== null) {
            $current->layout['pending']['matchedanswer'] = $matchedanswer;
        }
        foreach ($active as $i) {
            if ($rows[$i]->layout['pending'] === null) {
                $this->save($current);
                return 'waiting';
            }
        }
        $done = $options['limit'] > 0 && $index + 1 >= $options['limit'];
        foreach ($groups as $group) {
            $votes = 0;
            foreach ($group['active'] as $i) {
                $right = $rows[$i]->layout['pending']['correct'];
                $votes += (int)$right;
                $this->login_user($actors[$i]);
                $this->score($rows[$i], $id, $right);
            }
            $won = $votes * 2 > count($group['active']);
            $start = (int)$rows[$group['members'][0]]->square;
            $movement = board::move($map, $options['rules'], $start, $draw['die'], $won);
            $done = $done || $movement['finished'];
            foreach ($group['members'] as $i) {
                $rows[$i]->square = $movement['to'];
                $rows[$i]->layout['move'] = $movement + ['advanced' => $won];
            }
        }
        $time = $done ? time() : 0;
        foreach ($rows as $row) {
            $row->timeanswer = $time;
            $row->layout['review'] = true;
            $row->steps++;
            $this->save($row);
        }
        return 'ready';
    }

    /**
     * Grade only the submitting player, independently of any lucky move or team majority.
     * @param stdClass $row Actor board.
     * @param int $id Question bank entry.
     * @param bool $correct Individual response.
     */
    private function score(stdClass $row, int $id, bool $correct): void {
        $row->grade += (int)$correct;
        $row->mistakes += (int)!$correct;
        $delta = 0;
        $position = ($row->layout['previous'] ?? 0) + $row->grade + $row->mistakes;
        $next = $position + $this->get_selection()->compute_addnextattempt($id, (int)$correct);
        $this->get_qbank()->update_stats(null, $id, $correct, !$correct, $next, $delta);
        $this->get_qbank()->update_grades($this->get_auserid(), (int)$correct, $delta, ['timemodified' => time()]);
        $theta = $difficulty = null;
        $this->get_selection()->update($id, $correct, $theta, $difficulty);
    }

    /**
     * Do not disclose future rolls, bank identifiers, answer keys or early feedback.
     * @param array $rows Per-seat boards.
     * @param array $pool Live questions.
     * @param array $result Station snapshot.
     */
    private function project(array $rows, array $pool, array &$result): void {
        $lead = reset($rows);
        $review = $lead->layout['review'];
        $index = (int)$lead->steps - (int)$review;
        $draw = round_rules::draw($lead->layout['plan'], $index, $pool);
        $item = $pool[$draw['id']];
        $groups = round_rules::groups($this->get_mode(), array_keys($rows), (int)$lead->numattempt, $index);
        foreach ($groups as &$group) {
            $first = $rows[$group['members'][0]];
            $group['square'] = (int)$first->square;
            $group['steps'] = (int)$first->steps;
            $group['score'] = 0;
            $group['move'] = $first->layout['move'];
            foreach ($group['members'] as $i) {
                $group['score'] += (int)$rows[$i]->grade;
            }
        }
        unset($group);
        $places = round_rules::places($groups);
        foreach ($groups as $k => $group) {
            foreach ($group['members'] as $i) {
                $row = $rows[$i];
                $answer = $row->layout['pending'];
                $public = [
                    'seat' => $i, 'key' => $row->attemptkey, 'number' => (int)$row->numattempt,
                    'revision' => (int)$row->revision, 'score' => (int)$row->grade, 'mistakes' => (int)$row->mistakes,
                    'complete' => (bool)$row->timeanswer, 'review' => $review, 'step' => $index + 1,
                    'active' => in_array($i, $group['active'], true), 'locked' => $answer !== null,
                    'group' => $k, 'square' => (int)$row->square, 'die' => $draw['die'], 'question' => $item['prompt'],
                    'choices' => array_map(static fn($n) => $item['choices'][$n], $draw['order']),
                ];
                if ($review) {
                    $public['solution'] = $item['solutions'][0];
                    $public['answer'] = $answer;
                    unset($public['answer']['matchedanswer']);
                    if (!empty($this->get_rgame()->specificfeedback) && $answer !== null && !$answer['correct']) {
                        $id = $answer['matchedanswer'] ?? ($item['choiceids'][$draw['order'][$answer['choice']] ?? -1] ?? 0);
                        $feedback = \mod_mmogame\local\qbank\specific_feedback::for_answer($item['version'], $id);
                        if ($feedback !== '') {
                            $public['answer']['specificfeedback'] = $feedback;
                        }
                    }
                    $public['move'] = $group['move'];
                    $public['place'] = $row->timeanswer ? $places[$k] : 0;
                }
                $result['boards'][] = $public;
            }
        }
        usort($result['boards'], static fn($a, $b) => $a['seat'] <=> $b['seat']);
    }
}
