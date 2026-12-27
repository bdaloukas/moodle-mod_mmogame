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

namespace mmogametype_snakes\local;

use mod_mmogame\local\backup\participant_mapping;
use mod_mmogame\local\database\mmogame_database;
use mod_mmogame\local\mode_definition;
use mod_mmogame\local\type_erasure_provider;
use mod_mmogame\local\type_online_irt_erasure_provider;
use mod_mmogame\local\type_participant_provider;
use mod_mmogame\local\type_privacy_provider;
use mod_mmogame\local\type_provider;
use mod_mmogame\privacy\private_type_history;

/**
 * Snakes registration, settings and activity-owned records.
 *
 * @package mmogametype_snakes
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider implements
    type_erasure_provider,
    type_online_irt_erasure_provider,
    type_participant_provider,
    type_privacy_provider,
    type_provider {
    /** @var string One row per player's board. */
    public const TABLE = 'mmogame_snakes_boards';

    /** @var array Maximum number of admitted positions per station. */
    public const MODES = [
        'split' => 9, 'alone' => 1, 'aduel' => 1, 'splitrace' => 8,
        'cooperative' => 8, 'splitrelay' => 8, 'splitteamrace' => 8,
    ];

    /** @var array Portable defaults. */
    public const DEFAULTS = [
        'seats' => 2, 'board' => 4, 'rules' => 1, 'goalrule' => 1, 'placement' => 0, 'limit' => 0,
        'cols' => 6, 'rows' => 6, 'links' => 'L2-25,S4-23,L8-18,S16-20,L19-29,S27-33',
        'insets' => '0,0,0,0', 'picture' => '',
    ];

    /** @var array Strings for the embedded client. */
    private const STRINGS = [
        'pluginname', 'players', 'player', 'start', 'choose', 'palette', 'loading', 'wait', 'results', 'emptybank', 'failed',
        'retry', 'score', 'rank', 'board', 'next', 'how', 'help', 'close', 'correct', 'miss', 'stale', 'complete',
        'question', 'answer', 'controls', 'pad', 'helpkeys', 'intro_alone', 'intro_split', 'intro_aduel', 'intro_splitrace',
        'intro_cooperative', 'intro_splitrelay', 'intro_splitteamrace', 'teama', 'teamb', 'team', 'turn', 'turnwait',
        'winner', 'nextround', 'duelnew', 'duelplay', 'duelwait', 'duellast', 'won', 'lost', 'draw', 'periodpoints',
        'position', 'die', 'snake', 'ladder', 'risk', 'waiting', 'rule1', 'rule2', 'submit', 'solution', 'finish',
        'accuracy', 'done', 'limitreached', 'again', 'chooseanswer', 'step', 'stay', 'reach', 'boardlabel', 'ready',
        'endrule1', 'endrule2', 'passhint',
        'move', 'shared', 'hinttext', 'point', 'from', 'to', 'nodata', 'goal', 'go',
    ];

    /**
     * Register all Snakes rulesets with the common gate.
     */
    public function modes(): array {
        $modes = [];
        foreach (self::MODES as $mode => $limit) {
            $modes[$mode] = new mode_definition(
                get_string('mode_' . $mode, 'mmogametype_snakes'),
                mmogametype_snakes_split::class,
                'mmogametype_snakes/mmogametypesnakes' . $mode,
                ['multichoice', 'shortanswer', 'truefalse'],
                ['moodlequestion'],
                ['moodle', 'guid'],
                $limit
            );
        }
        return $modes;
    }

    /**
     * A fixed roster starts and ends each of these rounds together.
     * @param string $mode Stored identifier.
     */
    public static function grouped(string $mode): bool {
        return in_array($mode, ['splitrace', 'cooperative', 'splitrelay', 'splitteamrace'], true);
    }

    /**
     * Avoid changing the meaning of recorded attempts or moving seats between teams.
     * @param \stdClass $game Submitted settings.
     * @param array $options Resolved settings.
     */
    private function conflict(\stdClass $game, array $options): bool {
        global $DB;
        $id = (int)($game->instance ?? $game->id ?? 0);
        if (!$id || !$this->has_activity_data($id)) {
            return false;
        }
        $old = $DB->get_record('mmogame', ['id' => $id], '*', MUST_EXIST);
        $previous = $this->options($old, false);
        foreach (['board', 'rules', 'goalrule', 'limit', 'cols', 'rows', 'links'] as $name) {
            if ($options[$name] !== $previous[$name]) {
                return true;
            }
        }
        return $old->mode !== $game->mode || $old->kinduser !== $game->kinduser ||
            (self::grouped($old->mode) && $options['seats'] !== $previous['seats']);
    }

    /**
     * Validate the parent selection policy and local options.
     * @param \stdClass $game Submitted settings.
     */
    public function validate(\stdClass $game): array {
        if (!in_array($game->selection ?? 'heuristic', ['heuristic', 'irt'], true)) {
            return ['selection' => 'selectioninvalid'];
        }
        try {
            if ($this->conflict($game, $this->options($game))) {
                return ['typemode' => 'collaborationnewactivity'];
            }
        } catch (\JsonException | \LogicException $e) {
            return ['typemode' => 'unknowngametype'];
        }
        return [];
    }

    /**
     * Add settings for the selected ruleset only.
     * @param object $form Activity form.
     */
    public function define_form(object $form): void {
        $component = 'mmogametype_snakes';
        $lists = [
            'board' => [
                4 => get_string('board4', $component), 3 => get_string('board3', $component),
                2 => get_string('board2', $component), 1 => get_string('board1', $component),
                0 => get_string('custom', $component),
            ],
            'rules' => [1 => get_string('legacy', $component), 2 => get_string('classic', $component)],
            'goalrule' => [1 => get_string('endrule1', $component), 2 => get_string('endrule2', $component)],
            'placement' => [get_string('auto', $component), get_string('above', $component), get_string('below', $component)],
            'limit' => [0 => get_string('unlimited', $component), 10 => 10, 15 => 15, 20 => 20, 30 => 30, 50 => 50],
            'seats' => array_combine(range(1, 9), range(1, 9)),
            'groupseats' => array_combine(range(2, 8), range(2, 8)),
            'teamseats' => array_combine(range(4, 8), range(4, 8)),
        ];
        $form->addElement('static', 'typesnakes_source', '', get_string('sourcehelp', $component));
        foreach ($lists as $option => $choices) {
            $key = 'typesnakes_' . $option;
            $form->addElement('select', $key, get_string($option === 'board' ? 'background' : $option, $component), $choices);
            $form->setDefault($key, self::DEFAULTS[$option] ?? ($option === 'teamseats' ? 4 : 2));
        }
        $custom = ['boardhelp', 'cols', 'rows', 'links', 'upload', 'insets', 'remove'];
        $form->addElement('static', 'typesnakes_boardhelp', '', get_string('boardhelp', $component));
        foreach (['cols', 'rows', 'links', 'insets'] as $name) {
            $key = 'typesnakes_' . $name;
            $form->addElement('text', $key, get_string($name, $component), ['size' => $name === 'links' ? 50 : 12]);
            $form->setType($key, PARAM_TEXT);
            $form->setDefault($key, self::DEFAULTS[$name]);
        }
        $form->addElement('filepicker', 'typesnakes_upload', get_string('upload', $component), null, [
            'maxbytes' => 2097152, 'accepted_types' => ['.jpg', '.jpeg', '.png'],
        ]);
        $form->addElement('advcheckbox', 'typesnakes_remove', get_string('remove', $component));
        foreach ($custom as $name) {
            $form->hideIf('typesnakes_' . $name, 'typesnakes_board', 'neq', '0');
        }
        $fields = array_merge(array_keys($lists), $custom, ['source']);
        foreach (\mod_mmogame\local\type_registry::all() as $type => $provider) {
            foreach ($provider->modes() as $mode => $definition) {
                foreach ($fields as $name) {
                    if ($type !== 'snakes' || (str_ends_with($name, 'seats') && self::seat_field($mode) !== $name)) {
                        $form->hideIf('typesnakes_' . $name, 'typemode', 'eq', $type . '-' . $mode);
                    }
                }
            }
        }
    }

    /**
     * Resolve the field carrying the roster size.
     * @param string $mode Stored identifier.
     */
    private static function seat_field(string $mode): string {
        return match ($mode) {
            'alone', 'aduel' => '',
            'splitteamrace' => 'teamseats',
            'splitrace', 'cooperative', 'splitrelay' => 'groupseats',
            default => 'seats',
        };
    }

    /**
     * Restore defaults without changing unrelated types.
     * @param object $data Activity settings.
     */
    public function set_defaults(object $data): void {
        foreach ($this->options($data, false) as $key => $value) {
            $field = $key === 'seats' ? self::seat_field($data->mode ?? 'split') : $key;
            if ($field !== '' && $field !== 'picture') {
                $data->{'typesnakes_' . $field} = $value;
            }
        }
    }

    /**
     * Merge form settings with persisted values, rejecting unknown portable fields.
     * @param object $game Activity settings.
     * @param bool $form Include submitted fields.
     * @return array Validated portable settings.
     */
    public function options(object $game, bool $form = true): array {
        global $DB;
        $raw = (string)($game->modeparams ?? '');
        if ($form && $raw === '' && !empty($game->instance)) {
            $raw = (string)$DB->get_field('mmogame', 'modeparams', ['id' => $game->instance, 'type' => 'snakes']);
        }
        $saved = $raw === '' ? new \stdClass() : json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
        if (!$saved instanceof \stdClass || array_diff_key((array)$saved, self::DEFAULTS)) {
            throw new \LogicException('Invalid Snakes configuration');
        }
        $result = self::DEFAULTS;
        $mode = $game->mode ?? 'split';
        if (!is_string($mode) || !isset(self::MODES[$mode])) {
            throw new \LogicException('Unknown Snakes mode');
        }
        $result['seats'] = $mode === 'splitteamrace' ? 4 : (self::MODES[$mode] === 1 ? 1 : 2);
        $allowed = [
            'seats' => range(1, 9), 'board' => range(0, 4), 'rules' => [1, 2], 'goalrule' => [1, 2],
            'placement' => [0, 1, 2], 'limit' => [0, 10, 15, 20, 30, 50],
            'cols' => range(3, 12), 'rows' => range(3, 12),
        ];
        foreach ($allowed as $key => $choices) {
            if (in_array($key, ['cols', 'rows'], true) && $result['board'] !== 0) {
                continue;
            }
            $field = 'typesnakes_' . $key;
            if ($key === 'seats') {
                $specific = 'typesnakes_' . self::seat_field($mode);
                if (isset($game->$specific) || self::MODES[$mode] === 1) {
                    $field = $specific;
                }
            }
            $value = property_exists($saved, $key) ? $saved->$key : $result[$key];
            if ($form && $key === 'seats' && self::MODES[$mode] === 1 && isset($game->typemode)) {
                $value = 1;
            } else if ($form && isset($game->$field)) {
                $value = $game->$field;
                if (is_string($value) && preg_match('/^(0|[1-9][0-9]?)$/D', $value)) {
                    $value = (int)$value;
                }
            }
            if (!in_array($value, $choices, true)) {
                throw new \LogicException('Invalid Snakes setting ' . $key);
            }
            $result[$key] = $value;
        }
        if ($result['board'] === 0) {
            foreach (['links', 'insets'] as $key) {
                $field = 'typesnakes_' . $key;
                $value = $form && isset($game->$field) ? $game->$field : ($saved->$key ?? $result[$key]);
                if (!is_string($value)) {
                    throw new \LogicException('Invalid board text');
                }
                $result[$key] = strtoupper(preg_replace('/\s+/', '', $value));
            }
            $image = $saved->picture ?? '';
            if ($form && !empty($game->typesnakes_remove)) {
                $image = '';
            } else if ($form && !empty($game->typesnakes_upload)) {
                $image = board::from_draft((int)$game->typesnakes_upload) ?? $image;
            }
            if (!is_string($image)) {
                throw new \LogicException('Invalid board image');
            }
            $result['picture'] = $image;
            board::describe($result);
        }
        $min = $mode === 'splitteamrace' ? 4 : (self::grouped($mode) ? 2 : 1);
        if ($result['seats'] < $min || $result['seats'] > self::MODES[$mode]) {
            throw new \LogicException('Invalid Snakes roster');
        }
        return $result;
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
        $game->selection ??= 'heuristic';
    }

    /**
     * Allowlist settings-only backups.
     * @param \stdClass $game Activity.
     */
    public function portable_params(\stdClass $game): ?string {
        return json_encode($this->options($game, false), JSON_THROW_ON_ERROR);
    }

    /**
     * Register the player UI assets before the shared gate sends the header.
     * @param \moodle_page $page Current page.
     * @param mode_definition $mode Selected mode.
     */
    public function client_strings(\moodle_page $page, mode_definition $mode): void {
        $page->requires->strings_for_js(self::STRINGS, 'mmogametype_snakes');
        $page->requires->css('/mod/mmogame/type/snakes/board.css');
    }

    /**
     * Validate links in both directions before lifecycle changes.
     * @param int $gameid Activity.
     */
    public function assert_activity_boundary(int $gameid): void {
        global $DB;
        $sql = 'SELECT 1 FROM {mmogame_snakes_boards} w LEFT JOIN {mmogame_aa_users} u ON u.id = w.auserid
                 WHERE (w.mmogameid = ? AND (u.id IS NULL OR u.mmogameid <> ?))
                    OR (u.mmogameid = ? AND w.mmogameid <> ?)';
        if ($DB->record_exists_sql($sql, [$gameid, $gameid, $gameid, $gameid])) {
            throw new \LogicException('Inconsistent Snakes board ownership');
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
            'SELECT COUNT(1) FROM {mmogame_snakes_boards} w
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
        return ['snakes_boards' => $DB->count_records(self::TABLE, $scope)];
    }

    /**
     * Expose only approved individual result summaries, not private game state or credentials.
     *
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public function project_actor(array $scope): array {
        return ['snakes_boards' => private_type_history::project(self::TABLE, $scope)];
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
        return $game->type === 'snakes' && isset(self::MODES[$game->mode]);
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
        return 'EXISTS (SELECT 1 FROM {mmogame_snakes_boards} sb WHERE sb.mmogameid = g.id AND sb.auserid = au.id)';
    }

    /**
     * Preserve online calibration in this reviewed private mode, without enabling saved IRT reports.
     *
     * @param \stdClass $game Activity settings.
     * @return bool
     */
    public function permits_online_irt_erasure(\stdClass $game): bool {
        return $this->supports_participant_backup($game) && $game->selection === 'irt';
    }

    /**
     * Only independent Moodle-account Alone history has unambiguous attribution.
     *
     * @param \stdClass $game Activity configuration.
     * @return bool
     */
    public function supports_participant_backup(\stdClass $game): bool {
        return $game->type === 'snakes' && $game->mode === 'alone' && $game->kinduser === 'moodle' &&
            $game->qbank === 'moodlequestion' && in_array($game->selection ?? '', ['heuristic', 'irt'], true);
    }

    /**
     * Export validated boards without access keys.
     *
     * @param \stdClass $game Source activity.
     * @param participant_mapping $mapping Source reference validator.
     * @return array
     */
    public function export_participants(\stdClass $game, participant_mapping $mapping): array {
        return participant_backup::export($game, $mapping);
    }

    /**
     * Restore validated boards inside the parent transaction.
     *
     * @param \stdClass $game Destination activity.
     * @param array $data Type-specific payload.
     * @param participant_mapping $mapping Destination reference mapper.
     */
    public function restore_participants(\stdClass $game, array $data, participant_mapping $mapping): void {
        participant_backup::restore($game, $data, $mapping);
    }
}
