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

namespace mmogametype_crossword\local;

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
 * Crossword mode registration, settings and board ownership.
 *
 * @package mmogametype_crossword
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider implements
    type_erasure_provider,
    type_online_irt_erasure_provider,
    type_participant_provider,
    type_privacy_provider,
    type_provider {
    /** @var string Component name. */
    public const COMPONENT = 'mmogametype_crossword';
    /** @var string Only table owned by this subplugin. */
    public const TABLE = 'mmogame_crossword_boards';
    /** @var array Maximum number of seats per mode. */
    public const MODES = ['split' => 9, 'alone' => 1, 'aduel' => 1, 'splitrace' => 8, 'cooperative' => 2];
    /** @var array Initial settings on new activities. */
    private const DEFAULTS = ['seats' => 2, 'words' => 4];
    /** @var array Strings required by the AMD module. */
    private const STRINGS = [
        'mode_alone', 'mode_aduel', 'mode_splitrace', 'mode_cooperative', 'mode_split',
        'intro_alone', 'intro_aduel', 'intro_splitrace', 'intro_cooperative', 'bonus',
        'duelwait', 'duelplay', 'duelnew', 'duellast', 'win',
        'loss', 'draw', 'racewait', 'finish', 'place',
        'winner', 'rolecomplete', 'team', 'teamscore', 'jointnext',
        'roles',
        'title', 'seats', 'player', 'start', 'choose', 'palette', 'loading', 'waiting', 'results', 'emptybank',
        'round', 'points', 'rank', 'across', 'down', 'previous', 'next', 'check', 'erase', 'reveal', 'confirm',
        'again', 'incomplete', 'correct', 'revealed', 'complete', 'another', 'retry', 'error', 'changed',
        'keyboard', 'keyhelp', 'controls', 'letters', 'expand', 'resume', 'grid', 'cancel',
    ];

    /**
     * List declared modes.
     *
     * @return mode_definition[] Modes keyed by stored identifier.
     */
    public function modes(): array {
        $modes = [];
        foreach (self::MODES as $name => $limit) {
            $modes[$name] = new mode_definition(
                get_string('mode_' . $name, self::COMPONENT),
                mmogametype_crossword_split::class,
                self::COMPONENT . '/mmogametypecrossword' . $name,
                ['shortanswer'],
                ['moodlequestion'],
                ['moodle', 'guid'],
                $limit
            );
        }
        return $modes;
    }

    /**
     * Validate mode-specific configuration without modifying data.
     *
     * @param \stdClass $game Proposed configuration.
     * @return array Form field names mapped to language string identifiers.
     */
    public function validate(stdClass $game): array {
        $errors = [];
        if ($this->conflicts_with_play($game)) {
            $errors['typemode'] = 'collaborationnewactivity';
        }
        if (!empty($game->selection) && !in_array($game->selection, ['heuristic', 'irt'], true)) {
            $errors['selection'] = 'selectioninvalid';
        }
        foreach (self::DEFAULTS as $field => $default) {
            $name = self::form_field($game, $field);
            $race = $field === 'seats' && $game->mode === 'splitrace';
            if (isset($game->$name) && (!self::valid($field, $game->$name, $game->mode) || ($race && (int)$game->$name < 2))) {
                $errors[$name] = 'unknowngametype';
            }
        }
        return $errors;
    }

    /**
     * The race selector starts at two. Also accept the shared seats field from existing callers.
     *
     * @param stdClass $game Submitted game.
     * @param string $key Option name.
     * @return string
     */
    private static function form_field(stdClass $game, string $key): string {
        if ($key === 'seats' && $game->mode === 'splitrace' && isset($game->typecrossword_raceseats)) {
            return 'typecrossword_raceseats';
        }
        return 'typecrossword_' . $key;
    }

    /**
     * Preserve the identity and roster of a started station, including on partial updates.
     *
     * @param stdClass $game Proposed record.
     * @return bool
     */
    private function conflicts_with_play(stdClass $game): bool {
        global $DB;
        $id = (int)($game->instance ?? $game->id ?? 0);
        if (!$id || !$this->has_activity_data($id)) {
            return false;
        }
        $old = $DB->get_record('mmogame', ['id' => $id], '*', MUST_EXIST);
        if ($old->mode !== $game->mode || $old->kinduser !== $game->kinduser) {
            return true;
        }
        $field = self::form_field($game, 'seats');
        return $old->mode === 'splitrace' && (int)($game->$field ?? self::options($game)['seats']) !== self::options($old)['seats'];
    }

    /**
     * Validate a single numeric option before serialisation.
     *
     * @param string $key Option name.
     * @param mixed $value Submitted option.
     * @param string $mode Selected mode.
     * @return bool
     */
    private static function valid(string $key, mixed $value, string $mode = 'split'): bool {
        return isset(self::DEFAULTS[$key]) && (is_int($value) || is_string($value))
            && preg_match('/^[1-9]$/D', (string)$value)
            && (int)$value <= ($key === 'seats' && $mode !== 'splitrace' ? 9 : 8)
            && ($key !== 'words' || (int)$value >= 2);
    }

    /**
     * Add type-specific form fields.
     *
     * @param object $form Moodle form.
     */
    public function define_form(object $form): void {
        foreach (['seats' => 'split', 'raceseats' => 'splitrace', 'words' => null] as $input => $only) {
            $key = $input === 'raceseats' ? 'seats' : $input;
            $options = range($input === 'seats' ? 1 : 2, $input === 'seats' ? 9 : 8);
            $field = 'typecrossword_' . $input;
            $form->addElement('select', $field, get_string($key, self::COMPONENT), array_combine($options, $options));
            $form->addHelpButton($field, $key, self::COMPONENT);
            $form->setDefault($field, self::DEFAULTS[$key]);
            if ($only !== null) {
                $form->hideIf($field, 'typemode', 'neq', 'crossword-' . $only);
                continue;
            }
            foreach (\mod_mmogame\local\type_registry::all() as $type => $provider) {
                foreach ($provider->modes() as $mode => $definition) {
                    if ($type !== 'crossword') {
                        $form->hideIf($field, 'typemode', 'eq', $type . '-' . $mode);
                    }
                }
            }
        }
    }

    /**
     * Decode settings without accepting opaque data from backups.
     *
     * @param object $game Activity record.
     * @return array
     */
    public static function options(object $game): array {
        $settings = self::DEFAULTS;
        $params = json_decode(($game->modeparams ?? '') ?: '{}', false, 8, JSON_THROW_ON_ERROR);
        if (!$params instanceof stdClass) {
            throw new \LogicException('Invalid crossword settings');
        }
        foreach ($params as $key => $value) {
            if (!self::valid($key, $value, $game->mode ?? 'split')) {
                throw new \LogicException('Invalid crossword setting');
            }
            $settings[$key] = (int)$value;
        }
        $settings['seats'] = self::seat_count($game->mode ?? 'split', $settings['seats']);
        return $settings;
    }

    /**
     * Authoritative station size outside the original variable-size Split mode.
     *
     * @param string $mode Stored mode.
     * @param int $seats Requested size.
     * @return int
     */
    private static function seat_count(string $mode, int $seats): int {
        return match ($mode) {
            'alone', 'aduel' => 1,
            'cooperative' => 2,
            'splitrace' => max(2, $seats),
            default => $seats,
        };
    }

    /**
     * Restore type-specific form defaults.
     *
     * @param object $data Default values.
     */
    public function set_defaults(object $data): void {
        foreach (self::options($data) as $key => $value) {
            $data->{'typecrossword_' . $key} = $value;
        }
        $data->typecrossword_raceseats = min(8, max(2, $data->typecrossword_seats));
    }

    /**
     * Prepare type-specific fields for persistence.
     *
     * @param \stdClass $game Proposed configuration.
     */
    public function prepare(stdClass $game): void {
        if ($this->conflicts_with_play($game)) {
            throw new \moodle_exception('collaborationnewactivity', 'mod_mmogame');
        }
        // A form can change a not-yet-played Split with nine seats to a smaller fixed race.
        // Parse the previous saved settings using the Split limit when a new race size is supplied.
        $source = $game;
        if ($game->mode === 'splitrace' && isset($game->{self::form_field($game, 'seats')})) {
            $source = clone $game;
            $source->mode = 'split';
        }
        $settings = self::options($source);
        foreach ($settings as $key => $value) {
            $field = self::form_field($game, $key);
            if (isset($game->$field) && !self::valid($key, $game->$field, $game->mode)) {
                throw new \moodle_exception('unknowngametype', 'mod_mmogame');
            }
            $settings[$key] = (int)($game->$field ?? $value);
        }
        if ($game->mode === 'splitrace' && $settings['seats'] < 2) {
            throw new \moodle_exception('unknowngametype', 'mod_mmogame');
        }
        $settings['seats'] = self::seat_count($game->mode, $settings['seats']);
        $game->modeparams = json_encode($settings, JSON_THROW_ON_ERROR);
    }

    /**
     * Allowlist portable mode parameters; reject unsupported values.
     *
     * @param \stdClass $game Activity settings.
     * @return string|null
     */
    public function portable_params(stdClass $game): ?string {
        return json_encode(self::options($game), JSON_THROW_ON_ERROR);
    }

    /**
     * Register type-specific client strings.
     *
     * @param \moodle_page $page Current page.
     * @param mode_definition $mode Selected mode.
     */
    public function client_strings(\moodle_page $page, mode_definition $mode): void {
        $page->requires->strings_for_js(self::STRINGS, self::COMPONENT);
        $page->requires->css('/mod/mmogame/type/crossword/styles.css');
    }

    /**
     * Refuse cross-activity references in the type's storage.
     * @param int $gameid Activity identifier.
     */
    public function assert_activity_boundary(int $gameid): void {
        global $DB;
        $sql = 'SELECT 1 FROM {mmogame_crossword_boards} b
             LEFT JOIN {mmogame_aa_users} u ON u.id = b.auserid
                 WHERE (b.mmogameid = ? AND (u.id IS NULL OR u.mmogameid <> ?))
                    OR (u.mmogameid = ? AND b.mmogameid <> ?)';
        $links = 'SELECT 1 FROM {mmogame_crossword_boards} b
               LEFT JOIN {mmogame_crossword_boards} r ON r.id = b.roundid
                   WHERE b.roundid <> 0 AND (b.mmogameid = ? OR r.mmogameid = ?)
                     AND (r.id IS NULL OR r.roundid <> r.id OR b.mmogameid <> r.mmogameid OR b.numgame <> r.numgame)';
        if (
            $DB->record_exists_sql($sql, [$gameid, $gameid, $gameid, $gameid]) ||
            $DB->record_exists_sql($links, [$gameid, $gameid])
        ) {
            throw new \LogicException('Crossword board and player activities differ');
        }
    }

    /**
     * Whether any type-specific records belong to the activity.
     * @param int $gameid Activity identifier.
     * @return bool
     */
    public function has_activity_data(int $gameid): bool {
        global $DB;
        return $DB->record_exists(self::TABLE, ['mmogameid' => $gameid]);
    }

    /**
     * Delete only type-owned records for the activity after preflight.
     * @param int $gameid Activity identifier.
     */
    public function delete_activity_data(int $gameid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['mmogameid' => $gameid]);
    }

    /**
     * Remove type-specific actor records using the existing database abstraction.
     * @param mmogame_database $db Database adapter.
     * @param \stdClass $game Activity.
     * @param int|null $actorid Actor identifier, or null for all activity actors.
     */
    public function delete_actor_data(mmogame_database $db, stdClass $game, ?int $actorid): void {
        if ($actorid === null) {
            $db->delete_records_select(self::TABLE, 'mmogameid = ?', [$game->id]);
        } else {
            if (
                $db->get_record_select(
                    self::TABLE,
                    'mmogameid = ? AND auserid = ? AND roundid > 0',
                    [$game->id, $actorid],
                    'COUNT(1) AS total'
                )->total > 0
            ) {
                throw new \LogicException('Linked rounds require whole-activity cleanup');
            }
            $db->delete_records_select(self::TABLE, 'mmogameid = ? AND auserid = ?', [$game->id, $actorid]);
        }
    }

    /**
     * Count orphan records without modifying storage.
     *
     * @return array Read-only orphan counts keyed by the type's storage names.
     */
    public function orphan_counts(): array {
        global $DB;
        $sql = 'SELECT COUNT(1) FROM {mmogame_crossword_boards} b
             LEFT JOIN {mmogame} g ON g.id = b.mmogameid
             LEFT JOIN {mmogame_aa_users} u ON u.id = b.auserid AND u.mmogameid = b.mmogameid
                 WHERE g.id IS NULL OR u.id IS NULL';
        return [self::TABLE => (int)$DB->count_records_sql($sql)];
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
        return private_type_history::has_shared_history(self::TABLE, (int)$scope['mmogameid']);
    }

    /**
     * Return non-sensitive counts for the scoped actor.
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public function actor_counts(array $scope): array {
        global $DB;
        return ['crossword_boards' => $DB->count_records(self::TABLE, $scope)];
    }

    /**
     * Expose only approved individual result summaries, not private game state or credentials.
     *
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public function project_actor(array $scope): array {
        return ['crossword_boards' => private_type_history::project(self::TABLE, $scope)];
    }

    /**
     * Admit only the explicitly reviewed individually attributable Moodle-account configurations.
     *
     * @param stdClass $game Activity settings.
     * @return bool
     */
    public function permits_solo_erasure(stdClass $game): bool {
        return $this->supports_participant_backup($game);
    }

    /**
     * Whether the type supports the parent context-erasure operation.
     *
     * @param \stdClass $game Stored activity.
     * @param bool $offline Whether all site writers are isolated.
     * @return bool
     */
    public function permits_context_erasure(stdClass $game, bool $offline): bool {
        return $game->type === 'crossword' && isset(self::MODES[$game->mode]);
    }

    /**
     * Count direct type-owned references, including foreign and current-period rows.
     *
     * @param array $scope Activity and actor identifiers.
     * @param int $period Current activity period.
     * @return array
     */
    public function actor_reference_counts(array $scope, int $period): array {
        return private_type_history::reference_counts(self::TABLE, $scope, $period);
    }

    /**
     * Review period and individual attribution before the parent deletes anything.
     *
     * @param stdClass $game Activity settings.
     * @param array $scope Activity and actor identifiers.
     * @param bool $allowcurrent Current period approval.
     * @param bool $guid GUID policy.
     * @return array
     */
    public function actor_erasure_blockers(stdClass $game, array $scope, bool $allowcurrent, bool $guid = false): array {
        return private_type_history::blockers(self::TABLE, $game, $scope, $allowcurrent, $guid);
    }

    /**
     * Refuse shared history before the parent reconciles aggregates.
     *
     * @param int $gameid Activity identifier.
     */
    public function assert_unshared_history(int $gameid): void {
        private_type_history::assert_unshared(self::TABLE, $gameid);
    }

    /**
     * Delete only the parent-approved actor's type-owned boards.
     *
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public function erase_actor_records(array $scope): array {
        return private_type_history::erase(self::TABLE, $scope);
    }

    /**
     * Trusted SQL predicate for the compatibility discovery query, using aliases g and au.
     *
     * @return string SQL predicate with no request-derived values.
     */
    public function attempt_exists_sql(): string {
        return 'EXISTS (SELECT 1 FROM {mmogame_crossword_boards} b WHERE b.mmogameid = g.id AND b.auserid = au.id)';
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
        return $game->type === 'crossword' && $game->mode === 'alone' && $game->kinduser === 'moodle' &&
            $game->qbank === 'moodlequestion' && in_array($game->selection ?? '', ['heuristic', 'irt'], true);
    }

    /**
     * Export validated boards without access keys.
     *
     * @param stdClass $game Source activity.
     * @param participant_mapping $mapping Source reference validator.
     * @return array
     */
    public function export_participants(stdClass $game, participant_mapping $mapping): array {
        return participant_backup::export($game, $mapping);
    }

    /**
     * Restore validated boards inside the parent transaction.
     *
     * @param stdClass $game Destination activity.
     * @param array $data Type-specific payload.
     * @param participant_mapping $mapping Destination reference mapper.
     */
    public function restore_participants(stdClass $game, array $data, participant_mapping $mapping): void {
        participant_backup::restore($game, $data, $mapping);
    }
}
