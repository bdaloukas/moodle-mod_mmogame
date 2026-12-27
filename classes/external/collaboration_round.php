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

namespace mod_mmogame\external;

use core\context\module;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_mmogame\local\mode\mmogame_collaborative_access as Access;
use mod_mmogame\local\mode\mmogame_collaborative_store as Store;
use mod_mmogame\local\mode\mmogame_collaborative_round as Round;

/**
 * Development-only authenticated round API. Existing games do not call it.
 * Round creation and question selection are deliberately server-side only.
 * @package mod_mmogame
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @copyright 2026 Vasilis Daloukas
 */
final class collaboration_round extends external_api {
    /**
     * Define the common course module and round parameters.
     *
     * @return array Operation result or validated data.
     */
    private static function common(): array {
        return [
            'cmid' => new external_value(PARAM_INT, 'Course module ID'),
            'roundid' => new external_value(PARAM_INT, 'Existing collaborative round ID'),
        ];
    }

    /**
     * Define the optimistic revision and request key parameters.
     *
     * @return array Operation result or validated data.
     */
    private static function revision_fields(): array {
        return [
            'expectedrevision' => new external_value(PARAM_INT, 'Last observed revision'),
            'requestkey' => new external_value(PARAM_ALPHANUMEXT, 'Unique request key'),
        ];
    }

    /**
     * Define the external parameters for the start operation.
     *
     * @return external_function_parameters External parameter definition.
     */
    public static function start_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module ID'),
            'mode' => new external_value(PARAM_ALPHA, 'majority or unanimity'),
            'count' => new external_value(PARAM_INT, '2 to 4 local players; 0 resumes configured activity only'),
        ]);
    }

    /**
     * Start or resume an authenticated collaborative round.
     *
     * @param int $cmid Course module identifier.
     * @param string $mode Collaborative mode identifier.
     * @param int $count Requested number of local players, or zero to resume.
     * @return array Operation result or validated data.
     */
    public static function start(int $cmid, string $mode, int $count): array {
        global $DB, $USER;
        $p = self::validate_parameters(self::start_parameters(), compact('cmid', 'mode', 'count'));
        if (
            !defined('MMOGAME_COLLABORATION_DEV') || !MMOGAME_COLLABORATION_DEV ||
                !isloggedin() || isguestuser() || $p['cmid'] <= 0
        ) {
            throw self::denied();
        }
        $cm = get_coursemodule_from_id('mmogame', $p['cmid'], 0, false, MUST_EXIST);
        $context = module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/mmogame:view', $context);
        require_capability('mod/mmogame:play', $context);
        $game = $DB->get_record('mmogame', ['id' => $cm->instance, 'course' => $cm->course], '*', MUST_EXIST);
        try {
            $roundid = Store::start_browser_round(
                (int)$game->id,
                (int)$game->numgame,
                (int)$USER->id,
                $p['count'],
                $p['mode']
            );
        } catch (\InvalidArgumentException | \LogicException $e) {
            throw new \moodle_exception('collaborationstartfailed', 'mod_mmogame');
        }
        return ['roundid' => $roundid];
    }

    /**
     * Define the external return structure for the start operation.
     *
     * @return external_single_structure External return structure.
     */
    public static function start_returns(): external_single_structure {
        return new external_single_structure(['roundid' => new external_value(PARAM_INT, 'Current round ID')]);
    }

    /**
     * Define the external parameters for the read operation.
     *
     * @return external_function_parameters External parameter definition.
     */
    public static function read_parameters(): external_function_parameters {
        return new external_function_parameters(self::common());
    }

    /**
     * Define the external parameters for the vote operation.
     *
     * @return external_function_parameters External parameter definition.
     */
    public static function vote_parameters(): external_function_parameters {
        return new external_function_parameters(self::common() + [
            'slot' => new external_value(PARAM_INT, 'Zero-based local player slot'),
            'answerid' => new external_value(PARAM_INT, 'Selected answer ID'),
        ] + self::revision_fields());
    }

    /**
     * Define the external parameters for the close operation.
     *
     * @return external_function_parameters External parameter definition.
     */
    public static function close_parameters(): external_function_parameters {
        return new external_function_parameters(self::common() + self::revision_fields());
    }

    /**
     * Create the exception returned when collaborative access is denied.
     *
     * @return \moodle_exception The resulting object.
     */
    private static function denied(): \moodle_exception {
        return new \moodle_exception('collaborationaccessdenied', 'mod_mmogame');
    }

    /**
     * Validate current Moodle session, module, capability and round scope.
     *
     * @param int $cmid Course module identifier.
     * @param int $roundid Collaborative round identifier.
     * @param bool $manage Whether the user may manage the activity.
     */
    private static function resolve(int $cmid, int $roundid, bool $manage): array {
        global $DB, $USER;
        // Explicit opt-in during development. Do not enable on production sites.
        if (!defined('MMOGAME_COLLABORATION_DEV') || !MMOGAME_COLLABORATION_DEV || $cmid <= 0 || $roundid <= 0) {
            throw self::denied();
        }
        if (!isloggedin() || isguestuser()) {
            throw self::denied();
        }
        $cm = get_coursemodule_from_id('mmogame', $cmid, 0, false, MUST_EXIST);
        $context = module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/mmogame:view', $context);
        require_capability($manage ? 'mod/mmogame:manage' : 'mod/mmogame:play', $context);
        $game = $DB->get_record('mmogame', ['id' => $cm->instance, 'course' => $cm->course,
            'enabled' => 1], '*', IGNORE_MISSING);
        if (!$game) {
            throw self::denied();
        }
        try {
            Store::require_browser_game($game, null, $manage ? $game->kinduser : 'moodle');
        } catch (\LogicException $e) {
            throw self::denied();
        }
        $record = $DB->get_record(Store::ROUNDS, ['id' => $roundid, 'mmogameid' => $game->id,
            'numgame' => $game->numgame], '*', IGNORE_MISSING);
        if (!$record) {
            throw self::denied();
        }
        $state = json_decode($record->roundstate, true, 512, JSON_THROW_ON_ERROR);
        $members = $DB->get_records(Store::MEMBERS, ['roundid' => $roundid], 'slotnum ASC');
        if (
            !in_array($state['mode'], [Round::MAJORITY, Round::UNANIMITY], true) || count($members) < 2 ||
                count($members) > 4
        ) {
            throw self::denied();
        }
        if (
            Store::is_configured_game($game) && ($state['mode'] !== $game->mode ||
                (!$manage && $record->groupkey !== 'station_u' . $USER->id))
        ) {
            throw self::denied();
        }
        if ($manage) {
            $actors = array_map(static fn($member): int => (int)$member->auserid, array_values($members));
        } else {
            $ids = array_map(static fn($member): int => (int)$member->auserid, array_values($members));
            $players = $DB->get_records_list('mmogame_aa_users', 'id', $ids);
            try {
                $actors = Access::station_actors(array_values($members), $players, (int)$game->id, (int)$USER->id);
            } catch (\InvalidArgumentException $e) {
                throw self::denied();
            }
        }
        if ($actors !== $state['players']) {
            throw self::denied();
        }
        return [(int)$game->id, (int)$game->numgame, $actors];
    }

    /**
     * Read the round state projected for the authorised players.
     *
     * @param int $cmid Course module identifier.
     * @param int $roundid Collaborative round identifier.
     * @return array Operation result or validated data.
     */
    public static function read(int $cmid, int $roundid): array {
        $p = self::validate_parameters(self::read_parameters(), compact('cmid', 'roundid'));
        [$gameid, $epoch, $actors] = self::resolve($p['cmid'], $p['roundid'], false);
        $state = Store::read($gameid, $epoch, $p['roundid'], $actors[0]);
        return Access::project($state, $actors, $p['roundid'], $epoch, 'ok');
    }

    /**
     * Submit a local player vote and return the projected round state.
     *
     * @param int $cmid Course module identifier.
     * @param int $roundid Collaborative round identifier.
     * @param int $slot Zero-based player slot.
     * @param int $answerid Selected answer identifier.
     * @param int $expectedrevision Last observed round revision.
     * @param string $requestkey Unique request key.
     * @return array Operation result or validated data.
     */
    public static function vote(
        int $cmid,
        int $roundid,
        int $slot,
        int $answerid,
        int $expectedrevision,
        string $requestkey
    ): array {
        $p = self::validate_parameters(
            self::vote_parameters(),
            compact('cmid', 'roundid', 'slot', 'answerid', 'expectedrevision', 'requestkey')
        );
        [$gameid, $epoch, $actors] = self::resolve($p['cmid'], $p['roundid'], false);
        if (!isset($actors[$p['slot']]) || $p['answerid'] <= 0 || $p['expectedrevision'] < 0) {
            throw self::denied();
        }
        try {
            $result = Store::submit(
                $gameid,
                $epoch,
                $p['roundid'],
                $actors[$p['slot']],
                $p['answerid'],
                $p['expectedrevision'],
                $p['requestkey']
            );
        } catch (\InvalidArgumentException | \LogicException $e) {
            // Avoid disclosing raw server state or database identifiers.
            throw new \moodle_exception('collaborationinvalidvote', 'mod_mmogame');
        }
        return Access::project($result['state'], $actors, $p['roundid'], $epoch, $result['status']);
    }

    /**
     * Close an unresolved round and return its projected state.
     *
     * @param int $cmid Course module identifier.
     * @param int $roundid Collaborative round identifier.
     * @param int $expectedrevision Last observed round revision.
     * @param string $requestkey Unique request key.
     * @return array Operation result or validated data.
     */
    public static function close(int $cmid, int $roundid, int $expectedrevision, string $requestkey): array {
        $p = self::validate_parameters(self::close_parameters(), compact('cmid', 'roundid', 'expectedrevision', 'requestkey'));
        [$gameid, $epoch, $actors] = self::resolve($p['cmid'], $p['roundid'], true);
        $result = Store::close_unresolved($gameid, $epoch, $p['roundid'], $p['expectedrevision'], $p['requestkey']);
        return Access::project($result['state'], $actors, $p['roundid'], $epoch, $result['status']);
    }

    /**
     * Define the external structure of a local player profile.
     *
     * @return external_single_structure External return structure.
     */
    private static function profile_structure(): external_single_structure {
        return new external_single_structure([
            'nickname' => new external_value(PARAM_RAW, 'Nickname, up to 50 Unicode characters'),
            'avatar' => new external_value(PARAM_INT, 'Avatar ID or zero'),
            'palette' => new external_value(PARAM_INT, 'Palette ID or zero'),
        ]);
    }

    /**
     * Define the external parameters for the profiles operation.
     *
     * @return external_function_parameters External parameter definition.
     */
    public static function profiles_parameters(): external_function_parameters {
        return new external_function_parameters(self::common());
    }

    /**
     * Read the local player profiles for the authorised round.
     *
     * @param int $cmid Course module identifier.
     * @param int $roundid Collaborative round identifier.
     * @return array Operation result or validated data.
     */
    public static function profiles(int $cmid, int $roundid): array {
        global $USER;
        $p = self::validate_parameters(self::profiles_parameters(), compact('cmid', 'roundid'));
        [$gameid, $epoch, $actors] = self::resolve($p['cmid'], $p['roundid'], false);
        try {
            return Store::profiles($gameid, $epoch, $p['roundid'], (int)$USER->id, $actors);
        } catch (\LogicException $e) {
            throw self::denied();
        }
    }

    /**
     * Define the external return structure for the profiles operation.
     *
     * @return external_single_structure External return structure.
     */
    public static function profiles_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'ok or conflict'),
            'token' => new external_value(PARAM_ALPHANUM, 'Optimistic concurrency token'),
            'profiles' => new external_multiple_structure(self::profile_structure()),
        ]);
    }

    /**
     * Define the external parameters for the save profiles operation.
     *
     * @return external_function_parameters External parameter definition.
     */
    public static function save_profiles_parameters(): external_function_parameters {
        return new external_function_parameters(self::common() + [
            'token' => new external_value(PARAM_ALPHANUM, 'Last observed token'),
            'profiles' => new external_multiple_structure(self::profile_structure()),
        ]);
    }

    /**
     * Save the local player profiles using an optimistic concurrency token.
     *
     * @param int $cmid Course module identifier.
     * @param int $roundid Collaborative round identifier.
     * @param string $token Last observed profile concurrency token.
     * @param array $profiles Local player profile records.
     * @return array Operation result or validated data.
     */
    public static function save_profiles(int $cmid, int $roundid, string $token, array $profiles): array {
        global $USER;
        $p = self::validate_parameters(self::save_profiles_parameters(), compact('cmid', 'roundid', 'token', 'profiles'));
        [$gameid, $epoch, $actors] = self::resolve($p['cmid'], $p['roundid'], false);
        try {
            return Store::profiles($gameid, $epoch, $p['roundid'], (int)$USER->id, $actors, $p['profiles'], $p['token']);
        } catch (\LogicException $e) {
            throw self::denied();
        }
    }

    /**
     * Define the external return structure for the save profiles operation.
     *
     * @return external_single_structure External return structure.
     */
    public static function save_profiles_returns(): external_single_structure {
        return self::profiles_returns();
    }

    /**
     * Define the external parameters for the question operation.
     *
     * @return external_function_parameters External parameter definition.
     */
    public static function question_parameters(): external_function_parameters {
        return new external_function_parameters(self::common());
    }

    /**
     * Return the current question and progress for the authorised round.
     *
     * @param int $cmid Course module identifier.
     * @param int $roundid Collaborative round identifier.
     * @return array Operation result or validated data.
     */
    public static function question(int $cmid, int $roundid): array {
        $p = self::validate_parameters(self::question_parameters(), compact('cmid', 'roundid'));
        [$gameid, $epoch, $actors] = self::resolve($p['cmid'], $p['roundid'], false);
        try {
            $question = Store::bank_details($gameid, $epoch, $p['roundid'], $actors[0]);
            // Legacy synthetic fixtures need not have question history. Browser rounds do.
            $question['progress'] = Store::progress($gameid, $epoch, $p['roundid'], $actors[0]);
            return $question;
        } catch (\LogicException $e) {
            throw self::denied();
        }
    }

    /**
     * Define the external return structure for the question operation.
     *
     * @return external_single_structure External return structure.
     */
    public static function question_returns(): external_single_structure {
        return new external_single_structure([
            'text' => new external_value(PARAM_RAW, 'Plain text; render with textContent, never innerHTML'),
            'options' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Answer ID'),
                'text' => new external_value(PARAM_RAW, 'Plain text; render with textContent'),
            ])),
            'graded' => new external_value(PARAM_BOOL, 'Collective answer has been agreed'),
            'correctanswerid' => new external_value(PARAM_INT, 'Correct answer ID or zero until agreed'),
            'groupscore' => new external_value(PARAM_INT, '0/1 when agreed, -1 otherwise'),
            'progress' => new external_single_structure([
                'agreed' => new external_value(PARAM_INT, 'Number of scored rounds'),
                'unresolved' => new external_value(PARAM_INT, 'Closed without agreement'),
                'groupcorrect' => new external_value(PARAM_INT, 'Correct group responses'),
                'slots' => new external_multiple_structure(new external_single_structure([
                    'slot' => new external_value(PARAM_INT, 'Zero-based slot'),
                    'initialcorrect' => new external_value(PARAM_INT, 'Total initial correct'),
                    'finalcorrect' => new external_value(PARAM_INT, 'Total final correct'),
                ])),
            ]),
            'slotscores' => new external_multiple_structure(new external_single_structure([
                'slot' => new external_value(PARAM_INT, 'Zero-based slot'),
                'initialcorrect' => new external_value(PARAM_INT, '0/1 when agreed, -1 otherwise'),
                'finalcorrect' => new external_value(PARAM_INT, '0/1 when agreed, -1 otherwise'),
            ])),
        ]);
    }

    /**
     * Define the external parameters for the advance operation.
     *
     * @return external_function_parameters External parameter definition.
     */
    public static function advance_parameters(): external_function_parameters {
        return new external_function_parameters(self::common());
    }

    /**
     * Advance to the next question in the collaborative game.
     *
     * @param int $cmid Course module identifier.
     * @param int $roundid Collaborative round identifier.
     * @return array Operation result or validated data.
     */
    public static function advance(int $cmid, int $roundid): array {
        $p = self::validate_parameters(self::advance_parameters(), compact('cmid', 'roundid'));
        [$gameid, $epoch, $actors] = self::resolve($p['cmid'], $p['roundid'], false);
        try {
            $next = Store::advance_bank_round($gameid, $epoch, $p['roundid'], $actors[0]);
        } catch (\LogicException $e) {
            throw new \moodle_exception('collaborationinvalidvote', 'mod_mmogame');
        }
        return ['roundid' => $next, 'finished' => $next === 0];
    }

    /**
     * Define the external return structure for the advance operation.
     *
     * @return external_single_structure External return structure.
     */
    public static function advance_returns(): external_single_structure {
        return new external_single_structure([
            'roundid' => new external_value(PARAM_INT, 'Next round ID, zero when bank exhausted'),
            'finished' => new external_value(PARAM_BOOL, 'No unused eligible question found'),
        ]);
    }

    /**
     * Define the common external structure of a projected round state.
     *
     * @return external_single_structure External return structure.
     */
    private static function result_structure(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'ok, stale, or replayed'),
            'roundid' => new external_value(PARAM_INT, 'Round ID'),
            'numgame' => new external_value(PARAM_INT, 'Game epoch'),
            'revision' => new external_value(PARAM_INT, 'Current revision'),
            'phase' => new external_value(PARAM_ALPHA, 'Round phase'),
            'choicesvisible' => new external_value(PARAM_BOOL, 'Whether initial voting has completed'),
            'slots' => new external_multiple_structure(new external_single_structure([
                'slot' => new external_value(PARAM_INT, 'Zero-based local slot'),
                'submitted' => new external_value(PARAM_BOOL, 'Initial response submitted'),
                'answerid' => new external_value(PARAM_INT, 'Current choice or zero when hidden'),
            ])),
            'resultanswerid' => new external_value(PARAM_INT, 'Collective choice or zero; not correctness'),
        ]);
    }

    /**
     * Define the external return structure for the read operation.
     *
     * @return external_single_structure External return structure.
     */
    public static function read_returns(): external_single_structure {
        return self::result_structure();
    }
    /**
     * Define the external return structure for the vote operation.
     *
     * @return external_single_structure External return structure.
     */
    public static function vote_returns(): external_single_structure {
        return self::result_structure();
    }
    /**
     * Define the external return structure for the close operation.
     *
     * @return external_single_structure External return structure.
     */
    public static function close_returns(): external_single_structure {
        return self::result_structure();
    }
}
