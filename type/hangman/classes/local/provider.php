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

namespace mmogametype_hangman\local;

use mod_mmogame\local\backup\participant_mapping;
use mod_mmogame\local\database\mmogame_database;
use mod_mmogame\local\mode_definition;
use mod_mmogame\local\type_erasure_provider;
use mod_mmogame\local\type_online_irt_erasure_provider;
use mod_mmogame\local\type_participant_provider;
use mod_mmogame\local\type_privacy_provider;
use mod_mmogame\local\type_provider;
use mod_mmogame\privacy\private_type_history;
use stdClass;

/**
 * Hangman mode, launch, storage and account export policy for the MMOGame type registry.
 *
 * @package mmogametype_hangman
 * @copyright 2026 Vasilis Daloukas
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider implements
    type_erasure_provider,
    type_online_irt_erasure_provider,
    type_participant_provider,
    type_privacy_provider,
    type_provider {
    /** @var string[] Owned tables in deletion order. */
    private const TABLES = [mmogametype_hangman::ATTEMPTS, mmogametype_hangman::ROUNDS];

    /**
     * Declare the three modes and their local seat limits.
     *
     * @return mode_definition[]
     */
    public function modes(): array {
        $modes = [];
        foreach (['alone' => 2, 'aduel' => 2, 'step' => 1] as $name => $seats) {
            $modes[$name] = new mode_definition(
                get_string('mode_' . $name, 'mmogametype_hangman'),
                __NAMESPACE__ . '\\mmogametype_hangman_' . $name,
                'mmogametype_hangman/mmogametypehangman' . $name,
                ['shortanswer'],
                ['moodlequestion'],
                ['moodle', 'guid'],
                $seats,
            );
        }
        return $modes;
    }

    /**
     * Reject empty category selections and incompatible changes to an active game.
     *
     * @param stdClass $game Activity settings.
     * @return array
     */
    public function validate(stdClass $game): array {
        global $DB;
        $errors = [];
        if (
            property_exists($game, 'categoryid1') && empty($game->categoryid1) &&
            empty($game->categoryid2) && empty($game->categoryid3)
        ) {
            $errors['categoryid1'] = 'sourcemodule_questioncategory';
        }
        // Reusing a live game would reinterpret attempts, seats or Step round IDs as a different mode.
        $id = (int)($game->instance ?? $game->id ?? 0);
        if ($id && ($old = $DB->get_record('mmogame', ['id' => $id, 'type' => 'hangman'], 'id,mode,kinduser'))) {
            if (
                ($old->mode !== $game->mode || $old->kinduser !== $game->kinduser) &&
                ($this->has_activity_data($id) || $DB->record_exists('mmogame_aa_users', ['mmogameid' => $id]) ||
                $DB->record_exists_select('mmogame_aa_states', 'mmogameid = ? AND state <> 0', [$id]))
            ) {
                $errors['typemode'] = 'gametypechangeunsupported';
            }
        }
        return $errors;
    }

    /**
     * Explain which short answers qualify for play.
     *
     * @param object $form Activity form.
     */
    public function define_form(object $form): void {
        $form->addElement(
            'static',
            'hangmanbank',
            get_string('pluginname', 'mmogametype_hangman'),
            get_string('bankhelp', 'mmogametype_hangman')
        );
        foreach (\mod_mmogame\local\type_registry::all() as $type => $provider) {
            if ($type !== 'hangman') {
                foreach (array_keys($provider->modes()) as $name) {
                    $form->hideIf('hangmanbank', 'typemode', 'eq', $type . '-' . $name);
                }
            }
        }
    }

    /**
     * Keep the shared Moodle form defaults.
     *
     * @param object $data Existing form data.
     */
    public function set_defaults(object $data): void {
        // There are no additional editable settings.
    }

    /**
     * Discard client values for unused mode parameters.
     *
     * @param stdClass $game Activity settings.
     */
    public function prepare(stdClass $game): void {
        // Seat count is a per-device decision, never a setting or a secret in the launch page.
        $game->modeparams = null;
    }

    /**
     * Allow only an empty configuration in a settings backup.
     *
     * @param stdClass $game Activity settings.
     * @return string|null
     */
    public function portable_params(stdClass $game): ?string {
        if (!in_array($game->modeparams ?? null, [null, '', '{}'], true)) {
            throw new \LogicException('Unexpected Hangman mode parameters');
        }
        return null;
    }

    /**
     * Load the scoped game stylesheet before the page header.
     *
     * @param \moodle_page $page Moodle page.
     * @param mode_definition $mode Selected mode definition.
     */
    public function client_strings(\moodle_page $page, mode_definition $mode): void {
        // The authenticated intro call supplies strings in the player's current language.
        $page->requires->css('/mod/mmogame/type/hangman/styles.css');
    }

    /**
     * Check that all actor, pair and round links stay inside the activity.
     *
     * @param int $gameid Activity instance identifier.
     */
    public function assert_activity_boundary(int $gameid): void {
        global $DB;
        $sql = 'SELECT 1 FROM {mmogame_hangman_attempts} a
                  JOIN {mmogame_aa_users} u ON u.id = a.auserid
                 WHERE a.mmogameid <> u.mmogameid AND (a.mmogameid = ? OR u.mmogameid = ?)';
        if ($DB->record_exists_sql($sql, [$gameid, $gameid])) {
            throw new \LogicException('Hangman attempt refers to another activity');
        }
        // Team IDs use distinct namespaces in ADuel and Step.
        foreach (['aduel' => mmogametype_hangman::PAIRS, 'step' => mmogametype_hangman::ROUNDS] as $mode => $table) {
            $sql = "SELECT 1 FROM {mmogame_hangman_attempts} a
                      JOIN {mmogame} g ON g.id = a.mmogameid
                      JOIN {{$table}} t ON t.id = a.numteam
                     WHERE g.type = ? AND g.mode = ? AND (a.mmogameid = ? OR t.mmogameid = ?)
                       AND (a.mmogameid <> t.mmogameid OR a.numgame <> t.numgame)";
            if ($DB->record_exists_sql($sql, ['hangman', $mode, $gameid, $gameid])) {
                throw new \LogicException('Hangman round or pair belongs to another game');
            }
        }
    }

    /**
     * Check for player attempts or a teacher-created shared word.
     *
     * @param int $gameid Activity instance identifier.
     * @return bool
     */
    public function has_activity_data(int $gameid): bool {
        global $DB;
        foreach (self::TABLES as $table) {
            if ($DB->record_exists($table, ['mmogameid' => $gameid])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Remove the preflighted words before the parent deletes its actors.
     *
     * @param int $gameid Activity instance identifier.
     */
    public function delete_activity_data(int $gameid): void {
        global $DB;
        foreach (self::TABLES as $table) {
            $DB->delete_records($table, ['mmogameid' => $gameid]);
        }
    }

    /**
     * Remove attempts for one actor or reset all seats within the activity.
     *
     * @param mmogame_database $db Database adapter.
     * @param stdClass $game Activity settings.
     * @param int|null $actorid Actor to remove, or null for all local actors.
     */
    public function delete_actor_data(mmogame_database $db, stdClass $game, ?int $actorid): void {
        if ($actorid === null) {
            foreach (self::TABLES as $table) {
                $db->delete_records_select($table, 'mmogameid = ?', [$game->id]);
            }
            return;
        }
        // The parent also deletes the pair. Do not silently detach another player's history.
        if (
            $db->count_records_select(
                mmogametype_hangman::PAIRS,
                'mmogameid = ? AND (auserid1 = ? OR auserid2 = ?) AND auserid2 IS NOT NULL',
                [$game->id, $actorid, $actorid]
            ) > 0
        ) {
            throw new \LogicException('Matched duel requires shared history review');
        }
        $db->delete_records_select(mmogametype_hangman::ATTEMPTS, 'mmogameid = ? AND auserid = ?', [$game->id, $actorid]);
    }

    /**
     * Count rows that no longer have an owning activity.
     *
     * @return array
     */
    public function orphan_counts(): array {
        global $DB;
        $counts = [];
        foreach (self::TABLES as $table) {
            $counts[$table] = (int)$DB->count_records_sql(
                "SELECT COUNT(1) FROM {{$table}} h LEFT JOIN {mmogame} g ON g.id = h.mmogameid WHERE g.id IS NULL"
            );
        }
        return $counts;
    }

    /**
     * Only a reviewed independent Moodle-account mode may expose personal results.
     *
     * @param stdClass $game Activity settings.
     * @return bool
     */
    public function permits_individual_projection(stdClass $game): bool {
        return $this->supports_participant_backup($game);
    }

    /**
     * Withhold personal results if the activity has ambiguous identities or linked history.
     *
     * @param array $scope Activity and actor identifiers.
     * @return bool
     */
    public function has_shared_markers(array $scope): bool {
        return private_type_history::has_shared_history(mmogametype_hangman::ATTEMPTS, (int)$scope['mmogameid']);
    }

    /**
     * Count started words, excluding future words reserved in a batch.
     *
     * @param array $scope Approved activity and actor identifiers.
     * @return array
     */
    public function actor_counts(array $scope): array {
        global $DB;
        return ['hangman_attempts' => $DB->count_records_select(
            mmogametype_hangman::ATTEMPTS,
            'mmogameid = ? AND auserid = ? AND timestart > 0',
            [$scope['mmogameid'], $scope['auserid']]
        )];
    }

    /**
     * Expose only approved individual result summaries, not private game state or credentials.
     *
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public function project_actor(array $scope): array {
        return ['hangman_attempts' => private_type_history::project(mmogametype_hangman::ATTEMPTS, $scope)];
    }

    /**
     * Permit only reviewed disabled private-account Alone erasure after parent approval.
     *
     * @param stdClass $game Activity settings.
     * @return bool
     */
    public function permits_solo_erasure(stdClass $game): bool {
        return $this->supports_participant_backup($game);
    }

    /**
     * Permit whole-context erasure for the reviewed Alone configuration only.
     *
     * @param stdClass $game Activity settings.
     * @param bool $offline Whether writers are offline.
     * @return bool
     */
    public function permits_context_erasure(stdClass $game, bool $offline): bool {
        return $this->supports_participant_backup($game) &&
            !private_type_history::has_shared_history(mmogametype_hangman::ATTEMPTS, (int)$game->id);
    }

    /**
     * Count owned attempts, including future word reservations.
     *
     * @param array $scope Activity and actor identifiers.
     * @param int $period Current activity period.
     * @return array
     */
    public function actor_reference_counts(array $scope, int $period): array {
        return private_type_history::reference_counts(mmogametype_hangman::ATTEMPTS, $scope, $period);
    }

    /**
     * Review owned attempts and disallow mixed attribution or unsupported periods.
     *
     * @param stdClass $game Activity settings.
     * @param array $scope Activity and actor identifiers.
     * @param bool $allowcurrent Current period approval.
     * @param bool $guid GUID policy.
     * @return array
     */
    public function actor_erasure_blockers(stdClass $game, array $scope, bool $allowcurrent, bool $guid = false): array {
        return private_type_history::blockers(mmogametype_hangman::ATTEMPTS, $game, $scope, $allowcurrent, $guid);
    }

    /**
     * Refuse shared history before the parent reconciles aggregates.
     *
     * @param int $gameid Activity identifier.
     */
    public function assert_unshared_history(int $gameid): void {
        private_type_history::assert_unshared(mmogametype_hangman::ATTEMPTS, $gameid);
    }

    /**
     * Delete only the parent-approved actor's attempts, including reservations.
     *
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public function erase_actor_records(array $scope): array {
        return private_type_history::erase(mmogametype_hangman::ATTEMPTS, $scope);
    }

    /**
     * SQL for parent compatibility discovery.
     *
     * @return string
     */
    public function attempt_exists_sql(): string {
        return 'EXISTS (SELECT 1 FROM {mmogame_hangman_attempts} h WHERE h.mmogameid = g.id AND h.auserid = au.id)';
    }

    /**
     * Preserve online calibration in this reviewed private mode, without enabling saved IRT reports.
     *
     * @param stdClass $game Activity settings.
     * @return bool
     */
    public function permits_online_irt_erasure(stdClass $game): bool {
        return $this->supports_participant_backup($game) && $game->selection === 'irt';
    }

    /**
     * Only independent Moodle-account Alone history has unambiguous attribution.
     *
     * @param stdClass $game Activity configuration.
     * @return bool
     */
    public function supports_participant_backup(stdClass $game): bool {
        return $game->type === 'hangman' && $game->mode === 'alone' && $game->kinduser === 'moodle' &&
            $game->qbank === 'moodlequestion' && in_array($game->selection ?? '', ['heuristic', 'irt'], true);
    }

    /**
     * Export validated word attempts without access keys.
     *
     * @param stdClass $game Source activity.
     * @param participant_mapping $mapping Source reference validator.
     * @return array
     */
    public function export_participants(stdClass $game, participant_mapping $mapping): array {
        return participant_backup::export($game, $mapping);
    }

    /**
     * Restore validated word attempts inside the parent transaction.
     *
     * @param stdClass $game Destination activity.
     * @param array $data Type-specific payload.
     * @param participant_mapping $mapping Destination reference mapper.
     */
    public function restore_participants(stdClass $game, array $data, participant_mapping $mapping): void {
        participant_backup::restore($game, $data, $mapping);
    }
}
