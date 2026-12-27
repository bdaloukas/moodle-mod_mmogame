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

namespace mod_mmogame\local\backup;

use mod_mmogame\local\mode\mmogame_collaborative_round as Round;
use mod_mmogame\local\mode\mmogame_collaborative_store as Store;
use mod_mmogame\local\mode\mmogame_collaborative_question as Question;
use mod_mmogame\local\mode\mmogame_collaborative_bank as Bank;
use mod_mmogame\local\mode\mmogame_collaborative_profiles as Profiles;
use mod_mmogame\local\mode\mmogame_collaborative_catalog as Catalog;
use mod_mmogame\local\mmogame;
use mod_mmogame\local\type_collaboration_provider;

/**
 * Transport terminal, fixed-station Moodle-account voting rounds.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class voting_backup {
    /**
     * @var string[] Round archive fields.
     */
    private const ROUND_FIELDS = ['numgame', 'groupkey', 'roundno', 'queryid', 'timecreated', 'timemodified'];
    /**
     * @var string[] Accepted request fields, excluding nonportable request keys.
     */
    private const EVENT_FIELDS = ['auserid', 'action', 'answerid', 'baserevision', 'revision', 'timecreated'];
    /**
     * @var string[] Profile fields.
     */
    private const PROFILE_FIELDS = ['numgame', 'auserid', 'nickname', 'avatar', 'palette'];

    /**
     * Whether the shared voting protocol is supported by this archive format.
     *
     * @param \stdClass $game Activity configuration.
     * @return bool
     */
    public static function supports(\stdClass $game): bool {
        return ($game->kinduser ?? '') === 'moodle' && Store::protocol($game) === type_collaboration_provider::VOTING;
    }

    /**
     * Replay accepted events from an empty round and verify the exact terminal state.
     * No request credential or archived derived result is trusted.
     *
     * @param mixed $state Stored state including its question snapshot.
     * @param mixed $events Accepted events in insertion order.
     * @param string $mode Expected voting rule.
     * @return array Replayed state.
     */
    public static function replay(mixed $state, mixed $events, string $mode): array {
        participant_mapping::record($state, ['mode', 'players', 'answers', 'phase', 'initial', 'current', 'result',
            'revision', 'question'], ['players', 'answers', 'initial', 'current', 'question']);
        if (
            $state['mode'] !== $mode || !is_array($state['players']) || !array_is_list($state['players']) ||
            !is_array($state['answers']) || !array_is_list($state['answers'])
        ) {
            throw new \LogicException('Invalid voting round state');
        }
        try {
            $replayed = Round::create($state['players'], $state['answers'], $mode);
            foreach (participant_mapping::records($events) as $event) {
                $event = participant_mapping::record($event, self::EVENT_FIELDS);
                $actor = participant_mapping::integer($event['auserid']);
                $base = participant_mapping::integer($event['baserevision']);
                $revision = participant_mapping::integer($event['revision']);
                participant_mapping::integer($event['timecreated']);
                if ($base !== $replayed['revision']) {
                    throw new \LogicException('Invalid voting event order');
                }
                if ($event['action'] === 'vote') {
                    $replayed = Round::submit($replayed, $actor, participant_mapping::integer($event['answerid'], 1));
                } else if ($event['action'] === 'close' && $actor === 0 && $event['answerid'] === null) {
                    $replayed = Round::close_unresolved($replayed);
                } else {
                    throw new \LogicException('Unknown voting event');
                }
                if ($revision !== $replayed['revision']) {
                    throw new \LogicException('Invalid voting event revision');
                }
            }
        } catch (\InvalidArgumentException $e) {
            throw new \LogicException('Invalid voting history', 0, $e);
        }
        $replayed['question'] = $state['question'];
        if ($replayed !== $state || !in_array($replayed['phase'], [Round::AGREED, Round::CLOSED], true)) {
            throw new \LogicException('Nonterminal or inconsistent voting history');
        }
        return $replayed;
    }

    /**
     * Check the archived question against the destination bank and map answer IDs in display order.
     *
     * @param array $state Replayed source state.
     * @param int $entryid Mapped bank entry ID.
     * @param participant_mapping $mapping Reference mapper.
     * @return array Mapped question snapshot.
     */
    private static function question(array $state, int $entryid, participant_mapping $mapping): array {
        global $DB;
        $q = participant_mapping::record(
            $state['question'],
            ['entryid', 'questionid', 'text', 'options', 'correctid'],
            ['options']
        );
        if ($mapping->question($q['entryid']) !== $entryid) {
            throw new \LogicException('Voting question reference mismatch');
        }
        $version = $mapping->version($q['questionid'], $entryid);
        $question = $DB->get_record('question', ['id' => $version, 'qtype' => 'multichoice'], '*', MUST_EXIST);
        if (
            !Bank::supports_format((int)$question->questiontextformat) ||
            !$DB->record_exists('qtype_multichoice_options', ['questionid' => $version, 'single' => 1])
        ) {
            throw new \LogicException('Unsupported voting question');
        }
        $answers = $DB->get_records('question_answers', ['question' => $version], 'id ASC');
        foreach ($answers as $answer) {
            if (!Bank::supports_format((int)$answer->answerformat)) {
                throw new \LogicException('Unsupported voting answer');
            }
        }
        try {
            $trusted = Question::snapshot($entryid, $version, $question->questiontext, $answers);
        } catch (\InvalidArgumentException $e) {
            throw new \LogicException('Unsupported voting snapshot', 0, $e);
        }
        $texts = array_column($trusted['options'], 'text', 'id');
        $options = [];
        $oldids = [];
        foreach (participant_mapping::records($q['options']) as $option) {
            $option = participant_mapping::record($option, ['id', 'text']);
            $oldids[] = $option['id'];
            $id = $mapping->answer($option['id'], $version);
            if (isset($options[$id]) || !isset($texts[$id]) || $texts[$id] !== $option['text']) {
                throw new \LogicException('Voting option changed');
            }
            $options[$id] = ['id' => $id, 'text' => $option['text']];
        }
        if (
            $q['text'] !== $trusted['text'] || $oldids !== $state['answers'] || count($options) !== count($texts) ||
            $mapping->answer($q['correctid'], $version) !== $trusted['correctid']
        ) {
            throw new \LogicException('Voting snapshot changed');
        }
        $trusted['options'] = array_values($options);
        return $trusted;
    }

    /**
     * Validate the source event trail and regenerate a destination state from mapped events.
     *
     * @param mixed $row Archived round.
     * @param \stdClass $game Activity record.
     * @param participant_mapping $mapping Reference mapper.
     * @param array $stations Source actor ID to source account and slot.
     * @return array Database round, mapped events and mapped players.
     */
    private static function map_round(mixed $row, \stdClass $game, participant_mapping $mapping, array $stations): array {
        $row = participant_mapping::record($row, array_merge(self::ROUND_FIELDS, ['state', 'events']), ['state', 'events']);
        $state = self::replay($row['state'], $row['events'], $game->mode);
        $epoch = $mapping->period($row['numgame']);
        $roundno = participant_mapping::integer($row['roundno'], 1);
        $entryid = $mapping->question($row['queryid']);
        $question = self::question($state, $entryid, $mapping);
        $players = [];
        $account = null;
        foreach ($state['players'] as $slot => $oldactor) {
            $identity = $stations[$oldactor] ?? null;
            if (!$identity || $identity['slot'] !== $slot || ($account !== null && $identity['user'] !== $account)) {
                throw new \LogicException('Voting station membership changed');
            }
            $account = $identity['user'];
            $players[] = $mapping->actor($oldactor);
        }
        if ($row['groupkey'] !== Store::station_key('moodle', $account)) {
            throw new \LogicException('Invalid source voting station');
        }
        $groupkey = Store::station_key('moodle', $mapping->user($account));
        $mapped = Round::create($players, array_column($question['options'], 'id'), $game->mode);
        $events = [];
        foreach ($row['events'] as $event) {
            $event = participant_mapping::record($event, self::EVENT_FIELDS);
            if ($event['action'] === 'vote') {
                $event['auserid'] = $mapping->actor($event['auserid']);
                $event['answerid'] = $mapping->answer($event['answerid'], $question['questionid']);
                $mapped = Round::submit($mapped, $event['auserid'], $event['answerid']);
            } else {
                $event['auserid'] = 0;
                $mapped = Round::close_unresolved($mapped);
            }
            $events[] = $event;
        }
        $mapped['question'] = $question;
        $record = ['mmogameid' => (int)$game->id, 'numgame' => $epoch, 'groupkey' => $groupkey,
            'roundno' => $roundno, 'queryid' => $entryid, 'roundstate' => json_encode($mapped, JSON_THROW_ON_ERROR),
            'timecreated' => participant_mapping::integer($row['timecreated']),
            'timemodified' => participant_mapping::integer($row['timemodified'])];
        if ($record['timemodified'] < $record['timecreated']) {
            throw new \LogicException('Invalid voting round timestamps');
        }
        return [$record, $events, $players];
    }

    /**
     * Capture every stored round and appearance row under the parent's activity lock.
     *
     * @param \stdClass $game Source activity.
     * @param participant_mapping $mapping Identity reference mapper.
     * @param array $stations Source actor identities.
     * @param callable $resource Portable shared resource exporter.
     * @param callable $mapresource Shared resource mapper for validation.
     * @return array
     */
    public static function backup(
        \stdClass $game,
        participant_mapping $mapping,
        array $stations,
        callable $resource,
        callable $mapresource
    ): array {
        global $DB;
        $data = ['rounds' => [], 'profiles' => []];
        $scope = ['mmogameid' => (int)$game->id];
        foreach ($DB->get_records(Store::ROUNDS, $scope, 'numgame ASC, groupkey ASC, roundno ASC', '*', 0, 20001) as $record) {
            $row = participant_mapping::project($record, self::ROUND_FIELDS);
            $row['state'] = json_decode($record->roundstate, true, 32, JSON_THROW_ON_ERROR);
            $row['events'] = [];
            foreach ($DB->get_records(Store::EVENTS, ['roundid' => $record->id], 'id ASC', '*', 0, 20001) as $event) {
                $row['events'][] = participant_mapping::project($event, self::EVENT_FIELDS);
            }
            $members = $DB->get_records(Store::MEMBERS, ['roundid' => $record->id], 'slotnum ASC');
            $slots = [];
            foreach ($members as $member) {
                $slots[(int)$member->slotnum] = (int)$member->auserid;
            }
            if ($slots !== ($row['state']['players'] ?? null)) {
                throw new \LogicException('Voting members disagree with stored state');
            }
            $data['rounds'][] = $row;
        }
        foreach ($DB->get_records(Store::PROFILES, $scope, 'id ASC', '*', 0, 20001) as $record) {
            $row = participant_mapping::project($record, self::PROFILE_FIELDS);
            $row['avatar'] = $resource('avatarid', $row['avatar']);
            $row['palette'] = $resource('colorpaletteid', $row['palette']);
            $data['profiles'][] = $row;
        }
        self::mapped($game, $data, $mapping, $stations, $mapresource);
        return $data;
    }

    /**
     * Validate the complete voting envelope, sequence, and all dependent appearances.
     *
     * @param \stdClass $game Activity record.
     * @param array $data Voting archive.
     * @param participant_mapping $mapping Reference mapper.
     * @param array $stations Source actor identities.
     * @param callable $mapresource Shared resource mapper.
     * @return array Mapped rounds and profiles.
     */
    private static function mapped(
        \stdClass $game,
        array $data,
        participant_mapping $mapping,
        array $stations,
        callable $mapresource
    ): array {
        participant_mapping::record($data, ['rounds', 'profiles'], ['rounds', 'profiles']);
        $groups = $membership = $rounds = $profiles = [];
        foreach (participant_mapping::records($data['rounds']) as $row) {
            [$record, $events, $players] = self::map_round($row, $game, $mapping, $stations);
            $key = $record['numgame'] . ':' . $record['groupkey'];
            if (!isset($groups[$key])) {
                $groups[$key] = ['count' => 0, 'players' => $players, 'queries' => []];
            }
            $group = &$groups[$key];
            if (
                $record['roundno'] !== ++$group['count'] || $group['players'] !== $players ||
                isset($group['queries'][$record['queryid']])
            ) {
                throw new \LogicException('Invalid voting round sequence');
            }
            $group['queries'][$record['queryid']] = true;
            unset($group);
            foreach ($players as $actor) {
                $membership[$record['numgame'] . ':' . $actor] = $key;
            }
            $rounds[] = [$record, $events, $players];
        }
        $usedactors = [];
        foreach (array_keys($stations) as $oldactor) {
            $usedactors[$mapping->actor($oldactor)] = true;
        }
        foreach ($rounds as [, , $players]) {
            foreach ($players as $actor) {
                unset($usedactors[$actor]);
            }
        }
        if ($usedactors) {
            throw new \LogicException('Unattributed voting actor');
        }
        $appearances = [];
        foreach (participant_mapping::records($data['profiles']) as $row) {
            $row = participant_mapping::record($row, self::PROFILE_FIELDS, ['avatar', 'palette']);
            $epoch = $mapping->period($row['numgame']);
            $actor = $mapping->actor($row['auserid']);
            $key = $membership[$epoch . ':' . $actor] ?? null;
            if (
                $key === null || isset($appearances[$key][$actor]) ||
                ($row['nickname'] !== null && !is_string($row['nickname']))
            ) {
                throw new \LogicException('Invalid voting profile membership');
            }
            $profile = ['nickname' => (string)$row['nickname'], 'avatar' => $mapresource('avatarid', $row['avatar']),
                'palette' => $mapresource('colorpaletteid', $row['palette'])];
            $appearances[$key][$actor] = $profile;
            $profiles[] = ['mmogameid' => (int)$game->id, 'numgame' => $epoch, 'auserid' => $actor,
                'nickname' => $row['nickname'], 'avatar' => $profile['avatar'], 'palette' => $profile['palette']];
        }
        if ($appearances) {
            $catalog = Catalog::load();
            foreach ($appearances as $key => $rows) {
                $ordered = [];
                foreach ($groups[$key]['players'] as $actor) {
                    if (!isset($rows[$actor])) {
                        throw new \LogicException('Incomplete voting profiles');
                    }
                    $ordered[] = $rows[$actor];
                }
                try {
                    Profiles::validate($ordered, count($ordered), $catalog);
                } catch (\InvalidArgumentException $e) {
                    throw new \LogicException('Invalid voting appearance', 0, $e);
                }
            }
        }
        return [$rounds, $profiles];
    }

    /**
     * Insert the complete validated round and event graph under the parent's transaction.
     *
     * @param \stdClass $game Destination activity.
     * @param array $data Archive.
     * @param participant_mapping $mapping Reference mapper.
     * @param array $stations Source actor identities.
     * @param callable $mapresource Resource mapper.
     */
    public static function restore(
        \stdClass $game,
        array $data,
        participant_mapping $mapping,
        array $stations,
        callable $mapresource
    ): void {
        global $DB;
        [$rounds, $profiles] = self::mapped($game, $data, $mapping, $stations, $mapresource);
        foreach ($rounds as [$record, $events, $players]) {
            $id = $DB->insert_record(Store::ROUNDS, (object)$record);
            foreach ($players as $slot => $actor) {
                $DB->insert_record(Store::MEMBERS, (object)['roundid' => $id, 'auserid' => $actor, 'slotnum' => $slot]);
            }
            foreach ($events as $event) {
                $DB->insert_record(Store::EVENTS, (object)(['roundid' => $id, 'requestkey' => mmogame::createkey()] + $event));
            }
        }
        foreach ($profiles as $profile) {
            $DB->insert_record(Store::PROFILES, (object)$profile);
        }
    }
}
