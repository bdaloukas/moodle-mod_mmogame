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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Core MMOGame model and gameplay session manager.
 *
 * @package    mod_mmogame
 * @copyright  2024 Vasilis Daloukas
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame\local;

use coding_exception;
use mod_mmogame\local\database\mmogame_database;
use mod_mmogame\local\qbank\mmogame_qbank;
use mod_mmogame\local\selection\mmogame_selection;
use stdClass;

/**
 * Represents one MMOGame instance and coordinates users, state, selection and question bank access.
 */
abstract class mmogame {
    /**
     * @var mmogame_database $db: database to be used.
     */
    protected mmogame_database $db;
    /**
     * @var stdClass $rgame: the record of table mmogame.
     */
    protected stdClass $rgame;
    /**
     * @var int $auserid: the user (table mmogame_aa_users).
     */
    protected int $auserid = 0;
    /**
     * @var ?stdClass $auser: the user (table mmogame_aa_users).
     */
    protected ?stdClass $auser;
    /**
     * @var mmogame_qbank $qbank: question bank to be used.
     */
    protected ?mmogame_qbank $qbank = null;

    /**
     * @var ?stdClass $rgrade: question bank to be used.
     */
    protected ?stdClass $rgrade;

    /**
     * @var string $error: saves the error code.
     */
    protected string $error = '';

    /**
     * @var int $timelimit: maximum time in seconds for answer.
     */
    protected int $timelimit = 0;

    /**
     * @var ?stdClass $rstate: the record of table mmogame_aa_states.
     */
    protected ?stdClass $rstate;

    /**
     * @var mmogame_selection $selection: The algorithm for question selection
     */
    protected mmogame_selection $selection;

    /**
     * Create a game instance.
     *
     * @param mmogame_database $db (the database)
     * @param stdClass $rgame (a record from table mmogame)
     * @throws coding_exception
     */
    public function __construct(mmogame_database $db, stdClass $rgame) {
        $this->db = $db;

        if (0 === $rgame->numgame) {
            $this->db->update_record('mmogame', ['id' => $rgame->id, 'numgame' => 1]);
            $rgame = $this->db->get_record_select('mmogame', 'id=?', [$rgame->id]);
        }

        $this->rgame = $rgame;

        $this->rstate = $this->db->get_record_select(
            'mmogame_aa_states',
            'mmogameid=? AND numgame=?',
            [$this->rgame->id, $this->rgame->numgame]
        );
        if ($this->rstate === null) {
            $id = $this->db->insert_record(
                'mmogame_aa_states',
                ['mmogameid' => $this->rgame->id, 'numgame' => $this->rgame->numgame, 'state' => 0]
            );
            $this->rstate = $this->db->get_record_select('mmogame_aa_states', 'id=?', [$id]);
        }

        if ('' !== (string)($rgame->qbank ?? '')) {
            $classname = 'mod_mmogame\local\qbank\mmogame_qbank_' . $rgame->qbank;
            $this->qbank = new $classname($this);
        }

        $this->set_selection($rgame->selection);
    }

    /**
     * Creates a sessionkey or attemptkey.
     */
    public static function createkey(): string {
        return bin2hex(random_bytes(32));
    }

    /**
     * Sets the variable code.
     * @param string $errorcode
     */
    public function set_errorcode(string $errorcode): void {
        $this->error = $errorcode;
    }

    /**
     * Returns the variable timelimit.
     *
     * @return int
     */
    public function get_timelimit(): int {
        return $this->timelimit;
    }

    /**
     * Return the variable db.
     *
     * @return mmogame_database
     */
    public function get_db(): mmogame_database {
        return $this->db;
    }

    /**
     * Return the variable rgame.
     *
     * @return stdClass
     */
    public function get_rgame(): stdClass {
        return $this->rgame;
    }

    /**
     * Return the variable rstate.
     *
     * @return stdClass
     */
    public function get_rstate(): stdClass {
        return $this->rstate;
    }

    /**
     * Return the variable rgame->id.
     *
     * @return int
     */
    public function get_id(): int {
        return $this->rgame->id;
    }

    /**
     * Return the variable rgame->numgame.
     *
     * @return int
     */
    public function get_numgame(): int {
        return $this->rgame->numgame;
    }

    /**
     * Return the variable rstate->state.
     *
     * @return int
     */
    public function get_state(): int {
        return $this->rstate !== false ? $this->rstate->state : 0;
    }

    /**
     * Return the variable rstate->statetime. Tells in how many seconds state will go to next state.
     *
     * @return float
     */
    public function get_statetime(): float {
        if ($this->rstate === false) {
            return 0;
        }
        $statetime = $this->rstate->statetime;
        if ($statetime === 0) {
            return 0;
        }

        $time = microtime(true);
        return ($time > $statetime ? $time - $statetime : 0);
    }

    /**
     * Return the variable qbank.
     *
     * @return mmogame_qbank
     */
    public function get_qbank(): mmogame_qbank {
        if ($this->qbank === null) {
            throw new \coding_exception('This game has no question bank');
        }
        return $this->qbank;
    }

    /**
     * Return the variable auserid.
     */
    public function get_auserid(): ?int {
        return $this->auserid;
    }

    /**
     * Returns the member variable $auser.
     *
     * @return stdClass
     */
    public function get_auser(): stdClass {
        if ($this->auser === null) {
            return $this->auser;
        }

        return $this->db->get_record_select('mmogame_aa_users', 'id=?', [$this->auserid]);
    }

    /**
     * Returns the attempts table name.
     *
     * Base implementation returns an empty string and is overridden by game types.
     */
    public static function get_table_attempts(): string {
        return '';
    }

    /**
     * Return corresponding auserid from guid (login without a password).
     * @param mmogame_database $db
     * @param int $mmogameid
     * @param string $guid
     * @param bool $create
     * @param int $split
     * @return ?stdClass
     */
    public static function get_auser_from_guid(
        mmogame_database $db,
        int $mmogameid,
        string $guid,
        bool $create,
        int $split
    ): ?stdClass {
        $rec = $db->get_record_select('mmogame_aa_users_guid', 'guid=?', [$guid]);
        if ($rec === null) {
            if (!$create) {
                return null;
            }
            $userid = $db->insert_record(
                'mmogame_aa_users_guid',
                ['guid' => $guid, 'lastlogin' => time()]
            );
        } else {
            $userid = $rec->id;
        }
        return self::get_auser_from_db($db, $mmogameid, 'guid', $userid, $create, $split);
    }

    /**
     * Return corresponding auserid from a users in the table mmogame_aa_users_code.
     * @param mmogame_database $db
     * @param int $mmogameid
     * @param string $code
     * @param int $split
     * @return ?stdClass
     */
    public static function get_auser_from_usercode(mmogame_database $db, int $mmogameid, string $code, int $split): ?stdClass {
        $rec = $db->get_record_select('mmogame_aa_users_code', 'code=?', [$code]);
        if ($rec === false) {
            return null;
        }

        return self::get_auser_from_db($db, $mmogameid, 'usercode', $rec->id, true, $split);
    }

    /**
     * Return the corresponding auserid from a user.
     * @param mmogame_database $db
     * @param int $mmogameid
     * @param string $kind (the kind of user, for example guid
     * @param int $userid
     * @param bool $create
     * @param int $split
     * @return ?stdClass
     */
    public static function get_auser_from_db(
        mmogame_database $db,
        int $mmogameid,
        string $kind,
        int $userid,
        bool $create,
        int $split
    ): ?stdClass {
        $rec = $db->get_record_select(
            'mmogame_aa_users',
            'mmogameid = ? AND kind = ? AND instanceid=? AND splitnum=?',
            [$mmogameid, $kind, $userid, $split]
        );
        if ($rec !== null) {
            return $rec;
        }
        if (!$create) {
            return null;
        }
        $id = $db->insert_record(
            'mmogame_aa_users',
            [
                'kind' => $kind,
                'mmogameid' => $mmogameid,
                'instanceid' => $userid,
                'splitnum' => $split,
                'lastlogin' => time(),
                'sessionkey' => self::createkey(),
                'sessionexpires' => time() + 86400,
            ]
        );

        return $db->get_record_select('mmogame_aa_users', 'id=?', [$id]);
    }

    /**
     * Return the corresponding user record from database.
     * @param mmogame_database $db
     * @param string $sessionkey
     * @return ?stdClass
     */
    public static function get_auser_from_sessionkey(mmogame_database $db, string $sessionkey): ?stdClass {
        $rec = $db->get_record_select('mmogame_aa_users', 'sessionkey=?', [$sessionkey]);
        if ($rec === null) {
            return null;
        }
        if ($rec->sessionexpires <= time()) {
            return null;
        }

        return $rec;
    }

    /**
     * Return corresponding auserid from input parameters.
     * @param mmogame_database $db
     * @param int $mmogameid
     * @param string $kinduser
     * @param string $user
     * @param bool $create
     * @param int $split
     * @return ?stdClass (the rec of table mmogame_aa_users)
     */
    public static function get_auser_from_kinduser(
        mmogame_database $db,
        int $mmogameid,
        string $kinduser,
        string $user,
        bool $create,
        int $split
    ): ?stdClass {
        if ('usercode' === $kinduser) {
            return self::get_auser_from_usercode($db, $mmogameid, $user, $split);
        } else if ('guid' === $kinduser) {
            return self::get_auser_from_guid($db, $mmogameid, $user, $create, $split);
        } else {
            return self::get_auser_from_db($db, $mmogameid, $kinduser, $user, $create, $split);
        }
    }

    /**
     * Returns an array for auserids.
     * @param string $kinduser
     * @param string $user
     * @return ?array
     */
    public function get_ausers_split(string $kinduser, string $user): ?array {
        if ('guid' === $kinduser) {
            $rec = $this->db->get_record_select('mmogame_aa_users_guid', 'guid=?', [$user]);
            if ($rec === null) {
                return null;
            }
            $instanceid = $rec->id;
        } else {
            $instanceid = intval($user);
        }

        if (0 === $instanceid) {
            return null;
        }

        $recs = $this->db->get_records_select('mmogame_aa_users', 'kind=? AND instanceid=?', [$kinduser, $instanceid]);
        $ret = [];
        foreach ($recs as $rec) {
            $ret[] = $rec->id;
        }

        return $ret;
    }

    /**
     * Marks user as logged in.
     * @param stdClass $auser
     * @param bool $admission True only after identity and admission checks.
     */
    public function login_user(stdClass $auser, bool $admission = false): void {
        $now = time();
        $update = [
            'id' => $auser->id,
            'lastlogin' => $now,
            'lastip' => self::get_ip(),
            'sessionexpires' => $now + 86400,
        ];
        if ($admission && (int)$auser->sessionexpires <= $now) {
            $update['sessionkey'] = self::createkey();
        }
        $this->db->update_record('mmogame_aa_users', $update);
        if (isset($update['sessionkey'])) {
            $auser->sessionkey = $update['sessionkey'];
        }
        $auser->sessionexpires = $update['sessionexpires'];

        $this->auser = $auser;
        $this->auserid = $auser->id;
    }

    /**
     * Returns a mmogame
     *
     * @param mmogame_database $db
     * @param int $id
     * @return ?mmogame
     * @throws coding_exception
     */
    public static function create(mmogame_database $db, int $id): ?mmogame {
        $rgame = $db->get_record_select('mmogame', "id=?", [$id]);
        if ($rgame === null) {
            return null;
        }
        $definition = type_registry::mode($rgame);
        $classname = $definition->gameclass;
        if ($classname === null) {
            throw new \moodle_exception('collaborationlegacynotsupported', 'mod_mmogame');
        }
        if (!is_subclass_of($classname, self::class)) {
            throw new coding_exception('Invalid game implementation');
        }
        return new $classname($db, $rgame);
    }

    /**
     * Returns the next numattempt of the current game.
     *
     * @param string $table
     * @param int $auserid
     * @return int
     */
    public function compute_next_numattempt(string $table, int $auserid): int {
        $rec = $this->db->get_record_select(
            $table,
            'mmogameid=? AND numgame=? AND auserid=?',
            [$this->rgame->id, $this->rgame->numgame, $auserid],
            'MAX(numattempt) as maxnum'
        );
        return $rec->maxnum + 1;
    }

    /**
     * Returns the default avatar for user auserid
     *
     * @return int
     */
    protected function get_avatar_default(): int {
        // Compute default avatar.
        $db = $this->db;

        // Ones that are not used in this numgame.
        $sql = "SELECT a.id, a.numused
            FROM {mmogame_aa_avatars} a
            LEFT JOIN {mmogame_aa_grades} g ON g.avatarid=a.id AND g.mmogameid=? AND g.numgame=?
            WHERE g.id IS NULL
            ORDER BY a.numused,a.randomkey";
        $recs = $db->get_records_sql($sql, [$this->rgame->id, $this->rgame->numgame], 0, 1);
        if (count($recs) === 0) {
            // All avatars are used in this numgame (players > avatars).
            $recs = $db->get_records_select('mmogame_aa_avatars', '', null, 'numused, randomkey', '*', 0, 1);
            if (0 === count($recs)) {
                return 0;
            }
        }
        $rec = reset($recs);
        $db->update_record(
            'mmogame_aa_avatars',
            ['id' => $rec->id, 'numused' => $rec->numused + 1, 'randomkey' => mt_rand()]
        );

        return $rec->id;
    }

    /**
     * Retrieves avatar and color palette information for the selection UI.
     *
     * @param int $auserid
     * @param bool $computepalette
     * @param bool $create
     * @return stdClass|null Avatar and color palette data.
     */
    public function get_avatar_info(int $auserid, bool $computepalette = true, bool $create = false): ?stdClass {
        for ($step = 1; $step <= 2; $step++) {
            $sql = "SELECT g.*, a.directory, a.filename, a.id as aid";
            if ($computepalette) {
                $sql .= ", c.color1, c.color2, c.color3, c.color4, c.color5";
            }
            $sql .= " FROM {mmogame_aa_grades} g
                    LEFT JOIN {mmogame_aa_avatars} a ON g.avatarid=a.id";
            if ($computepalette) {
                $sql .= " LEFT JOIN {mmogame_aa_colorpalettes} c ON c.id=g.colorpaletteid ";
            }
            $sql .= " WHERE g.mmogameid=? AND g.numgame=? AND g.auserid=?";
            $rgrade = $this->db->get_record_sql($sql, [$this->rgame->id, $this->rgame->numgame, $auserid]);

            if ($rgrade === null) {
                if ($create === false) {
                    return null;
                }
                $this->get_rgrade($auserid, true);
                continue;
            }
            $rgrade->avatar = $rgrade->directory . '/' . $rgrade->filename;
            if ($computepalette) {
                $rgrade->colors = [$rgrade->color1, $rgrade->color2, $rgrade->color3, $rgrade->color4, $rgrade->color5];
            }

            return $rgrade;
        }

        return null;
    }

    /**
     * Retrieves the ranking data for a game session.
     *
     * @param mixed $value Value against which the ranking field is compared.
     * @param string $field
     * @return int Ranking rows.
     */
    public function get_rank($value, string $field): int {
        return $this->db->count_records_select(
            'mmogame_aa_grades',
            "mmogameid=? AND numgame=? AND $field > ?",
            [$this->rgame->id, $this->rgame->numgame, $value]
        ) + 1;
    }

    /**
     * Returns IP address of the client.
     *
     * @return string
     */
    public static function get_ip(): string {
        return array_key_exists('REMOTE_ADDR', $_SERVER) ? $_SERVER['REMOTE_ADDR'] : '';
    }

    /**
     * Retrieves the available avatar records.
     *
     * @param int|null $auserid
     * @return array<int, object> Avatar rows.
     */
    public function get_avatars(?int $auserid): array {
        $where = '';
        $params = [];
        if ($auserid !== null) {
            $where = "id NOT IN (SELECT avatarid
                FROM {mmogame_aa_grades} WHERE mmogameid=? AND numgame=? AND auserid<>?)";
            $params = [$this->rgame->id, $this->rgame->numgame, $auserid];
        }
        $grades = $this->db->get_records_select('mmogame_aa_avatars', $where, $params);
        $ret = [];
        foreach ($grades as $grade) {
            $ret[$grade->id] = $grade->directory . '/' . $grade->filename;
        }

        return $ret;
    }

    /**
     * Returns the available color palettes for the user auserid.
     *
     * @return array with id in key and 5 colors at value
     */
    public function get_palettes(): array {
        $recs = $this->db->get_records_select('mmogame_aa_colorpalettes', '', null, 'hue');
        $ret = [];
        foreach ($recs as $rec) {
            $ret[$rec->id] = [$rec->colorsort1, $rec->colorsort2, $rec->colorsort3, $rec->colorsort4, $rec->colorsort5];
        }

        return $ret;
    }

    /**
     * Update state in database.
     *
     * @param int $state
     */
    public function update_state(int $state): void {
        $this->rstate->state = $state;
        $this->db->update_record('mmogame_aa_states', ['id' => $this->rstate->id, 'state' => $state]);
    }

    /**
     * Deletes info for a given mmogame and auser
     *
     * @param mmogame_database $db
     * @param stdClass $rgame
     * @param ?int $auserid
     */
    public static function delete_auser(mmogame_database $db, stdClass $rgame, ?int $auserid): void {
        $provider = type_registry::get($rgame->type);
        type_registry::mode($rgame);
        if ($auserid !== null && !$db->get_record_select('mmogame_aa_users', 'id=? AND mmogameid=?', [$auserid, $rgame->id])) {
            throw new coding_exception('Actor does not belong to the game');
        }
        $provider->delete_actor_data($db, $rgame, $auserid);
        $select = 'mmogameid=?';
        $params = [$rgame->id];

        if ($auserid !== null) {
            $select .= ' AND auserid=?';
            $params[] = $auserid;
        }

        $db->delete_records_select('mmogame_aa_grades', $select, $params);
        $db->delete_records_select('mmogame_aa_stats', $select, $params);

        $select = 'mmogameid=?';
        $params = [$rgame->id];

        if ($auserid !== null) {
            $select .= ' AND (auserid1=? OR auserid2=?)';
            $params[] = $auserid;
            $params[] = $auserid;
        }

        $db->delete_records_select('mmogame_am_aduel_pairs', $select, $params);

        if ($auserid !== null) {
            $db->delete_records_select('mmogame_aa_users', 'id=? AND mmogameid=?', [$auserid, $rgame->id]);
        }
    }

    /**
     * Starts one or more gameplay sessions for the requested MMOGame instance.
     *
     * @param int $countsplit
     * @param int $countpalettes
     * @param int $countavatars
     * @param array $sessionkeys
     * @param array $retpalettes
     * @param array $retavatars
     * @param int $maxavatars
     * @param string $kinduser
     * @param string $user
     * @return void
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
        $db = $this->db;

        // Reads info from database.
        $recs = $db->get_records_select('mmogame_aa_colorpalettes', '');
        $palettes = [];
        foreach ($recs as $rec) {
            $palettes[$rec->id] = [$rec->colorsort1, $rec->colorsort2, $rec->colorsort3, $rec->colorsort4, $rec->colorsort5];
        }

        $retpalettes = [];
        $n = min($countpalettes, count($palettes));
        $random = $n > 0 ? (array)array_rand($palettes, $n) : [];
        foreach ($random as $r) {
            $retpalettes[$r] = $palettes[$r];
        }

        $avatars = [];
        $recs = $db->get_records_select('mmogame_aa_avatars', '');
        foreach ($recs as $rec) {
            $avatars[$rec->id] = $rec->directory . '/' . $rec->filename;
        }

        $currentids = $currentfiles = [];
        for ($i = 0; $i < $countsplit; ++$i) {
            $rec = self::get_auser_from_kinduser($this->db, $this->get_id(), $kinduser, $user, true, $i);
            if ($rec !== null) {
                $info = $this->get_avatar_info($rec->id, false, true);
                $avatarid = $info->avatarid;
                if (array_key_exists($avatarid, $avatars)) {
                    $currentids[$i] = $avatarid;
                    $currentfiles[$i] = $avatars[$avatarid];
                    unset($avatars[$avatarid]);
                }
                $this->login_user($rec, true);
                $sessionkeys[$i] = $rec->sessionkey;
            }
        }
        $maxavatars = count($avatars);
        $retavatars = $avatars2 = [];
        for ($i = 0; $i < $countsplit; ++$i) {
            if (array_key_exists($i, $currentids)) {
                $set = [$currentids[$i] => $currentfiles[$i]];
            } else {
                $set = [];
            }

            $maxcount = min($maxavatars, $countavatars);
            while (count($set) < $maxcount) {
                $n = min($maxcount - count($set), count($avatars));
                $keys = array_rand($avatars, $n);
                if (1 === $n) {
                    $keys = [$keys];
                }
                shuffle($keys);

                $temp = [];
                foreach ($keys as $key) {
                    $temp[] = $key;
                    $value = $avatars[$key];
                    $avatars2[$key] = $value;
                    $set[$key] = $value;
                }
                foreach ($temp as $key) {
                    unset($avatars[$key]);
                }

                if (0 === count($avatars)) {
                    $avatars = $avatars2;
                    $avatars2 = [];
                }
            }
            $retavatars[] = $set;
        }
    }

    /**
     * Return the variable rgame->type.
     *
     * @return string
     */
    public function get_type(): string {
        return $this->rgame->type;
    }


    /**
     * Return the variable rgame->mode.
     *
     * @return string
     */
    public function get_mode(): string {
        return $this->rgame->mode;
    }

    /**
     * Appends one value to a JSON-encoded array field.
     *
     * @param array $ret
     * @param stdClass|null $attempt
     * @param string $subcommand
     * @return stdClass|null Updated JSON array string.
     */
    abstract public function append_json(array &$ret, ?stdClass $attempt, string $subcommand = ''): ?stdClass;

    /**
     * Assigns the selection queries algorithm
     *
     * @param ?string $selection
     * @return void
     * @throws coding_exception
     */
    private function set_selection(?string $selection) {
        $classname = 'mod_mmogame\local\selection\mmogame_selection_' . ($selection === 'irt' ? 'irt' : 'heuristic');

        if (!class_exists($classname)) {
            throw new coding_exception("Class $classname does not exist.");
        }
        $this->selection = new $classname($this);
    }

    /**
     * Return mmogame_aa_grades record
     *
     * @param int $auserid
     * @param bool $create
     * @return ?stdClass
     */
    public function get_rgrade(int $auserid, bool $create = false): ?stdClass {
        if (isset($this->rgrade->auserid) && $this->rgrade->auserid === $auserid) {
            return $this->rgrade;
        }

        $db = $this->db;

        $this->rgrade = $db->get_record_select(
            'mmogame_aa_grades',
            'mmogameid=? AND numgame=? AND auserid=?',
            [$this->rgame->id, $this->rgame->numgame, $auserid]
        );
        if ($this->rgrade !== null) {
            return $this->rgrade;
        }

        if (!$create) {
            return null;
        }

        $grades = $db->get_records_select(
            'mmogame_aa_grades',
            'mmogameid=? AND auserid=? AND numgame < ?',
            [$this->rgame->id, $auserid, $this->rgame->numgame],
            'numgame DESC',
            '*',
            1
        );
        $a = [
            'mmogameid' => $this->rgame->id, 'numgame' => $this->rgame->numgame,
            'auserid' => $auserid, 'timemodified' => time(), 'grade' => 0,
        ];
        if (count($grades) > 0) {
            $rgrade = reset($grades);
            $a['avatarid'] = $rgrade->avatarid;
            $a['usercode'] = $rgrade->usercode;
            $a['nickname'] = $rgrade->nickname;
            $a['colorpaletteid'] = $rgrade->colorpaletteid;
        } else {
            $a['avatarid'] = $this->get_avatar_default();
            $recs = $db->get_records_select('mmogame_aa_colorpalettes', '', [], 'id', 'id', 1);
            $a['colorpaletteid'] = reset($recs)->id;

            $user = $db->get_record_select('mmogame_aa_users', 'id=?', [$auserid]);
            if ($user !== null) {
                if ('usercode' === $user->kind) {
                    $rec = $db->get_record_select('mmogame_aa_users_code', 'id=?', [$user->instanceid]);
                    if ($rec !== false && 0 !== $rec->code) {
                        $a['usercode'] = $rec->code;
                    }
                }
            }
        }
        $id = $db->insert_record('mmogame_aa_grades', $a);

        $this->rgrade = $db->get_record_select('mmogame_aa_grades', 'id=?', [$id]);

        return $this->rgrade;
    }

    /**
     * Returns selection queries algorithm.
     *
     * @return mmogame_selection
     */
    public function get_selection(): mmogame_selection {
        return $this->selection;
    }
}
