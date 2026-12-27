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

namespace mod_mmogame\local\mode;

use core\lock\lock_config;
use mod_mmogame\local\lifecycle\activity_deletion;
use mod_mmogame\local\type_registry;
use mod_mmogame\local\type_collaboration_provider;
use stdClass;

/**
 * Server-side persistence for collaborative rounds (not a public endpoint).
 *
 * @package mod_mmogame
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * The future controller must authenticate the session, resolve station membership,
 * select a question from the game's bank and supply its actual answer IDs. Never
 * forward arbitrary client IDs to create(), submit() or close_unresolved().
 * No grading, question selection, or client access is performed here.
 * @copyright 2026 Vasilis Daloukas
 */
final class mmogame_collaborative_store {
    /**
     * Database table for collaborative rounds.
     */
    public const ROUNDS = 'mmogame_am_coll_rounds';
    /**
     * Database table for collaborative round members.
     */
    public const MEMBERS = 'mmogame_am_coll_members';
    /**
     * Database table for collaborative round events.
     */
    public const EVENTS = 'mmogame_am_coll_events';
    /**
     * Database table for collaborative player profiles.
     */
    public const PROFILES = 'mmogame_am_coll_profiles';

    /**
     * Serialize operations in a single activity. Use short transactions only.
     *
     * @param int $gameid Activity instance identifier.
     * @param callable $fn Callback to execute.
     */
    private static function locked(int $gameid, callable $fn) {
        global $DB;
        if ($gameid <= 0) {
            throw new \InvalidArgumentException('Invalid game ID');
        }
        // Do not release our lock before an enclosing transaction commits.
        if ($DB->is_transaction_started()) {
            throw new \LogicException('Collaborative store requires its own transaction');
        }
        $factory = lock_config::get_lock_factory('mod_mmogame_collaboration');
        $lock = $factory->get_lock('game_' . $gameid, 10);
        if (!$lock) {
            throw new \RuntimeException('Collaborative activity is busy; retry');
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $result = $fn();
                $transaction->allow_commit();
                return $result;
            } catch (\Throwable $e) {
                $transaction->rollback($e); // Moodle rolls back and rethrows.
                throw $e;
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Ensure the round belongs to the current game epoch.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     */
    private static function game(int $gameid, int $numgame): stdClass {
        global $DB;
        $game = $DB->get_record('mmogame', ['id' => $gameid], '*', MUST_EXIST);
        if ((int)$game->numgame !== $numgame || self::protocol($game) === null) {
            throw new \LogicException('Game epoch or type mismatch');
        }
        return $game;
    }

    /**
     * Decode the stored collaborative round state.
     *
     * @param stdClass $record Stored round record.
     * @return array Operation result or validated data.
     */
    private static function state(stdClass $record): array {
        return json_decode($record->roundstate, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Validate a collaborative request key.
     *
     * @param string $key Request key to validate.
     * @return void
     */
    private static function key(string $key): void {
        if (!preg_match('/\A[a-z0-9_-]{1,64}\z/D', $key)) {
            throw new \InvalidArgumentException('Invalid key');
        }
    }

    /**
     * Idempotent creation for a server-defined group and round number.
     * Player IDs must belong to this activity; question/answer IDs come from
     * the trusted question-bank controller. Group key is not a credential.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     * @param string $groupkey Group identifier or key.
     * @param int $roundno Round number.
     * @param int $queryid Question query identifier.
     * @param array $players Player count or player data, as required by the operation.
     * @param array $answers Answer data or identifiers.
     * @param string $mode Game mode identifier.
     */
    public static function create(
        int $gameid,
        int $numgame,
        string $groupkey,
        int $roundno,
        int $queryid,
        array $players,
        array $answers,
        string $mode
    ): int {
        global $DB;
        self::key($groupkey);
        if ($roundno < 1 || $queryid < 1 || $numgame < 0) {
            throw new \InvalidArgumentException('Invalid round identifiers');
        }
        $initial = mmogame_collaborative_round::create($players, $answers, $mode);
        return self::locked($gameid, static function () use (
            $gameid,
            $numgame,
            $groupkey,
            $roundno,
            $queryid,
            $initial,
            $DB
): int {
            self::game($gameid, $numgame);
            foreach ($initial['players'] as $player) {
                if (!$DB->record_exists('mmogame_aa_users', ['id' => $player, 'mmogameid' => $gameid])) {
                    throw new \InvalidArgumentException('Player does not belong to this game');
                }
            }
            $scope = ['mmogameid' => $gameid, 'numgame' => $numgame,
                'groupkey' => $groupkey, 'roundno' => $roundno];
            $old = $DB->get_record(self::ROUNDS, $scope);
            if ($old) {
                $state = self::state($old);
                if (
                    (int)$old->queryid !== $queryid || $state['mode'] !== $initial['mode'] ||
                        $state['players'] !== $initial['players'] || $state['answers'] !== $initial['answers']
                ) {
                    throw new \LogicException('Round key already used for different content');
                }
                return (int)$old->id;
            }
            $now = time();
            $id = (int)$DB->insert_record(self::ROUNDS, (object)($scope + [
                'queryid' => $queryid, 'roundstate' => json_encode($initial, JSON_THROW_ON_ERROR),
                'timecreated' => $now, 'timemodified' => $now,
            ]));
            foreach ($initial['players'] as $slot => $player) {
                $DB->insert_record(self::MEMBERS, (object)['roundid' => $id,
                    'auserid' => $player, 'slotnum' => $slot]);
            }
            return $id;
        });
    }

    /**
     * Development-only bank-backed rounds. No changes to legacy attempts or gradebook.
     * First round is created by trusted server setup; subsequent rounds require a terminal predecessor.
     * Callers must authenticate the station before use. A repeated advance returns the same next round.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     * @param string $groupkey Group identifier or key.
     * @param array $players Player count or player data, as required by the operation.
     * @param string $mode Game mode identifier.
     * @param int $previous Previous value or state.
     */
    public static function next_bank_round(
        int $gameid,
        int $numgame,
        string $groupkey,
        array $players,
        string $mode,
        int $previous = 0
    ): int {
        global $DB;
        self::key($groupkey);
        return self::locked($gameid, static function () use (
            $gameid,
            $numgame,
            $groupkey,
            $players,
            $mode,
            $previous,
            $DB
): int {
            return self::next_bank_round_locked($gameid, $numgame, $groupkey, $players, $mode, $previous);
        });
    }

    /**
     * The caller must hold the game lock and transaction.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     * @param string $groupkey Group identifier or key.
     * @param array $players Player count or player data, as required by the operation.
     * @param string $mode Game mode identifier.
     * @param int $previous Previous value or state.
     */
    private static function next_bank_round_locked(
        int $gameid,
        int $numgame,
        string $groupkey,
        array $players,
        string $mode,
        int $previous
    ): int {
        global $DB;
        $game = self::game($gameid, $numgame);
        self::require_browser_game($game, $mode, $game->kinduser);
        $scope = ['mmogameid' => $gameid, 'numgame' => $numgame, 'groupkey' => $groupkey];
        $records = $DB->get_records(self::ROUNDS, $scope, 'roundno ASC');
        $used = [];
        $nextno = 1;
        if ($previous) {
            $prev = $records[$previous] ?? null;
            if (!$prev) {
                throw new \LogicException('Wrong predecessor');
            }
            $state = self::state($prev);
            if (
                !isset($state['question']) || $state['players'] !== $players || $state['mode'] !== $mode ||
                    !in_array($state['phase'], [mmogame_collaborative_round::AGREED,
                        mmogame_collaborative_round::CLOSED], true)
            ) {
                throw new \LogicException('Predecessor must be terminal and belong to this group');
            }
            $nextno = (int)$prev->roundno + 1;
        }
        foreach ($records as $record) {
            $state = self::state($record);
            if (!isset($state['question']) || $state['players'] !== $players || $state['mode'] !== $mode) {
                throw new \LogicException('Group already used for other content');
            }
            if ((int)$record->roundno === $nextno) {
                return (int)$record->id;
            }
            if ((int)$record->roundno > $nextno) {
                throw new \LogicException('Unexpected round order');
            }
            $used[] = (int)$record->queryid;
        }
        foreach ($players as $player) {
            if (!$DB->record_exists('mmogame_aa_users', ['id' => $player, 'mmogameid' => $gameid])) {
                throw new \InvalidArgumentException('Player does not belong to this game');
            }
        }
        $q = mmogame_collaborative_bank::next($game, $used);
        if ($q === null) {
            return 0;
        }
        $state = mmogame_collaborative_round::create($players, array_column($q['options'], 'id'), $mode);
        $state['question'] = $q;
        $now = time();
        $id = (int)$DB->insert_record(self::ROUNDS, (object)($scope + ['roundno' => $nextno,
            'queryid' => $q['entryid'], 'roundstate' => json_encode($state, JSON_THROW_ON_ERROR),
            'timecreated' => $now, 'timemodified' => $now]));
        foreach ($players as $slot => $player) {
            $DB->insert_record(self::MEMBERS, (object)['roundid' => $id, 'auserid' => $player, 'slotnum' => $slot]);
        }
        return $id;
    }

    /**
     * Browser development is limited to a deliberately dedicated activity.
     *
     * @param stdClass $game Activity record.
     */
    public static function require_dev_game(stdClass $game): void {
        if (
            !defined('MMOGAME_COLLABORATION_DEV') || !MMOGAME_COLLABORATION_DEV ||
                $game->name !== 'COLLABORATION API SELFTEST' || self::protocol($game) !== type_collaboration_provider::SPLIT_TEST ||
                $game->mode !== 'split' || $game->kinduser !== 'moodle' || (int)$game->enabled !== 1 ||
                (int)$game->numgame < 1
        ) {
            throw new \LogicException('Use dedicated development activity only');
        }
    }

    /**
     * Resolve an explicit opt-in to a known shared protocol; stored mode names alone are not authorization.
     *
     * @param stdClass $game Activity record.
     * @return string|null
     */
    public static function protocol(stdClass $game): ?string {
        try {
            $provider = type_registry::get((string)($game->type ?? ''));
        } catch (\moodle_exception $e) {
            return null;
        }
        if (!$provider instanceof type_collaboration_provider) {
            return null;
        }
        $protocol = $provider->collaboration_protocol($game);
        $expected = match ($game->mode ?? '') {
            mmogame_collaborative_round::MAJORITY, mmogame_collaborative_round::UNANIMITY => type_collaboration_provider::VOTING,
            'arguegraph' => type_collaboration_provider::ARGUEGRAPH,
            'split' => type_collaboration_provider::SPLIT_TEST,
            default => null,
        };
        return $protocol === $expected ? $protocol : null;
    }

    /**
     * Configured collaborative mode, independent of the test activity name.
     *
     * @param stdClass $game Activity record.
     * @return bool
     */
    public static function is_configured_game(stdClass $game): bool {
        return in_array(
            self::protocol($game),
            [type_collaboration_provider::VOTING, type_collaboration_provider::ARGUEGRAPH],
            true
        );
    }

    /**
     * Keep the explicit experimental opt-in until production lifecycle support is complete.
     *
     * @param stdClass $game Activity record.
     * @param string|null $mode Game mode identifier.
     * @param string $kind Participant identity kind.
     */
    public static function require_browser_game(stdClass $game, ?string $mode = null, string $kind = 'moodle'): void {
        if ($game->mode === 'arguegraph') {
            throw new \LogicException('Use ArgueGraph phase-one interface');
        }
        if (!self::is_configured_game($game)) {
            if ($kind !== 'moodle') {
                throw new \LogicException('Invalid development identity');
            }
            self::require_dev_game($game);
            return;
        }
        if (
            !defined('MMOGAME_COLLABORATION_DEV') || !MMOGAME_COLLABORATION_DEV ||
                $game->kinduser !== $kind || !in_array($kind, ['moodle', 'guid'], true) ||
                ($kind === 'guid' && (!defined('MMOGAME_COLLABORATION_GUID_DEV') || !MMOGAME_COLLABORATION_GUID_DEV)) ||
                (int)$game->enabled !== 1 || (int)$game->numgame < 1 ||
                $game->qbank !== 'moodlequestion' || ($mode !== null && $mode !== $game->mode)
        ) {
            throw new \LogicException('Invalid configured collaborative activity');
        }
    }

    /**
     * Start/resume one prototype session per station, mode, size and epoch.
     * Caller MUST validate Moodle context/capability or the isolated GUID PIN policy.
     * Never accept actor IDs or a station/group key from the browser.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     * @param int $userid Moodle user identifier.
     * @param int $count Expected or requested count.
     * @param string $mode Game mode identifier.
     * @param string $kind Participant identity kind.
     * @param string $credential Participant or station credential.
     */
    public static function start_browser_round(
        int $gameid,
        int $numgame,
        int $userid,
        int $count,
        string $mode,
        string $kind = 'moodle',
        string $credential = ''
    ): int {
        global $DB;
        if ($kind === 'moodle' && $userid <= 0) {
            throw new \InvalidArgumentException('Invalid user');
        }
        return self::locked($gameid, static function () use (
            $gameid,
            $numgame,
            $userid,
            $count,
            $mode,
            $kind,
            $credential,
            $DB
): int {
            $game = self::game($gameid, $numgame);
            self::require_browser_game($game, $mode, $kind);
            if (
                in_array($game->name, ['COLLABORATION ROSTER SELFTEST', 'COLLABORATION ARGUEGRAPH PHASE1 SELFTEST'], true) ||
                    $DB->record_exists(self::ARGROSTER, ['mmogameid' => $gameid])
            ) {
                throw new \LogicException('ArgueGraph roster fixture cannot start fixed-group gameplay');
            }
            if ($kind === 'guid') {
                if ($count !== 0) {
                    mmogame_collaborative_round::threshold($count, $mode);
                }
                $userid = self::guid_instance($gameid, $credential, $count !== 0);
                if (!$userid) {
                    return 0;
                }
            }
            $configured = self::is_configured_game($game);
            if ($configured) {
                // One group per station and epoch, not one group per selected size.
                $groupkey = self::station_key($kind, $userid);
                $records = $DB->get_records(self::ROUNDS, ['mmogameid' => $gameid, 'numgame' => $numgame,
                    'groupkey' => $groupkey], 'roundno DESC');
                if ($records) {
                    $latest = reset($records);
                    $state = self::state($latest);
                    $existingcount = count($state['players']);
                    if (
                        $state['mode'] !== $mode || !isset($state['question']) ||
                            $existingcount < 2 || $existingcount > 4 || ($count !== 0 && $count !== $existingcount)
                    ) {
                        throw new \LogicException('Station size or mode cannot change within a session');
                    }
                    return (int)$latest->id;
                }
                if ($count === 0) {
                    // Read-only automatic resume: never create a group on page load.
                    return 0;
                }
            } else {
                $groupkey = 'browser_u' . $userid . '_' . $mode . '_' . $count;
            }
            mmogame_collaborative_round::threshold($count, $mode);
            self::key($groupkey);
            // Do not mix the prototype with the existing gameplay or gradebook.
            if (
                $DB->record_exists('mmogame_aa_grades', ['mmogameid' => $gameid]) ||
                    type_registry::get($game->type)->has_activity_data($gameid)
            ) {
                throw new \LogicException('Use a dedicated activity without legacy attempts or grades');
            }
            $players = [];
            for ($slot = 0; $slot < $count; ++$slot) {
                $scope = ['mmogameid' => $gameid, 'kind' => self::actor_kind($kind), 'instanceid' => $userid, 'splitnum' => $slot];
                $old = $DB->get_record('mmogame_aa_users', $scope);
                if ($old) {
                    // Prototype actors have an intentionally expired legacy session key.
                    if ((int)$old->sessionexpires !== 0) {
                        throw new \LogicException('Existing legacy player; use a fresh development activity');
                    }
                    $players[] = (int)$old->id;
                } else {
                    $players[] = (int)$DB->insert_record('mmogame_aa_users', (object)($scope + [
                        'lastlogin' => time(), 'lastip' => '', 'sessionkey' => bin2hex(random_bytes(32)),
                        'sessionexpires' => 0, 'hashcompute' => '',
                    ]));
                }
            }
            $records = $DB->get_records(self::ROUNDS, ['mmogameid' => $gameid, 'numgame' => $numgame,
                'groupkey' => $groupkey], 'roundno DESC');
            if ($records) {
                $latest = reset($records);
                $state = self::state($latest);
                if ($state['players'] !== $players || $state['mode'] !== $mode || !isset($state['question'])) {
                    throw new \LogicException('Station session does not match');
                }
                return (int)$latest->id;
            }
            $id = self::next_bank_round_locked($gameid, $numgame, $groupkey, $players, $mode, 0);
            if (!$id) {
                // Roll back newly allocated players if there is no eligible question.
                throw new \LogicException('No eligible question');
            }
            return $id;
        });
    }

    /**
     * Separate namespaces keep legacy GUID and Moodle actors isolated.
     *
     * @param string $kind Participant identity kind.
     */
    public static function actor_kind(string $kind): string {
        if (!in_array($kind, ['moodle', 'guid'], true)) {
            throw new \InvalidArgumentException('Invalid identity kind');
        }
        return $kind === 'guid' ? 'collabguid' : 'moodle';
    }

    /**
     * Build a station identity key from its participant kind and ID.
     *
     * @param string $kind Participant identity kind.
     * @param int $id Participant identity identifier.
     * @return string The resulting string.
     */
    public static function station_key(string $kind, int $id): string {
        return (self::actor_kind($kind) === 'collabguid' ? 'station_g' : 'station_u') . $id;
    }

    /**
     * Hash a high entropy browser credential, scoped to this game, into the existing 50-char GUID column.
     * Creation is only called from the locked start operation. No raw bearer secret is persisted.
     *
     * @param int $gameid Activity instance identifier.
     * @param string $credential Participant or station credential.
     * @param bool $create Whether to create a missing record.
     */
    public static function guid_instance(int $gameid, string $credential, bool $create = false): int {
        global $DB;
        if ($gameid <= 0 || !preg_match('/\A[0-9a-f]{64}\z/D', $credential)) {
            throw new \InvalidArgumentException('Invalid station credential');
        }
        $key = 'cg_' . rtrim(strtr(
            base64_encode(hash('sha256', 'mmogame-collab:' . $gameid . ':' . $credential, true)),
            '+/',
            '-_'
        ), '=');
        $row = $DB->get_record('mmogame_aa_users_guid', ['guid' => $key]);
        if ($row) {
            return (int)$row->id;
        }
        if (!$create) {
            return 0;
        }
        return (int)$DB->insert_record('mmogame_aa_users_guid', (object)['guid' => $key, 'lastlogin' => time()]);
    }

    /**
     * Database table for ArgueGraph rosters.
     */
    public const ARGROSTER = 'mmogame_am_arg_roster';

    /**
     * Internal ArgueGraph infrastructure only: no web endpoint or student capability is added.
     * The special existing-mode fixture is allowed exclusively from the CLI selftest.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     */
    private static function roster_game(int $gameid, int $epoch): stdClass {
        global $DB;
        $game = self::game($gameid, $epoch);
        $fixture = defined('CLI_SCRIPT') && CLI_SCRIPT && $game->mode === 'majority' &&
            in_array($game->name, ['COLLABORATION ROSTER SELFTEST', 'COLLABORATION ARGUEGRAPH PHASE1 SELFTEST'], true);
        if (
            !defined('MMOGAME_COLLABORATION_DEV') || !MMOGAME_COLLABORATION_DEV ||
                (!$fixture && $game->mode !== 'arguegraph') || (int)$game->enabled !== 1 || $epoch < 1 ||
                $game->qbank !== 'moodlequestion' || !in_array($game->kinduser, ['guid', 'moodle'], true) ||
                ($game->kinduser === 'guid' && (!defined('MMOGAME_COLLABORATION_GUID_DEV') || !MMOGAME_COLLABORATION_GUID_DEV))
        ) {
            throw new \LogicException('ArgueGraph roster is not enabled for this activity');
        }
        if (
            $DB->record_exists(self::ROUNDS, ['mmogameid' => $gameid]) ||
                $DB->record_exists('mmogame_aa_grades', ['mmogameid' => $gameid]) ||
                type_registry::get($game->type)->has_activity_data($gameid)
        ) {
            throw new \LogicException('Cannot mix fixed-group or legacy gameplay with ArgueGraph roster');
        }
        return $game;
    }

    /**
     * Caller must have authenticated this identity, including PIN/site policy for GUID.
     * Raw GUID credentials are resolved here and never stored in the roster.
     *
     * @param stdClass $game Activity record.
     * @param int|string $identity Participant identity.
     * @param bool $create Whether to create a missing record.
     */
    private static function roster_station(stdClass $game, int|string $identity, bool $create = false): int {
        global $DB;
        if ($game->kinduser === 'guid') {
            if (!is_string($identity)) {
                throw new \InvalidArgumentException('Invalid GUID station');
            }
            $id = self::guid_instance((int)$game->id, $identity, $create);
        } else {
            if (
                !is_int($identity) || $identity <= 0 || !$DB->record_exists(
                    'user',
                    ['id' => $identity, 'deleted' => 0, 'suspended' => 0]
                )
            ) {
                throw new \InvalidArgumentException('Invalid Moodle station');
            }
            $id = $identity;
        }
        if (!$id) {
            throw new \LogicException('Unknown station');
        }
        return $id;
    }

    /**
     * Load the stored roster or initialise its default state.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @return array Operation result or validated data.
     */
    private static function roster_record(int $gameid, int $epoch): array {
        global $DB;
        $row = $DB->get_record(self::ARGROSTER, ['mmogameid' => $gameid, 'numgame' => $epoch]);
        $state = $row ? json_decode($row->rosterstate, true, 512, JSON_THROW_ON_ERROR) : [
            'revision' => 0, 'phase' => 'enrolling', 'origin' => [], 'current' => [],
            'initial' => [], 'solution' => null,
        ];
        return [$row, $state];
    }

    /**
     * Persist the roster state by inserting or updating its record.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param \stdClass|false $row Existing roster record or false when absent.
     * @param array $state Current game or round state.
     * @return void
     */
    private static function roster_write(int $gameid, int $epoch, $row, array $state): void {
        global $DB;
        $data = ['rosterstate' => json_encode($state, JSON_THROW_ON_ERROR), 'timemodified' => time()];
        if ($row) {
            $DB->update_record(self::ARGROSTER, (object)(['id' => $row->id] + $data));
        } else {
            $DB->insert_record(self::ARGROSTER, (object)(['mmogameid' => $gameid, 'numgame' => $epoch] + $data));
        }
    }

    /**
     * Register a trusted station once, with two stable logical actor IDs. No public dispatcher.
     * The legacy instanceid/splitnum are immutable origin information, not current seat authority.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int|string $identity Participant identity.
     * @param bool $phase1 Initial-phase state.
     */
    public static function roster_enrol(int $gameid, int $epoch, int|string $identity, bool $phase1 = false): array {
        global $DB;
        return self::locked($gameid, static function () use ($gameid, $epoch, $identity, $phase1, $DB): array {
            $game = self::roster_game($gameid, $epoch);
            [$row, $state] = self::roster_record($gameid, $epoch);
            if ($phase1) {
                self::phase1_game($game);
                self::phase1_require($state);
            } else if (isset($state['phase1']) || $game->name === 'COLLABORATION ARGUEGRAPH PHASE1 SELFTEST') {
                throw new \LogicException('Use phase-one enrolment');
            }
            // No station/actor creation after freeze; allow known stations to resume via roster_view instead.
            if ($state['phase'] !== 'enrolling') {
                throw new \LogicException('Enrolment closed');
            }
            $station = self::roster_station($game, $identity, true);
            foreach ($state['origin'] as $pair) {
                if ($pair['station'] === $station) {
                    return $phase1 ? self::phase1_projection($state, $station, !empty($game->specificfeedback)) : $state;
                }
            }
            if (count($state['origin']) >= ($phase1 ? $state['phase1']['stations'] : mmogame_arguegraph_roster::MAX_STATIONS)) {
                throw new \LogicException('Roster capacity reached');
            }
            $kind = $game->kinduser === 'guid' ? 'arguegraph_g' : 'arguegraph_u';
            // A station from a prior session must not reuse its old logical actors.
            // Known current stations returned above; new sessions require a fresh browser credential.
            if (
                $phase1 && $game->kinduser === 'guid' && $epoch > 1 &&
                    $DB->record_exists('mmogame_aa_users', ['mmogameid' => $gameid, 'kind' => $kind, 'instanceid' => $station])
            ) {
                throw new \LogicException('Prior session station; reload the current session');
            }
            $actors = [];
            for ($slot = 0; $slot < 2; ++$slot) {
                $scope = ['mmogameid' => $gameid, 'kind' => $kind, 'instanceid' => $station, 'splitnum' => $slot];
                $old = $DB->get_record('mmogame_aa_users', $scope);
                if ($old && (int)$old->sessionexpires !== 0) {
                    throw new \LogicException('Unexpected legacy identity');
                }
                $actors[] = $old ? (int)$old->id : (int)$DB->insert_record('mmogame_aa_users', (object)($scope + [
                    'lastlogin' => time(), 'lastip' => '', 'sessionkey' => bin2hex(random_bytes(32)),
                    'sessionexpires' => 0, 'hashcompute' => '',
                ]));
            }
            $state['origin'][] = ['station' => $station, 'actors' => $actors];
            $state['current'] = $state['origin'];
            ++$state['revision'];
            self::roster_write($gameid, $epoch, $row, $state);
            // Legacy result is trusted server only.
            return $phase1 ? self::phase1_projection($state, $station, !empty($game->specificfeedback)) : $state;
        });
    }

    /**
     * Teacher-side transition: the caller must enforce the teacher's capability and context.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $revision Current state revision.
     */
    public static function roster_freeze(int $gameid, int $epoch, int $revision): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $revision): array {
            self::roster_game($gameid, $epoch);
            [$row, $state] = self::roster_record($gameid, $epoch);
            if (
                isset($state['phase1']) || $state['phase'] !== 'enrolling' || $state['revision'] !== $revision
                || count($state['origin']) < 2
            ) {
                throw new \LogicException('Cannot freeze incomplete or stale roster');
            }
            $state['phase'] = 'initial';
            ++$state['revision'];
            self::roster_write($gameid, $epoch, $row, $state);
            return $state;
        });
    }

    /**
     * Teacher-side atomic transition, after all initial vectors have been verified against the shared bank.
     * No partial reassignment and no mutation of original actors, profiles or old round/event records.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $revision Current state revision.
     * @param array $responses Participant response data.
     * @param string $strategy Matching or selection strategy identifier.
     */
    public static function roster_match(
        int $gameid,
        int $epoch,
        int $revision,
        array $responses,
        string $strategy = mmogame_arguegraph_matching::MIN_MOVES
    ): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $revision, $responses, $strategy): array {
            self::roster_game($gameid, $epoch);
            [$row, $state] = self::roster_record($gameid, $epoch);
            if (isset($state['phase1']) || $state['phase'] !== 'initial' || $state['revision'] !== $revision) {
                throw new \LogicException('Cannot match stale or already matched roster');
            }
            $matched = mmogame_arguegraph_roster::match($state['origin'], $responses, $strategy);
            $state['current'] = $matched['current'];
            $state['solution'] = $matched['solution'];
            $state['initial'] = $responses;
            $state['phase'] = 'matched';
            ++$state['revision'];
            self::roster_write($gameid, $epoch, $row, $state);
            return $state;
        });
    }

    /**
     * Internal resolution of CURRENT seats using trusted authenticated station identity.
     * Never accept a client-supplied actor or authorize an old seat by its origin fields.
     * Callers must not use this result to authorize a later write outside the same lock.
     * No answers, foreign seats, raw credentials or session keys are returned.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int|string $identity Participant identity.
     * @param int|null $revision Current state revision.
     */
    public static function roster_view(int $gameid, int $epoch, int|string $identity, ?int $revision = null): array {
        global $DB;
        return self::locked($gameid, static function () use ($gameid, $epoch, $identity, $revision, $DB): array {
            $game = self::roster_game($gameid, $epoch);
            $station = self::roster_station($game, $identity);
            [, $state] = self::roster_record($gameid, $epoch);
            if ($revision !== null && $state['revision'] !== $revision) {
                throw new \LogicException('Stale seat assignment');
            }
            $actors = mmogame_arguegraph_roster::actors($state['current'], $station);
            $profiles = [];
            foreach ($actors as $actor) {
                $kind = $game->kinduser === 'guid' ? 'arguegraph_g' : 'arguegraph_u';
                if (
                    !$DB->record_exists('mmogame_aa_users', ['id' => $actor, 'mmogameid' => $gameid,
                        'kind' => $kind, 'sessionexpires' => 0])
                ) {
                    throw new \LogicException('Assigned actor no longer exists');
                }
                $p = $DB->get_record(self::PROFILES, ['mmogameid' => $gameid, 'numgame' => $epoch, 'auserid' => $actor]);
                $profiles[] = $p ? ['nickname' => (string)$p->nickname, 'avatar' => (int)$p->avatar,
                    'palette' => (int)$p->palette] : null;
            }
            return ['revision' => $state['revision'], 'phase' => $state['phase'], 'actors' => $actors, 'profiles' => $profiles];
        });
    }

    /**
     * Internal first-phase teacher API. Caller must authenticate and authorize the teacher.
     * Configure once, before enrolment, from the actual bank, not a client-provided snapshot.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $stations Station data or requested station count.
     * @param int $questions Question data or requested question count.
     * @param string $strategy Matching or selection strategy identifier.
     */
    public static function phase1_configure(
        int $gameid,
        int $epoch,
        int $stations,
        int $questions,
        string $strategy = mmogame_arguegraph_matching::MIN_MOVES
    ): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $stations, $questions, $strategy): array {
            $game = self::roster_game($gameid, $epoch);
            self::phase1_game($game);
            [$row, $state] = self::roster_record($gameid, $epoch);
            if (
                $row || $stations < 2 || $stations > mmogame_arguegraph_roster::MAX_STATIONS ||
                    $questions < 0 || $questions > 100 || !in_array(
                        $strategy,
                        [mmogame_arguegraph_matching::MAX_DISAGREEMENT, mmogame_arguegraph_matching::MIN_MOVES],
                        true
                    )
            ) {
                throw new \LogicException('Invalid or already configured ArgueGraph phase');
            }
            $bank = [];
            $used = [];
            for ($i = 0; $i < ($questions === 0 ? 100 : $questions); ++$i) {
                $q = mmogame_collaborative_bank::next($game, $used);
                if (!$q) {
                    if ($questions === 0 && $bank) {
                        break;
                    }
                    throw new \LogicException('Insufficient eligible questions in configured bank');
                }
                if ($questions === 0 && $bank && strlen(json_encode([...$bank, $q], JSON_THROW_ON_ERROR)) > 1000000) {
                    break;
                }
                $bank[] = $q;
                $used[] = $q['entryid'];
            }
            if (strlen(json_encode($bank, JSON_THROW_ON_ERROR)) > 1000000) {
                throw new \LogicException('ArgueGraph bank snapshot too large');
            }
            $state['phase1'] = ['stations' => $stations, 'strategy' => $strategy, 'bank' => $bank];
            if ($questions === 0) {
                $state['phase1']['flexible'] = true;
            }
            ++$state['revision'];
            self::roster_write($gameid, $epoch, $row, $state);
            return self::phase1_summary($state);
        });
    }

    /**
     * Dedicated CLI fixture only, in addition to the future actual ArgueGraph mode.
     *
     * @param stdClass $game Activity record.
     */
    private static function phase1_game(stdClass $game): void {
        if (
            $game->mode !== 'arguegraph' && !(defined('CLI_SCRIPT') && CLI_SCRIPT &&
                $game->mode === 'majority' && $game->name === 'COLLABORATION ARGUEGRAPH PHASE1 SELFTEST')
        ) {
            throw new \LogicException('Not an ArgueGraph phase-one activity');
        }
    }

    /**
     * Require an existing phase-one configuration.
     *
     * @param array $state Current game or round state.
     * @return void
     */
    private static function phase1_require(array $state): void {
        if (!isset($state['phase1'])) {
            throw new \LogicException('Configure phase one first');
        }
    }

    /**
     * Only aggregate progress and station numbers, never initial choices, correct IDs or credentials.
     *
     * @param array $state Current game or round state.
     */
    private static function phase1_summary(array $state): array {
        self::phase1_require($state);
        $config = $state['phase1'];
        $count = count($config['bank']);
        $stations = [];
        $complete = 0;
        $answers = 0;
        foreach ($state['origin'] as $index => $pair) {
            $progress = [];
            foreach ($pair['actors'] as $actor) {
                $n = count($state['initial'][$actor] ?? []);
                $progress[] = $n;
                $answers += $n;
                $complete += (int)($n === $count);
            }
            $stations[] = ['number' => $index + 1, 'answered' => $progress];
        }
        $result = ['phase' => $state['phase'], 'revision' => $state['revision'],
            'expectedstations' => $config['stations'], 'enrolledstations' => count($stations),
            'questions' => $count, 'strategy' => $config['strategy'], 'completedplayers' => $complete,
            'answered' => $answers, 'expectedanswers' => 2 * $config['stations'] * $count,
            'stations' => $stations];
        if (!empty($config['flexible'])) {
            $result['flexible'] = true;
            $result['canmatch'] = $state['phase'] === 'initial' &&
                (bool)array_filter($stations, static fn($s) => $s['answered'][0] > 0) &&
                (bool)array_filter($stations, static fn($s) => $s['answered'][1] > 0);
        }
        if ($state['phase'] === 'initial_cancelled') {
            $result['termination'] = $state['termination'];
        }
        if (in_array($state['phase'], ['matched', 'relocated'], true) || mmogame_arguegraph_phase2::started($state)) {
            $result['matching'] = ['total_disagreement' => $state['solution']['total_disagreement'],
                'moves' => $state['solution']['moves']];
            if (isset($state['solution']['total_correct_gap'])) {
                $result['matching']['total_correct_gap'] = $state['solution']['total_correct_gap'];
            }
            $result['relocation'] = self::relocation_summary($state);
        }
        if (mmogame_arguegraph_phase2::started($state)) {
            $result['phase2'] = mmogame_arguegraph_phase2::summary($state);
        }
        return $result;
    }

    /**
     * Number of history records per page.
     */
    public const HISTORY_PAGE_SIZE = 10;

    /**
     * Teacher-only read model. The authenticated page must enforce the module context and capabilities.
     * Do not use historical epochs with any of the station or mutation methods.
     * Only persisted metadata is returned: no identities, bank content, answers or recovery secrets.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $page Requested page number.
     */
    public static function arguegraph_history(int $gameid, int $epoch, int $page = 0): array {
        global $DB;
        return self::locked($gameid, static function () use ($gameid, $epoch, $page, $DB): array {
            $game = self::roster_game($gameid, $epoch);
            mmogame_arguegraph_browser::require_game($game);
            $where = ['mmogameid' => $gameid];
            $total = (int)$DB->count_records(self::ARGROSTER, $where);
            $lastpage = $total ? intdiv($total - 1, self::HISTORY_PAGE_SIZE) : 0;
            if ($page < 0 || $page > $lastpage) {
                throw new \LogicException('Invalid history page');
            }
            $rows = $DB->get_records(
                self::ARGROSTER,
                $where,
                'numgame DESC',
                'id, numgame, rosterstate, timemodified',
                $page * self::HISTORY_PAGE_SIZE,
                self::HISTORY_PAGE_SIZE
            );
            $out = ['currentepoch' => $epoch, 'currentsaved' => $DB->record_exists(
                self::ARGROSTER,
                $where + ['numgame' => $epoch]
            ), 'total' => $total, 'page' => $page, 'lastpage' => $lastpage, 'sessions' => []];
            foreach ($rows as $row) {
                $state = json_decode($row->rosterstate, true, 512, JSON_THROW_ON_ERROR);
                $number = (int)$row->numgame;
                if (
                    $number < 1 || !is_array($state) || !in_array(
                        $state['phase'] ?? '',
                        ['enrolling', 'initial', 'matched', 'relocated', 'collaborative', 'collaborative_complete',
                        'initial_cancelled'],
                        true
                    )
                ) {
                    throw new \LogicException('Invalid stored session');
                }
                $session = ['epoch' => $number, 'timemodified' => (int)$row->timemodified,
                    'phase' => 'unconfigured', 'stations' => null, 'enrolled' => null, 'questions' => null,
                    'answered' => null, 'expectedanswers' => null, 'teacherstopped' => false, 'unresolved' => null];
                if (isset($state['phase1'])) {
                    $summary = self::phase1_summary($state);
                    $session['phase'] = $summary['phase'];
                    $session['stations'] = (int)$summary['expectedstations'];
                    $session['enrolled'] = (int)$summary['enrolledstations'];
                    $session['questions'] = (int)$summary['questions'];
                    $session['answered'] = (int)$summary['answered'];
                    $session['expectedanswers'] = (int)$summary['expectedanswers'];
                    if (isset($summary['phase2'])) {
                        $session['teacherstopped'] = (bool)$summary['phase2']['teacherstopped'];
                        $session['unresolved'] = (int)$summary['phase2']['unresolved'];
                    }
                }
                $out['sessions'][] = $session;
            }
            return $out;
        });
    }

    /**
     * Advance only a terminal current ArgueGraph session. Caller owns teacher authorization.
     * Preserve every old row, including frozen questions, responses, profiles and GUID mappings.
     * An unsaved new period cannot be advanced again until configured and closed.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $revision Current state revision.
     */
    public static function arguegraph_restart(int $gameid, int $epoch, int $revision): array {
        global $DB;
        return self::locked($gameid, static function () use ($gameid, $epoch, $revision, $DB): array {
            $game = self::roster_game($gameid, $epoch);
            mmogame_arguegraph_browser::require_game($game);
            [$row, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            if (
                !$row || $state['revision'] !== $revision || !in_array(
                    $state['phase'],
                    ['collaborative_complete', 'initial_cancelled'],
                    true
                ) || $epoch >= 2147483647
            ) {
                throw new \LogicException('Cannot restart an active, stale or exhausted session');
            }
            // Validate terminal data before moving the current pointer.
            if ($state['phase'] === 'collaborative_complete') {
                mmogame_arguegraph_scoring::calculate($state);
            } else {
                mmogame_arguegraph_csv::initial_data($state);
            }
            $latest = $DB->get_records(self::ARGROSTER, ['mmogameid' => $gameid], 'numgame DESC', 'id, numgame', 0, 1);
            if (
                !$latest || (int)reset($latest)->numgame !== $epoch ||
                    $DB->record_exists(self::PROFILES, ['mmogameid' => $gameid, 'numgame' => $epoch + 1])
            ) {
                throw new \LogicException('Conflicting stored session');
            }
            $DB->update_record('mmogame', (object)['id' => $gameid, 'numgame' => $epoch + 1]);
            return ['previousepoch' => $epoch, 'epoch' => $epoch + 1, 'phase' => 'unconfigured'];
        });
    }

    /**
     * Internal teacher progress. Do not expose this method as an unauthenticated endpoint.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     */
    public static function phase1_teacher(int $gameid, int $epoch): array {
        return self::locked($gameid, static function () use ($gameid, $epoch): array {
            self::phase1_game(self::roster_game($gameid, $epoch));
            [, $state] = self::roster_record($gameid, $epoch);
            return self::phase1_summary($state);
        });
    }

    /**
     * Resolve immutable origin seats during phase one. No authority over incoming players yet.
     *
     * @param array $state Current game or round state.
     * @param int $station Station number.
     */
    private static function phase1_origin(array $state, int $station): array {
        $actors = mmogame_arguegraph_roster::actors($state['origin'], $station);
        foreach ($state['origin'] as $index => $pair) {
            if ($pair['station'] === $station) {
                return [$index + 1, $actors];
            }
        }
        throw new \LogicException('Unknown station');
    }

    /**
     * Learner-safe projection: two local slots, each with its next unanswered question only.
     *
     * @param array $state Current game or round state.
     * @param int $station Station number.
     * @param bool $feedback Whether specific explanations are enabled.
     */
    private static function phase1_projection(array $state, int $station, bool $feedback = false): array {
        self::phase1_require($state);
        [$number, $actors] = self::phase1_origin($state, $station);
        if (($state['phase'] === 'relocated' || mmogame_arguegraph_phase2::started($state))) {
            $actors = mmogame_arguegraph_roster::actors($state['current'], $station);
        }
        $bank = $state['phase1']['bank'];
        $slots = [];
        foreach ($actors as $index => $actor) {
            $answered = count($state['initial'][$actor] ?? []);
            $question = null;
            if ($state['phase'] === 'initial' && isset($bank[$answered])) {
                $q = $bank[$answered];
                $question = ['entryid' => $q['entryid'], 'text' => $q['text'], 'options' => $q['options']];
            }
            $slots[] = ['slot' => $index, 'answered' => $answered, 'question' => $question];
        }
        $out = ['phase' => $state['phase'], 'station' => $number, 'questions' => count($bank), 'slots' => $slots];
        if (!empty($state['phase1']['flexible'])) {
            $out['flexible'] = true;
        }
        if (mmogame_arguegraph_phase2::started($state)) {
            $out['phase2'] = mmogame_arguegraph_phase2::project($state, $station, $feedback);
        }
        return $out;
    }

    /**
     * Internal station API: caller has checked Moodle identity or GUID PIN/site policy.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int|string $identity Participant identity.
     */
    public static function phase1_view(int $gameid, int $epoch, int|string $identity): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $identity): array {
            $game = self::roster_game($gameid, $epoch);
            self::phase1_game($game);
            [, $state] = self::roster_record($gameid, $epoch);
            return self::phase1_projection($state, self::roster_station($game, $identity), !empty($game->specificfeedback));
        });
    }

    /**
     * Freeze exactly the configured number of stations. Stale teacher requests cannot start play.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $revision Current state revision.
     */
    public static function phase1_freeze(int $gameid, int $epoch, int $revision): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $revision): array {
            self::phase1_game(self::roster_game($gameid, $epoch));
            [$row, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            if (
                $state['phase'] !== 'enrolling' || $state['revision'] !== $revision ||
                    count($state['origin']) !== $state['phase1']['stations']
            ) {
                throw new \LogicException('Cannot start incomplete or stale phase');
            }
            $state['phase'] = 'initial';
            ++$state['revision'];
            if (!empty($state['phase1']['flexible'])) {
                $state['phase1']['startrevision'] = $state['revision'];
            }
            self::roster_write($gameid, $epoch, $row, $state);
            return self::phase1_summary($state);
        });
    }

    /**
     * Each actor answers in snapshot order. Same-answer retry is idempotent; no answer changes.
     * No client actor IDs, question text, grades or response vectors are accepted.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int|string $identity Participant identity.
     * @param int $slot Player slot number.
     * @param int $entryid Question or response entry identifier.
     * @param int $answerid Answer identifier.
     */
    public static function phase1_vote(
        int $gameid,
        int $epoch,
        int|string $identity,
        int $slot,
        int $entryid,
        int $answerid
    ): array {
        global $DB;
        return self::locked($gameid, static function () use ($gameid, $epoch, $identity, $slot, $entryid, $answerid, $DB): array {
            $game = self::roster_game($gameid, $epoch);
            self::phase1_game($game);
            [$row, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            if ($state['phase'] !== 'initial' || !in_array($slot, [0, 1], true)) {
                throw new \LogicException('Initial voting is not available');
            }
            $station = self::roster_station($game, $identity);
            [, $actors] = self::phase1_origin($state, $station);
            $actor = $actors[$slot];
            $kind = $game->kinduser === 'guid' ? 'arguegraph_g' : 'arguegraph_u';
            if (
                !$DB->record_exists('mmogame_aa_users', ['id' => $actor, 'mmogameid' => $gameid,
                    'kind' => $kind, 'instanceid' => $station, 'splitnum' => $slot, 'sessionexpires' => 0])
            ) {
                throw new \LogicException('Invalid origin actor');
            }
            $votes = $state['initial'][$actor] ?? [];
            if (isset($votes[$entryid])) {
                if ($votes[$entryid] !== $answerid) {
                    throw new \LogicException('Initial answer is immutable');
                }
                return self::phase1_projection($state, $station, !empty($game->specificfeedback));
            }
            $q = $state['phase1']['bank'][count($votes)] ?? null;
            if (!$q || $q['entryid'] !== $entryid || !in_array($answerid, array_column($q['options'], 'id'), true)) {
                throw new \InvalidArgumentException('Answer does not belong to the next snapshot question');
            }
            $state['initial'][$actor][$entryid] = $answerid;
            ++$state['revision'];
            self::roster_write($gameid, $epoch, $row, $state);
            return self::phase1_projection($state, $station, !empty($game->specificfeedback));
        });
    }

    /**
     * Atomically close voting and match persisted responses. No client-supplied vectors.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $revision Current state revision.
     */
    public static function phase1_match(int $gameid, int $epoch, int $revision): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $revision): array {
            self::phase1_game(self::roster_game($gameid, $epoch));
            [$row, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            $summary = self::phase1_summary($state);
            $flexible = !empty($state['phase1']['flexible']);
            $revisionok = $flexible ? ($revision >= ($state['phase1']['startrevision'] ?? PHP_INT_MAX) &&
                $revision <= $state['revision']) : $state['revision'] === $revision;
            if (
                $state['phase'] !== 'initial' || !$revisionok ||
                    ($flexible ? !$summary['canmatch'] : $summary['completedplayers'] !== 2 * $state['phase1']['stations'])
            ) {
                throw new \LogicException('Cannot match incomplete or stale phase');
            }
            $keys = array_column($state['phase1']['bank'], 'entryid');
            if ($flexible) {
                foreach ($state['origin'] as $pair) {
                    foreach ($pair['actors'] as $actor) {
                        $state['initial'][$actor] ??= [];
                    }
                }
            }
            foreach ($state['initial'] as $vector) {
                if (array_keys($vector) !== ($flexible ? array_slice($keys, 0, count($vector)) : $keys)) {
                    throw new \LogicException('Invalid stored vector order');
                }
                foreach ($state['phase1']['bank'] as $q) {
                    if ($flexible && !array_key_exists($q['entryid'], $vector)) {
                        continue;
                    }
                    if (!in_array($vector[$q['entryid']], array_column($q['options'], 'id'), true)) {
                        throw new \LogicException('Invalid stored answer ID');
                    }
                }
            }
            $matched = mmogame_arguegraph_roster::match(
                $state['origin'],
                $state['initial'],
                $state['phase1']['strategy'],
                $flexible,
                array_column($state['phase1']['bank'], 'correctid', 'entryid')
            );
            $state['current'] = $matched['current'];
            $state['solution'] = $matched['solution'];
            $state['phase'] = 'matched';
            ++$state['revision'];
            self::roster_write($gameid, $epoch, $row, $state);
            return self::phase1_summary($state);
        });
    }

    /**
     * Read or replace a configured station's appearance atomically, independent of scores.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     * @param int $roundid Collaborative round identifier.
     * @param int $userid Moodle user identifier.
     * @param array $actors Participant actor identifiers.
     * @param array|null $input Input to validate or process.
     * @param string $expected Expected value or structure.
     * @param string $kind Participant identity kind.
     */
    public static function profiles(
        int $gameid,
        int $numgame,
        int $roundid,
        int $userid,
        array $actors,
        ?array $input = null,
        string $expected = '',
        string $kind = 'moodle'
    ): array {
        global $DB;
        return self::locked($gameid, static function () use (
            $gameid,
            $numgame,
            $roundid,
            $userid,
            $actors,
            $input,
            $expected,
            $kind,
            $DB
): array {
            $game = self::game($gameid, $numgame);
            self::require_browser_game($game, null, $kind);
            $record = self::record($gameid, $numgame, $roundid);
            $state = self::state($record);
            if (
                !self::is_configured_game($game) || $record->groupkey !== self::station_key($kind, $userid) ||
                    $state['players'] !== $actors || $state['mode'] !== $game->mode ||
                    count($actors) < 2 || count($actors) > 4
            ) {
                throw new \LogicException('Invalid profile scope');
            }
            return self::profile_rows($gameid, $numgame, $actors, $input, $expected, self::actor_kind($kind), $userid);
        });
    }

    /**
     * Shared profile storage; caller holds game lock and has validated origin actors.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     * @param array $actors Participant actor identifiers.
     * @param array|null $input Input to validate or process.
     * @param string $expected Expected value or structure.
     * @param string $actorkind Participant identity kind.
     * @param int $station Station number.
     */
    private static function profile_rows(
        int $gameid,
        int $numgame,
        array $actors,
        ?array $input,
        string $expected,
        string $actorkind,
        int $station
    ): array {
        global $DB;
        $scope = ['mmogameid' => $gameid, 'numgame' => $numgame];
        $rows = [];
        $current = [];
        $any = false;
        foreach ($actors as $slot => $actor) {
            if (
                !$DB->record_exists('mmogame_aa_users', ['id' => $actor, 'mmogameid' => $gameid,
                    'kind' => $actorkind, 'instanceid' => $station, 'splitnum' => $slot, 'sessionexpires' => 0])
            ) {
                throw new \LogicException('Invalid profile actor');
            }
            $row = $DB->get_record(self::PROFILES, $scope + ['auserid' => $actor]);
            $rows[] = $row;
            $any = $any || (bool)$row;
            $current[] = ['nickname' => (string)($row->nickname ?? ''), 'avatar' => (int)($row->avatar ?? 0),
                'palette' => (int)($row->palette ?? 0)];
        }
        if (!$any) {
            $current = [];
        }
        $token = mmogame_collaborative_profiles::token($current);
        if ($input === null) {
            return ['status' => 'ok', 'token' => $token, 'profiles' => $current];
        }
        $new = mmogame_collaborative_profiles::validate($input, count($actors), mmogame_collaborative_catalog::load());
        if (!hash_equals($token, $expected)) {
            return ['status' => 'conflict', 'token' => $token, 'profiles' => $current];
        }
        foreach ($actors as $slot => $actor) {
            $values = (object)($scope + ['auserid' => $actor] + $new[$slot]);
            $values->nickname = $values->nickname === '' ? null : $values->nickname;
            if ($rows[$slot]) {
                $values->id = $rows[$slot]->id;
                $DB->update_record(self::PROFILES, $values);
            } else {
                $DB->insert_record(self::PROFILES, $values);
            }
        }
        return ['status' => 'ok', 'token' => mmogame_collaborative_profiles::token($new), 'profiles' => $new];
    }

    /**
     * Issue a one-use, ten-minute station recovery code. Trusted teacher caller only.
     * Keep the existing credential valid until the replacement browser redeems the code.
     * Store only its digest in this period's roster, never the clear code.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $revision Current state revision.
     * @param int $number Number used by the operation.
     */
    public static function recovery_issue(int $gameid, int $epoch, int $revision, int $number): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $revision, $number): array {
            $game = self::roster_game($gameid, $epoch);
            mmogame_arguegraph_browser::require_game($game);
            [$row, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            if ($state['revision'] !== $revision || !isset($state['origin'][$number - 1])) {
                throw new \LogicException('Unknown station or stale revision');
            }
            $station = (int)$state['origin'][$number - 1]['station'];
            self::recovery_station($gameid, $station, $state['origin'][$number - 1]['actors']);
            $code = bin2hex(random_bytes(16));
            $expires = time() + 600;
            $state['recovery'][$station] = ['digest' => hash('sha256', $code), 'expires' => $expires];
            ++$state['revision'];
            self::roster_write($gameid, $epoch, $row, $state);
            return ['station' => $number, 'code' => $code, 'expires' => $expires];
        });
    }

    /**
     * Verify that the stable physical station and immutable origin actors still exist.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $station Station number.
     * @param array $actors Participant actor identifiers.
     */
    private static function recovery_station(int $gameid, int $station, array $actors): \stdClass {
        global $DB;
        $row = $DB->get_record('mmogame_aa_users_guid', ['id' => $station], '*', MUST_EXIST);
        if (!preg_match('/\Acg_[A-Za-z0-9_-]{43}\z/D', $row->guid) || count($actors) !== 2) {
            throw new \LogicException('Invalid station');
        }
        foreach ($actors as $slot => $actor) {
            if (
                !$DB->record_exists('mmogame_aa_users', ['id' => $actor, 'mmogameid' => $gameid,
                    'kind' => 'arguegraph_g', 'instanceid' => $station, 'splitnum' => $slot, 'sessionexpires' => 0])
            ) {
                throw new \LogicException('Invalid origin actor');
            }
        }
        return $row;
    }

    /**
     * PIN/site policy checked by GUID endpoint; code is an additional high-entropy secret.
     * Replace only the credential, under the same lock as votes and profiles.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param string $credential Participant or station credential.
     * @param string $code Access or recovery code.
     */
    public static function recovery_redeem(int $gameid, int $epoch, string $credential, string $code): array {
        global $DB;
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $code)) {
            throw new \LogicException('Invalid recovery');
        }
        return self::locked($gameid, static function () use ($gameid, $epoch, $credential, $code, $DB): array {
            $game = self::roster_game($gameid, $epoch);
            mmogame_arguegraph_browser::require_game($game);
            [$row, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            if (self::guid_instance($gameid, $credential)) {
                throw new \LogicException('Browser already has an identity');
            }
            $digest = hash('sha256', $code);
            $found = null;
            foreach ($state['origin'] as $index => $pair) {
                $pending = $state['recovery'][$pair['station']] ?? null;
                if ($pending && $pending['expires'] > time() && hash_equals($pending['digest'], $digest)) {
                    $found = $index;
                }
            }
            if ($found === null) {
                throw new \LogicException('Invalid recovery');
            }
            $pair = $state['origin'][$found];
            $station = (int)$pair['station'];
            self::recovery_station($gameid, $station, $pair['actors']);
            $hash = 'cg_' . rtrim(strtr(
                base64_encode(hash('sha256', 'mmogame-collab:' . $gameid . ':' . $credential, true)),
                '+/',
                '-_'
            ), '=');
            $DB->update_record('mmogame_aa_users_guid', (object)['id' => $station, 'guid' => $hash]);
            if (self::guid_instance($gameid, $credential) !== $station) {
                throw new \LogicException('Recovery verification failed');
            }
            unset($state['recovery'][$station]);
            if (!$state['recovery']) {
                unset($state['recovery']);
            }
            ++$state['revision'];
            self::roster_write($gameid, $epoch, $row, $state);
            return ['station' => $found + 1];
        });
    }

    /**
     * Browser status; no bank, answer keys, actor IDs or raw station IDs are exposed.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param string $identity Participant identity.
     * @param bool $teacher Teacher operation data.
     */
    public static function phase1_browser(int $gameid, int $epoch, string $identity, bool $teacher = false): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $identity, $teacher): array {
            $game = self::roster_game($gameid, $epoch);
            self::phase1_game($game);
            [, $state] = self::roster_record($gameid, $epoch);
            if (!isset($state['phase1'])) {
                return ['phase' => 'unconfigured'];
            }
            if ($teacher) {
                $out = self::phase1_summary($state);
                if (in_array($state['phase'], ['matched', 'relocated'], true) || mmogame_arguegraph_phase2::started($state)) {
                    $out['destinations'] = self::phase1_destinations($state);
                }
                return $out;
            }
            $station = self::guid_instance($gameid, $identity);
            if (!$station || !in_array($station, array_column($state['origin'], 'station'), true)) {
                return ['phase' => 'unregistered', 'enrolopen' => $state['phase'] === 'enrolling' &&
                    count($state['origin']) < $state['phase1']['stations']];
            }
            $out = self::phase1_projection($state, $station, !empty($game->specificfeedback));
            if (in_array($state['phase'], ['matched', 'relocated'], true) || mmogame_arguegraph_phase2::started($state)) {
                $out = self::relocation_projection($state, $station, $out);
            }
            return $out;
        });
    }

    /**
     * Station-only feedback, resolved under the same game lock as voting and roster changes.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param string $identity Participant identity.
     */
    public static function phase2_feedback(int $gameid, int $epoch, string $identity): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $identity): array {
            $game = self::roster_game($gameid, $epoch);
            self::phase1_game($game);
            [, $state] = self::roster_record($gameid, $epoch);
            if ($state['phase'] !== mmogame_arguegraph_phase2::COMPLETE) {
                throw new \LogicException('Feedback is not available before all pairs finish');
            }
            $station = self::roster_station($game, $identity);
            [$number] = self::phase1_origin($state, $station);
            return mmogame_arguegraph_scoring::station_feedback($state, $number, !empty($game->specificfeedback));
        });
    }

    /**
     * Terminal-session report only. Never pass the selected epoch to a station or mutation method.
     * Caller must authenticate and authorize the activity context. Read the current pointer under the lock.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $selected Selected item or items.
     * @param bool $includeresponses Whether to include individual responses.
     */
    public static function arguegraph_results(int $gameid, int $selected, bool $includeresponses = false): array {
        global $DB;
        return self::locked($gameid, static function () use ($gameid, $selected, $includeresponses, $DB): array {
            $game = $DB->get_record('mmogame', ['id' => $gameid], '*', MUST_EXIST);
            mmogame_arguegraph_browser::require_game($game);
            $current = (int)$game->numgame;
            self::roster_game($gameid, $current);
            if ($selected < 1 || $selected > $current) {
                throw new \LogicException('Invalid report period');
            }
            [$row, $state] = self::roster_record($gameid, $selected);
            if (!$row || !isset($state['phase1'])) {
                throw new \LogicException('No saved session');
            }
            $data = match ($state['phase']) {
                'collaborative_complete' => mmogame_arguegraph_scoring::calculate($state, $includeresponses),
                'initial_cancelled' => mmogame_arguegraph_csv::initial_data($state),
                default => throw new \LogicException('Session is not terminal'),
            };
            return ['epoch' => $selected, 'currentepoch' => $current, 'phase' => $state['phase'], 'data' => $data];
        });
    }

    /**
     * Internal history projection for future backup integration. No public dispatcher or writes.
     * All rosters are read under one activity lock. By default the current state is omitted.
     * Report transport may include a current terminal roster of a disabled activity.
     * Not a full user-data backup. The caller must enforce backup authorization.
     *
     * @param int $gameid Activity instance identifier.
     * @param bool $includecurrent Include a terminal current session for report transport.
     */
    public static function arguegraph_archive_history(int $gameid, bool $includecurrent = false): array {
        global $DB;
        return self::locked($gameid, static function () use ($gameid, $DB, $includecurrent): array {
            $game = $DB->get_record('mmogame', ['id' => $gameid], '*', MUST_EXIST);
            return self::arguegraph_archive_history_locked($game, $includecurrent);
        });
    }

    /**
     * Validate terminal ArgueGraph state before whole-context erasure, without acquiring a second lock.
     * The lifecycle caller must already hold the activity lock and transaction. No authorization or writes here.
     *
     * @param stdClass $game Stored activity.
     */
    public static function assert_arguegraph_context_erasure(stdClass $game): void {
        global $DB;
        if (!$DB->is_transaction_started()) {
            throw new \LogicException('ArgueGraph context review requires the parent transaction');
        }
        self::arguegraph_archive_history_locked($game, true);
        $scope = ['mmogameid' => (int)$game->id];
        foreach ($DB->get_records(self::PROFILES, $scope, 'id ASC', 'id,auserid,numgame') as $profile) {
            if (
                (int)$profile->numgame < 1 || (int)$profile->numgame > (int)$game->numgame ||
                !$DB->record_exists('mmogame_aa_users', $scope + ['id' => $profile->auserid, 'kind' => 'arguegraph_g'])
            ) {
                throw new \LogicException('Unattributed ArgueGraph profile');
            }
        }
    }

    /**
     * Project terminal history while the caller owns the activity lock and transaction.
     *
     * @param stdClass $game Stored activity.
     * @param bool $includecurrent Include a terminal current session.
     * @return array Validated report projection.
     */
    private static function arguegraph_archive_history_locked(stdClass $game, bool $includecurrent): array {
        global $DB;
        $gameid = (int)$game->id;
        $archive = \mod_mmogame\local\backup\arguegraph_history::class;
        $current = (int)$game->numgame;
        if (
            self::protocol($game) !== type_collaboration_provider::ARGUEGRAPH || $game->qbank !== 'moodlequestion' ||
                $game->kinduser !== 'guid' || $current < 1
        ) {
            throw new \LogicException('Unsupported history archive activity');
        }
        $scope = ['mmogameid' => $gameid];
        if ($includecurrent) {
            self::assert_report_transport_scope($game);
        }
        if ($DB->count_records(self::ARGROSTER, $scope) > $archive::MAX_SESSIONS + 1) {
            throw new \LogicException('Too many saved sessions for archive');
        }
        $sessions = [];
        $omitted = false;
        $bytes = 0;
        // Fetch only identifiers first to avoid holding many large JSON rows simultaneously.
        foreach ($DB->get_records(self::ARGROSTER, $scope, 'numgame DESC', 'id,numgame') as $ref) {
            $epoch = (int)$ref->numgame;
            if ($epoch < 1 || $epoch > $current || isset($sessions[$epoch])) {
                throw new \LogicException('Invalid history epoch');
            }
            if ($epoch === $current && !$includecurrent) {
                if ($omitted) {
                    throw new \LogicException('Duplicate current epoch');
                }
                $omitted = true;
                continue;
            }
            $row = $DB->get_record(self::ARGROSTER, $scope + ['id' => (int)$ref->id, 'numgame' => $epoch], '*', MUST_EXIST);
            if (strlen($row->rosterstate) > $archive::MAX_BYTES) {
                throw new \LogicException('Oversized saved session');
            }
            try {
                $state = json_decode($row->rosterstate, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($state)) {
                    throw new \LogicException('Invalid saved session');
                }
                $session = $archive::project($state, $epoch);
            } catch (\JsonException | \LogicException | \TypeError $e) {
                // Do not disclose raw saved state or identifiers in the exception message.
                throw new \LogicException('Unsupported historical session');
            }
            foreach ($state['origin'] as $pair) {
                foreach ($pair['actors'] as $slot => $actor) {
                    if (
                        !$DB->record_exists('mmogame_aa_users', $scope + ['id' => $actor, 'kind' => 'arguegraph_g',
                            'instanceid' => $pair['station'], 'splitnum' => $slot])
                    ) {
                        throw new \LogicException('Historical actor scope mismatch');
                    }
                }
            }
            $bytes += strlen(json_encode($session, JSON_THROW_ON_ERROR));
            if ($bytes > $archive::MAX_BYTES || count($sessions) >= $archive::MAX_SESSIONS) {
                throw new \LogicException('History archive size limit exceeded');
            }
            $sessions[$epoch] = $session;
        }
        ksort($sessions, SORT_NUMERIC);
        return ['format' => $archive::FORMAT, 'kind' => 'arguegraph_historical_reports', 'current_session_omitted' => $omitted,
            'sessions' => array_values($sessions)];
    }

    /**
     * Fail closed on mixed gameplay data before projecting a report-only transport.
     * The caller holds the activity lock. No identity or profile records are exported.
     *
     * @param stdClass $game Stored activity.
     */
    private static function assert_report_transport_scope(stdClass $game): void {
        global $DB;
        if ((int)$game->enabled !== 0 || !empty($game->deletioninprogress)) {
            throw new \LogicException('Report transport requires a disabled activity');
        }
        $gameid = (int)$game->id;
        $scope = ['mmogameid' => $gameid];
        activity_deletion::assert_activity_boundary($gameid);
        type_registry::assert_data_boundary($game);
        $allowed = [self::ARGROSTER, self::PROFILES, 'mmogame_aa_users', 'mmogame_aa_states'];
        foreach (array_diff(array_merge(activity_deletion::DIRECT, activity_deletion::PARENTS), $allowed) as $table) {
            if ($DB->record_exists($table, $scope)) {
                throw new \LogicException('Mixed gameplay requires report transport review');
            }
        }
        if (type_registry::get($game->type)->has_activity_data($gameid)) {
            throw new \LogicException('Type-owned gameplay requires report transport review');
        }
        foreach ($DB->get_records('mmogame_aa_states', $scope, 'id ASC', 'id,info,param1') as $state) {
            if ((string)$state->info !== '' || (int)$state->param1 !== 0) {
                throw new \LogicException('Opaque gameplay state requires report transport review');
            }
        }
        foreach ($DB->get_records('mmogame_aa_users', $scope, 'id ASC', 'id,kind,splitnum') as $actor) {
            if ($actor->kind !== 'arguegraph_g' || !in_array((int)$actor->splitnum, [0, 1], true)) {
                throw new \LogicException('Mixed identity history requires report transport review');
            }
        }
    }

    /**
     * Permanently remove only an explicitly selected terminal historical roster and its epoch profiles.
     * Identity rows intentionally remain: they have no epoch and block reuse of prior GUIDs.
     * Caller must enforce teacher authorization and explicit confirmation. No current pointer change.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $selected Selected item or items.
     * @param int $expectedcurrent Expected current value.
     */
    public static function arguegraph_delete_session(int $gameid, int $selected, int $expectedcurrent): array {
        global $DB;
        return self::locked($gameid, static function () use ($gameid, $selected, $expectedcurrent, $DB): array {
            $game = self::roster_game($gameid, $expectedcurrent);
            mmogame_arguegraph_browser::require_game($game);
            if ($selected < 1 || $selected >= $expectedcurrent) {
                throw new \LogicException('Only previous terminal sessions may be deleted');
            }
            [$row, $state] = self::roster_record($gameid, $selected);
            if (!$row || !isset($state['phase1'])) {
                throw new \LogicException('No saved session');
            }
            // Fail closed on nonterminal or inconsistent snapshots.
            if ($state['phase'] === 'collaborative_complete') {
                mmogame_arguegraph_scoring::calculate($state);
            } else if ($state['phase'] === 'initial_cancelled') {
                mmogame_arguegraph_csv::initial_data($state);
            } else {
                throw new \LogicException('Session is not terminal');
            }
            $scope = ['mmogameid' => $gameid, 'numgame' => $selected];
            $DB->delete_records(self::PROFILES, $scope);
            $DB->delete_records(self::ARGROSTER, $scope);
            if ($DB->record_exists(self::PROFILES, $scope) || $DB->record_exists(self::ARGROSTER, $scope)) {
                throw new \RuntimeException('Incomplete session deletion');
            }
            return ['epoch' => $selected, 'currentepoch' => $expectedcurrent];
        });
    }

    /**
     * Read-only teacher results. The authenticated page/dispatcher is responsible for capability checks.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param bool $includeresponses Whether to include individual responses.
     */
    public static function phase2_scores(int $gameid, int $epoch, bool $includeresponses = false): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $includeresponses): array {
            self::phase1_game(self::roster_game($gameid, $epoch));
            [, $state] = self::roster_record($gameid, $epoch);
            return mmogame_arguegraph_scoring::calculate($state, $includeresponses);
        });
    }

    /**
     * Public station numbers only; no raw actor IDs, answers or credentials.
     *
     * @param array $state Current game or round state.
     */
    private static function relocation_summary(array $state): array {
        $confirmed = [];
        foreach ($state['origin'] as $i => $pair) {
            $confirmed[] = !empty($state['relocation']['confirmed'][$pair['station']]);
        }
        return ['confirmed' => $confirmed, 'count' => count(array_filter($confirmed)),
            'expected' => count($confirmed), 'released' => ($state['phase'] === 'relocated'
                || mmogame_arguegraph_phase2::started($state))];
    }

    /**
     * Local station instructions. The right player arriving here originated at incomingfrom.
     *
     * @param array $state Current game or round state.
     * @param int $station Station number.
     * @param array $out Output data to update.
     */
    private static function relocation_projection(array $state, int $station, array $out): array {
        $number = $out['station'];
        $out['destination'] = self::phase1_destinations($state)[$number - 1];
        $out['incomingfrom'] = $state['solution']['right_for_left'][$number - 1] + 1;
        $out['confirmed'] = !empty($state['relocation']['confirmed'][$station]);
        return $out;
    }

    /**
     * A station can confirm or withdraw ONLY its own physical seating acknowledgement.
     * This is a supervised acknowledgement, not proof of an individual's identity.
     * No supplied actor IDs or target stations are trusted. Matching is immutable in this epoch.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param string $identity Participant identity.
     * @param bool $confirmed Whether the operation was confirmed.
     */
    public static function relocation_confirm(int $gameid, int $epoch, string $identity, bool $confirmed): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $identity, $confirmed): array {
            $game = self::roster_game($gameid, $epoch);
            self::phase1_game($game);
            [$row, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            if ($state['phase'] !== 'matched') {
                throw new \LogicException('Relocation confirmation is closed');
            }
            $station = self::roster_station($game, $identity);
            $out = self::phase1_projection($state, $station, !empty($game->specificfeedback)); // Also checks enrolled origin.
            if (!empty($state['relocation']['confirmed'][$station]) !== $confirmed) {
                if ($confirmed) {
                    $state['relocation']['confirmed'][$station] = true;
                } else {
                    unset($state['relocation']['confirmed'][$station]);
                }
                ++$state['revision'];
                self::roster_write($gameid, $epoch, $row, $state);
            }
            return self::relocation_projection($state, $station, $out);
        });
    }

    /**
     * Teacher verifies actual seating in person, after every station acknowledged.
     * Only the trusted teacher dispatcher may call this transition. No phase-two voting yet.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $revision Current state revision.
     */
    public static function relocation_release(int $gameid, int $epoch, int $revision): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $revision): array {
            self::phase1_game(self::roster_game($gameid, $epoch));
            [$row, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            if ($state['phase'] !== 'matched' || $state['revision'] !== $revision) {
                throw new \LogicException('Relocation not matched or stale teacher revision');
            }
            $summary = self::relocation_summary($state);
            if ($summary['count'] !== $summary['expected']) {
                throw new \LogicException('All stations must acknowledge seating');
            }
            $state['phase'] = 'relocated';
            ++$state['revision'];
            self::roster_write($gameid, $epoch, $row, $state);
            return self::phase1_summary($state);
        });
    }

    /**
     * Only the teacher may start the second phase after supervised seating release.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $revision Current state revision.
     */
    public static function phase2_start(int $gameid, int $epoch, int $revision): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $revision): array {
            $game = self::roster_game($gameid, $epoch);
            self::phase1_game($game);
            [$row, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            if ($state['revision'] !== $revision || $state['phase'] !== 'relocated') {
                throw new \LogicException('Stale teacher revision or unavailable collaboration');
            }
            $pool = mmogame_arguegraph_practice::pool($game, $state);
            $state = mmogame_arguegraph_phase2::start($state, $pool, $game->selection ?: 'heuristic');
            self::roster_write($gameid, $epoch, $row, $state);
            return self::phase1_summary($state);
        });
    }

    /**
     * Teacher-only action; caller enforces manage capability and sesskey.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $revision Current state revision.
     * @param int $number Number used by the operation.
     * @param int $entryid Question or response entry identifier.
     */
    public static function phase2_close(int $gameid, int $epoch, int $revision, int $number, int $entryid): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $revision, $number, $entryid): array {
            self::phase1_game(self::roster_game($gameid, $epoch));
            [$row, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            if ($state['revision'] !== $revision || !isset($state['origin'][$number - 1])) {
                throw new \LogicException('Stale teacher revision or invalid station');
            }
            $station = $state['origin'][$number - 1]['station'];
            $next = mmogame_arguegraph_phase2::close_unresolved($state, $station, $entryid);
            self::roster_write($gameid, $epoch, $row, $next);
            return self::phase1_summary($next);
        });
    }

    /**
     * Cancel before collaboration. Preserve all enrolled actors and every submitted initial response.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $revision Current state revision.
     * @param string $reason Reason for the operation.
     */
    public static function phase1_abort(int $gameid, int $epoch, int $revision, string $reason): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $revision, $reason): array {
            self::phase1_game(self::roster_game($gameid, $epoch));
            [$row, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            if (
                $state['revision'] !== $revision || !in_array(
                    $state['phase'],
                    ['enrolling', 'initial', 'matched', 'relocated'],
                    true
                ) ||
                    !in_array($reason, ['time', 'withdrawal', 'other'], true)
            ) {
                throw new \LogicException('Cannot cancel stale or unavailable initial phase');
            }
            $state['termination'] = ['phase' => $state['phase'], 'reason' => $reason];
            $state['phase'] = 'initial_cancelled';
            ++$state['revision'];
            self::roster_write($gameid, $epoch, $row, $state);
            return self::phase1_summary($state);
        });
    }

    /**
     * Teacher-only read of cancelled initial data; never return raw IDs or answer keys.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     */
    public static function phase1_partial(int $gameid, int $epoch): array {
        return self::locked($gameid, static function () use ($gameid, $epoch): array {
            self::phase1_game(self::roster_game($gameid, $epoch));
            [, $state] = self::roster_record($gameid, $epoch);
            return mmogame_arguegraph_csv::initial_data($state);
        });
    }

    /**
     * Close only an affected current pair, preserving already achieved agreements.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $revision Current state revision.
     * @param int $number Number used by the operation.
     * @param int $seat Player seat number.
     */
    public static function phase2_withdraw(int $gameid, int $epoch, int $revision, int $number, int $seat): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $revision, $number, $seat): array {
            self::phase1_game(self::roster_game($gameid, $epoch));
            [$row, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            if ($state['revision'] !== $revision || !isset($state['origin'][$number - 1])) {
                throw new \LogicException('Stale teacher revision or invalid station');
            }
            $station = $state['origin'][$number - 1]['station'];
            $next = mmogame_arguegraph_phase2::withdraw($state, $station, $seat);
            self::roster_write($gameid, $epoch, $row, $next);
            return self::phase1_summary($next);
        });
    }

    /**
     * Stop the entire active collaborative phase under the same lock as votes.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $revision Observed state revision.
     * @param bool $latest Whether to stop the latest state of the same active epoch.
     */
    public static function phase2_stop(int $gameid, int $epoch, int $revision, bool $latest = false): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $revision, $latest): array {
            self::phase1_game(self::roster_game($gameid, $epoch));
            [$row, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            if ($revision < 0 || $revision > $state['revision'] || (!$latest && $state['revision'] !== $revision)) {
                throw new \LogicException('Stale teacher revision');
            }
            if ($latest && $state['phase'] === mmogame_arguegraph_phase2::COMPLETE) {
                return self::phase1_summary($state);
            }
            $next = mmogame_arguegraph_phase2::stop($state);
            self::roster_write($gameid, $epoch, $row, $next);
            return self::phase1_summary($next);
        });
    }

    /**
     * Resolve authenticated destination and logical actors under the game lock.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param string $identity Participant identity.
     * @param int $slot Player slot number.
     * @param int $entryid Question or response entry identifier.
     * @param int $attempt Attempt data.
     * @param int $choice Selected answer.
     */
    public static function phase2_vote(
        int $gameid,
        int $epoch,
        string $identity,
        int $slot,
        int $entryid,
        int $attempt,
        int $choice
    ): array {
        return self::locked($gameid, static function () use (
            $gameid,
            $epoch,
            $identity,
            $slot,
            $entryid,
            $attempt,
            $choice
): array {
            $game = self::roster_game($gameid, $epoch);
            self::phase1_game($game);
            [$row, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            $station = self::roster_station($game, $identity);
            // Validate both current actors against their immutable origin records, as for profile reads.
            if (!mmogame_arguegraph_phase2::started($state)) {
                throw new \LogicException('Phase two unavailable');
            }
            self::relocated_profiles($gameid, $epoch, $state, $station);
            $next = mmogame_arguegraph_phase2::vote(
                $state,
                $station,
                $slot,
                $entryid,
                $attempt,
                $choice,
                !empty($game->specificfeedback)
            );
            if ($next !== $state) {
                self::roster_write($gameid, $epoch, $row, $next);
            }
            return self::relocation_projection(
                $next,
                $station,
                self::phase1_projection($next, $station, !empty($game->specificfeedback))
            );
        });
    }

    /**
     * Read ONLY the two currently assigned profiles after teacher release.
     * Validate every actor against its immutable origin record, not the physical destination.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param array $state Current game or round state.
     * @param int $station Station number.
     */
    private static function relocated_profiles(int $gameid, int $epoch, array $state, int $station): array {
        $actors = mmogame_arguegraph_roster::actors($state['current'], $station);
        $profiles = [];
        foreach ($actors as $actor) {
            $found = false;
            foreach ($state['origin'] as $pair) {
                $slot = array_search($actor, $pair['actors'], true);
                if ($slot !== false) {
                    $result = self::profile_rows($gameid, $epoch, $pair['actors'], null, '', 'arguegraph_g', $pair['station']);
                    $profiles[] = $result['profiles'][$slot] ?? ['nickname' => '', 'avatar' => 0, 'palette' => 0];
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                throw new \LogicException('Invalid current actor');
            }
        }
        return ['status' => 'ok', 'token' => mmogame_collaborative_profiles::token($profiles), 'profiles' => $profiles];
    }

    /**
     * Index of destination station for every origin right player, using public station numbers only.
     *
     * @param array $state Current game or round state.
     */
    private static function phase1_destinations(array $state): array {
        $dest = [];
        foreach ($state['solution']['right_for_left'] as $left => $right) {
            $dest[$right] = $left + 1;
        }
        ksort($dest);
        return array_values($dest);
    }

    /**
     * Only the original two profiles, writable before teacher starts; no moved actor authority.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param string $identity Participant identity.
     * @param array|null $input Input to validate or process.
     * @param string $expected Expected value or structure.
     */
    public static function phase1_profiles(
        int $gameid,
        int $epoch,
        string $identity,
        ?array $input = null,
        string $expected = ''
    ): array {
        return self::locked($gameid, static function () use ($gameid, $epoch, $identity, $input, $expected): array {
            $game = self::roster_game($gameid, $epoch);
            self::phase1_game($game);
            [, $state] = self::roster_record($gameid, $epoch);
            self::phase1_require($state);
            if ($input !== null && $state['phase'] !== 'enrolling') {
                throw new \LogicException('Profiles locked');
            }
            $station = self::roster_station($game, $identity);
            if (($state['phase'] === 'relocated' || mmogame_arguegraph_phase2::started($state))) {
                return self::relocated_profiles($gameid, $epoch, $state, $station);
            }
            [, $actors] = self::phase1_origin($state, $station);
            return self::profile_rows($gameid, $epoch, $actors, $input, $expected, 'arguegraph_g', $station);
        });
    }

    /**
     * Snapshot plus authorised terminal scoring, derived once from immutable state (no score increments).
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     * @param int $roundid Collaborative round identifier.
     * @param int $actor Participant actor identifier.
     */
    public static function bank_details(int $gameid, int $numgame, int $roundid, int $actor): array {
        global $DB;
        $record = self::record($gameid, $numgame, $roundid);
        $state = self::state($record);
        self::member($state, $actor);
        if (!isset($state['question'])) {
            throw new \LogicException('No real question snapshot');
        }
        return mmogame_collaborative_question::project(
            $state,
            (bool)$DB->get_field('mmogame', 'specificfeedback', ['id' => $gameid])
        );
    }

    /**
     * Derive cumulative scores from terminal snapshots; no mutable counter or double increment.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     * @param int $roundid Collaborative round identifier.
     * @param int $actor Participant actor identifier.
     */
    public static function progress(int $gameid, int $numgame, int $roundid, int $actor): array {
        global $DB;
        $record = self::record($gameid, $numgame, $roundid);
        $state = self::state($record);
        self::member($state, $actor);
        $scores = [];
        foreach ($state['players'] as $slot => $unused) {
            $scores[] = ['slot' => $slot, 'initialcorrect' => 0, 'finalcorrect' => 0];
        }
        $result = ['agreed' => 0, 'unresolved' => 0, 'groupcorrect' => 0, 'slots' => $scores];
        $records = $DB->get_records(self::ROUNDS, ['mmogameid' => $gameid, 'numgame' => $numgame,
            'groupkey' => $record->groupkey], 'roundno ASC');
        foreach ($records as $row) {
            if ((int)$row->roundno > (int)$record->roundno) {
                break;
            }
            $s = self::state($row);
            if ($s['players'] !== $state['players'] || $s['mode'] !== $state['mode'] || !isset($s['question'])) {
                throw new \LogicException('Inconsistent group history');
            }
            if ($s['phase'] === mmogame_collaborative_round::CLOSED) {
                ++$result['unresolved'];
            } else if ($s['phase'] === mmogame_collaborative_round::AGREED) {
                $q = mmogame_collaborative_question::project($s);
                ++$result['agreed'];
                $result['groupcorrect'] += $q['groupscore'];
                foreach ($q['slotscores'] as $score) {
                    $slot = $score['slot'];
                    $result['slots'][$slot]['initialcorrect'] += $score['initialcorrect'];
                    $result['slots'][$slot]['finalcorrect'] += $score['finalcorrect'];
                }
            }
        }
        return $result;
    }

    /**
     * Advance a bank-backed round after checking player membership.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     * @param int $roundid Collaborative round identifier.
     * @param int $actor Participant actor identifier.
     * @return int The resulting integer.
     */
    public static function advance_bank_round(int $gameid, int $numgame, int $roundid, int $actor): int {
        $record = self::record($gameid, $numgame, $roundid);
        $state = self::state($record);
        self::member($state, $actor);
        return self::next_bank_round($gameid, $numgame, $record->groupkey, $state['players'], $state['mode'], $roundid);
    }

    /**
     * Load the round record for the specified activity and session.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     * @param int $roundid Collaborative round identifier.
     * @return stdClass The resulting object.
     */
    private static function record(int $gameid, int $numgame, int $roundid): stdClass {
        global $DB;
        self::game($gameid, $numgame);
        return $DB->get_record(self::ROUNDS, ['id' => $roundid, 'mmogameid' => $gameid,
            'numgame' => $numgame], '*', MUST_EXIST);
    }

    /**
     * Require the actor to be a member of the round.
     *
     * @param array $state Current game or round state.
     * @param int $actor Participant actor identifier.
     * @return void
     */
    private static function member(array $state, int $actor): void {
        if (!in_array($actor, $state['players'], true)) {
            throw new \InvalidArgumentException('Not a member of this round');
        }
    }

    /**
     * Shared display projection only; caller must resolve an authenticated member.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     * @param int $roundid Collaborative round identifier.
     * @param int $actor Participant actor identifier.
     */
    public static function read(int $gameid, int $numgame, int $roundid, int $actor): array {
        $state = self::state(self::record($gameid, $numgame, $roundid));
        self::member($state, $actor);
        return mmogame_collaborative_round::display_state($state);
    }

    /**
     * Submit a vote from an authenticated member, with a unique request key.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     * @param int $roundid Collaborative round identifier.
     * @param int $actor Participant actor identifier.
     * @param int $answerid Answer identifier.
     * @param int $expectedrevision Expected state revision.
     * @param string $requestkey Idempotent request key.
     */
    public static function submit(
        int $gameid,
        int $numgame,
        int $roundid,
        int $actor,
        int $answerid,
        int $expectedrevision,
        string $requestkey
    ): array {
        return self::mutate(
            $gameid,
            $numgame,
            $roundid,
            $actor,
            $answerid,
            $expectedrevision,
            $requestkey,
            'vote'
        );
    }

    /**
     * Administrative close: the caller MUST check mod/mmogame:manage (or equivalent).
     * No policy of automatic timeout is imposed. No answer is fabricated.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     * @param int $roundid Collaborative round identifier.
     * @param int $expectedrevision Expected state revision.
     * @param string $requestkey Idempotent request key.
     */
    public static function close_unresolved(
        int $gameid,
        int $numgame,
        int $roundid,
        int $expectedrevision,
        string $requestkey
    ): array {
        return self::mutate(
            $gameid,
            $numgame,
            $roundid,
            0,
            null,
            $expectedrevision,
            $requestkey,
            'close'
        );
    }

    /**
     * Apply an idempotent round mutation under the activity lock.
     *
     * @param int $gameid Activity instance identifier.
     * @param int $numgame Game session number.
     * @param int $roundid Collaborative round identifier.
     * @param int $actor Participant actor identifier.
     * @param int|null $answer Answer identifier or null for a close operation.
     * @param int $expectedrevision Last observed round revision.
     * @param string $requestkey Unique request key.
     * @param string $action Operation identifier.
     * @return array Operation result or validated data.
     */
    private static function mutate(
        int $gameid,
        int $numgame,
        int $roundid,
        int $actor,
        ?int $answer,
        int $expectedrevision,
        string $requestkey,
        string $action
    ): array {
        global $DB;
        self::key($requestkey);
        if ($expectedrevision < 0) {
            throw new \InvalidArgumentException('Invalid revision');
        }
        return self::locked($gameid, static function () use (
            $gameid,
            $numgame,
            $roundid,
            $actor,
            $answer,
            $expectedrevision,
            $requestkey,
            $action,
            $DB
): array {
            $record = self::record($gameid, $numgame, $roundid);
            $state = self::state($record);
            if ($action === 'vote') {
                self::member($state, $actor);
            }
            $old = $DB->get_record(self::EVENTS, ['roundid' => $roundid, 'requestkey' => $requestkey]);
            if ($old) {
                if (
                    (int)$old->auserid !== $actor || $old->action !== $action ||
                        ($old->answerid === null ? null : (int)$old->answerid) !== $answer ||
                        (int)$old->baserevision !== $expectedrevision
                ) {
                    throw new \LogicException('Request key already used for different payload');
                }
                // A late retry must not change state or return an obsolete view.
                return ['status' => 'replayed', 'state' => mmogame_collaborative_round::display_state($state)];
            }
            if ($state['revision'] !== $expectedrevision) {
                return ['status' => 'stale', 'state' => mmogame_collaborative_round::display_state($state)];
            }
            $new = $action === 'vote'
                ? mmogame_collaborative_round::submit($state, $actor, $answer)
                : mmogame_collaborative_round::close_unresolved($state);
            $now = time();
            if ($new !== $state) {
                $DB->update_record(self::ROUNDS, (object)['id' => $roundid,
                    'roundstate' => json_encode($new, JSON_THROW_ON_ERROR), 'timemodified' => $now]);
            }
            // Store accepted requests even for no-op votes, to make retries safe.
            $DB->insert_record(self::EVENTS, (object)['roundid' => $roundid,
                'requestkey' => $requestkey, 'auserid' => $actor, 'action' => $action,
                'answerid' => $answer, 'baserevision' => $expectedrevision,
                'revision' => $new['revision'], 'timecreated' => $now]);
            return ['status' => 'ok', 'state' => mmogame_collaborative_round::display_state($new)];
        });
    }

    /**
     * Remove every round of an activity, or every round involving a removed member.
     *
     * @param int $gameid Activity instance identifier.
     * @param int|null $actor Participant actor identifier.
     */
    public static function delete_game(int $gameid, ?int $actor = null): void {
        global $DB;
        if ($gameid <= 0 || ($actor !== null && $actor <= 0)) {
            throw new \InvalidArgumentException('Invalid deletion scope');
        }
        $delete = static function () use ($gameid, $actor, $DB): void {
            // A roster contains cross-station references; invalidate it as a whole on actor deletion.
            $DB->delete_records(self::ARGROSTER, ['mmogameid' => $gameid]);
            $profilewhere = ['mmogameid' => $gameid];
            if ($actor !== null) {
                $profilewhere['auserid'] = $actor;
            }
            $DB->delete_records(self::PROFILES, $profilewhere);
            $params = [$gameid];
            $where = 'mmogameid = ?';
            if ($actor !== null) {
                $where .= ' AND id IN (SELECT roundid FROM {' . self::MEMBERS . '} WHERE auserid = ?)';
                $params[] = $actor;
            }
            $ids = $DB->get_fieldset_select(self::ROUNDS, 'id', $where, $params);
            foreach ($ids as $id) {
                $DB->delete_records(self::EVENTS, ['roundid' => $id]);
                $DB->delete_records(self::MEMBERS, ['roundid' => $id]);
                $DB->delete_records(self::ROUNDS, ['id' => $id]);
            }
        };
        // Existing module deletion may already be inside Moodle's own transaction.
        // No interactive collaborative endpoint is enabled in this development stage.
        if ($DB->is_transaction_started()) {
            $delete();
        } else {
            self::locked($gameid, $delete);
        }
    }
}
