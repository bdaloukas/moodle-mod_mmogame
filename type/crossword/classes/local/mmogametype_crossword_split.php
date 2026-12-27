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

use mod_mmogame\local\mmogame;
use stdClass;

/**
 * Crossword engine for individual, competitive and cooperative play. All writes run inside the station transaction.
 *
 * @package mmogametype_crossword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogametype_crossword_split extends mmogame {
    /** @var array|null Live bank, shared only within this service request. */
    private ?array $bank = null;

    /**
     * Return the table owned by this game.
     *
     * @return string
     */
    public static function get_table_attempts(): string {
        return provider::TABLE;
    }

    /**
     * Load the latest board in this activity and period, including the completion screen.
     *
     * @param int|null $actorid Seat to inspect, defaulting to the actor making the move.
     *
     * @return stdClass|null
     */
    private function latest(?int $actorid = null): ?stdClass {
        $boards = $this->db->get_records_select(
            provider::TABLE,
            'mmogameid = ? AND numgame = ? AND auserid = ?',
            [$this->get_id(), $this->get_numgame(), $actorid ?? $this->get_auserid()],
            'numattempt DESC',
            '*',
            0,
            1
        );
        return reset($boards) ?: null;
    }

    /**
     * Initialise adaptive statistics on first use in a period. The parent's actor hash spans periods.
     *
     * @param int $round Board number.
     * @return array Bank entry IDs in adaptive order, restricted to live entries.
     */
    private function candidates(int $round): array {
        global $DB;
        $ids = array_map(static fn($item) => $item['category'], $this->bank);
        $scope = ['mmogameid' => $this->get_id(), 'numgame' => $this->get_numgame(), 'auserid' => $this->auserid];
        if ($this->auser->hashcompute !== $this->rstate->hashcompute || !$DB->record_exists('mmogame_aa_stats', $scope)) {
            $DB->set_field('mmogame_aa_users', 'hashcompute', '', ['id' => $this->auserid, 'mmogameid' => $this->get_id()]);
        }
        $target = provider::options($this->rgame)['words'];
        $order = $this->selection->get_queries($ids, min(40, count($ids)), ($round - 1) * $target + 1);
        $ordered = array_intersect_key(array_flip($order), $ids) + $ids;
        return array_keys($ordered);
    }

    /**
     * Whether the whole station starts and advances as a single unit.
     *
     * @return bool
     */
    public function grouped(): bool {
        return in_array($this->get_mode(), ['splitrace', 'cooperative'], true);
    }

    /**
     * Open every seat of a local round in one transaction. A repeated advance is safe.
     *
     * @param stdClass[] $actors Fully authenticated actors in screen order.
     * @param string $advance First seat's completed credential, empty to resume.
     */
    public function prepare_round(array $actors, string $advance): void {
        if (!$this->grouped()) {
            if ($advance !== '') {
                throw new \invalid_parameter_exception('Unexpected station advance');
            }
            return;
        }
        if ($this->get_state() !== 1) {
            return;
        }
        $this->bank = word_bank::load($this->rgame);
        $boards = array_map(fn($actor) => $this->latest((int)$actor->id), $actors);
        $first = $boards[0];
        $round = (int)($first->numattempt ?? 0) + 1;
        if ($first) {
            $complete = true;
            foreach ($boards as $board) {
                if (!$board || !$first->roundid || (int)$board->roundid !== (int)$first->roundid) {
                    throw new \LogicException('Incomplete crossword station');
                }
                $complete = $complete && $board->timeanswer > 0;
            }
            if ($this->read_layout($first)) {
                if ($advance === '' || !hash_equals($first->attemptkey, $advance)) {
                    return;
                }
                if (!$complete) {
                    throw new \invalid_parameter_exception('The round is still being played');
                }
            }
        } else if (array_filter($boards) || $advance !== '') {
            throw new \invalid_parameter_exception('Invalid crossword station');
        }
        // Rotate whose adaptive order seeds the grid. All players get their own observations.
        $offset = ($round - 1) % count($actors);
        $source = null;
        for ($i = 0; $i < count($actors); $i++) {
            $actor = $actors[($i + $offset) % count($actors)];
            $this->login_user($actor);
            $this->get_rgrade((int)$actor->id, true);
            $board = $this->generate($round, $source);
            if (!$board) {
                if ($source) {
                    throw new \LogicException('Could not initialise every seat');
                }
                return;
            }
            $source ??= $board;
        }
    }

    /**
     * Take the oldest compatible completed challenge from a different player.
     * The activity lock serialises the selection and creation of its second board.
     *
     * @return stdClass|null
     */
    private function challenge(): ?stdClass {
        global $DB;
        $sql = 'SELECT b.* FROM {mmogame_crossword_boards} b
                 WHERE b.mmogameid = ? AND b.numgame = ? AND b.auserid <> ?
                   AND b.roundid = b.id AND b.timeanswer > 0
                   AND NOT EXISTS (SELECT 1 FROM {mmogame_crossword_boards} p
                                    WHERE p.mmogameid = b.mmogameid AND p.numgame = b.numgame
                                      AND p.roundid = b.id AND p.id <> b.id)
              ORDER BY b.timeanswer, b.id';
        $rows = $DB->get_recordset_sql($sql, [$this->get_id(), $this->get_numgame(), $this->auserid]);
        try {
            foreach ($rows as $candidate) {
                if ($this->read_layout($candidate)) {
                    return $candidate;
                }
            }
        } finally {
            $rows->close();
        }
        return null;
    }

    /**
     * Create a fresh board, optionally using a linked board's geometry without any outcomes.
     *
     * @param int $round Next board number for the current player.
     * @param stdClass|null $source First seat of a linked station.
     * @return stdClass|null
     */
    private function generate(int $round, ?stdClass $source = null): ?stdClass {
        global $DB;
        if (count($this->bank) < 2) {
            return null;
        }
        $order = $this->candidates($round);
        if ($this->get_mode() === 'aduel') {
            $source = $this->challenge();
        }
        if ($source) {
            $layout = $this->read_layout($source);
        } else {
            $words = [];
            foreach ($order as $id) {
                $words[$id] = $this->bank[$id]['word'];
            }
            $layout = grid::build($words, provider::options($this->rgame)['words']);
        }
        if (!$layout) {
            return null;
        }
        foreach ($layout as &$entry) {
            $entry['version'] = $this->bank[$entry['id']]['version'];
            $entry['result'] = 'open';
            $entry['errors'] = 0;
        }
        unset($entry);
        $row = [
            'mmogameid' => $this->get_id(),
            'numgame' => $this->get_numgame(),
            'auserid' => $this->auserid,
            'numattempt' => $round,
            'attemptkey' => self::createkey(),
            'timestart' => $this->grouped() && $source ? (int)$source->timestart : time(),
            'roundid' => (int)($source->id ?? 0),
            'bonus' => 0,
            'finishpos' => 0,
            'timeanswer' => 0,
            'revision' => 0,
            'grade' => 0,
            'layout' => json_encode($layout, JSON_THROW_ON_ERROR),
        ];
        $row['id'] = $this->db->insert_record(provider::TABLE, $row);
        if (!$source && ($this->grouped() || $this->get_mode() === 'aduel')) {
            $row['roundid'] = $row['id'];
            $DB->set_field(provider::TABLE, 'roundid', $row['id'], ['id' => $row['id']]);
        }
        return (object)$row;
    }

    /**
     * A changed, removed, hidden or out-of-scope clue invalidates the entire layout.
     *
     * @param stdClass $board Stored board.
     * @return array|null
     */
    private function read_layout(stdClass $board): ?array {
        $this->bank ??= word_bank::load($this->rgame);
        $layout = json_decode($board->layout, true, 16, JSON_THROW_ON_ERROR);
        foreach ($layout as $entry) {
            if (($this->bank[$entry['id']]['version'] ?? null) !== $entry['version']) {
                return null;
            }
        }
        return $layout;
    }

    /**
     * Emit only the public representation. Solutions remain private until a word is closed.
     *
     * @param array $ret Response for this seat.
     * @param stdClass|null $attempt Board record.
     * @param string $subcommand Last operation status.
     * @return stdClass|null
     */
    public function append_json(array &$ret, ?stdClass $attempt, string $subcommand = ''): ?stdClass {
        $ret = ['feedback' => $subcommand, 'words' => []];
        if (!$attempt) {
            $ret['feedback'] = 'emptybank';
            return null;
        }
        if (
            (int)$attempt->mmogameid !== $this->get_id() || (int)$attempt->numgame !== $this->get_numgame() ||
            (int)$attempt->auserid !== $this->auserid || $this->get_state() !== 1
        ) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
        $layout = $this->read_layout($attempt);
        if (!$layout) {
            $ret['feedback'] = 'changed';
            return null;
        }
        $ret['attemptkey'] = $attempt->attemptkey;
        $ret['revision'] = (int)$attempt->revision;
        $ret['round'] = (int)$attempt->numattempt;
        $ret['complete'] = (int)$attempt->timeanswer > 0;
        $ret['score'] = (int)$attempt->grade;
        foreach ($layout as $entry) {
            $item = $this->bank[$entry['id']];
            $ret['words'][] = [
                'number' => $entry['number'],
                'x' => $entry['x'],
                'y' => $entry['y'],
                'dir' => $entry['dir'],
                'length' => $entry['length'],
                'clue' => $item['clue'],
                'result' => $entry['result'],
                'letters' => $entry['result'] === 'open' ? '' : $item['word'],
            ];
        }
        $ret['alphabet'] = preg_match('/[Α-Ω]/u', $item['word']) ? 'el' : 'en';
        return $attempt;
    }

    /**
     * Resume one board. Retire a stale layout when the bank changes, keeping its earned points.
     *
     * @return array
     */
    public function open_board(): array {
        $this->bank ??= word_bank::load($this->rgame);
        $board = $this->latest();
        $feedback = '';
        if (!$board || !$this->read_layout($board)) {
            $feedback = $board ? 'changed' : '';
            $board = $this->grouped() ? null : $this->generate((int)($board->numattempt ?? 0) + 1);
        }
        $out = [];
        $this->append_json($out, $board, $feedback);
        return $out;
    }

    /**
     * Record exactly the first check of each word for adaptive practice, even if later corrected.
     *
     * @param int $id Bank entry.
     * @param bool $correct First check was correct.
     * @param int $sequence Position in the sequence of word presentations.
     */
    private function observe(int $id, bool $correct, int $sequence): void {
        global $DB;
        $next = $sequence + $this->selection->compute_addnextattempt($id, (int)$correct);
        $scope = ['mmogameid' => $this->get_id(), 'numgame' => $this->get_numgame(),
            'auserid' => $this->auserid, 'queryid' => $id, 'numteam' => null];
        $previous = $DB->get_record('mmogame_aa_stats', $scope, 'id,serialcorrects', MUST_EXIST);
        $delta = 0;
        $this->qbank->update_stats(null, $id, $correct, !$correct, $next, $delta);
        $mastery = (int)$correct - (int)((int)$previous->serialcorrects > 0);
        // In 14v, a database string "0" misses the strict integer check for the first successful response.
        if ($mastery === 1 && $delta === 0) {
            $DB->set_field('mmogame_aa_stats', 'serialcorrects', 1, ['id' => $previous->id] + $scope);
        }
        if ($mastery !== 0) {
            $this->qbank->update_grades($this->auserid, 0, $mastery);
        }
        $theta = $difficulty = null;
        $this->selection->update($id, $correct, $theta, $difficulty);
    }

    /**
     * Apply effects which span linked seats under the same game lock as the original move.
     *
     * @param stdClass $board Updated, not yet persisted, board of the active player.
     * @param array $layout Server-side letter results for this board.
     */
    private function linked_move(stdClass $board, array $layout): void {
        global $DB;
        if (!$board->roundid) {
            return;
        }
        $mode = $this->get_mode();
        $scope = ['mmogameid' => $this->get_id(), 'numgame' => $this->get_numgame(), 'roundid' => $board->roundid];
        if ($mode === 'splitrace' && $board->timeanswer) {
            $board->finishpos = 1 + $DB->count_records_select(
                provider::TABLE,
                'mmogameid = ? AND numgame = ? AND roundid = ? AND timeanswer > 0',
                array_values($scope)
            );
        } else if ($mode === 'cooperative') {
            $mates = $DB->get_records(provider::TABLE, $scope);
            unset($mates[$board->id]);
            $other = reset($mates);
            if (count($mates) !== 1 || (int)$other->auserid === (int)$board->auserid || $other->timeanswer) {
                throw new \LogicException('Invalid cooperative round');
            }
            // Only the owner of the submitted direction advances their local revision.
            $DB->update_record(provider::TABLE, (object)[
                'id' => $other->id, 'layout' => $board->layout, 'timeanswer' => $board->timeanswer,
            ]);
        } else if ($mode === 'aduel' && $board->timeanswer && (int)$board->id !== (int)$board->roundid) {
            $other = $DB->get_record(provider::TABLE, $scope + ['id' => $board->roundid], '*', MUST_EXIST);
            $original = $this->read_layout($other);
            if (
                !$other->timeanswer || (int)$other->auserid === (int)$board->auserid ||
                !$original || array_column($original, 'id') !== array_column($layout, 'id')
            ) {
                throw new \LogicException('Invalid duel reference');
            }
            // Only the second player's first transition to completed can settle this duel.
            foreach ($layout as $i => $entry) {
                $a = $original[$i]['result'] === 'correct';
                $b = $entry['result'] === 'correct';
                $other->bonus += (int)($a && !$b);
                $board->bonus += (int)($b && !$a);
            }
            $DB->set_field(provider::TABLE, 'bonus', $other->bonus, ['id' => $other->id]);
            foreach ([$other, $board] as $player) {
                if ($player->bonus) {
                    $this->qbank->update_grades((int)$player->auserid, (int)$player->bonus, 0);
                }
            }
        }
    }

    /**
     * Supply public standings for a seat, including late ADuel settlements during later rounds.
     *
     * @param int $actorid Authorised seat.
     * @return array Only numbers and booleans. Never include the other player's credentials.
     */
    public function standings(int $actorid): array {
        global $DB;
        $mode = $this->get_mode();
        if (!$this->grouped() && $mode !== 'aduel') {
            return [];
        }
        $current = $this->latest($actorid);
        if (!$current || !$current->roundid) {
            return [];
        }
        $scope = ['mmogameid' => $this->get_id(), 'numgame' => $this->get_numgame(), 'roundid' => $current->roundid];
        $peers = $DB->get_records(provider::TABLE, $scope, '', 'id, grade, timeanswer, finishpos, bonus');
        $result = ['ready' => !in_array(0, array_map('intval', array_column($peers, 'timeanswer')), true)];
        if ($mode === 'splitrace') {
            $result['finishpos'] = (int)$current->finishpos;
            if ($result['ready']) {
                $place = 1;
                foreach ($peers as $peer) {
                    if (
                        $peer->grade > $current->grade ||
                        ((int)$peer->grade === (int)$current->grade && $peer->finishpos < $current->finishpos)
                    ) {
                        $place++;
                    }
                }
                $result['place'] = $place;
            }
        } else if ($mode === 'cooperative') {
            $result['teamscore'] = array_sum(array_column($peers, 'grade'));
        } else {
            $result['ready'] = $result['ready'] && count($peers) === 2;
            $result['challenger'] = (int)$current->id !== (int)$current->roundid;
            $sql = 'SELECT b.id, b.numattempt, b.grade, b.bonus, p.grade + p.bonus AS rival
                      FROM {mmogame_crossword_boards} b
                      JOIN {mmogame_crossword_boards} p ON p.roundid = b.roundid AND p.mmogameid = b.mmogameid
                            AND p.numgame = b.numgame AND p.auserid <> b.auserid
                     WHERE b.mmogameid = ? AND b.numgame = ? AND b.auserid = ? AND b.roundid > 0
                       AND b.timeanswer > 0 AND p.timeanswer > 0
                  ORDER BY CASE WHEN p.id > b.id THEN p.timeanswer ELSE b.timeanswer END DESC,
                           CASE WHEN p.id > b.id THEN p.id ELSE b.id END DESC';
            $rows = $DB->get_records_sql($sql, [$this->get_id(), $this->get_numgame(), $actorid], 0, 1);
            if ($last = reset($rows)) {
                $result['duelround'] = (int)$last->numattempt;
                $result['lastscore'] = (int)$last->grade + (int)$last->bonus;
                $result['lastbonus'] = (int)$last->bonus;
                $result['lastrival'] = (int)$last->rival;
            }
        }
        return $result;
    }

    /**
     * Apply exactly one word action to the latest board. Replays return current state without scoring twice.
     *
     * @param string $key Opaque board credential.
     * @param int $revision Expected revision.
     * @param int $index Zero-based clue position.
     * @param string $action check, reveal or next.
     * @param string $answer Proposed word.
     * @return array
     */
    public function move(string $key, int $revision, int $index, string $action, string $answer): array {
        $board = $this->latest();
        if (!$board || !hash_equals($board->attemptkey, $key) || $this->get_state() !== 1) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
        if ($action === 'next' && $this->grouped()) {
            throw new \invalid_parameter_exception('All seats must advance together');
        }
        $layout = $this->read_layout($board);
        if ($this->get_mode() === 'cooperative' && $layout && ($layout[$index]['dir'] ?? 0) !== 1 + (int)$this->auser->splitnum) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
        if (!$layout) {
            return ['feedback' => 'changed', 'words' => []];
        }
        $out = [];
        $feedback = '';
        if ($revision !== (int)$board->revision) {
            $feedback = 'resume';
        } else if ($action === 'next' && (int)$board->timeanswer > 0) {
            $board = $this->generate((int)$board->numattempt + 1);
        } else if (!isset($layout[$index]) || !in_array($action, ['check', 'reveal'], true)) {
            throw new \invalid_parameter_exception('Invalid crossword move');
        } else if ($layout[$index]['result'] !== 'open' || (int)$board->timeanswer > 0) {
            $feedback = 'resume';
        } else {
            $entry = &$layout[$index];
            $guess = word_bank::normalise($answer);
            if ($action === 'check' && mb_strlen($guess) !== $entry['length']) {
                throw new \invalid_parameter_exception('Invalid word length');
            }
            $correct = $action === 'check' && $guess === $this->bank[$entry['id']]['word'];
            if ($entry['errors'] === 0) {
                $sequence = ((int)$board->numattempt - 1) * provider::options($this->rgame)['words'] + $index + 1;
                $this->observe($entry['id'], $correct, $sequence);
            }
            if ($correct) {
                $feedback = $entry['result'] = 'correct';
                $board->grade++;
                $this->qbank->update_grades($this->auserid, 1, 0);
            } else if ($action === 'reveal') {
                $feedback = $entry['result'] = 'revealed';
            } else {
                $entry['errors']++;
                $feedback = 'again';
            }
            unset($entry);
            $board->revision++;
            $board->layout = json_encode($layout, JSON_THROW_ON_ERROR);
            if (!in_array('open', array_column($layout, 'result'), true)) {
                $board->timeanswer = time();
            }
            $this->linked_move($board, $layout);
            $this->db->update_record(provider::TABLE, (array)$board);
        }
        $this->append_json($out, $board, $feedback);
        return $out;
    }
}
