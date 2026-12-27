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

namespace mod_mmogame\privacy;

use mod_mmogame\local\backup\participant_mapping;
use mod_mmogame\local\backup\voting_backup;
use mod_mmogame\local\lifecycle\activity_deletion;
use mod_mmogame\local\mode\mmogame_collaborative_store as Store;
use mod_mmogame\local\type_collaboration_provider;
use mod_mmogame\local\type_registry;

/**
 * Read-only validation of voting data for whole-context erasure.
 * The parent owns Moodle approval, the activity lock and the transaction.
 * A station is an account- or GUID-linked record, not proof of an individual pupil's identity.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class voting_erasure {
    /**
     * Determine whether a game uses the reviewed voting protocol.
     *
     * @param \stdClass $game Stored activity.
     * @return bool
     */
    public static function supports(\stdClass $game): bool {
        return in_array($game->kinduser ?? '', ['moodle', 'guid'], true) &&
            Store::protocol($game) === type_collaboration_provider::VOTING;
    }

    /**
     * Validate all fixed-station records before whole-context erasure.
     * No writes or authorization here. Never infer seat-level approval from an account.
     *
     * @param \stdClass $game Stored activity under lock.
     * @param \core\context\module $context Exact activity context.
     */
    public static function validate(\stdClass $game, \core\context\module $context): void {
        global $DB;
        if (!$DB->is_transaction_started() || (int)$game->enabled !== 0 || !self::supports($game)) {
            throw new \LogicException('Voting erasure requires a disabled supported activity');
        }
        $gid = (int)$game->id;
        $cm = get_coursemodule_from_id('mmogame', $context->instanceid);
        if (!$cm || (int)$cm->instance !== $gid || (int)$cm->course !== (int)$game->course || !empty($cm->deletioninprogress)) {
            throw new \LogicException('Invalid voting erasure context');
        }
        activity_deletion::assert_activity_boundary($gid);
        type_registry::assert_data_boundary($game);
        $scope = ['mmogameid' => $gid];
        $allowed = ['mmogame_aa_users', 'mmogame_aa_states', Store::ROUNDS, Store::PROFILES];
        foreach (array_diff(array_merge(activity_deletion::DIRECT, activity_deletion::PARENTS), $allowed) as $table) {
            if ($DB->record_exists($table, $scope)) {
                throw new \LogicException('Mixed voting data require review');
            }
        }
        if (type_registry::get($game->type)->has_activity_data($gid)) {
            throw new \LogicException('Type-owned voting data require review');
        }
        foreach ($DB->get_records('mmogame_aa_states', $scope, 'id ASC') as $state) {
            if ((string)$state->info !== '' || (int)$state->param1 !== 0) {
                throw new \LogicException('Opaque voting state requires review');
            }
        }
        $actors = $stations = [];
        $kind = $game->kinduser;
        $actorkind = Store::actor_kind($kind);
        foreach ($DB->get_records('mmogame_aa_users', $scope, 'id ASC') as $actor) {
            $station = (int)$actor->instanceid;
            $slot = (int)$actor->splitnum;
            if (
                $actor->kind !== $actorkind || $station <= 0 || $slot < 0 || $slot > 3 ||
                (int)$actor->sessionexpires !== 0 || isset($stations[$station][$slot]) ||
                !self::valid_station($kind, $station)
            ) {
                throw new \LogicException('Ambiguous voting station identity');
            }
            $id = (int)$actor->id;
            $actors[$id] = [$station, $slot];
            $stations[$station][$slot] = $id;
        }
        foreach ($DB->get_records(Store::ROUNDS, $scope, 'id ASC', 'id') as $ref) {
            $round = $DB->get_record(Store::ROUNDS, $scope + ['id' => $ref->id], '*', MUST_EXIST);
            self::validate_round($round, $game, $actors);
        }
        foreach ($DB->get_records(Store::PROFILES, $scope, 'id ASC') as $profile) {
            if (
                !isset($actors[(int)$profile->auserid]) || (int)$profile->numgame < 0 ||
                (int)$profile->numgame > (int)$game->numgame
            ) {
                throw new \LogicException('Unattributed voting profile');
            }
        }
    }

    /**
     * Plan erasure of account-linked station registrations which have no pupil data.
     * A populated or ambiguous station still requires whole-context approval.
     * The caller owns the approved account list, activity lock and transaction.
     *
     * @param \stdClass $game Stored activity under lock.
     * @param \core\context\module $context Exact activity context.
     * @param int $userid Approved Moodle account.
     * @return array Actor identities safe to remove.
     */
    public static function unused_account_actors(\stdClass $game, \core\context\module $context, int $userid): array {
        global $DB;
        if ($game->kinduser !== 'moodle' || $userid <= 0 || !self::valid_station('moodle', $userid)) {
            throw new \LogicException('Invalid unused voting station account');
        }
        self::validate($game, $context);
        if (get_file_storage()->get_area_files($context->id, 'mod_mmogame', 'restoredhistory', false, 'id', false)) {
            throw new \LogicException('Portable history requires review');
        }
        $scope = ['mmogameid' => (int)$game->id, 'kind' => 'moodle', 'instanceid' => $userid];
        $roundscope = ['mmogameid' => (int)$game->id, 'groupkey' => Store::station_key('moodle', $userid)];
        if ($DB->record_exists(Store::ROUNDS, $roundscope)) {
            throw new \LogicException('Voting station contains pupil data');
        }
        $actors = [];
        foreach ($DB->get_records('mmogame_aa_users', $scope, 'id ASC') as $actor) {
            $id = (int)$actor->id;
            foreach ([Store::MEMBERS, Store::EVENTS, Store::PROFILES] as $table) {
                if ($DB->record_exists($table, ['auserid' => $id])) {
                    throw new \LogicException('Voting station contains pupil data');
                }
            }
            $actors[] = $scope + ['id' => $id, 'splitnum' => (int)$actor->splitnum];
        }
        return $actors;
    }

    /**
     * Verify the identity namespace without exposing or deleting credentials.
     * Only the hashed collaboration GUID format is accepted, not legacy UUIDs.
     *
     * @param string $kind Activity identity kind.
     * @param int $station Station identity identifier.
     * @return bool Whether a matching identity record exists.
     */
    private static function valid_station(string $kind, int $station): bool {
        global $DB;
        if ($kind === 'moodle') {
            return $DB->record_exists('user', ['id' => $station]);
        }
        $credential = $DB->get_field('mmogame_aa_users_guid', 'guid', ['id' => $station]);
        return is_string($credential) && preg_match('/\Acg_[A-Za-z0-9_-]{43}\z/D', $credential) === 1;
    }

    /**
     * Establish ownership from station key, relational slots and a replayed terminal event trail.
     * No question-bank lookup is needed: erasure must not depend on questions still existing.
     *
     * @param \stdClass $round Stored round.
     * @param \stdClass $game Stored activity.
     * @param array $actors Actor to account and slot map.
     */
    private static function validate_round(\stdClass $round, \stdClass $game, array $actors): void {
        global $DB;
        if ((int)$round->numgame < 0 || (int)$round->numgame > (int)$game->numgame) {
            throw new \LogicException('Invalid voting period');
        }
        try {
            $state = json_decode($round->roundstate, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \LogicException('Invalid voting state', 0, $e);
        }
        $events = [];
        foreach ($DB->get_records(Store::EVENTS, ['roundid' => $round->id], 'id ASC', '*', 0, 20001) as $event) {
            $events[] = participant_mapping::project($event, ['auserid', 'action', 'answerid', 'baserevision',
                'revision', 'timecreated']);
        }
        $state = voting_backup::replay($state, $events, $game->mode);
        $question = participant_mapping::record($state['question'], ['entryid', 'questionid', 'text', 'options',
            'correctid'], ['options']);
        $options = [];
        foreach (participant_mapping::records($question['options']) as $option) {
            $option = participant_mapping::record($option, ['id', 'text']);
            $options[] = participant_mapping::integer($option['id'], 1);
        }
        if ($options !== $state['answers'] || !in_array($question['correctid'], $options, true)) {
            throw new \LogicException('Invalid voting question snapshot');
        }
        $players = [];
        $account = null;
        foreach ($DB->get_records(Store::MEMBERS, ['roundid' => $round->id], 'slotnum ASC') as $member) {
            $id = (int)$member->auserid;
            $identity = $actors[$id] ?? null;
            $slot = (int)$member->slotnum;
            if (
                !$identity || $slot !== count($players) || $identity[1] !== $slot ||
                ($account !== null && $identity[0] !== $account)
            ) {
                throw new \LogicException('Mixed or invalid voting membership');
            }
            $account = $identity[0];
            $players[] = $id;
        }
        if (
            $account === null || $players !== $state['players'] ||
            $round->groupkey !== Store::station_key($game->kinduser, $account)
        ) {
            throw new \LogicException('Voting station ownership mismatch');
        }
    }
}
