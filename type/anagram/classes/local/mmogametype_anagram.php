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

use mod_mmogame\local\mmogame;
use stdClass;

/**
 * Short-answer puzzles using the activity's selection and session services.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class mmogametype_anagram extends mmogame {
    /**
     * Return the attempt table owned by this type.
     *
     * @return string
     */
    public static function get_table_attempts(): string {
        return 'mmogame_anagram_attempts';
    }

    /**
     * Anagram exposes only the typed external boards, never a raw legacy attempt.
     *
     * @param array $ret Legacy output.
     * @param stdClass|null $attempt Attempt.
     * @param string $subcommand Requested legacy operation.
     * @return stdClass|null
     */
    public function append_json(array &$ret, ?stdClass $attempt, string $subcommand = ''): ?stdClass {
        return null;
    }

    /** @var array Playable entries keyed by question bank entry ID, scoped to this request. */
    protected array $words = [];

    /**
     * Select only Moodle short-answer questions.
     *
     * @return string[]
     */
    public function get_qtypes(): array {
        return ['shortanswer'];
    }

    /**
     * Keep the first literal full-credit answer as the target and accept valid alternatives.
     * Only the latest ready version of a configured entry may supply a puzzle.
     *
     * @param int|null $only Limit answer loading to one entry while revalidating an open word.
     * @return array Bank entry ID to category ID.
     */
    protected function load_words(?int $only = null): array {
        $this->words = [];
        // The provider restricts candidates to short answers in the configured bank and its allowed children.
        $ids = $this->qbank->get_queries_ids() ?? [];
        if ($only !== null) {
            $ids = array_intersect_key($ids, [$only => true]);
        }
        ksort($ids, SORT_NUMERIC);
        foreach (array_chunk(array_keys($ids), 500) as $chunk) {
            [$insql, $params] = $this->db->get_in_or_equal($chunk);
            $sql = "SELECT a.id, v.questionbankentryid AS entryid, q.id AS questionid, q.questiontext,
                           q.generalfeedback, o.usecase, a.answer
                      FROM {question_versions} v
                      JOIN {question} q ON q.id = v.questionid
                      JOIN {qtype_shortanswer_options} o ON o.questionid = q.id
                      JOIN {question_answers} a ON a.question = q.id
                     WHERE v.questionbankentryid $insql AND v.status = 'ready'
                           AND q.qtype = 'shortanswer' AND a.fraction = 1
                           AND v.version = (SELECT MAX(s.version) FROM {question_versions} s
                                             WHERE s.questionbankentryid = v.questionbankentryid)
                  ORDER BY a.id";
            foreach ($this->db->get_records_sql($sql, $params) as $row) {
                $letters = puzzle::letters($row->answer);
                if (!$letters) {
                    continue;
                }
                $id = (int)$row->entryid;
                if (!isset($this->words[$id])) {
                    $this->words[$id] = (object)[
                        'version' => (int)$row->questionid,
                        'definition' => self::plain_text($row->questiontext),
                        'tip' => self::plain_text((string)$row->generalfeedback),
                        'usecase' => (bool)$row->usecase,
                        'letters' => $letters,
                        'answers' => [],
                    ];
                }
                $this->words[$id]->answers[] = implode('', $letters);
            }
        }
        return array_intersect_key($ids, $this->words);
    }

    /**
     * Return text only. The client also renders all bank text using textContent.
     *
     * @param string $text Question text or optional feedback.
     * @return string
     */
    private static function plain_text(string $text): string {
        $text = preg_replace('~<br\s*/?>|</(?:p|div|li)>~i', ' ', $text);
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * Check only literal full-credit answers using this question's case setting.
     *
     * @param stdClass $word Bank entry.
     * @param string $answer Text assembled on the server.
     * @return bool
     */
    protected function matches(stdClass $word, string $answer): bool {
        return puzzle::matches($word->answers, $word->usecase, $answer);
    }

    /** @var int Maximum puzzles in one independent player round. */
    protected const BATCH_SIZE = 4;

    /** @var bool Allow another submission after an incorrect word. */
    protected const RETRY = true;

    /** @var bool Require an explicit action before opening another round. */
    protected const EXPLICIT_ROUND = false;

    /**
     * Read or update the requested boards inside the activity lock and transaction.
     *
     * @param array $actors Authenticated players in response order.
     * @param array $avatars Optional chosen avatar IDs in player order.
     * @param array $answers Optional actions keyed by player position.
     * @param bool $begin Whether a new round has been requested.
     * @return array
     */
    public function get_attempts(
        array $actors,
        array $avatars = [],
        array $answers = [],
        bool $begin = true
    ): array {
        $state = $this->get_state();
        $ids = $state === 1 ? $this->load_words() : [];
        $players = [];
        foreach ($actors as $pos => $actor) {
            $this->bind_player($actor, $avatars[$pos] ?? null);
            $player = ['attempts' => [], 'result' => '', 'solution' => ''];
            if ($state === 1) {
                $pending = $this->pending();
                if (isset($answers[$pos])) {
                    $first = reset($pending);
                    if (!$first || !hash_equals($first->attemptkey, $answers[$pos]['attemptkey'])) {
                        throw new \invalid_parameter_exception('Invalid or expired anagram attempt');
                    }
                    $this->set_answer($first, $answers[$pos], $player);
                    $pending = $this->pending();
                }
                if (!$pending && $ids && (!static::EXPLICIT_ROUND || ($begin && !isset($answers[$pos])))) {
                    $pending = $this->new_round($ids);
                }
                foreach ($pending as $attempt) {
                    if (!$player['attempts'] && !$attempt->timestart) {
                        $this->db->update_record(self::get_table_attempts(), ['id' => $attempt->id, 'timestart' => time()]);
                    }
                    $player['attempts'][] = $this->public_board($attempt);
                    if ($this->get_mode() !== 'split') {
                        break;
                    }
                }
            }
            if ($state !== 0) {
                $this->describe_round($player);
            }
            $player['mastered'] = (int)$this->get_rgrade($actor->id)->countmastered;
            $players[] = $player;
        }
        return $this->response($actors, $players, $state, $ids);
    }

    /**
     * Select the active player and persist an optional new avatar.
     *
     * @param stdClass $actor Validated player.
     * @param int|null $avatarid Requested avatar.
     */
    protected function bind_player(stdClass $actor, ?int $avatarid): void {
        $this->login_user($actor);
        $grade = $this->get_rgrade($actor->id, true);
        if ($avatarid !== null && (int)$grade->avatarid !== $avatarid) {
            $grade->avatarid = $avatarid;
            $this->db->update_record('mmogame_aa_grades', ['id' => $grade->id, 'avatarid' => $grade->avatarid]);
        }
    }

    /**
     * Return a board without any correct answers.
     *
     * @param stdClass $attempt Stored puzzle with decoded layout.
     * @return array
     */
    protected function public_board(stdClass $attempt): array {
        $word = $this->words[$attempt->queryid];
        return [
            'attemptkey' => $attempt->attemptkey,
            'number' => (int)$attempt->numattempt,
            'definition' => $word->definition,
            'tip' => $word->tip,
            'letters' => $attempt->board->letters,
            'difficulty' => (int)$this->selection->get_rankquery($attempt->queryid),
        ];
    }

    /**
     * Attach current points, ranks and avatars in the requested order.
     *
     * @param array $actors Players.
     * @param array $players Public boards.
     * @param int $state Activity state.
     * @param array $ids Eligible entries.
     * @return array
     */
    protected function response(array $actors, array $players, int $state, array $ids): array {
        [$grades, $ranks, $files] = $this->selection->compute_ranks(array_column($actors, 'id'));
        foreach ($players as $pos => &$player) {
            $player['grade'] = (int)$grades[$pos];
            $player['rank'] = (int)$ranks[$pos];
            $player['avatar'] = $files[$pos];
        }
        unset($player);
        return [
            'state' => $state,
            'numgame' => $this->get_numgame(),
            'countqueries' => $state === 1 ? count($ids) : (int)$this->rstate->countqueries,
            'players' => $players,
        ];
    }

    /**
     * Resume a saved layout, discarding only unanswered puzzles whose source has changed.
     *
     * @return array
     */
    protected function pending(): array {
        $rows = $this->db->get_records_select(
            self::get_table_attempts(),
            'mmogameid = ? AND numgame = ? AND auserid = ? AND timeanswer = 0',
            [$this->get_id(), $this->get_numgame(), $this->auserid],
            'numqueryround, numattempt, id'
        );
        foreach ($rows as $id => $attempt) {
            $attempt->board = json_decode((string)$attempt->layout);
            $word = $this->words[$attempt->queryid] ?? null;
            if (!$word || ($attempt->board->version ?? null) !== $word->version) {
                if ($this->retire_obsolete_round($attempt)) {
                    return [];
                }
                $this->db->delete_records_select(self::get_table_attempts(), 'id = ? AND timeanswer = 0', [$id]);
                unset($rows[$id]);
            }
        }
        return $rows;
    }

    /**
     * Initialise per-player statistics and select a fresh batch for this mode.
     *
     * @param array $ids Eligible ID to category map.
     * @return array
     */
    protected function new_round(array $ids): array {
        $number = $this->compute_next_numattempt(self::get_table_attempts(), $this->auserid);
        // The actor is shared across periods but its selection statistics are per period.
        if ($number === 1) {
            $this->auser->hashcompute = '';
        }
        $count = min(static::BATCH_SIZE, count($ids));
        $selected = $this->selection->get_queries($ids, $count, $number);
        $selected = array_intersect($selected, array_keys($ids));
        if (count($selected) < $count) {
            $remaining = array_diff(array_keys($ids), $selected);
            shuffle($remaining);
            $selected = array_slice(array_merge($selected, $remaining), 0, $count);
        }
        $this->rstate->countqueries = count($ids);
        $this->db->update_record('mmogame_aa_states', ['id' => $this->rstate->id, 'countqueries' => count($ids)]);
        $this->open_round($selected, $number);
        return $this->pending();
    }

    /**
     * Open a mode-specific round using eligible question entries.
     *
     * @param int[] $selected Selected bank entries.
     * @param int $number Next attempt number.
     */
    abstract protected function open_round(array $selected, int $number): void;

    /**
     * Optionally retire a round that can no longer be replayed fairly.
     *
     * @param stdClass $attempt Outdated puzzle.
     * @return bool Whether the whole round has been discarded.
     */
    protected function retire_obsolete_round(stdClass $attempt): bool {
        return false;
    }

    /**
     * Add mode-specific public progress without exposing unsolved words.
     *
     * @param array $player Player response.
     */
    protected function describe_round(array &$player): void {
    }

    /**
     * Update the round after a definitive answer.
     *
     * @param stdClass $attempt Graded attempt.
     * @param stdClass $grade Updated grade.
     * @param bool $correct Whether the word was solved.
     * @param array $player Private feedback for the acting player.
     */
    protected function finish_move(stdClass $attempt, stdClass $grade, bool $correct, array &$player): void {
    }

    /**
     * Persist the shuffle so a page reload or retry of the read operation cannot change the puzzle.
     *
     * @param int $queryid Bank entry identifier.
     * @param int $roundid Player round identifier.
     * @param int $position Position in the batch.
     * @param int $number Attempt sequence number.
     * @param string|null $savedlayout Validated layout from a recorded challenge.
     */
    protected function insert_puzzle(
        int $queryid,
        int $roundid,
        int $position,
        int $number,
        ?string $savedlayout = null
    ): void {
        if ($savedlayout === null) {
            $word = $this->words[$queryid];
            $layout = ['version' => $word->version, 'letters' => puzzle::shuffle_letters($word->letters)];
            $savedlayout = json_encode($layout, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        $this->db->insert_record(self::get_table_attempts(), [
            'mmogameid' => $this->get_id(),
            'numgame' => $this->get_numgame(),
            'numteam' => $roundid,
            'numqueryround' => $position,
            'auserid' => $this->auserid,
            'queryid' => $queryid,
            'numattempt' => $number,
            'timestart' => 0,
            'timeanswer' => 0,
            'timeclose' => 0,
            'attemptkey' => self::createkey(),
            'layout' => $savedlayout,
        ]);
    }

    /**
     * Grade an active attempt once. Only practice modes repeat a missed word immediately.
     *
     * @param stdClass $attempt First pending board for the authenticated slot.
     * @param array $action Validated positions or an explicit skip.
     * @param array $player Feedback for this slot only.
     */
    private function set_answer(stdClass $attempt, array $action, array &$player): void {
        $answer = $this->submitted_word($attempt, $action);
        $correct = !$action['skip'] && $this->matches($this->words[$attempt->queryid], $answer);
        $this->grade_answer($attempt, $answer, $action['skip'], $correct, (int)$correct, $player);
    }

    /**
     * Validate the positions before storing or grading an answer.
     *
     * @param stdClass $attempt Current board.
     * @param array $action Player move.
     * @return string
     */
    protected function submitted_word(stdClass $attempt, array $action): string {
        if ($action['skip'] && $action['order']) {
            throw new \invalid_parameter_exception('Skipped anagrams cannot have an answer');
        }
        return $action['skip'] ? '' : puzzle::assemble($attempt->board->letters, $action['order']);
    }

    /**
     * Apply the server-calculated result and any mode-specific points once.
     *
     * @param stdClass $attempt Current attempt.
     * @param string $answer Validated word.
     * @param bool $skip Whether the player passed.
     * @param bool $correct Whether the word matches.
     * @param int $points Points for this answer.
     * @param array $player Feedback for this slot.
     */
    protected function grade_answer(
        stdClass $attempt,
        string $answer,
        bool $skip,
        bool $correct,
        int $points,
        array &$player
    ): void {
        $word = $this->words[$attempt->queryid];
        $queryid = (int)$attempt->queryid;
        $delay = $this->selection->compute_addnextattempt($queryid, (int)$correct);
        $delta = 0;
        $this->qbank->update_stats(null, $queryid, $correct, !$correct, $attempt->numattempt + $delay, $delta);
        // The 14k counter can stay at string zero on the first correct response after a miss.
        if ($correct) {
            $stat = $this->db->get_record_select(
                'mmogame_aa_stats',
                'mmogameid = ? AND numgame = ? AND auserid = ? AND queryid = ? AND numteam IS NULL AND serialcorrects = 0',
                [$this->get_id(), $this->get_numgame(), $this->auserid, $queryid],
                'id'
            );
            if ($stat) {
                $this->db->update_record('mmogame_aa_stats', ['id' => $stat->id, 'serialcorrects' => 1]);
            }
        }
        $theta = $difficulty = null;
        $this->selection->update($queryid, $correct, $theta, $difficulty);
        $this->db->update_record(self::get_table_attempts(), [
            'id' => $attempt->id,
            'timeanswer' => $attempt->timeanswer ?: time(),
            'useranswer' => $answer,
            'iscorrect' => (int)$correct,
            'grade' => $points,
            'tools' => $skip ? 2 : 0,
            'theta' => $theta,
            'difficulty' => $difficulty,
        ]);
        // Count distinct current words whose latest answer is correct, including after a retry.
        $mastered = $this->db->count_records_select(
            'mmogame_aa_stats',
            'mmogameid = ? AND numgame = ? AND auserid = ? AND isvalid = 1 AND serialcorrects > 0',
            [$this->get_id(), $this->get_numgame(), $this->auserid]
        );
        $change = $mastered - (int)$this->get_rgrade($this->auserid)->countmastered;
        $grade = $this->qbank->update_grades($this->auserid, $points, $change, ['timemodified' => time()]);
        $player['result'] = $skip ? 'skipped' : ($correct ? 'correct' : (static::RETRY ? 'retry' : 'wrong'));
        if (static::RETRY && !$correct && !$skip) {
            $number = $this->compute_next_numattempt(self::get_table_attempts(), $this->auserid);
            $this->insert_puzzle($queryid, $attempt->numteam, $attempt->numqueryround, $number);
            return;
        }
        $player['solution'] = $correct ? $answer : $word->answers[0];
        $this->finish_move($attempt, $grade, $correct, $player);
    }
}
