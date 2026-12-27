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

use mod_mmogame\local\backup\participant_mapping;
use mod_mmogame\local\database\mmogame_database;
use mod_mmogame\local\irt_provider;
use mod_mmogame\local\mmogame;
use mod_mmogame\local\mode_definition;
use mod_mmogame\local\type_erasure_provider;
use mod_mmogame\local\type_participant_provider;
use mod_mmogame\local\type_privacy_provider;
use mod_mmogame\local\type_provider;

/**
 * Anagram mode declarations, settings and activity data boundaries for MMOGame.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider implements
    irt_provider,
    type_erasure_provider,
    type_participant_provider,
    type_privacy_provider,
    type_provider {
    /** @var string[] Shared scoring modes which draw words for the whole station. */
    private const TEAM_MODES = ['splitcoop', 'splitrelay', 'unanimity', 'majority', 'splitteamrace'];

    /** @var string[] Modes which accept a split-screen layout. */
    private const SHARED_MODES = ['split', 'splitrace', ...self::TEAM_MODES];

    /**
     * Declare supported sources, identities, seat limits and launch classes.
     *
     * @return mode_definition[]
     */
    public function modes(): array {
        $modes = [];
        $limits = ['alone' => 1, 'aduel' => 1, 'split' => 9] + array_fill_keys(self::SHARED_MODES, 8);
        foreach ($limits as $name => $seats) {
            $modes[$name] = new mode_definition(
                get_string('mode_' . $name, 'mmogametype_anagram'),
                __NAMESPACE__ . '\\mmogametype_anagram_' . $name,
                'mmogametype_anagram/mmogametypeanagram' . $name,
                ['shortanswer'],
                ['moodlequestion'],
                ['moodle', 'guid'],
                $seats
            );
        }
        return $modes;
    }

    /**
     * Keep an existing station's mode and identity stable after the first admission.
     *
     * @param \stdClass $game Proposed activity settings.
     * @return array
     */
    public function validate(\stdClass $game): array {
        global $DB;
        $id = (int)($game->instance ?? $game->id ?? 0);
        if ($id && $DB->record_exists('mmogame_aa_users', ['mmogameid' => $id])) {
            $old = $DB->get_record('mmogame', ['id' => $id, 'type' => 'anagram'], 'mode,kinduser');
            if ($old && ($old->mode !== $game->mode || $old->kinduser !== $game->kinduser)) {
                return ['typemode' => 'collaborationnewactivity'];
            }
        }
        return [];
    }

    /**
     * Explain the relevant rules only for the selected mode.
     *
     * @param object $form Activity form.
     */
    public function define_form(object $form): void {
        // Team modes draw by station history instead of individual selection.
        if (method_exists($form, 'elementExists') && $form->elementExists('selection')) {
            foreach (self::TEAM_MODES as $mode) {
                $form->hideIf('selection', 'typemode', 'eq', 'anagram-' . $mode);
            }
        }
        foreach ($this->modes() as $mode => $definition) {
            $name = 'anagrambank' . $mode;
            $form->addElement('static', $name, '', get_string('bankhelp', 'mmogametype_anagram'));
            $form->hideIf($name, 'typemode', 'neq', 'anagram-' . $mode);
        }
        $help = [
            'aduel' => 'duelhelp',
            'splitrace' => 'racehelp',
            'splitcoop' => 'coophelp',
            'splitrelay' => 'relayhelp',
            'unanimity' => 'unanimityhelp',
            'majority' => 'majorityhelp',
            'splitteamrace' => 'teamracehelp',
        ];
        foreach ($help as $mode => $key) {
            $form->addElement('static', 'anagram' . $key, '', get_string($key, 'mmogametype_anagram'));
            $form->hideIf('anagram' . $key, 'typemode', 'neq', 'anagram-' . $mode);
        }
    }

    /**
     * This type has no extra editable fields.
     *
     * @param object $data Default values.
     */
    public function set_defaults(object $data): void {
    }

    /**
     * Keep only recognised layout options.
     *
     * @param \stdClass $game Activity settings.
     */
    public function prepare(\stdClass $game): void {
        $game->modeparams = $this->portable_params($game);
    }

    /**
     * Allow only a valid default split geometry. Never copy player state or secrets.
     *
     * @param \stdClass $game Activity settings.
     * @return string|null
     */
    public function portable_params(\stdClass $game): ?string {
        $value = $game->modeparams ?? null;
        if ($value === null || $value === '' || $value === '{}') {
            return $value;
        }
        $options = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        if (
            !in_array($game->mode, self::SHARED_MODES, true) ||
            !is_array($options) || count($options) !== 2 ||
            !is_int($options['splitx'] ?? null) || !is_int($options['splity'] ?? null) ||
            $options['splitx'] < 1 || $options['splity'] < 1 ||
            $options['splitx'] * $options['splity'] > ($game->mode === 'split' ? 9 : 8) ||
            ($game->mode !== 'split' && $options['splitx'] * $options['splity'] < 2) ||
            ($game->mode === 'splitteamrace' && $options['splitx'] * $options['splity'] < 4)
        ) {
            throw new \LogicException('Invalid Anagram layout options');
        }
        return json_encode($options, JSON_THROW_ON_ERROR);
    }

    /**
     * The common Anagram AMD module loads its own translations via core/str.
     *
     * @param \moodle_page $page Current page.
     * @param mode_definition $mode Selected mode.
     */
    public function client_strings(\moodle_page $page, mode_definition $mode): void {
    }

    /**
     * Restrict IRT to registered Anagram modes with a question bank.
     *
     * @param \stdClass $game Activity record.
     * @return bool
     */
    public function supports_irt(\stdClass $game): bool {
        return $game->type === 'anagram' && $game->qbank === 'moodlequestion' &&
            !in_array($game->mode, self::TEAM_MODES, true) && isset($this->modes()[$game->mode]);
    }

    /**
     * Read IRT inputs from the Anagram-owned attempt store.
     *
     * @param mmogame $game Game instance.
     * @param \context $context Activity context.
     * @param array|null $responses Responses.
     * @param array|null $mapqueries Questions.
     * @param array|null $mapusers Users.
     * @param string $filter Safe filter.
     * @param array $params Bound parameters.
     * @return array
     */
    public function read_irt(
        mmogame $game,
        \context $context,
        ?array &$responses,
        ?array &$mapqueries,
        ?array &$mapusers,
        string $filter,
        array $params
    ): array {
        if (!$this->supports_irt($game->get_rgame())) {
            throw new \moodle_exception('irtunsupported', 'mod_mmogame');
        }
        return irt_reader::read($game, $context, $responses, $mapqueries, $mapusers, $filter, $params);
    }

    /**
     * Reject links to actors or duel rounds outside the owning activity.
     *
     * @param int $gameid Activity identifier.
     */
    public function assert_activity_boundary(int $gameid): void {
        global $DB;
        $sql = 'SELECT 1 FROM {mmogame_anagram_attempts} d LEFT JOIN {mmogame_aa_users} p ON p.id = d.auserid ' .
            'WHERE ((d.mmogameid = ? AND (p.id IS NULL OR p.mmogameid <> ?)) ' .
            'OR (p.mmogameid = ? AND (d.mmogameid IS NULL OR d.mmogameid <> ?)))';
        if ($DB->record_exists_sql($sql, [$gameid, $gameid, $gameid, $gameid])) {
            throw new \LogicException('Cross-activity dependency requires review');
        }
        $sql = "SELECT 1
                  FROM {mmogame_anagram_attempts} a
             LEFT JOIN {mmogame_am_aduel_pairs} p ON p.id = a.numteam
                 WHERE a.numteam > 0 AND (a.mmogameid = ? OR p.mmogameid = ?)
                       AND (p.id IS NULL OR a.mmogameid <> p.mmogameid OR a.numgame <> p.numgame
                            OR (a.auserid <> p.auserid1 AND (p.auserid2 IS NULL OR a.auserid <> p.auserid2)))";
        if ($DB->record_exists_sql($sql, [$gameid, $gameid])) {
            throw new \LogicException('Unexpected Anagram round ownership');
        }
    }

    /**
     * Whether the activity has Anagram attempts.
     *
     * @param int $gameid Activity identifier.
     * @return bool
     */
    public function has_activity_data(int $gameid): bool {
        global $DB;
        return $DB->record_exists('mmogame_anagram_attempts', ['mmogameid' => $gameid]);
    }

    /**
     * Remove only the preflighted Anagram attempts.
     *
     * @param int $gameid Activity identifier.
     */
    public function delete_activity_data(int $gameid): void {
        global $DB;
        $DB->delete_records('mmogame_anagram_attempts', ['mmogameid' => $gameid]);
    }

    /**
     * Remove Anagram-specific actor data, without recursively invoking the parent.
     *
     * @param mmogame_database $db Database adapter.
     * @param \stdClass $game Activity.
     * @param int|null $actorid Actor identifier.
     */
    public function delete_actor_data(mmogame_database $db, \stdClass $game, ?int $actorid): void {
        if ($game->type !== 'anagram') {
            throw new \LogicException('Unexpected activity type');
        }
        $where = 'mmogameid = ?';
        $values = [$game->id];
        if ($actorid !== null) {
            $where .= ' AND auserid = ?';
            $values[] = $actorid;
        }
        $db->delete_records_select('mmogame_anagram_attempts', $where, $values);
    }

    /**
     * Count orphan Anagram records.
     *
     * @return array Orphan counts for Anagram-owned tables.
     */
    public function orphan_counts(): array {
        global $DB;
        return ['mmogame_anagram_attempts' => (int)$DB->count_records_sql(
            'SELECT COUNT(1) FROM {mmogame_anagram_attempts} c LEFT JOIN {mmogame} p ON p.id = c.mmogameid WHERE p.id IS NULL'
        )];
    }

    /**
     * The historical private projection is limited to eligible legacy Anagram modes.
     *
     * @param \stdClass $game Activity settings.
     * @return bool
     */
    public function permits_individual_projection(\stdClass $game): bool {
        return $game->type === 'anagram' && $game->mode === 'alone';
    }

    /**
     * Detect historical shared attempt markers.
     * @param array $scope Activity and actor identifiers.
     * @return bool
     */
    public function has_shared_markers(array $scope): bool {
        global $DB;
        return $DB->record_exists_select(
            'mmogame_anagram_attempts',
            'mmogameid = ? AND auserid = ? AND (numteam IS NOT NULL AND numteam <> 0)',
            [$scope['mmogameid'], $scope['auserid']]
        );
    }

    /**
     * Count scoped attempts without revealing answers.
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public function actor_counts(array $scope): array {
        global $DB;
        return ['anagram_attempts' => $DB->count_records('mmogame_anagram_attempts', $scope)];
    }

    /**
     * Export attempts after the parent approves the actor scope.
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public function project_actor(array $scope): array {
        return ['anagram_attempts' => \mmogametype_anagram\privacy\provider::project_account_attempts(
            $scope['mmogameid'],
            $scope['auserid']
        )];
    }

    /**
     * Preserve the reviewed Alone erasure boundary.
     *
     * @param \stdClass $game Stored activity.
     * @return bool
     */
    public function permits_solo_erasure(\stdClass $game): bool {
        return $game->type === 'anagram' && $game->mode === 'alone';
    }

    /**
     * Permit context erasure only for the already reviewed modes.
     *
     * @param \stdClass $game Stored activity.
     * @param bool $offline Whether all writers are isolated.
     * @return bool
     */
    public function permits_context_erasure(\stdClass $game, bool $offline): bool {
        return $game->type === 'anagram' &&
            !in_array($game->mode, self::TEAM_MODES, true) && isset($this->modes()[$game->mode]);
    }

    /**
     * Count scoped attempts and their current and foreign references.
     *
     * @param array $scope Activity and actor identifiers.
     * @param int $period Current activity period.
     * @return array
     */
    public function actor_reference_counts(array $scope, int $period): array {
        global $DB;
        $count = $DB->count_records('mmogame_anagram_attempts', $scope);
        return [
            'counts' => ['mmogame_anagram_attempts' => $count],
            'current' => $DB->count_records('mmogame_anagram_attempts', $scope + ['numgame' => $period]),
            'foreign' => $DB->count_records('mmogame_anagram_attempts', ['auserid' => $scope['auserid']]) - $count,
        ];
    }

    /**
     * Refuse attempts outside the approved historical period or with shared team markers.
     *
     * @param \stdClass $game Stored activity.
     * @param array $scope Activity and actor identifiers.
     * @param bool $allowcurrent Whether current records are approved.
     * @param bool $guid Whether this is the historical GUID policy.
     * @return array
     */
    public function actor_erasure_blockers(\stdClass $game, array $scope, bool $allowcurrent, bool $guid = false): array {
        global $DB;
        $blockers = [];
        foreach ($DB->get_records('mmogame_anagram_attempts', $scope, 'id ASC', 'id,numgame,numteam') as $row) {
            if ($row->numgame === null || (int)$row->numgame < 0 || (int)$row->numgame > (int)$game->numgame) {
                $blockers[] = $guid ? 'not_strictly_historical' : 'invalid_period';
            } else if (!$allowcurrent && (int)$row->numgame === (int)$game->numgame) {
                $blockers[] = 'not_strictly_historical';
            }
            if ($row->numteam !== null && (int)$row->numteam !== 0) {
                $blockers[] = 'legacy_team_or_code';
            }
        }
        return array_values(array_unique($blockers));
    }

    /**
     * Reject historical team markers before individual statistic recalculation.
     *
     * @param int $gameid Activity identifier.
     */
    public function assert_unshared_history(int $gameid): void {
        global $DB;
        if ($DB->record_exists_select('mmogame_anagram_attempts', 'mmogameid = ? AND numteam <> 0', [$gameid])) {
            throw new \LogicException('Historical team data require review');
        }
    }

    /**
     * Erase only the preflighted actor's Anagram attempts.
     *
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public function erase_actor_records(array $scope): array {
        global $DB;
        $count = $DB->count_records('mmogame_anagram_attempts', $scope);
        $DB->delete_records('mmogame_anagram_attempts', $scope);
        if ($DB->record_exists('mmogame_anagram_attempts', $scope)) {
            throw new \RuntimeException('Type erasure incomplete');
        }
        return ['mmogame_anagram_attempts' => $count];
    }

    /**
     * Predicate for compatibility discovery restricted to Anagram attempts.
     *
     * @return string
     */
    public function attempt_exists_sql(): string {
        return 'EXISTS (SELECT 1 FROM {mmogame_anagram_attempts} qa WHERE qa.mmogameid = g.id AND qa.auserid = au.id)';
    }

    /**
     * Anagram supports private Moodle Alone activities with either online selection algorithm.
     *
     * @param \stdClass $game Activity configuration.
     * @return bool
     */
    public function supports_participant_backup(\stdClass $game): bool {
        return $game->type === 'anagram' && $game->mode === 'alone' && $game->kinduser === 'moodle' &&
            $game->qbank === 'moodlequestion' &&
            in_array($game->selection ?? '', ['heuristic', 'irt'], true);
    }

    /**
     * Capture all supported Anagram-specific participant rows.
     *
     * @param \stdClass $game Source activity.
     * @param participant_mapping $mapping Source reference validator.
     * @return array
     */
    public function export_participants(\stdClass $game, participant_mapping $mapping): array {
        return participant_backup::export($game, $mapping);
    }

    /**
     * Restore Anagram-specific data inside the common transaction.
     *
     * @param \stdClass $game Destination activity.
     * @param array $data Type-specific payload.
     * @param participant_mapping $mapping Reference mapper.
     */
    public function restore_participants(\stdClass $game, array $data, participant_mapping $mapping): void {
        participant_backup::restore($game, $data, $mapping);
    }
}
