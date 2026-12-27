<?php
// This file is part of Moodle - https://moodle.org/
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

/**
 * Hangman for Octopus Learning Games.
 *
 * @package mmogametype_hangman
 * @copyright 2026 Vasilis Daloukas
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mmogametype_hangman\local;

use mod_mmogame\local\database\mmogame_database;
use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\mmogame;
use stdClass;

/**
 * Shared session, progression, attempt and scoring code for all three game modes.
 */
abstract class mmogametype_hangman extends mmogame {
    /** @var string Local attempt table. */
    public const ATTEMPTS = 'mmogame_hangman_attempts';
    /** @var string Shared Step words. */
    public const ROUNDS = 'mmogame_hangman_rounds';
    /** @var string Pairs maintained by the shared duel service. */
    public const PAIRS = 'mmogame_am_aduel_pairs';
    /** @var string Activity-scoped device hash used for duel matching. */
    protected string $devicehash = '';

    /**
     * Use the Moodle adapter with explicit defaults on strict databases.
     *
     * @param mmogame_database $db Database adapter.
     * @param stdClass $rgame Stored game record.
     */
    public function __construct(mmogame_database $db, stdClass $rgame) {
        if (get_class($db) === mmogame_database_moodle::class) {
            $db = new hangman_database();
        }
        parent::__construct($db, $rgame);
    }

    /**
     * Return the Hangman attempt table name.
     *
     * @return string
     */
    public static function get_table_attempts(): string {
        return self::ATTEMPTS;
    }

    /**
     * Return the supported question types for legacy callers.
     *
     * @return string[]
     */
    public function get_qtypes(): array {
        return ['shortanswer'];
    }

    /**
     * Constrain queries to the current activity and period.
     *
     * @return array
     */
    public function scope(): array {
        return ['mmogameid' => $this->get_id(), 'numgame' => $this->get_numgame()];
    }

    /**
     * Prepare independent seats, palettes and avatar options for this device.
     *
     * @param int $count Number of requested seats.
     * @param string $user Account identifier or device UUID.
     * @return array
     */
    public function open_seats(int $count, string $user): array {
        global $DB;
        $keys = $palettes = $sets = [];
        $max = 0;
        if (!\mod_mmogame\local\type_registry::mode($this->rgame)->accepts_seats($count)) {
            throw new \invalid_parameter_exception('Invalid Hangman seat count');
        }
        $kind = $this->rgame->kinduser;
        $np = $DB->count_records('mmogame_aa_colorpalettes');
        $na = $DB->count_records('mmogame_aa_avatars');
        if (!$np || $na < $count) {
            throw new \moodle_exception('noassets', 'mmogametype_hangman');
        }
        // Match the responsive avatar chooser, within the common service limits.
        $avatarcount = $count === 1 ? 48 : 32;
        $palettecount = 24;
        if ($np > 1 && $na >= 24) {
            $this->start_sessions($count, $palettecount, $avatarcount, $keys, $palettes, $sets, $max, $kind, $user);
        } else {
            $palettes = array_slice($this->get_palettes(), 0, $palettecount, true);
            $icons = $DB->get_records('mmogame_aa_avatars', null, 'id', '*', 0, $avatarcount);
            for ($i = 0; $i < $count; $i++) {
                $u = self::get_auser_from_kinduser($this->db, $this->get_id(), $kind, $user, true, $i);
                $this->login_user($u, true);
                $this->get_rgrade($u->id, true);
                $keys[] = $u->sessionkey;
                $sets[$i] = [];
                foreach ($icons as $icon) {
                    $sets[$i][$icon->id] = $icon->directory . '/' . $icon->filename;
                }
            }
        }
        $out = ['avatarids' => [], 'avatars' => [], 'sessionkeys' => [], 'numavatars' => [], 'current' => [],
            'colorpaletteids' => array_keys($palettes), 'colorpalettes' => array_values($palettes)];
        foreach ($sets as $i => $icons) {
            $u = self::get_auser_from_sessionkey($this->db, $keys[$i]);
            if (!$u || (int)$u->splitnum !== $i || (int)$u->mmogameid !== $this->get_id()) {
                throw new \moodle_exception('expired', 'mmogametype_hangman');
            }
            $grade = $this->get_avatar_info($u->id, true);
            $out['sessionkeys'][] = $this->token($u);
            $out['numavatars'][] = count($icons);
            $out['current'][] = (int)$grade->avatarid;
            foreach ($icons as $id => $file) {
                $out['avatarids'][] = (int)$id;
                $out['avatars'][] = $file;
            }
        }
        return $out;
    }

    /**
     * Bind a seat credential to the actor, mode, period and server-side session.
     *
     * @param stdClass $u Server-side player record.
     * @return string
     */
    private function token(stdClass $u): string {
        global $CFG;
        $data = implode('|', ['hangman', $this->get_id(), $this->get_numgame(), $this->get_mode(),
            $u->id, $u->splitnum, $u->sessionkey]);
        return hash_hmac('sha256', $data, $CFG->passwordsaltmain ?? $u->sessionkey);
    }

    /**
     * Resolve a seat credential and initialise its device and actor context.
     *
     * @param string $user Account identifier or device UUID.
     * @param int $slot Zero-based player slot.
     * @param string $token Seat credential.
     * @param string $device Browser identifier.
     */
    public function seat(string $user, int $slot, string $token, string $device): void {
        if (!\mod_mmogame\local\type_registry::mode($this->rgame)->accepts_seats($slot + 1)) {
            throw new \invalid_parameter_exception('Invalid Hangman seat');
        }
        $u = self::get_auser_from_kinduser($this->db, $this->get_id(), $this->rgame->kinduser, $user, false, $slot);
        if (!$u || $u->sessionexpires <= time() || !hash_equals($this->token($u), $token)) {
            throw new \moodle_exception('expired', 'mmogametype_hangman');
        }
        $this->rgrade = null;
        $this->auser = $u;
        $this->auserid = (int)$u->id;
        $this->devicehash = hash('sha256', $this->get_id() . ':' . $device);
    }

    /**
     * Apply the selected avatar and palette after checking their identifiers.
     *
     * @param int $avatarid Selected avatar.
     * @param int $paletteid Selected colour palette.
     */
    public function appearance(int $avatarid, int $paletteid): void {
        global $DB;
        if (
            !$DB->record_exists('mmogame_aa_avatars', ['id' => $avatarid]) ||
                !$DB->record_exists('mmogame_aa_colorpalettes', ['id' => $paletteid])
        ) {
            throw new \invalid_parameter_exception('Invalid avatar or palette');
        }
        $this->get_qbank()->update_grades(
            $this->auserid,
            0,
            0,
            ['avatarid' => $avatarid, 'colorpaletteid' => $paletteid, 'timemodified' => time()]
        );
    }

    /**
     * Accept a move for the current word and return the latest visible state.
     *
     * @param string $action Requested operation.
     * @param string $key Client attempt key.
     * @param string $letter Proposed letter.
     * @return array
     */
    public function move(string $action, string $key, string $letter): array {
        if ($this->get_state() === 0) {
            return ['state' => 'wait'];
        }
        $row = $this->current();
        if ($row && hash_equals($row->attemptkey, $key) && $this->get_state() === 1) {
            if ($action === 'next' && $row->timeanswer && $this->get_mode() !== 'step') {
                $row = $this->advance($row);
            } else if ($action === 'guess' && rules::guess($row, $letter)) {
                $this->save($row);
            }
        }
        $ret = ['state' => $row ? 'play' : ($this->get_state() === 2 ? 'wait' : 'empty')];
        $this->append_json($ret, $row);
        return $ret;
    }

    /**
     * Append only the fields visible to the current player.
     *
     * @param array $ret Response being built.
     * @param stdClass|null $attempt Active word, if available.
     * @param string $subcommand Optional legacy command.
     * @return stdClass|null
     */
    public function append_json(array &$ret, ?stdClass $attempt, string $subcommand = ''): ?stdClass {
        if ($attempt) {
            $closed = $this->get_mode() === 'step' && $this->get_state() === 2;
            $ret += rules::display($attempt, $this->get_mode() !== 'step' || $closed);
            $ret['closed'] = $closed;
            $grade = $this->get_rgrade($this->auserid, true);
            $ret['grade'] = (int)$grade->grade;
            $ret['rank'] = $this->get_rank($ret['grade'], 'grade');
            $ret['mastered'] = (int)$grade->countmastered;
        }
        return $attempt;
    }

    /**
     * Find or initialise the word for the current player.
     *
     * @return stdClass|null
     */
    protected function current(): ?stdClass {
        global $DB;
        $records = $DB->get_records_select(
            self::ATTEMPTS,
            'mmogameid = ? AND numgame = ? AND auserid = ? AND timestart > 0',
            [$this->get_id(), $this->get_numgame(), $this->auserid],
            'numattempt DESC',
            '*',
            0,
            1
        );
        return $records ? reset($records) : $this->advance(null);
    }

    /**
     * Open the next word, reserving a new batch if necessary.
     *
     * @param stdClass|null $last Previous word, if any.
     * @return stdClass|null
     */
    protected function advance(?stdClass $last): ?stdClass {
        global $DB;
        $next = $last ? $last->numattempt + 1 : 1;
        $where = $this->scope() + ['auserid' => $this->auserid, 'numattempt' => $next];
        $row = $DB->get_record(self::ATTEMPTS, $where);
        if (!$row) {
            $this->batch($next);
            $row = $DB->get_record(self::ATTEMPTS, $where);
        }
        if (!$row) {
            return null;
        }
        if (!$row->timestart) {
            $row->timestart = time();
            $DB->set_field(self::ATTEMPTS, 'timestart', $row->timestart, ['id' => $row->id]);
        }
        return $row;
    }

    /**
     * Resolve usable answers from the configured question bank.
     *
     * @return \stdClass[]
     */
    protected function word_pool(): array {
        return bank::words($this->rgame);
    }

    /**
     * Filter the selection result against eligible words and fill any missing slots.
     *
     * @param int $next Ordinal of the first new attempt.
     * @return \stdClass[]
     */
    protected function select_words(int $next): array {
        $pool = $this->word_pool();
        if (!$pool) {
            return [];
        }
        $ids = array_map(static fn($r) => $r->categoryid, $pool);
        $count = min(rules::BATCH, count($pool));
        $selected = $this->selection->get_queries($ids, $count, $next);
        $fallback = array_keys($pool);
        shuffle($fallback);
        $result = [];
        foreach (array_merge($selected, $fallback) as $id) {
            if (isset($pool[$id])) {
                $result[$id] = $pool[$id];
            }
            if (count($result) >= $count) {
                break;
            }
        }
        return array_values($result);
    }

    /**
     * Reserve the next group of words for the current player.
     *
     * @param int $next Ordinal of the first new attempt.
     */
    protected function batch(int $next): void {
        $this->insert_words($this->select_words($next), $next, 0);
    }

    /**
     * Snapshot the selected words to keep them stable during play.
     *
     * @param array $words Selected question snapshots.
     * @param int $next Ordinal of the first new attempt.
     * @param int $team Round or pair ID, zero in Alone.
     */
    protected function insert_words(array $words, int $next, int $team): void {
        foreach (array_values($words) as $offset => $word) {
            $this->db->insert_record(self::ATTEMPTS, $this->scope() + [
                'auserid' => $this->auserid, 'numattempt' => $next + $offset, 'numteam' => $team,
                'positionnum' => $offset + 1, 'batchsize' => count($words), 'attemptkey' => self::createkey(),
                'devicehash' => $this->get_mode() === 'aduel' ? $this->devicehash : '',
                'queryid' => $word->queryid, 'definition' => $word->definition, 'concept' => $word->concept,
                'lang' => $word->lang, 'letters' => '', 'timestart' => $offset ? 0 : time(),
            ]);
        }
    }

    /**
     * Record a move and apply scoring once on completion.
     *
     * @param stdClass $row Attempt state.
     */
    protected function save(stdClass $row): void {
        global $DB;
        $DB->update_record(self::ATTEMPTS, $row);
        if (!$row->timeanswer) {
            return;
        }
        $uid = (int)$row->auserid;
        $where = $this->scope() + ['auserid' => $uid, 'queryid' => $row->queryid, 'numteam' => null];
        $old = $DB->get_record('mmogame_aa_stats', $where);
        $correct = (bool)$row->iscorrect;
        $count = (int)($old->countused ?? 0) + 1;
        $right = (int)($old->countcorrect ?? 0) + (int)$correct;
        $previous = (int)($old->serialcorrects ?? 0);
        $stats = $where + [
            'countused' => $count, 'countcorrect' => $right, 'counterror' => $count - $right,
            'serialcorrects' => $correct ? $previous + 1 : 0, 'percent' => $right / $count,
            'timeerror' => $correct ? ($old->timeerror ?? 0) : time(),
            'nextattempt' => $row->numattempt + ($correct ? 10 : 5),
            'randkey' => random_int(1, 2147483647),
        ];
        if ($old) {
            $DB->update_record('mmogame_aa_stats', ['id' => $old->id] + $stats);
        } else {
            $DB->insert_record('mmogame_aa_stats', $stats);
        }
        $mastered = (int)$correct - (int)($previous > 0);
        $this->qbank->update_grades($uid, (int)$row->score, $mastered, ['timemodified' => time()]);
        if ($this->selection->can_update_heuristic()) {
            $this->selection->update_stats((int)$row->queryid, $correct);
        } else if ($this->get_mode() !== 'step' && $uid === $this->auserid) {
            $theta = $difficulty = null;
            $this->selection->update((int)$row->queryid, $correct, $theta, $difficulty);
            $this->rgrade = null;
        }
        $this->after_score($row);
        $this->rgrade = null;
    }

    /**
     * Apply mode-specific effects after scoring.
     *
     * @param stdClass $row Attempt state.
     */
    protected function after_score(stdClass $row): void {
    }

    /**
     * Apply a teacher action to the expected round.
     *
     * @param string $action Requested operation.
     * @param int $round Round shown to the teacher.
     */
    public function teacher(string $action, int $round): void {
        if ($action === 'pause' || $action === 'start') {
            $this->update_state($action === 'start' ? 1 : 0);
        }
    }
}
