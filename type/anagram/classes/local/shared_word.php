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

use stdClass;

/**
 * One synchronised word for two to eight players at the same station.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class shared_word extends mmogametype_anagram {
    /** @var int Smallest permitted station. */
    protected const MIN_PLAYERS = 2;

    /** @var int Request a second candidate to avoid consecutive repeats. */
    protected const BATCH_SIZE = 2;

    /** @var int Number of slots at this station when the word was opened. */
    protected int $size = 0;

    /** @var int Eligible entries when the current shared word was drawn. */
    private int $bankcount = 0;

    /** @var int Entry played immediately before this word. */
    protected int $previous = 0;

    /** @var array Initial mode-specific state for a new word. */
    private array $defaults = [];

    /** @var int Shared question entry for a new word. */
    private int $entry = 0;

    /** @var stdClass|null New layout shared by all slots. */
    private ?stdClass $layout = null;

    /**
     * The common mode definition sets the maximum. Reject a lone seat before creating any actors.
     *
     * @param int $countsplit Requested seats.
     * @param int $countpalettes Requested palettes.
     * @param int $countavatars Requested avatars.
     * @param array $sessionkeys Issued keys.
     * @param array $retpalettes Returned palettes.
     * @param array $retavatars Returned avatars.
     * @param int $maxavatars Available avatars.
     * @param string $kinduser Identity type.
     * @param string $user Identity.
     */
    public function start_sessions(
        int $countsplit,
        int $countpalettes,
        int $countavatars,
        array &$sessionkeys,
        array &$retpalettes,
        array &$retavatars,
        int &$maxavatars,
        string $kinduser,
        string $user
    ): void {
        if ($countsplit < static::MIN_PLAYERS || $countsplit > 8) {
            throw new \invalid_parameter_exception('Unsupported number of players for this shared word');
        }
        parent::start_sessions(
            $countsplit,
            $countpalettes,
            $countavatars,
            $sessionkeys,
            $retpalettes,
            $retavatars,
            $maxavatars,
            $kinduser,
            $user
        );
    }

    /**
     * Read, submit or explicitly advance a shared word under the station lock.
     *
     * @param array $actors Players in slot order.
     * @param array $avatars Chosen avatars.
     * @param array $answers Submitted moves keyed by slot.
     * @param bool $begin Reserved for individual modes.
     * @param string $advance Token of the completed word.
     * @return array
     */
    public function get_attempts(
        array $actors,
        array $avatars = [],
        array $answers = [],
        bool $begin = true,
        string $advance = ''
    ): array {
        $this->size = count($actors);
        if ($this->size < static::MIN_PLAYERS || $this->size > 8 || ($advance !== '' && $answers)) {
            throw new \invalid_parameter_exception('Invalid station request');
        }
        foreach ($actors as $pos => $actor) {
            if ((int)$actor->splitnum !== $pos) {
                throw new \invalid_parameter_exception('Expected consecutive station slots starting at zero');
            }
        }
        if ($this->get_state() !== 1) {
            return parent::get_attempts($actors, $avatars, [], false);
        }

        $rows = $this->current_word($actors[0]);
        $this->previous = (int)($rows[0]->queryid ?? 0);
        $closed = $rows && $this->completed($rows[0]);
        // Input can arrive once per letter. Recheck membership and version without decoding the entire bank again.
        // On reads, including advances, refresh the full selection. Older layouts have no stored bank size.
        $single = $answers && isset($rows[0]->board->bankcount);
        $ids = $this->load_words($single ? $this->previous : null);
        $this->bankcount = $single ? (int)$rows[0]->board->bankcount : count($ids);
        $word = $this->words[$this->previous] ?? null;
        $obsolete = $rows && (!$word || $word->version !== $rows[0]->board->version);
        if ($advance !== '' && (!$closed || !hash_equals($rows[0]->board->token, $advance))) {
            throw new \invalid_parameter_exception('This word cannot be advanced');
        }
        if ($answers && (!$rows || $obsolete || $closed || $this->size !== count($rows))) {
            throw new \invalid_parameter_exception('Expired word submission');
        }
        $this->defaults = $this->word_defaults($rows[0]->board ?? null);
        if ($obsolete && !$closed) {
            // Discard the whole ungraded word if the source changed while people were playing.
            foreach ($rows as $row) {
                $this->db->delete_records_select(self::get_table_attempts(), 'id = ? AND grade IS NULL', [$row->id]);
            }
        }
        if ($obsolete || $advance !== '' || ($closed && count($rows) !== $this->size)) {
            $rows = [];
        }
        if ($rows && count($rows) !== $this->size) {
            return [
                'state' => 1,
                'numgame' => $this->get_numgame(),
                'countqueries' => count($ids),
                'players' => [],
                'required' => count($rows),
            ];
        }

        $open = !$rows && $ids;
        $this->layout = null;
        foreach ($actors as $pos => $actor) {
            $this->bind_player($actor, $avatars[$pos] ?? null);
            if ($open) {
                // Allocate one row per seat using one common draw.
                $pending = $this->new_round($ids);
                $row = reset($pending);
                $this->db->update_record(self::get_table_attempts(), ['id' => $row->id, 'timestart' => time()]);
                $rows[] = $row;
            }
            if ($rows && (int)$rows[$pos]->auserid !== (int)$actor->id) {
                throw new \invalid_parameter_exception('Station player has changed');
            }
        }
        if ($answers) {
            $this->submit_moves($actors, $rows, $answers);
        }
        $response = $this->word_response($actors, $rows, $ids);
        $response['countqueries'] = $this->bankcount;
        return $response;
    }

    /**
     * Use slot zero's attempt number as the station sequence even when the group changes size.
     *
     * @param stdClass $first Validated slot zero.
     * @return array Latest word in split order, including submitted slots.
     */
    private function current_word(stdClass $first): array {
        $latest = $this->db->get_records_select(
            self::get_table_attempts(),
            'mmogameid = ? AND numgame = ? AND auserid = ?',
            [$this->get_id(), $this->get_numgame(), $first->id],
            'id DESC',
            'id, numqueryround',
            0,
            1
        );
        if (!$latest) {
            return [];
        }
        $sql = "SELECT a.*, u.splitnum
                  FROM {mmogame_anagram_attempts} a
                  JOIN {mmogame_aa_users} u ON u.id = a.auserid AND u.mmogameid = a.mmogameid
                 WHERE a.mmogameid = ? AND a.numgame = ? AND a.numqueryround = ?
                       AND u.kind = ? AND u.instanceid = ?
              ORDER BY u.splitnum";
        $params = [$this->get_id(), $this->get_numgame(), reset($latest)->numqueryround, $first->kind, $first->instanceid];
        $rows = array_values($this->db->get_records_sql($sql, $params));
        foreach ($rows as $pos => $row) {
            $row->board = json_decode($row->layout, false, 512, JSON_THROW_ON_ERROR);
            if (
                (int)$row->splitnum !== $pos || $row->board->size !== count($rows) ||
                $row->board->token !== $rows[0]->board->token || $row->queryid !== $rows[0]->queryid
            ) {
                throw new \invalid_parameter_exception('Inconsistent station word');
            }
        }
        return $rows;
    }

    /**
     * Save identical tiles and clue for this station, with a different attempt key per player.
     *
     * @param int[] $selected Selected question candidates.
     * @param int $number Personal sequence number.
     */
    protected function open_round(array $selected, int $number): void {
        if (!$this->layout) {
            $choices = array_diff($selected, [$this->previous]) ?: $selected;
            $this->entry = (int)reset($choices);
            $word = $this->words[$this->entry];
            $this->layout = (object)([
                'version' => $word->version,
                'letters' => puzzle::shuffle_letters($word->letters),
                'token' => self::createkey(),
                'size' => $this->size,
                'number' => $number,
                'bankcount' => $this->bankcount,
            ] + $this->defaults);
        }
        $saved = json_encode($this->layout, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->insert_puzzle($this->entry, 0, $this->layout->number, $number, $saved);
    }

    /**
     * Carry forward only mode-specific values needed to initialise another word.
     *
     * @param stdClass|null $previous Latest station layout in this period.
     * @return array
     */
    protected function word_defaults(?stdClass $previous): array {
        return [];
    }

    /**
     * Determine whether a station may move to another word.
     *
     * @param stdClass $first First seat in a consistent word.
     * @return bool
     */
    protected function completed(stdClass $first): bool {
        return $first->grade !== null;
    }

    /**
     * Apply moves inside the station transaction.
     *
     * @param array $actors Players.
     * @param array $rows Shared word records.
     * @param array $answers Actions to apply.
     */
    abstract protected function submit_moves(array $actors, array $rows, array $answers): void;

    /**
     * Return the mode-specific public state of the station.
     *
     * @param array $actors Players.
     * @param array $rows Shared word records or an empty list.
     * @param array $ids Eligible questions.
     * @return array
     */
    abstract protected function word_response(array $actors, array $rows, array $ids): array;
}
