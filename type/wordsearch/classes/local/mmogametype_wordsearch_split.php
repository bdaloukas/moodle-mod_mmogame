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

use mod_mmogame\local\mmogame;
use stdClass;

/**
 * WordSearch board engine for solo, asynchronous, shared and competitive play.
 *
 * @package mmogametype_wordsearch
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogametype_wordsearch_split extends mmogame {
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
     * Read a station or apply a move under the caller's lock and transaction.
     * @param array $actors Verified, ordered actors.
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
            $pool = word_bank::load($this->rgame);
            if (!$pool) {
                $result['feedback'] = 'emptybank';
            } else if (count($pool) < provider::minimum($mode, count($actors))) {
                $result['feedback'] = 'shortbank';
            } else if (provider::grouped($mode)) {
                $this->station($actors, $pool, $options, $request, $result);
            } else {
                foreach ($actors as $seat => $actor) {
                    if ($action === 'open' || $seat === $request['seat']) {
                        $this->login_user($actor);
                        $result['boards'][] = $this->board($seat, $pool, $options, $request, $result['feedback']);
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
     * Immutable ownership boundary for every lookup.
     * @param int $actor Actor id.
     */
    private function scope(int $actor): array {
        return ['mmogameid' => $this->get_id(), 'numgame' => $this->get_numgame(), 'auserid' => $actor];
    }

    /**
     * Retrieve the newest board only.
     * @param int $actor Actor id.
     */
    private function latest(int $actor): ?stdClass {
        global $DB;
        $rows = $DB->get_records(provider::TABLE, $this->scope($actor), 'numattempt DESC', '*', 0, 1);
        return reset($rows) ?: null;
    }

    /**
     * Never accept a command addressed to another attempt.
     * @param stdClass|null $row Latest row.
     * @param array $request Station request.
     */
    private function require_key(?stdClass $row, array $request): void {
        if (!$row || !hash_equals($row->attemptkey, $request['attemptkey'])) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
    }

    /**
     * Independent Split boards, solo games and asynchronous challenge matching.
     * @param int $seat Zero-based seat.
     * @param array $pool Live bank.
     * @param array $options Settings.
     * @param array $request Station request.
     * @param string $feedback Public feedback identifier.
     */
    private function board(int $seat, array $pool, array $options, array $request, string &$feedback): array {
        $actor = $this->get_auserid();
        $board = $this->latest($actor);
        $layout = $board ? json_decode($board->layout, true, 16, JSON_THROW_ON_ERROR) : null;
        $valid = $layout && puzzle::valid($layout, $pool);
        $action = $request['action'];
        if ($action !== 'open') {
            $this->require_key($board, $request);
            if (!$valid || (int)$board->revision !== $request['revision']) {
                $feedback = 'stale';
            } else if ($action === 'next') {
                if (!$board->timeanswer) {
                    throw new \invalid_parameter_exception('Finish the current board first');
                }
                $valid = false;
            } else if ($board->timeanswer) {
                $feedback = 'already';
            } else {
                $feedback = $this->resolve($board, $layout, $pool, $request, [$seat]);
                if ($board->timeanswer && $this->get_mode() === 'aduel') {
                    duel::settle($this, $board, $layout);
                }
            }
        }
        if (!$valid) {
            $number = $board ? (int)$board->numattempt + 1 : 1;
            $matched = $this->get_mode() === 'aduel' ? duel::take($this->scope($actor), $pool) : null;
            $selected = $this->select_entries($pool, $options, $number);
            [$layout, $round] = $matched ?? [puzzle::build($selected, $options['directions']), 0];
            $board = $this->insert_board($actor, $number, $layout, $round, time());
        }
        return $this->visible($board, $seat, $pool, [$seat], false);
    }

    /**
     * Persist a seat with an independent, single-use revision sequence.
     * @param int $actor Actor id.
     * @param int $number Board sequence number.
     * @param array $layout Initial layout.
     * @param int $round First attempt id, or zero when opening a round.
     * @param int $start Common start time.
     */
    private function insert_board(int $actor, int $number, array $layout, int $round, int $start): stdClass {
        global $DB;
        $row = (object)($this->scope($actor) + [
            'numattempt' => $number, 'attemptkey' => self::createkey(), 'timestart' => $start,
            'layout' => json_encode($layout, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'revision' => 0, 'grade' => 0, 'timeanswer' => 0, 'mistakes' => 0,
            'roundid' => $round, 'bonus' => 0, 'finishpos' => 0,
        ]);
        $row->id = $DB->insert_record(provider::TABLE, $row);
        if (!$round && !in_array($this->get_mode(), ['alone', 'split'], true)) {
            $row->roundid = $row->id;
            $DB->set_field(provider::TABLE, 'roundid', $row->id, ['id' => $row->id]);
        }
        return $row;
    }

    /**
     * Return a public seat projection. A revealed answer must not help a rival still playing.
     * @param stdClass $board Seat board.
     * @param int $seat Seat number.
     * @param array $pool Current questions.
     * @param array $members Team members.
     * @param bool $mask Hide reveals until the end of the race.
     */
    private function visible(stdClass $board, int $seat, array $pool, array $members, bool $mask): array {
        $layout = json_decode($board->layout, true, 16, JSON_THROW_ON_ERROR);
        $visible = puzzle::visible($layout, $pool);
        foreach ($visible['clues'] as $i => &$clue) {
            if ($mask && $clue['status'] === 'shown') {
                unset($clue['start'], $clue['end'], $clue['word']);
            }
            if (in_array($this->get_mode(), ['cooperative', 'splitteamrace'], true)) {
                $clue['owner'] = round_rules::role($members, (int)$board->numattempt, $i);
            }
            if (isset($layout['targets'][$i]['by'])) {
                $clue['by'] = $layout['targets'][$i]['by'];
            }
        }
        unset($clue);
        return $visible + [
            'seat' => $seat, 'key' => $board->attemptkey, 'number' => (int)$board->numattempt,
            'revision' => (int)$board->revision, 'won' => (int)$board->grade, 'complete' => (bool)$board->timeanswer,
        ];
    }

    /**
     * Start or resume an entire station in one transaction. Never mix rounds.
     * @param array $actors Ordered session owners.
     * @param array $pool Live bank.
     * @param array $options Validated settings.
     * @param array $request Station request.
     * @param array $result Response under construction.
     */
    private function station(array $actors, array $pool, array $options, array $request, array &$result): void {
        $mode = $this->get_mode();
        $teams = round_rules::teams($mode, count($actors));
        $rows = [];
        $number = 0;
        $valid = true;
        foreach ($actors as $i => $actor) {
            $row = $this->latest((int)$actor->id);
            $rows[] = $row;
            if (!$row) {
                $valid = false;
                continue;
            }
            $number = max($number, (int)$row->numattempt);
            $layout = json_decode($row->layout, true, 16, JSON_THROW_ON_ERROR);
            $valid = $valid && $rows[0] && (int)$row->roundid === (int)$rows[0]->id &&
                (int)$row->numattempt === (int)$rows[0]->numattempt && puzzle::valid($layout, $pool);
        }
        $seat = $request['seat'];
        if ($request['action'] !== 'open') {
            $this->require_key($rows[$seat], $request);
            if (!$valid || (int)$rows[$seat]->revision !== $request['revision']) {
                $result['feedback'] = 'stale';
            } else if ($request['action'] === 'next') {
                if (!round_rules::results($teams, $rows, $mode)['done']) {
                    throw new \invalid_parameter_exception('The other players are still playing');
                }
                $valid = false;
            } else if ($rows[$seat]->timeanswer) {
                $result['feedback'] = 'already';
            } else {
                $this->login_user($actors[$seat]);
                $result['feedback'] = $this->team_move($teams, $rows, $request, $pool);
            }
        }
        if (!$valid) {
            $rows = $this->start_station($actors, $pool, $options, $number + 1);
        }
        $summary = round_rules::results($teams, $rows, $mode);
        $result['round'] = $summary;
        $mask = count($teams) > 1 && !$summary['done'];
        foreach ($teams as $members) {
            foreach ($members as $i) {
                $result['boards'][$i] = $this->visible($rows[$i], $i, $pool, $members, $mask);
            }
        }
        ksort($result['boards']);
    }

    /**
     * Initialise statistics for all actors. Rotate the player whose selector supplies the common questions.
     * @param array $actors Ordered actors.
     * @param array $pool Live bank.
     * @param array $options Validated settings.
     * @param int $number Board sequence.
     */
    private function start_station(array $actors, array $pool, array $options, int $number): array {
        $lead = ($number - 1) % count($actors);
        foreach ($actors as $index => $actor) {
            $this->login_user($actor);
            $entries = $this->select_entries($pool, $options, $number);
            if ($index === $lead) {
                $layout = puzzle::build($entries, $options['directions']);
            }
        }
        $rows = [];
        $start = time();
        foreach ($actors as $actor) {
            $rows[] = $this->insert_board((int)$actor->id, $number, $layout, (int)($rows[0]->id ?? 0), $start);
        }
        return $rows;
    }

    /**
     * Record the submitting player's grade only. Copy the shared progress to their teammates.
     * @param array $teams Teams in display order.
     * @param array $rows Per-seat board records.
     * @param array $request Station request.
     * @param array $pool Live bank.
     */
    private function team_move(array $teams, array $rows, array $request, array $pool): string {
        global $DB;
        $seat = $request['seat'];
        $groups = round_rules::results($teams, $rows, $this->get_mode())['groups'];
        $finish = 1 + count(array_filter(array_column($groups, 'finish')));
        foreach ($groups as $group) {
            if (in_array($seat, $group['members'], true)) {
                break;
            }
        }
        if ($group['turn'] >= 0 && $group['turn'] !== $seat) {
            return 'turnwait';
        }
        $board = $rows[$seat];
        $layout = json_decode($board->layout, true, 16, JSON_THROW_ON_ERROR);
        $feedback = $this->resolve($board, $layout, $pool, $request, $group['members']);
        if (!in_array($feedback, ['correct', 'shown'], true)) {
            return $feedback;
        }
        foreach ($group['members'] as $member) {
            $peer = $rows[$member];
            if ($member !== $seat) {
                $peer->layout = $board->layout;
                $peer->revision++;
                $peer->timeanswer = $board->timeanswer;
            }
            if ($board->timeanswer) {
                $peer->finishpos = $finish;
            }
            $DB->update_record(provider::TABLE, $peer);
        }
        return $feedback;
    }

    /**
     * Use the shared selector with valid entry IDs only, including after a period switch.
     * @param array $pool Eligible questions.
     * @param array $options Settings for the next board.
     * @param int $number Board number.
     */
    private function select_entries(array $pool, array $options, int $number): array {
        global $DB;
        $ids = array_map(static fn($entry) => $entry['category'], $pool);
        $count = min(count($ids), $options['words']);
        $scope = ['mmogameid' => $this->get_id(), 'numgame' => $this->get_numgame(), 'auserid' => $this->get_auserid()];
        // The parent caches this hash per actor, whereas statistics belong to periods.
        if (!$DB->record_exists('mmogame_aa_stats', $scope)) {
            $DB->set_field('mmogame_aa_users', 'hashcompute', '', ['id' => $this->get_auserid()]);
        }
        $order = $this->get_selection()->get_queries($ids, $count, ($number - 1) * $options['words'] + 1);
        $selected = [];
        foreach (array_merge($order, array_keys($ids)) as $id) {
            if (isset($pool[$id])) {
                $selected[$id] = $pool[$id];
            }
            if (count($selected) === $count) {
                break;
            }
        }
        return $selected;
    }

    /**
     * Resolve one line or confirmed reveal and store all dependent changes atomically.
     * @param stdClass $board Current database row.
     * @param array $layout Server-only board.
     * @param array $pool Current answers and clues.
     * @param array $request Move.
     * @param array $members Seats playing on this board.
     * @return string Feedback identifier.
     */
    private function resolve(stdClass $board, array &$layout, array $pool, array $request, array $members): string {
        global $DB;
        $found = $request['action'] === 'select';
        $index = $found ? puzzle::match($layout, $pool, $request['first'], $request['last']) : $request['clue'];
        if (!$found && !isset($layout['targets'][$index])) {
            throw new \invalid_parameter_exception('Unknown clue');
        }
        if ($index !== null && $layout['targets'][$index]['resolved'] !== '') {
            return 'already';
        }
        if (
            $index !== null && in_array($this->get_mode(), ['cooperative', 'splitteamrace'], true) &&
            round_rules::role($members, (int)$board->numattempt, $index) !== $request['seat']
        ) {
            return 'otherclue';
        }
        $board->revision++;
        if ($index === null) {
            // A free selection has no identifiable question. Do not invent a wrong answer for a clue.
            $board->mistakes++;
            $DB->update_record(provider::TABLE, $board);
            return 'miss';
        }
        $target = &$layout['targets'][$index];
        $target['resolved'] = $found ? 'found' : 'shown';
        $target['time'] = time();
        if (count($members) > 1) {
            $target['by'] = $request['seat'];
        }
        if ($found && $this->get_mode() === 'aduel' && (int)$board->roundid === (int)$board->id) {
            $target['placed'] = [$target['start'], $target['end']];
        }
        if ($found) {
            $target['start'] = $request['first'];
            $target['end'] = $request['last'];
            $board->grade++;
        }
        if (!in_array('', array_column($layout['targets'], 'resolved'), true)) {
            $board->timeanswer = time();
        }
        $id = $target['id'];
        $delta = 0;
        $position = ($board->numattempt - 1) * count($layout['targets']) + $index + 1;
        $next = $position + $this->get_selection()->compute_addnextattempt($id, (int)$found);
        $this->get_qbank()->update_stats(null, $id, $found, !$found, $next, $delta);
        $this->get_qbank()->update_grades($this->get_auserid(), (int)$found, $delta, ['timemodified' => time()]);
        $theta = $difficulty = null;
        $this->get_selection()->update($id, $found, $theta, $difficulty);
        $board->layout = json_encode($layout, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $DB->update_record(provider::TABLE, $board);
        return $found ? 'correct' : 'shown';
    }
}
