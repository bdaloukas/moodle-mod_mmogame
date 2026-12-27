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

use mod_mmogame\local\backup\participant_mapping;
use mod_mmogame\local\database\mmogame_database;
use mod_mmogame\local\mode_definition;
use mod_mmogame\local\type_erasure_provider;
use mod_mmogame\local\type_participant_provider;
use mod_mmogame\local\type_privacy_provider;
use mod_mmogame\local\type_provider;
use mod_mmogame\privacy\private_type_history;

/**
 * PWN registration, settings and activity-owned records.
 *
 * @package mmogametype_pwn
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider implements type_erasure_provider, type_participant_provider, type_privacy_provider, type_provider {
    /** @var string One row per player's board. */
    public const TABLE = 'mmogame_pwn_boards';

    /** @var array Minimum and maximum station size. */
    public const MODES = [
        'aduel' => [1, 1], 'alone' => [1, 1], 'classchallenge' => [1, 1], 'cooperative' => [2, 8],
        'majority' => [2, 8], 'marathon' => [1, 1], 'puzzle' => [1, 1], 'split' => [1, 9],
        'splitcoop' => [2, 4], 'splitrace' => [2, 8], 'splitrelay' => [2, 8], 'splitsurvival' => [2, 8],
        'splitteamrace' => [4, 8], 'sprint' => [1, 1], 'step' => [1, 1], 'unanimity' => [2, 8],
    ];

    /** @var array Portable settings. Each falling piece starts in its numbered column. */
    public const DEFAULTS = [
        'sum' => 9, 'height' => 10, 'speed' => 3000, 'limit' => 0, 'goal' => 20, 'sequence' => 0,
        'preview' => 0, 'dual' => 0, 'seats' => 2, 'layout' => 0,
    ];

    /** @var array Available settings. */
    private const VALUES = [
        'sum' => [5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20],
        'height' => [6, 8, 10, 12], 'speed' => [1500, 2000, 3000, 4500, 6000, 9000],
        'limit' => [0, 10, 20, 30, 50, 100], 'goal' => [5, 10, 15, 20, 30, 50, 100],
        'sequence' => [0, 1], 'preview' => [0, 1], 'dual' => [0, 1], 'layout' => [0, 2, 3, 4],
    ];

    /**
     * Declare bank-free modes in the parent registry.
     */
    public function modes(): array {
        $modes = [];
        foreach (self::MODES as $mode => [, $max]) {
            $modes[$mode] = new mode_definition(
                get_string('mode_' . $mode, 'mmogametype_pwn'),
                mmogametype_pwn::class,
                'mmogametype_pwn/mmogametypepwn' . $mode,
                [],
                [''],
                ['moodle', 'guid'],
                $max
            );
        }
        return $modes;
    }

    /**
     * Select a field with its own permitted number of seats.
     * @param string $mode Stored mode.
     */
    private static function seat_field(string $mode): string {
        return match ($mode) {
            'split' => 'seats',
            'splitteamrace' => 'teamseats',
            'splitcoop' => 'pairseats',
            default => self::MODES[$mode][1] > 1 ? 'groupseats' : '',
        };
    }

    /**
     * Expose relevant settings only, including when another game is selected.
     * @param object $form Moodle form.
     */
    public function define_form(object $form): void {
        global $PAGE;
        $component = 'mmogametype_pwn';
        $PAGE->requires->js_call_amd('mmogametype_pwn/settings', 'init');
        $form->addElement('static', 'typepwn_help', '', get_string('sourcehelp', $component));
        $lists = self::VALUES + [
            'seats' => range(1, 9), 'groupseats' => range(2, 8), 'teamseats' => range(4, 8), 'pairseats' => range(2, 4),
        ];
        foreach ($lists as $option => $values) {
            $key = 'typepwn_' . $option;
            $choices = array_combine($values, $values);
            if ($option === 'speed') {
                foreach ($choices as $value) {
                    $choices[$value] = format_float($value / 1000, 1) . ' s';
                }
            } else if ($option === 'limit') {
                $choices[0] = get_string('autolimit', $component);
            } else if ($option === 'layout') {
                $choices[0] = get_string('auto', $component);
            } else if ($option === 'sequence') {
                $choices = [get_string('fresh', $component), get_string('legacy', $component)];
            } else if ($option === 'dual' || $option === 'preview') {
                $choices = [get_string('no'), get_string('yes')];
            }
            $form->addElement('select', $key, get_string($option, $component), $choices);
            $form->setDefault($key, self::DEFAULTS[$option] ?? ($option === 'teamseats' ? 4 : 2));
        }
        foreach (\mod_mmogame\local\type_registry::all() as $type => $provider) {
            foreach ($provider->modes() as $mode => $definition) {
                foreach (array_merge(array_keys($lists), ['help']) as $field) {
                    if ($type !== 'pwn' || !self::visible($mode, $field)) {
                        $form->hideIf('typepwn_' . $field, 'typemode', 'eq', $type . '-' . $mode);
                    }
                }
            }
        }
    }

    /**
     * Check applicability of a control.
     * @param string $mode Mode identifier.
     * @param string $field Option name.
     */
    private static function visible(string $mode, string $field): bool {
        if (str_ends_with($field, 'seats')) {
            return self::seat_field($mode) === $field;
        }
        return match ($field) {
            'speed' => !in_array($mode, engine::MANUAL, true),
            'goal' => in_array($mode, engine::TARGET, true),
            'limit' => !in_array($mode, ['puzzle', 'splitsurvival', 'marathon'], true),
            'layout' => in_array($mode, ['split', 'splitrace', 'cooperative', 'splitsurvival'], true),
            'dual' => self::MODES[$mode][1] > 1,
            default => true,
        };
    }

    /**
     * Decode the allowlisted options, merging form fields only on a write.
     * @param object $game Activity.
     * @param bool $form Accept form fields.
     */
    public function options(object $game, bool $form = true): array {
        $mode = $game->mode ?? '';
        if (!isset(self::MODES[$mode])) {
            throw new \LogicException('Unknown PWN mode');
        }
        $raw = (string)($game->modeparams ?? '');
        $saved = $raw === '' ? new \stdClass() : json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
        if (!$saved instanceof \stdClass || array_diff_key((array)$saved, self::DEFAULTS)) {
            throw new \LogicException('Unknown PWN option');
        }
        [$min, $max] = self::MODES[$mode];
        $values = self::DEFAULTS;
        $values['seats'] = min($max, max($min, 2));
        foreach (self::VALUES + ['seats' => range($min, $max)] as $key => $allowed) {
            $field = 'typepwn_' . ($key === 'seats' ? self::seat_field($mode) : $key);
            $value = $saved->$key ?? $values[$key];
            if ($form && $key === 'seats' && $max === 1 && isset($game->typemode)) {
                $value = 1;
            } else if ($form && isset($game->$field)) {
                $value = $game->$field;
                if (is_string($value) && preg_match('/^(0|[1-9]\d{0,3})$/D', $value)) {
                    $value = (int)$value;
                }
            } else if ($form && $key === 'seats' && $max > 1 && isset($game->typepwn_seats)) {
                $value = (int)$game->typepwn_seats;
            }
            if (!in_array($value, $allowed, true)) {
                throw new \LogicException('Invalid PWN option ' . $key);
            }
            $values[$key] = $value;
        }
        return $values;
    }

    /**
     * Reject changes to an ongoing game's mechanics.
     * @param \stdClass $game Submitted game.
     * @param array $options Parsed settings.
     */
    private function conflict(\stdClass $game, array $options): bool {
        global $DB;
        $id = (int)($game->instance ?? $game->id ?? 0);
        if (!$id || !$this->has_activity_data($id)) {
            return false;
        }
        $old = $DB->get_record('mmogame', ['id' => $id], '*', MUST_EXIST);
        if ($old->mode !== $game->mode || $old->kinduser !== $game->kinduser) {
            return true;
        }
        $oldsettings = $this->options($old, false);
        foreach (['sum', 'height', 'speed', 'limit', 'goal', 'sequence', 'preview', 'seats'] as $name) {
            if ($name === 'seats' && $game->mode === 'split') {
                continue;
            }
            if ($options[$name] !== $oldsettings[$name]) {
                return true;
            }
        }
        return false;
    }

    /**
     * Validate the proposed activity.
     * @param \stdClass $game Submitted game.
     */
    public function validate(\stdClass $game): array {
        try {
            if ($this->conflict($game, $this->options($game))) {
                return ['typemode' => 'collaborationnewactivity'];
            }
        } catch (\LogicException | \JsonException $error) {
            return ['typemode' => 'unknowngametype'];
        }
        return [];
    }

    /**
     * Prepare the new or updated record.
     * @param \stdClass $game Activity.
     */
    public function prepare(\stdClass $game): void {
        $options = $this->options($game);
        if ($this->conflict($game, $options)) {
            throw new \moodle_exception('collaborationnewactivity', 'mod_mmogame');
        }
        $game->modeparams = json_encode($options, JSON_THROW_ON_ERROR);
        $game->qbank = '';
        $game->qbankparams = '';
        $game->subcategories = 0;
        $game->selection = 'heuristic';
    }

    /**
     * Restore defaults without changing unrelated game types.
     * @param object $data Activity.
     */
    public function set_defaults(object $data): void {
        foreach ($this->options($data, false) as $key => $value) {
            $field = $key === 'seats' ? self::seat_field($data->mode) : $key;
            if ($field !== '') {
                $data->{'typepwn_' . $field} = $value;
            }
        }
    }

    /**
     * Project settings-only backups.
     * @param \stdClass $game Activity.
     */
    public function portable_params(\stdClass $game): ?string {
        return json_encode($this->options($game, false), JSON_THROW_ON_ERROR);
    }

    /**
     * Register assets and strings at the gate.
     * @param \moodle_page $page Current page.
     * @param mode_definition $mode Selected mode.
     */
    public function client_strings(\moodle_page $page, mode_definition $mode): void {
        $page->requires->strings_for_js(strings::CLIENT, 'mmogametype_pwn');
        $page->requires->css('/mod/mmogame/type/pwn/board.css');
    }

    /**
     * Validate links in both directions before lifecycle changes.
     * @param int $gameid Activity.
     */
    public function assert_activity_boundary(int $gameid): void {
        global $DB;
        $sql = 'SELECT 1 FROM {mmogame_pwn_boards} w LEFT JOIN {mmogame_aa_users} u ON u.id = w.auserid
                 WHERE (w.mmogameid = ? AND (u.id IS NULL OR u.mmogameid <> ?))
                    OR (u.mmogameid = ? AND w.mmogameid <> ?)';
        if ($DB->record_exists_sql($sql, [$gameid, $gameid, $gameid, $gameid])) {
            throw new \LogicException('Inconsistent PWN board ownership');
        }
    }

    /**
     * Detect an activity with participant data.
     * @param int $gameid Activity.
     */
    public function has_activity_data(int $gameid): bool {
        global $DB;
        return $DB->record_exists(self::TABLE, ['mmogameid' => $gameid]);
    }

    /**
     * Delete only the authorised activity.
     * @param int $gameid Activity.
     */
    public function delete_activity_data(int $gameid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['mmogameid' => $gameid]);
    }

    /**
     * Scoped cleanup under the parent's transaction.
     * @param mmogame_database $db Database adapter.
     * @param \stdClass $game Activity.
     * @param int|null $actorid Optional actor.
     */
    public function delete_actor_data(mmogame_database $db, \stdClass $game, ?int $actorid): void {
        $where = $actorid === null ? 'mmogameid = ?' : 'mmogameid = ? AND auserid = ?';
        $db->delete_records_select(self::TABLE, $where, $actorid === null ? [$game->id] : [$game->id, $actorid]);
    }

    /**
     * Count orphaned boards.
     */
    public function orphan_counts(): array {
        global $DB;
        return [self::TABLE => $DB->count_records_sql(
            'SELECT COUNT(1) FROM {mmogame_pwn_boards} w
              LEFT JOIN {mmogame} g ON g.id = w.mmogameid WHERE g.id IS NULL'
        )];
    }

    /**
     * Only a reviewed independent Moodle-account mode may expose personal results.
     *
     * @param \stdClass $game Activity settings.
     * @return bool
     */
    public function permits_individual_projection(\stdClass $game): bool {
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
     * Only the board count is eligible for the account summary.
     * @param array $scope Actor scope.
     */
    public function actor_counts(array $scope): array {
        global $DB;
        return ['pwn_boards' => $DB->count_records(self::TABLE, $scope)];
    }

    /**
     * Expose only approved individual result summaries, not private game state or credentials.
     *
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public function project_actor(array $scope): array {
        return ['pwn_boards' => private_type_history::project(self::TABLE, $scope)];
    }

    /**
     * Admit only the explicitly reviewed individually attributable Moodle-account configurations.
     *
     * @param \stdClass $game Activity settings.
     * @return bool
     */
    public function permits_solo_erasure(\stdClass $game): bool {
        return $this->supports_participant_backup($game);
    }

    /**
     * The parent checks full-context approval, disabled state, locks and foreign keys.
     * @param \stdClass $game Activity.
     * @param bool $offline Whether writers are offline.
     */
    public function permits_context_erasure(\stdClass $game, bool $offline): bool {
        return $game->type === 'pwn' && isset(self::MODES[$game->mode]);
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
     * @param \stdClass $game Activity settings.
     * @param array $scope Activity and actor identifiers.
     * @param bool $allowcurrent Current period approval.
     * @param bool $guid GUID policy.
     * @return array
     */
    public function actor_erasure_blockers(\stdClass $game, array $scope, bool $allowcurrent, bool $guid = false): array {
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
     * SQL for the parent's compatibility check.
     */
    public function attempt_exists_sql(): string {
        return 'EXISTS (SELECT 1 FROM {mmogame_pwn_boards} sb WHERE sb.mmogameid = g.id AND sb.auserid = au.id)';
    }

    /**
     * Permit bank-free individual modes only, not a shared station or class competition.
     *
     * @param \stdClass $game Activity.
     * @return bool
     */
    public function supports_participant_backup(\stdClass $game): bool {
        return $game->type === 'pwn' && $game->kinduser === 'moodle' && ($game->qbank ?? '') === '' &&
            ($game->selection ?? '') === 'heuristic' &&
            in_array($game->mode, ['alone', 'step', 'marathon', 'puzzle', 'sprint'], true);
    }

    /**
     * Export validated independent wells with no access keys or round IDs.
     *
     * @param \stdClass $game Source.
     * @param participant_mapping $mapping Reference validator.
     * @return array
     */
    public function export_participants(\stdClass $game, participant_mapping $mapping): array {
        return participant_backup::export($game, $mapping);
    }

    /**
     * Restore validated independent wells under the parent transaction.
     *
     * @param \stdClass $game Destination.
     * @param array $data Type-specific history.
     * @param participant_mapping $mapping Reference mapper.
     */
    public function restore_participants(\stdClass $game, array $data, participant_mapping $mapping): void {
        participant_backup::restore($game, $data, $mapping);
    }
}
