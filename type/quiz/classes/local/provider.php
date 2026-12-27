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

namespace mmogametype_quiz\local;

use mod_mmogame\local\mode_definition;
use mod_mmogame\local\type_provider;
use mod_mmogame\local\type_history_provider;
use mod_mmogame\local\type_pair_erasure_provider;
use mod_mmogame\local\backup\participant_mapping;
use mod_mmogame\local\type_collaboration_provider;
use mod_mmogame\local\backup\arguegraph_history_validator;
use mod_mmogame\local\mode\mmogame_collaborative_store;
use mod_mmogame\local\type_privacy_provider;
use mod_mmogame\local\report_provider;
use mod_mmogame\local\irt_provider;
use mod_mmogame\local\mmogame;
use mod_mmogame\local\database\mmogame_database;

/**
 * Quiz-specific mode, form, launch and reporting policy.
 *
 * @package mmogametype_quiz
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider implements
    irt_provider,
    report_provider,
    type_collaboration_provider,
    type_history_provider,
    type_pair_erasure_provider,
    type_privacy_provider,
    type_provider {
    /**
     * List supported Quiz modes.
     *
     * @return mode_definition[]
     */
    public function modes(): array {
        $modes = [];
        foreach (['alone', 'aduel', 'split'] as $name) {
            $modes[$name] = new mode_definition(
                get_string('mode_' . $name, 'mmogametype_quiz'),
                __NAMESPACE__ . '\\mmogametype_quiz_' . $name,
                'mmogametype_quiz/mmogametypequiz' . $name,
                ['multichoice'],
                ['moodlequestion'],
                ['moodle', 'guid', 'usercode'],
                $name === 'split' ? 9 : 8,
                alwaysincludedescendants: true,
            );
        }
        foreach (['majority', 'unanimity', 'arguegraph'] as $name) {
            $modes[$name] = new mode_definition(
                get_string('collaborationmode_' . $name, 'mod_mmogame'),
                null,
                null,
                ['multichoice'],
                ['moodlequestion'],
                $name === 'arguegraph' ? ['guid'] : ['moodle', 'guid'],
                8,
                $name === 'arguegraph' ? 'type/quiz/arguegraph.php' : 'collaboration.php',
                $name === 'arguegraph' ? 'type/quiz/arguegraph_teacher.php' : null,
                defined('MMOGAME_COLLABORATION_DEV') && MMOGAME_COLLABORATION_DEV,
                singlechoiceonly: true,
                alwaysincludedescendants: true,
            );
        }
        return $modes;
    }

    /**
     * Apply the established pilot and identity restrictions.
     *
     * @param \stdClass $game Proposed settings.
     * @return array
     */
    public function validate(\stdClass $game): array {
        $errors = [];
        if (!empty($game->selection) && !in_array($game->selection, ['heuristic', 'irt'], true)) {
            $errors['selection'] = 'selectioninvalid';
        }
        if (in_array($game->mode, ['majority', 'unanimity', 'arguegraph'], true)) {
            if (!defined('MMOGAME_COLLABORATION_DEV') || !MMOGAME_COLLABORATION_DEV) {
                $errors['typemode'] = 'collaborationpilotdisabled';
            }
            if (
                ($game->kinduser !== 'moodle' && ($game->kinduser !== 'guid' ||
                    !defined('MMOGAME_COLLABORATION_GUID_DEV') || !MMOGAME_COLLABORATION_GUID_DEV ||
                    (int)$game->pin <= 0))
            ) {
                $errors['kinduser'] = 'collaborationmoodleonly';
            }
            if ($game->qbank !== 'moodlequestion') {
                $errors['qbank'] = 'collaborationmoodleonly';
            }
            if ($game->mode === 'arguegraph' && ($game->kinduser !== 'guid' || (int)$game->pin <= 0)) {
                $errors['kinduser'] = 'arguegraphguidonly';
            }
        }
        return $errors;
    }

    /**
     * Add form controls.
     *
     * @param object $form Moodle form.
     */
    public function define_form(object $form): void {
        $form->addElement('advcheckbox', 'typequiz_idea', get_string('idea', 'mmogametype_quiz'));
        $form->hideIf('typequiz_idea', 'typemode', 'neq', 'quiz-split');
    }

    /**
     * Restore the existing idea option.
     *
     * @param object $data Default values.
     */
    public function set_defaults(object $data): void {
        $params = json_decode((string)($data->modeparams ?? ''), true);
        $data->typequiz_idea = !empty($params['idea']) ? 1 : 0;
    }

    /**
     * Persist the type-specific option, preserving existing programmatic updates.
     *
     * @param \stdClass $game Activity settings.
     */
    public function prepare(\stdClass $game): void {
        if (isset($game->typequiz_idea) && $game->mode === 'split') {
            $params = json_decode((string)($game->modeparams ?? ''), true);
            if (!is_array($params)) {
                $params = [];
            }
            $params['idea'] = !empty($game->typequiz_idea);
            $game->modeparams = json_encode($params, JSON_THROW_ON_ERROR);
        }
    }

    /**
     * Allowlist portable options; never include credentials.
     *
     * @param \stdClass $game Activity settings.
     * @return string|null
     */
    public function portable_params(\stdClass $game): ?string {
        $value = $game->modeparams ?? null;
        if ($value === null || $value === '') {
            return $value;
        }
        $params = json_decode($value, false, 16, JSON_THROW_ON_ERROR);
        if (!$params instanceof \stdClass) {
            throw new \LogicException('Unsupported mode parameters');
        }
        foreach (get_object_vars($params) as $key => $val) {
            if ($key !== 'idea' || !in_array($val, [true, false, 0, 1, '0', '1'], true)) {
                throw new \LogicException('Unsupported mode parameters');
            }
        }
        return json_encode($params, JSON_THROW_ON_ERROR);
    }

    /**
     * Register client language strings.
     *
     * @param \moodle_page $page Current page.
     * @param mode_definition $mode Mode declaration.
     */
    public function client_strings(\moodle_page $page, mode_definition $mode): void {
        $page->requires->strings_for_js(
            ['js_alone_help', 'js_aduel_example1', 'js_aduel_example2', 'js_ranking_order', 'js_next_question', 'js_wizard',
                'js_help_5050', 'js_help_skip', 'js_aduel_wizard', 'js_aduel_skip', 'js_aduel_help', 'js_aduel_cut',
                'js_correct_answer', 'js_wrong_answer', 'js_feedback_unavailable'],
            'mmogametype_quiz'
        );
    }

    /**
     * List the legacy reports for this activity.
     *
     * @param \stdClass $game Activity settings.
     * @return array
     */
    public function reports(\stdClass $game): array {
        return $this->supports_irt($game) ? ['overview' => get_string('report_overview', 'mmogametype_quiz')] : [];
    }

    /**
     * Display an authorised report.
     *
     * @param string $report Report identifier.
     */
    public function display_report(string $report): void {
        if ($report !== 'overview') {
            throw new \moodle_exception('unknowngametype', 'mod_mmogame');
        }
        $controller = new \mmogametype_quiz\output\overview\overview_controller();
        $controller->display();
    }

    /**
     * Extend report navigation for the selected type.
     *
     * @param \settings_navigation $settings Navigation settings.
     * @param \navigation_node $node Activity node.
     */
    public function report_navigation(\settings_navigation $settings, \navigation_node $node): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/mmogame/type/quiz/lib.php');
        mmogametype_quiz_extend_settings_navigation($settings, $node);
    }

    /**
     * Whether the activity supports IRT.
     *
     * @param \stdClass $game Activity settings.
     * @return bool
     */
    public function supports_irt(\stdClass $game): bool {
        return $game->qbank === 'moodlequestion' && in_array($game->mode, ['alone', 'aduel', 'split'], true);
    }

    /**
     * Read IRT inputs through the existing Quiz adapter.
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
        global $CFG;
        require_once($CFG->dirroot . '/mod/mmogame/type/quiz/lib.php');
        return mmogametype_quiz_irt_read($game, $context, $responses, $mapqueries, $mapusers, $filter, $params);
    }

    /**
     * Refuse attempts linked to actors in a different activity.
     *
     * @param int $gameid Activity identifier.
     */
    public function assert_activity_boundary(int $gameid): void {
        global $DB;
        $sql = 'SELECT 1 FROM {mmogame_quiz_attempts} d LEFT JOIN {mmogame_aa_users} p ON p.id = d.auserid ' .
            'WHERE ((d.mmogameid = ? AND (p.id IS NULL OR p.mmogameid <> ?)) ' .
            'OR (p.mmogameid = ? AND (d.mmogameid IS NULL OR d.mmogameid <> ?)))';
        if ($DB->record_exists_sql($sql, [$gameid, $gameid, $gameid, $gameid])) {
            throw new \LogicException('Cross-activity dependency requires review');
        }
    }

    /**
     * Whether the activity has Quiz attempts.
     *
     * @param int $gameid Activity identifier.
     * @return bool
     */
    public function has_activity_data(int $gameid): bool {
        global $DB;
        return $DB->record_exists('mmogame_quiz_attempts', ['mmogameid' => $gameid]);
    }

    /**
     * Remove only the preflighted Quiz attempts.
     *
     * @param int $gameid Activity identifier.
     */
    public function delete_activity_data(int $gameid): void {
        global $DB;
        $DB->delete_records('mmogame_quiz_attempts', ['mmogameid' => $gameid]);
    }

    /**
     * Remove Quiz-specific actor data, without recursively invoking the parent.
     *
     * @param mmogame_database $db Database adapter.
     * @param \stdClass $game Activity.
     * @param int|null $actorid Actor identifier.
     */
    public function delete_actor_data(mmogame_database $db, \stdClass $game, ?int $actorid): void {
        mmogametype_quiz::delete_auser($db, $game, $actorid);
    }

    /**
     * Count orphan Quiz records.
     *
     * @return array Orphan counts for Quiz-owned tables.
     */
    public function orphan_counts(): array {
        global $DB;
        return ['mmogame_quiz_attempts' => (int)$DB->count_records_sql(
            'SELECT COUNT(1) FROM {mmogame_quiz_attempts} c LEFT JOIN {mmogame} p ON p.id = c.mmogameid WHERE p.id IS NULL'
        )];
    }

    /**
     * The historical private projection is limited to eligible legacy Quiz modes.
     *
     * @param \stdClass $game Activity settings.
     * @return bool
     */
    public function permits_individual_projection(\stdClass $game): bool {
        return in_array($game->mode, ['alone', 'aduel'], true);
    }

    /**
     * Detect historical shared attempt markers.
     * @param array $scope Activity and actor identifiers.
     * @return bool
     */
    public function has_shared_markers(array $scope): bool {
        global $DB;
        return $DB->record_exists_select(
            'mmogame_quiz_attempts',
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
        return ['quiz_attempts' => $DB->count_records('mmogame_quiz_attempts', $scope)];
    }

    /**
     * Export attempts after the parent approves the actor scope.
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public function project_actor(array $scope): array {
        return ['quiz_attempts' => \mmogametype_quiz\privacy\provider::project_account_attempts(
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
        return $game->mode === 'alone';
    }

    /**
     * Permit context erasure only for reviewed modes and identity configurations.
     *
     * @param \stdClass $game Stored activity.
     * @param bool $offline Whether all writers are isolated.
     * @return bool
     */
    public function permits_context_erasure(\stdClass $game, bool $offline): bool {
        return $offline || in_array($game->mode, ['alone', 'aduel', 'split'], true) ||
            (in_array($game->kinduser, ['moodle', 'guid'], true) &&
                in_array($game->mode, ['majority', 'unanimity'], true)) ||
            $this->supports_report_history($game);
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
        $count = $DB->count_records('mmogame_quiz_attempts', $scope);
        return [
            'counts' => ['mmogame_quiz_attempts' => $count],
            'current' => $DB->count_records('mmogame_quiz_attempts', $scope + ['numgame' => $period]),
            'foreign' => $DB->count_records('mmogame_quiz_attempts', ['auserid' => $scope['auserid']]) - $count,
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
        foreach ($DB->get_records('mmogame_quiz_attempts', $scope, 'id ASC', 'id,numgame,numteam') as $row) {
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
        if ($DB->record_exists_select('mmogame_quiz_attempts', 'mmogameid = ? AND numteam <> 0', [$gameid])) {
            throw new \LogicException('Historical team data require review');
        }
    }

    /**
     * Erase only the preflighted actor's Quiz attempts.
     *
     * @param array $scope Activity and actor identifiers.
     * @return array
     */
    public function erase_actor_records(array $scope): array {
        global $DB;
        $count = $DB->count_records('mmogame_quiz_attempts', $scope);
        $DB->delete_records('mmogame_quiz_attempts', $scope);
        if ($DB->record_exists('mmogame_quiz_attempts', $scope)) {
            throw new \RuntimeException('Type erasure incomplete');
        }
        return ['mmogame_quiz_attempts' => $count];
    }

    /**
     * Predicate for compatibility discovery restricted to Quiz attempts.
     *
     * @return string
     */
    public function attempt_exists_sql(): string {
        return 'EXISTS (SELECT 1 FROM {mmogame_quiz_attempts} qa WHERE qa.mmogameid = g.id AND qa.auserid = au.id)';
    }

    /**
     * Review supported Moodle-account modes for format 3.
     *
     * @param \stdClass $game Activity configuration.
     * @return bool
     */
    public function supports_participant_backup(\stdClass $game): bool {
        return $game->kinduser === 'moodle' && $game->qbank === 'moodlequestion' &&
            ((in_array($game->mode, ['alone', 'aduel', 'split'], true) &&
                in_array($game->selection ?? '', ['heuristic', 'irt'], true)) ||
                (in_array($game->mode, ['majority', 'unanimity'], true) && ($game->selection ?? '') === 'heuristic'));
    }

    /**
     * Declare the legacy pair protocol for supported Quiz modes.
     *
     * @param \stdClass $game Activity configuration.
     * @return ?string
     */
    public function participant_pair_policy(\stdClass $game): ?string {
        return match ($game->mode) {
            'aduel' => 'duel',
            'split' => 'single',
            default => null,
        };
    }

    /**
     * Validate terminal Quiz pair references before any approved deletion.
     *
     * @param \stdClass $game Activity configuration.
     * @param participant_mapping $mapping Registered actors and pairs.
     */
    public function validate_pair_erasure(\stdClass $game, participant_mapping $mapping): void {
        global $DB;
        $gameid = (int)$game->id;
        $sql = 'SELECT 1 FROM {mmogame_quiz_attempts} a JOIN {mmogame_am_aduel_pairs} p ON p.id = a.numteam ' .
            'WHERE p.mmogameid = ? AND (a.mmogameid IS NULL OR a.mmogameid <> ?)';
        if ($DB->record_exists_sql($sql, [$gameid, $gameid])) {
            throw new \LogicException('Foreign attempt references an activity pair');
        }
        $rows = $DB->get_records('mmogame_quiz_attempts', ['mmogameid' => $gameid], 'id ASC', '*', 0, 20001);
        if (count($rows) > 20000) {
            throw new \LogicException('Pair erasure review exceeds record limit');
        }
        foreach ($rows as $row) {
            if (
                (int)$row->timeanswer <= 0 || !in_array($row->useranswer, [null, ''], true) ||
                !is_finite((float)$row->theta) || !is_finite((float)$row->difficulty) ||
                ($game->selection !== 'irt' && ((float)$row->theta !== 0.0 || (float)$row->difficulty !== 0.0))
            ) {
                throw new \LogicException('Unfinished or unsupported pair attempt');
            }
            $mapping->pair_attempt(
                $row->numteam,
                $mapping->actor($row->auserid),
                $mapping->period($row->numgame),
                participant_mapping::integer($row->numattempt, 1),
                participant_mapping::integer($row->numqueryround),
                participant_mapping::integer($row->queryid, 1)
            );
        }
        $mapping->assert_pair_attempts();
    }

    /**
     * Capture all supported Quiz-specific participant rows.
     *
     * @param \stdClass $game Source activity.
     * @param participant_mapping $mapping Source reference validator.
     * @return array
     */
    public function export_participants(\stdClass $game, participant_mapping $mapping): array {
        if (in_array($game->mode, ['majority', 'unanimity'], true)) {
            if ($this->has_activity_data((int)$game->id)) {
                throw new \LogicException('Mixed legacy attempts and voting rounds');
            }
            return ['attempts' => []];
        }
        return participant_backup::export($game, $mapping);
    }

    /**
     * Restore Quiz-specific data inside the common transaction.
     *
     * @param \stdClass $game Destination activity.
     * @param array $data Type-specific payload.
     * @param participant_mapping $mapping Reference mapper.
     */
    public function restore_participants(\stdClass $game, array $data, participant_mapping $mapping): void {
        if (in_array($game->mode, ['majority', 'unanimity'], true)) {
            if ($data !== ['attempts' => []]) {
                throw new \LogicException('Mixed legacy attempts and voting rounds');
            }
            return;
        }
        participant_backup::restore($game, $data, $mapping);
    }

    /**
     * Whether this activity supports the existing ArgueGraph report format.
     *
     * @param \stdClass $game Activity configuration.
     * @return bool
     */
    public function supports_report_history(\stdClass $game): bool {
        return ($game->type ?? '') === 'quiz' && ($game->mode ?? '') === 'arguegraph' &&
            ($game->kinduser ?? '') === 'guid' && ($game->qbank ?? '') === 'moodlequestion';
    }

    /**
     * Validate the ArgueGraph archive and enforce the original transport restriction.
     *
     * @param string $json Archive bytes.
     * @param bool $transport Whether the archive is being transported in activity XML.
     * @return array
     */
    public function decode_report_history(string $json, bool $transport): array {
        $archive = arguegraph_history_validator::decode($json);
        if ($transport && (!$archive['sessions'] || $archive['current_session_omitted'])) {
            throw new \LogicException('Only nonempty terminal history without omitted sessions is supported');
        }
        return $archive;
    }

    /**
     * Maximum size of the original report archive.
     *
     * @return int
     */
    public function report_history_max_bytes(): int {
        return arguegraph_history_validator::MAX_DOCUMENT_BYTES;
    }

    /**
     * Export native or previously restored history, but never merge them.
     *
     * @param \stdClass $game Activity configuration.
     * @param array|null $saved Previously restored report.
     * @return string
     */
    public function export_report_history(\stdClass $game, ?array $saved): string {
        if (!$this->supports_report_history($game)) {
            throw new \LogicException('Unsupported history archive activity');
        }
        $native = mmogame_collaborative_store::arguegraph_archive_history((int)$game->id, true);
        if ($native['current_session_omitted'] || ($saved !== null && $native['sessions'])) {
            throw new \LogicException('Mixed or omitted report history is not supported');
        }
        return arguegraph_history_validator::encode($saved ?? $native);
    }

    /**
     * Declare the exact shared collaboration protocol implemented by each Quiz mode.
     *
     * @param \stdClass $game Stored activity.
     * @return string|null
     */
    public function collaboration_protocol(\stdClass $game): ?string {
        if (($game->type ?? '') !== 'quiz') {
            return null;
        }
        return match ($game->mode ?? '') {
            'majority', 'unanimity' => self::VOTING,
            'arguegraph' => self::ARGUEGRAPH,
            'split' => self::SPLIT_TEST,
            default => null,
        };
    }
}
