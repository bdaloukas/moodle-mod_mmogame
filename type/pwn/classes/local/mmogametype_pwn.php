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

namespace mmogametype_pwn\local;

use mod_mmogame\local\mmogame;
use stdClass;

/**
 * PWN moves and period scores, serialized through the common activity lock.
 *
 * @package mmogametype_pwn
 * @copyright 2025 onwards Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogametype_pwn extends mmogame {
    /**
     * Name of the per-seat table.
     */
    public static function get_table_attempts(): string {
        return provider::TABLE;
    }

    /**
     * This type does not use the single-question serializer.
     * @param array $ret Output.
     * @param stdClass|null $attempt Attempt.
     * @param string $subcommand Command.
     */
    public function append_json(array &$ret, ?stdClass $attempt, string $subcommand = ''): ?stdClass {
        return null;
    }

    /**
     * Return a snapshot for a verified ordered station.
     * @param array $actors Parent session owners.
     * @param array $avatars Selected avatar identifiers on open.
     * @param array $request Validated request.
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
        $out = ['state' => $state, 'period' => $this->get_numgame(), 'tables' => [], 'feedback' => '', 'mode' => $mode];
        if ($action === 'open') {
            foreach ($actors as $seat => $actor) {
                $grade = $this->get_rgrade($actor->id, true);
                if (isset($avatars[$seat]) && (int)$grade->avatarid !== $avatars[$seat]) {
                    $DB->set_field('mmogame_aa_grades', 'avatarid', $avatars[$seat], ['id' => $grade->id]);
                }
            }
        }
        if ($action !== 'sync' && $state === 1) {
            $sets = $mode === 'split' ? array_map(static fn($i) => [$i], array_keys($actors)) : [array_keys($actors)];
            foreach ($sets as $seats) {
                if ($action === 'open' || in_array($request['seat'], $seats, true)) {
                    $out['tables'][] = $this->station($actors, $seats, $options, $request, $out['feedback']);
                }
            }
        }
        if ($mode === 'aduel') {
            $out['duel'] = duel::summary($this->scope($actors[0]->id));
        }
        [$grades, $ranks] = $this->get_selection()->compute_ranks(array_column($actors, 'id'));
        $out['grades'] = array_map('intval', $grades);
        $out['ranks'] = array_map('intval', $ranks);
        return $out;
    }

    /**
     * Limit records to the current period.
     * @param int $actor Participant ID.
     */
    private function scope(int $actor): array {
        return ['mmogameid' => $this->get_id(), 'numgame' => $this->get_numgame(), 'auserid' => $actor];
    }

    /**
     * Route moves to the correct well. A combined station owns one layout and one credential per seat.
     * @param array $actors Verified identities.
     * @param array $seats Station seats.
     * @param array $options Teacher rules.
     * @param array $request Action.
     * @param string $feedback Action outcome.
     */
    private function station(array $actors, array $seats, array $options, array $request, string &$feedback): array {
        global $DB;
        $rows = [];
        $leader = $seats[0];
        $action = $request['action'];
        foreach ($seats as $i) {
            $records = $DB->get_records(provider::TABLE, $this->scope($actors[$i]->id), 'numattempt DESC', '*', 0, 1);
            if ($row = reset($records)) {
                $rows[$i] = $row;
            }
        }
        if (!$rows && $action === 'open') {
            $rows = $this->create_round($actors, $seats, $options, 1);
        }
        if (
            count($rows) !== count($seats) || count(array_unique(array_column($rows, 'roundid'))) !== 1 ||
            count(array_unique(array_column($rows, 'numattempt'))) !== 1
        ) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
        $state = json_decode($rows[$leader]->layout, true, 16, JSON_THROW_ON_ERROR);
        if ($state['seats'] !== $seats || $state['mode'] !== $this->get_mode()) {
            throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
        }
        if ($action !== 'open') {
            $seat = $request['seat'];
            $current = $rows[$seat];
            if (!hash_equals($current->attemptkey, $request['attemptkey'])) {
                throw new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
            }
            if ((int)$current->revision !== $request['revision']) {
                $feedback = 'stale';
            } else if ($action === 'next') {
                if ($state['end'] === '' || $state['mode'] === 'classchallenge') {
                    throw new \invalid_parameter_exception('Round cannot restart');
                }
                $rows = $this->create_round($actors, $seats, $options, $state['round'] + 1);
                $state = json_decode($rows[$leader]->layout, true, 16, JSON_THROW_ON_ERROR);
            } else {
                $feedback = engine::commit($state, $seat, $request['column']);
                $rows[$leader]->layout = json_encode($state, JSON_THROW_ON_ERROR);
                foreach ($rows as $i => $row) {
                    if ($feedback !== 'waiting' || $i === $seat) {
                        $row->revision++;
                    }
                    if ($feedback === 'placed') {
                        $this->update_points($state, $row, $i);
                    }
                    if ($feedback !== 'waiting' || $i === $leader || $i === $seat) {
                        $DB->update_record(provider::TABLE, $row);
                    }
                }
            }
        }
        $users = [];
        foreach ($rows as $i => $row) {
            $users[] = ['seat' => $i, 'key' => $row->attemptkey, 'revision' => (int)$row->revision];
        }
        $table = engine::project($state) + ['users' => $users, 'leader' => $leader];
        if ($this->get_mode() === 'sprint') {
            $best = $DB->get_field_sql(
                'SELECT MIN(steps) FROM {mmogame_pwn_boards}
                  WHERE mmogameid = ? AND numgame = ? AND auserid = ? AND timeanswer > 0 AND lost = 0 AND grade >= ?',
                [$this->get_id(), $this->get_numgame(), $actors[$leader]->id, $state['goal']]
            );
            $table['best'] = (int)$best;
        }
        return $table;
    }

    /**
     * Persist only point deltas computed from server moves. No client score field exists.
     * @param array $state Board snapshot.
     * @param stdClass $row Individual round record.
     * @param int $seat Seat identifier.
     */
    private function update_points(array $state, stdClass $row, int $seat): void {
        global $DB;
        $before = (int)$row->grade;
        [$row->grade, $row->steps, $row->lost] = engine::result($state, $seat);
        $row->timeanswer = $state['end'] !== '' ? time() : 0;
        $delta = $row->grade - $before;
        if ($delta) {
            $grade = $this->get_rgrade((int)$row->auserid, true);
            $grade->grade = (int)$grade->grade + $delta;
            $DB->update_record('mmogame_aa_grades', (object)[
                'id' => $grade->id, 'grade' => $grade->grade, 'timemodified' => time(),
            ]);
        }
    }

    /**
     * Initialise exactly one private number stream per round.
     * @param array $actors Verified identities.
     * @param array $seats Ordered seat IDs.
     * @param array $options Activity options.
     * @param int $round One-based round number.
     */
    private function create_round(array $actors, array $seats, array $options, int $round): array {
        global $DB;
        $mode = $this->get_mode();
        $seed = $options['sequence'] ? 1 : random_int(1, 900000000);
        $roundid = 0;
        if ($mode === 'classchallenge' && !$options['sequence']) {
            $input = $this->get_id() . '/' . $this->get_numgame() . '/' . $this->rgame->course;
            $seed = hexdec(substr(hash('sha256', $input), 0, 7)) + 1;
        } else if ($mode === 'aduel') {
            [$seed, $roundid] = duel::take($this->scope($actors[$seats[0]]->id)) ?? [$seed, 0];
        }
        $state = engine::start($mode, $options, $seats, $seed, $round);
        $rows = [];
        foreach ($seats as $i) {
            $row = (object)($this->scope($actors[$i]->id) + [
                'numattempt' => $round, 'attemptkey' => self::createkey(), 'timestart' => time(),
                'layout' => $i === $seats[0] ? json_encode($state, JSON_THROW_ON_ERROR) : '{}',
                'revision' => 0, 'grade' => 0, 'timeanswer' => 0, 'lost' => 0, 'roundid' => $roundid, 'steps' => 0,
            ]);
            $row->id = $DB->insert_record(provider::TABLE, $row);
            if (!$roundid) {
                $row->roundid = $roundid = $row->id;
                $DB->set_field(provider::TABLE, 'roundid', $roundid, ['id' => $row->id]);
            }
            $rows[$i] = $row;
        }
        return $rows;
    }
}
