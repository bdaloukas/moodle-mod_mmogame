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
 * ArgueGraph scenarios using the real Moodle database and question bank.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame\local\mode;

use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

#[CoversClass(mmogame_collaborative_store::class)]
#[CoversClass(mmogame_arguegraph_roster::class)]
#[CoversClass(mmogame_arguegraph_browser::class)]
#[CoversClass(mmogame_collaborative_guid::class)]
#[CoversClass(mmogame_arguegraph_phase2::class)]
#[CoversClass(mmogame_arguegraph_practice::class)]
#[CoversClass(mmogame_arguegraph_scoring::class)]
#[CoversClass(mmogame_arguegraph_csv::class)]
#[CoversClass(mmogame_arguegraph_results::class)]
#[CoversClass(mmogame_arguegraph_audit::class)]
#[CoversClass(\mod_mmogame\local\backup\history_transport::class)]
#[CoversClass(\mod_mmogame\local\backup\restored_history::class)]
#[CoversClass(\mod_mmogame\local\backup\arguegraph_history_validator::class)]
#[CoversClass(\mod_mmogame\local\backup\settings::class)]
#[CoversClass(\mod_mmogame\local\backup\empty_userinfo::class)]
#[CoversClass(\mod_mmogame\local\lifecycle\activity_deletion::class)]
/**
 * Reuse the standalone regression scenarios with real Moodle transactions.
 *
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_store
 * @covers \mod_mmogame\local\mode\mmogame_arguegraph_roster
 * @covers \mod_mmogame\local\mode\mmogame_arguegraph_browser
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_guid
 * @covers \mod_mmogame\local\mode\mmogame_arguegraph_phase2
 * @covers \mod_mmogame\local\mode\mmogame_arguegraph_practice
 * @covers \mod_mmogame\local\mode\mmogame_arguegraph_scoring
 * @covers \mod_mmogame\local\mode\mmogame_arguegraph_csv
 * @covers \mod_mmogame\local\mode\mmogame_arguegraph_results
 * @covers \mod_mmogame\local\mode\mmogame_arguegraph_audit
 * @covers \mod_mmogame\local\backup\history_transport
 * @covers \mod_mmogame\local\backup\restored_history
 * @covers \mod_mmogame\local\backup\arguegraph_history_validator
 * @covers \mod_mmogame\local\backup\settings
 * @covers \mod_mmogame\local\backup\empty_userinfo
 * @covers \mod_mmogame\local\lifecycle\activity_deletion
 */
final class arguegraph_integration_test extends \advanced_testcase {
    /**
     * Prepare a disposable database without an enclosing transaction.
     */
    protected function setUp(): void {
        parent::setUp();
        if (
            !defined('MMOGAME_COLLABORATION_DEV') || !MMOGAME_COLLABORATION_DEV ||
                !defined('MMOGAME_COLLABORATION_GUID_DEV') || !MMOGAME_COLLABORATION_GUID_DEV
        ) {
            $this->markTestSkipped('ArgueGraph requires both collaboration development flags in the PHPUnit configuration.');
        }
        $this->resetAfterTest(true);
        // The store requires its own transaction so that a rejected mutation really rolls back.
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /**
     * Create an actual ArgueGraph activity and a private test question bank.
     *
     * @param int $questions Number of eligible questions.
     * @return stdClass Fresh activity record.
     */
    private function create_game(int $questions = 2): stdClass {
        global $DB;
        $data = $this->getDataGenerator();
        $generator = $data->get_plugin_generator('mod_mmogame');
        $course = $data->create_course();
        $category = $generator->create_bank_category((int)$course->id);
        for ($i = 1; $i <= $questions; $i++) {
            $ids = $texts = [];
            $generator->create_multichoice_question(
                (int)$category->id,
                'ArgueGraph question ' . $i,
                'Choose one: ' . $i,
                ['First ' . $i, 'Second ' . $i, 'Third ' . $i],
                $ids,
                $texts
            );
        }
        $game = $data->create_module('mmogame', [
            'course' => $course->id,
            'qbank' => 'moodlequestion',
            'categoryid1' => $category->id,
            'pin' => 123456,
            'numgame' => 1,
            'type' => 'quiz',
            'mode' => 'arguegraph',
            'typemode' => 'quiz-arguegraph',
            'kinduser' => 'guid',
            'selection' => 'heuristic',
            'enabled' => 1,
        ]);
        $record = $DB->get_record('mmogame', ['id' => $game->id], '*', MUST_EXIST);
        $this->assertSame('arguegraph', $record->mode);
        $this->assertSame('guid', $record->kinduser);
        $this->assertCount($questions, mmogame_collaborative_bank::candidates($record));
        $this->assertFalse($DB->is_transaction_started());
        return $record;
    }

    /**
     * Generate independent synthetic station credentials.
     *
     * @param int $count Number of credentials.
     * @return array
     */
    private function tokens(int $count = 4): array {
        return array_map(static fn($i) => bin2hex(random_bytes(32)), range(1, $count));
    }

    /**
     * Snapshot activity-scoped persistent state, including GUID rows.
     *
     * @param int $gameid Activity ID.
     * @return array Snapshot for rollback assertions.
     */
    private function snapshot(int $gameid): array {
        global $DB;
        $store = mmogame_collaborative_store::class;
        $data = ['game' => $DB->get_record('mmogame', ['id' => $gameid], '*', MUST_EXIST)];
        foreach (
            [$store::ARGROSTER, $store::PROFILES, $store::ROUNDS,
                'mmogame_aa_users', 'mmogame_aa_grades', 'mmogame_quiz_attempts'] as $table
        ) {
            $data[$table] = $DB->get_records($table, ['mmogameid' => $gameid], 'id ASC');
        }
        foreach ([$store::MEMBERS, $store::EVENTS] as $table) {
            $data[$table] = [];
            foreach ($data[$store::ROUNDS] as $round) {
                $data[$table] += $DB->get_records($table, ['roundid' => $round->id], 'id ASC');
            }
        }
        // GUIDs are not keyed by activity ID. This is the isolated PHPUnit database.
        $data['guid'] = $DB->get_records('mmogame_aa_users_guid', null, 'id ASC');
        return $data;
    }

    /**
     * Adapt the shared check and rejection callbacks to PHPUnit assertions.
     *
     * @param int $gameid Activity ID.
     * @return array Check and rejection callbacks.
     */
    private function callbacks(int $gameid): array {
        $check = function (bool $ok, string $label): void {
            $this->assertTrue($ok, $label);
        };
        $reject = function (callable $fn, string $label) use ($gameid): void {
            global $DB;
            // Serialize database records so comparisons check values, not PHP object identity.
            $before = serialize($this->snapshot($gameid));
            try {
                $fn();
            } catch (\LogicException $e) {
                $this->assertSame($before, serialize($this->snapshot($gameid)), $label . ': no writes');
                $this->assertFalse($DB->is_transaction_started(), $label . ': transaction released');
                return;
            }
            $this->fail($label . ': unexpectedly accepted');
        };
        return [$check, $reject];
    }

    /**
     * Run a session with one initial and three additional bank entries.
     *
     * @param string $algorithm Activity selection algorithm.
     * @param bool $stop Whether to exercise teacher termination during an unfinished ballot.
     * @param bool $retry Whether to deliberately make and correct an extra mistake.
     */
    private function exercise_practice(string $algorithm, bool $stop, bool $retry = false): void {
        global $DB;
        $game = $this->create_game(4);
        $DB->set_field('mmogame', 'selection', $algorithm, ['id' => $game->id]);
        $game->selection = $algorithm;
        $epoch = (int)$game->numgame;
        $gid = (int)$game->id;
        $tokens = $this->tokens();
        [, $reject] = $this->callbacks($gid);
        $teacher = static fn($action, $p = []) => mmogame_arguegraph_browser::teacher($game, $action, $p + ['epoch' => $epoch]);
        $station = static fn($i, $action, $p = []) => mmogame_arguegraph_browser::station(
            $game,
            $tokens[$i],
            $action,
            $p + ['epoch' => $epoch]
        );
        $rev = static fn() => $teacher('status')['revision'];
        $teacher('configure', ['stations' => 2, 'questions' => 1, 'strategy' => mmogame_arguegraph_matching::MIN_MOVES]);
        foreach ([0, 1] as $i) {
            $station($i, 'arg_enrol');
        }
        $teacher('freeze', ['revision' => $rev()]);
        $initialid = 0;
        foreach ([0, 1] as $i) {
            foreach ([0, 1] as $slot) {
                $q = $station($i, 'arg_status')['slots'][$slot]['question'];
                $initialid = $q['entryid'];
                // The stop case starts with no disagreements; the other case must process both disagreements first.
                $station($i, 'arg_vote', ['slot' => $slot, 'entryid' => $initialid,
                    'answerid' => $q['options'][$stop ? 0 : $i]['id']]);
            }
        }
        $teacher('match', ['revision' => $rev()]);
        foreach ([0, 1] as $i) {
            $station($i, 'arg_confirm_seats');
        }
        $teacher('release', ['revision' => $rev()]);
        $start = $teacher('collaborate', ['revision' => $rev()]);
        $this->assertSame('collaborative', $start['phase']);
        $this->assertSame($stop ? 0 : 2, $start['phase2']['required']);
        $keys = array_column($this->bank_snapshots($game), 'correctid', 'entryid');
        $seen = [[], []];
        $wrongid = $wrongchoice = null;
        $retried = false;
        foreach ([0, 1] as $i) {
            $view = $station($i, 'arg_status');
            if (!$stop) {
                $q = $view['phase2']['question'];
                $this->assertSame($initialid, $q['entryid']);
                $this->assertArrayNotHasKey('practice', $q);
                foreach ([0, 1] as $slot) {
                    $view = $station($i, 'arg_discuss', ['slot' => $slot, 'entryid' => $initialid, 'attempt' => 1,
                        'answerid' => $q['options'][0]['id']]);
                }
                $this->assertArrayNotHasKey('practicefeedback', $view['phase2']);
            }
            $oldrevision = $rev();
            while (!empty($view['phase2']['question']['practice'])) {
                $q = $view['phase2']['question'];
                $this->assertNotSame($initialid, $q['entryid']);
                $this->assertArrayNotHasKey('correctid', $q);
                $this->assertSame([], $view['phase2']['initialchoices']);
                $answer = $keys[$q['entryid']];
                $attempt = $view['phase2']['attempt'];
                if (!empty($q['retry'])) {
                    $this->assertTrue($retry && $i === 0 && !$retried);
                    $this->assertSame($wrongid, $q['entryid']);
                    $this->assertSame(2, $attempt);
                    $this->assertSame(1, $view['phase2']['discussionattempt']);
                    $reject(fn() => $station($i, 'arg_discuss', ['slot' => 0, 'entryid' => $wrongid,
                        'attempt' => 1, 'answerid' => $wrongchoice]), 'Old presentation cannot be replayed');
                    $retried = true;
                } else {
                    $this->assertNotContains($q['entryid'], $seen[$i]);
                    $seen[$i][] = $q['entryid'];
                    $this->assertLessThanOrEqual(3, count($seen[$i]));
                    if ($retry && $i === 0 && $wrongid === null) {
                        $wrongid = $q['entryid'];
                        $answer = $wrongchoice = array_values(array_diff(array_column($q['options'], 'id'), [$answer]))[0];
                    }
                }
                $beforefeedback = $view['phase2']['practicefeedback'] ?? null;
                foreach ([0, 1] as $slot) {
                    $view = $station($i, 'arg_discuss', ['slot' => $slot, 'entryid' => $q['entryid'], 'attempt' => $attempt,
                        'answerid' => $answer]);
                    if ($slot === 0) {
                        $this->assertSame($beforefeedback, $view['phase2']['practicefeedback'] ?? null);
                    } else {
                        $correct = $answer === $keys[$q['entryid']];
                        $this->assertSame([$correct, $correct], $view['phase2']['practicefeedback']['correct']);
                        $this->assertSame($q['entryid'], $view['phase2']['practicefeedback']['entryid']);
                    }
                    if ($stop && $i === 0 && $slot === 0) {
                        $reject(fn() => $station(0, 'stoplatest', ['revision' => $oldrevision]), 'station cannot end session');
                        $reject(fn() => $teacher('stop', ['revision' => $oldrevision]), 'strict API still rejects stale revision');
                        $reject(fn() => $teacher('stoplatest', ['revision' => $rev() + 1]), 'future stop rejected');
                        $end = $teacher('stoplatest', ['revision' => $oldrevision]);
                        $this->assertSame('collaborative_complete', $end['phase']);
                        $this->assertTrue($end['phase2']['teacherstopped']);
                        $reject(fn() => $station(0, 'arg_discuss', ['slot' => 1, 'entryid' => $q['entryid'],
                            'attempt' => 1, 'answerid' => $q['options'][0]['id']]), 'late practice vote rejected');
                        break 3;
                    }
                }
            }
        }
        $this->assertSame('collaborative_complete', $teacher('status')['phase']);
        $scores = $teacher('export');
        $this->assertSame(1, $scores['questions']);
        $this->assertCount(4, $scores['responses']);
        $this->assertCount(2, $scores['practice']);
        $this->assertSame($stop ? 0 : 2, $scores['totals']['disagreements']);
        $this->assertSame($stop ? 0 : 6, array_sum(array_column($scores['practice'], 'answered')));
        $this->assertSame($stop ? 2 : 0, array_sum(array_column($scores['practice'], 'unresolved')));
        if (!$stop) {
            $this->assertCount(3, $seen[0]);
            $this->assertCount(3, $seen[1]);
        }
        if ($retry) {
            $this->assertTrue($retried);
            $history = array_values(array_filter($scores['practice'][0]['items'], fn($q) => !empty($q['previous'])));
            $this->assertCount(1, $history);
            $this->assertCount(1, $history[0]['previous']);
            $this->assertNotSame($history[0]['correct_choice'], $history[0]['previous'][0]['choice']);
            $this->assertSame($history[0]['correct_choice'], $history[0]['choice']);
            $this->assertSame(6, array_sum(array_column($scores['practice'], 'correct')));
        }
        $feedback = $station(0, 'arg_feedback');
        $this->assertSame($scores['practice'][0], $feedback['practice']);
        $this->assertStringContainsString('correct_choice', mmogame_arguegraph_csv::render($scores, 'practice', 1, $epoch));
        $state = json_decode($DB->get_field(mmogame_collaborative_store::ARGROSTER, 'rosterstate', [
            'mmogameid' => $gid, 'numgame' => $epoch], MUST_EXIST), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($algorithm, $state['phase2']['practice']['algorithm']);
        $this->assertFalse($DB->record_exists('mmogame_quiz_attempts', ['mmogameid' => $gid]));
        $this->assertFalse($DB->record_exists('mmogame_aa_grades', ['mmogameid' => $gid]));
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $gid]);
        $currentarchive = mmogame_collaborative_store::arguegraph_archive_history($gid, true);
        $this->assertFalse($currentarchive['current_session_omitted']);
        $this->assertSame($scores['practice'], $currentarchive['sessions'][0]['report']['practice']);
        $DB->set_field('mmogame', 'enabled', 1, ['id' => $gid]);
        $teacher('restart', ['revision' => $rev()]);
        $archive = mmogame_collaborative_store::arguegraph_archive_history($gid);
        $this->assertSame($scores['practice'], $archive['sessions'][0]['report']['practice']);
        $validator = \mod_mmogame\local\backup\arguegraph_history_validator::class;
        $this->assertSame($archive, $validator::decode($validator::encode($archive)));
        $archive['sessions'][0]['report']['practice'][0]['correct'] += 1;
        $this->expectException(\LogicException::class);
        $validator::encode($archive);
    }

    /**
     * Disagreements are completed before additional heuristic questions.
     */
    public function test_additional_heuristic_questions(): void {
        $this->exercise_practice('heuristic', false);
    }

    /**
     * IRT starts additional questions immediately for pairs without disagreements; teacher may end at any point.
     */
    public function test_additional_irt_and_latest_stop(): void {
        $this->exercise_practice('irt', true);
    }

    /**
     * Heuristic practice repeats an incorrect extra without changing initial measures.
     */
    public function test_additional_heuristic_retry(): void {
        $this->exercise_practice('heuristic', false, true);
    }

    /**
     * Online IRT practice also repeats an incorrect extra and preserves earlier choices in history.
     */
    public function test_additional_irt_retry(): void {
        $this->exercise_practice('irt', false, true);
    }

    /**
     * Roster enrolment, identity, matching, profile movement and rollback.
     */
    public function test_roster(): void {
        global $DB;
        require_once(__DIR__ . '/fixtures/collaboration_roster_scenario.php');
        $game = $this->create_game();
        $gid = (int)$game->id;
        $epoch = (int)$game->numgame;
        $tokens = $this->tokens();
        [$check, $reject] = $this->callbacks($gid);
        $seed = static function (int $actor, string $nickname) use ($DB, $gid, $epoch): void {
            $DB->insert_record(mmogame_collaborative_store::PROFILES, (object)[
                'mmogameid' => $gid, 'numgame' => $epoch, 'auserid' => $actor,
                'nickname' => $nickname, 'avatar' => 0, 'palette' => 0,
            ]);
        };
        $reject(fn() => mmogame_collaborative_store::start_browser_round(
            $gid,
            $epoch,
            0,
            2,
            'majority',
            'guid',
            $tokens[0]
        ), 'no fixed-group play in ArgueGraph');
        \roster_scenario($gid, $epoch, $tokens, $check, $reject, $seed);
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Phase one uses real bank snapshots and immutable per-player votes.
     */
    public function test_phase1(): void {
        global $DB;
        require_once(__DIR__ . '/fixtures/collaboration_arguegraph_phase1_scenario.php');
        $game = $this->create_game();
        $gid = (int)$game->id;
        $epoch = (int)$game->numgame;
        $tokens = $this->tokens();
        [$check, $reject] = $this->callbacks($gid);
        $reject(fn() => mmogame_collaborative_store::start_browser_round(
            $gid,
            $epoch,
            0,
            2,
            'majority',
            'guid',
            $tokens[0]
        ), 'no fixed-group play in ArgueGraph');
        \arguegraph_phase1_scenario($gid, $epoch, $tokens, $check, $reject);
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Empty and insufficient question banks must not persist configuration.
     */
    public function test_phase1_insufficient_bank(): void {
        global $DB;
        foreach ([0, 1] as $count) {
            $game = $this->create_game($count);
            $gid = (int)$game->id;
            [, $reject] = $this->callbacks($gid);
            $reject(fn() => mmogame_collaborative_store::phase1_configure(
                $gid,
                (int)$game->numgame,
                3,
                2
            ), 'insufficient eligible questions: ' . $count);
            $this->assertFalse($DB->record_exists(mmogame_collaborative_store::ARGROSTER, ['mmogameid' => $gid]));
        }
    }

    /**
     * The alternative matching strategy remains supported.
     */
    public function test_phase1_alternative_strategy(): void {
        global $DB;
        $game = $this->create_game();
        $gid = (int)$game->id;
        $epoch = (int)$game->numgame;
        $tokens = $this->tokens();
        $store = mmogame_collaborative_store::class;
        $state = $store::phase1_configure($gid, $epoch, 2, 1, mmogame_arguegraph_matching::MAX_DISAGREEMENT);
        $this->assertSame(mmogame_arguegraph_matching::MAX_DISAGREEMENT, $state['strategy']);
        foreach (array_slice($tokens, 0, 2) as $token) {
            $store::roster_enrol($gid, $epoch, $token, true);
        }
        $store::phase1_freeze($gid, $epoch, $store::phase1_teacher($gid, $epoch)['revision']);
        $question = $store::phase1_view($gid, $epoch, $tokens[0])['slots'][0]['question'];
        // Change the selected bank, not the frozen snapshot.
        $originalparams = $game->qbankparams;
        $other = $this->getDataGenerator()->get_plugin_generator('mod_mmogame')->create_bank_category((int)$game->course);
        $DB->set_field('mmogame', 'qbankparams', (string)$other->id, ['id' => $gid]);
        $changed = $DB->get_record('mmogame', ['id' => $gid], '*', MUST_EXIST);
        $this->assertNull(mmogame_collaborative_bank::next($changed, []));
        $this->assertSame($question, $store::phase1_view($gid, $epoch, $tokens[1])['slots'][1]['question']);
        foreach (array_slice($tokens, 0, 2) as $i => $token) {
            foreach ([0, 1] as $slot) {
                $store::phase1_vote($gid, $epoch, $token, $slot, $question['entryid'], $question['options'][$i]['id']);
            }
        }
        $matched = $store::phase1_match($gid, $epoch, $store::phase1_teacher($gid, $epoch)['revision']);
        $this->assertSame(2, $matched['matching']['total_disagreement']);
        $this->assertSame(mmogame_arguegraph_matching::MAX_DISAGREEMENT, $matched['strategy']);
        $DB->set_field('mmogame', 'qbankparams', $originalparams, ['id' => $gid]);
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Run a collaborative phase through the real teacher and station dispatchers.
     *
     * @param string $case Scenario name.
     */
    private function run_phase2(string $case): void {
        global $DB;
        require_once(__DIR__ . '/fixtures/collaboration_arguegraph_phase2_scenario.php');
        $game = $this->create_game();
        [$check, $reject] = $this->callbacks((int)$game->id);
        $tokens = $this->tokens();
        $reject(fn() => mmogame_collaborative_store::start_browser_round(
            (int)$game->id,
            (int)$game->numgame,
            0,
            2,
            'majority',
            'guid',
            $tokens[0]
        ), 'no fixed-group play in ArgueGraph');
        \arguegraph_phase2_scenario($game, $tokens, $check, $reject, $case);
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Flexible responses, honest denominators, historical reports and epoch isolation.
     */
    public function test_flexible_history(): void {
        global $DB;
        require_once(__DIR__ . '/fixtures/olg_flexible_history_scenario.php');
        $game = $this->create_game();
        $gid = (int)$game->id;
        [$check, $reject] = $this->callbacks($gid);
        \olg_flexible_history_scenario($game, $this->tokens(), $check, $reject);
        $this->assertSame(3, (int)$DB->get_field('mmogame', 'numgame', ['id' => $gid], MUST_EXIST));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Both relocated pairs have a disagreement.
     */
    public function test_phase2_swap(): void {
        $this->run_phase2('swap');
    }

    /**
     * Only one pair needs collaborative discussion.
     */
    public function test_phase2_one(): void {
        $this->run_phase2('one');
    }

    /**
     * No disagreement, so the phase completes automatically.
     */
    public function test_phase2_zero(): void {
        $this->run_phase2('zero');
    }

    /**
     * Create a fresh fixture and load only reusable scenario functions, never CLI runners.
     *
     * @param array $names Scenario file suffixes.
     * @param int $count Number of credentials.
     * @return array Game, credentials, assertion callbacks.
     */
    private function scenario_fixture(array $names, int $count = 4): array {
        foreach ($names as $name) {
            require_once(__DIR__ . '/fixtures/collaboration_arguegraph_' . $name . '_scenario.php');
        }
        $game = $this->create_game();
        $gid = (int)$game->id;
        $epoch = (int)$game->numgame;
        $tokens = $this->tokens($count);
        [$check, $reject] = $this->callbacks($gid);
        $reject(fn() => mmogame_collaborative_store::start_browser_round(
            $gid,
            $epoch,
            0,
            2,
            'majority',
            'guid',
            $tokens[0]
        ), 'no fixed-group play in ArgueGraph');
        $reject(
            fn() => mmogame_arguegraph_browser::teacher($game, 'scores', ['epoch' => $epoch]),
            'unconfigured scoring unavailable'
        );
        $reject(
            fn() => mmogame_arguegraph_browser::teacher($game, 'export', ['epoch' => $epoch]),
            'unconfigured export unavailable'
        );
        $reject(
            fn() => mmogame_collaborative_guid::dispatch($game, $tokens[0], 'arg_feedback', ['epoch' => $epoch]),
            'unconfigured feedback denied'
        );
        return [$game, $tokens, $check, $reject];
    }

    /**
     * Test dispatcher boundaries and profile locking, not the HTTP transport.
     */
    public function test_browser_dispatch(): void {
        [$game, $tokens, $check, $reject] = $this->scenario_fixture(['browser']);
        \arguegraph_browser_scenario($game, $tokens, $check, $reject);
    }

    /**
     * Recover a station after collaborative completion.
     */
    public function test_recovery(): void {
        [$game, $tokens, $check, $reject] = $this->scenario_fixture(['phase2', 'recovery']);
        \arguegraph_phase2_scenario($game, $tokens, $check, $reject, 'swap');
        \arguegraph_recovery_scenario($game, $tokens, $check, $reject);
    }

    /**
     * Relocate players when the optimal arrangement requires a swap.
     */
    public function test_relocation_swap(): void {
        [$game, $tokens, $check, $reject] = $this->scenario_fixture(['relocation']);
        \arguegraph_relocation_scenario($game, $tokens, $check, $reject, true);
    }

    /**
     * Confirm seats even if no physical swap is necessary.
     */
    public function test_relocation_no_swap(): void {
        [$game, $tokens, $check, $reject] = $this->scenario_fixture(['relocation']);
        \arguegraph_relocation_scenario($game, $tokens, $check, $reject, false);
    }

    /**
     * Restart, preserve prior results, and delete selected historical sessions only.
     */
    public function test_restart_and_session_deletion(): void {
        [$game, $tokens, $check, $reject] = $this->scenario_fixture(['restart', 'delete'], 6);
        \arguegraph_restart_scenario($game, $tokens, $check, $reject, true);
        \arguegraph_delete_scenario($game, $tokens, $check, $reject);
    }

    /**
     * Stop active collaboration with honest unresolved counts.
     */
    public function test_teacher_stop(): void {
        [$game, $tokens, $check, $reject] = $this->scenario_fixture(['stop']);
        \arguegraph_stop_scenario($game, $tokens, $check, $reject);
    }

    /**
     * Explicitly mark unresolved discussions.
     */
    public function test_unresolved(): void {
        [$game, $tokens, $check, $reject] = $this->scenario_fixture(['unresolved']);
        \arguegraph_unresolved_scenario($game, $tokens, $check, $reject);
    }

    /**
     * Check scoring, feedback and CSV without changing any persistent records.
     */
    public function test_scoring_feedback_and_csv(): void {
        [$game, $tokens, $check, $reject] = $this->scenario_fixture(['phase2', 'scoring', 'feedback', 'csv']);
        $observe = static function ($phase, $station) use ($reject): void {
            $reject(fn() => $station(0, 'arg_feedback'), 'early feedback denied ' . $phase);
        };
        \arguegraph_phase2_scenario($game, $tokens, $check, $reject, 'swap', $observe);
        $gid = (int)$game->id;
        $cm = get_coursemodule_from_instance('mmogame', $gid, $game->course, false, MUST_EXIST);
        $before = serialize($this->snapshot($gid));
        \arguegraph_check_scores($game, $tokens, $check, $reject);
        \arguegraph_check_feedback($game, $tokens, $check, $reject);
        \arguegraph_check_csv($game, (int)$cm->id, $tokens, $check, $reject);
        $this->assertSame($before, serialize($this->snapshot($gid)), 'Read-only operations preserve records');
    }

    /**
     * Exercise one exception path on a fresh isolated fixture.
     *
     * @param string $case Scenario name.
     */
    private function run_exception(string $case): void {
        [$game, $tokens, $check, $reject] = $this->scenario_fixture(['exceptions']);
        \arguegraph_exceptions_scenario($game, $tokens, $check, $reject, $case);
    }

    /**
     * Exception path: empty.
     */
    public function test_exception_empty(): void {
        $this->run_exception('empty');
    }

    /**
     * Exception path: enrolment.
     */
    public function test_exception_enrolment(): void {
        $this->run_exception('enrolment');
    }

    /**
     * Exception path: initial.
     */
    public function test_exception_initial(): void {
        $this->run_exception('initial');
    }

    /**
     * Exception path: matched.
     */
    public function test_exception_matched(): void {
        $this->run_exception('matched');
    }

    /**
     * Exception path: relocated.
     */
    public function test_exception_relocated(): void {
        $this->run_exception('relocated');
    }

    /**
     * Exception path: withdrawal.
     */
    public function test_exception_withdrawal(): void {
        $this->run_exception('withdrawal');
    }

    /**
     * Verify persisted history projections and the report-only archive transport.
     */
    public function test_history_and_transport(): void {
        global $DB;
        require_once(__DIR__ . '/fixtures/olg_flexible_history_scenario.php');
        $game = $this->create_game();
        $gid = (int)$game->id;
        [$check, $reject] = $this->callbacks($gid);
        \olg_flexible_history_scenario($game, $this->tokens(), $check, $reject);
        $epoch = (int)$DB->get_field('mmogame', 'numgame', ['id' => $gid], MUST_EXIST);
        $scope = ['mmogameid' => $gid];
        $before = serialize($this->snapshot($gid));
        $rows = array_values($DB->get_records(mmogame_collaborative_store::ARGROSTER, $scope, 'numgame DESC'));
        $total = count($rows);
        $check($total > 0, 'fixture contains saved sessions');
        $seen = 0;
        $last = intdiv($total - 1, mmogame_collaborative_store::HISTORY_PAGE_SIZE);
        for ($page = 0; $page <= $last; ++$page) {
            $out = mmogame_collaborative_store::arguegraph_history($gid, $epoch, $page);
            $check($out['currentepoch'] === $epoch && $out['total'] === $total, 'current epoch and saved count');
            $check($out['page'] === $page && $out['lastpage'] === $last, 'pagination');
            $check($out['currentsaved'] === $DB->record_exists(
                mmogame_collaborative_store::ARGROSTER,
                $scope + ['numgame' => $epoch]
            ), 'current row presence');
            foreach ($out['sessions'] as $s) {
                $r = $rows[$seen++];
                $state = json_decode($r->rosterstate, true, 512, JSON_THROW_ON_ERROR);
                $check($s['epoch'] === (int)$r->numgame && $s['timemodified'] === (int)$r->timemodified, 'epoch and timestamp');
                $check(array_keys($s) === ['epoch', 'timemodified', 'phase', 'stations', 'enrolled', 'questions', 'answered',
                    'expectedanswers', 'teacherstopped', 'unresolved'], 'safe projection');
                if (isset($state['phase1'])) {
                    $answered = 0;
                    foreach ($state['origin'] as $pair) {
                        foreach ($pair['actors'] as $actor) {
                            $answered += count($state['initial'][$actor] ?? []);
                        }
                    }
                    $check($s['phase'] === $state['phase'], 'stored phase');
                    $check(
                        $s['stations'] === (int)$state['phase1']['stations'] && $s['enrolled'] === count($state['origin']),
                        'station progress'
                    );
                    $check($s['questions'] === count($state['phase1']['bank']) && $s['answered'] === $answered, 'initial answers');
                    $check($s['expectedanswers'] === 2 * $s['stations'] * $s['questions'], 'expected answers');
                } else {
                    $check($s['phase'] === 'unconfigured' && $s['answered'] === null, 'legacy unconfigured roster');
                }
            }
        }
        $check($seen === $total, 'all sessions visited exactly once');
        $reject(fn() => mmogame_collaborative_store::arguegraph_history($gid, $epoch, $last + 1), 'out-of-range page');
        $check($before === serialize($this->snapshot($gid)), 'plugin records unchanged');
        $check(!$DB->is_transaction_started(), 'transaction released');
        $archive = mmogame_collaborative_store::arguegraph_archive_history($gid);
        $json = \mod_mmogame\local\backup\arguegraph_history_validator::encode($archive);
        $transport = \mod_mmogame\local\backup\history_transport::class;
        $packed = $transport::pack($json, $game);
        $this->assertSame($json, $transport::unpack($packed, $game));
        $reject(fn() => $transport::unpack($packed . '!', $game), 'noncanonical base64');
        $reject(fn() => $transport::unpack('', $game), 'empty transport');
        $wrongmode = clone $game;
        $wrongmode->mode = 'alone';
        $reject(fn() => $transport::unpack($packed, $wrongmode), 'history cannot enter another mode');
        $wrongtype = clone $game;
        $wrongtype->type = 'notinstalledfixture';
        $reject(fn() => $transport::pack($json, $wrongtype), 'unknown history type');
        $wrongidentity = clone $game;
        $wrongidentity->kinduser = 'moodle';
        $reject(fn() => $transport::unpack($packed, $wrongidentity), 'unsupported history identity');
        $this->assertSame($before, serialize($this->snapshot($gid)));
    }

    /**
     * A disabled terminal current session can be transported without incrementing its epoch.
     */
    public function test_current_terminal_report_transport(): void {
        global $DB;
        [$game, $tokens, $check, $reject] = $this->scenario_fixture(['stop']);
        \arguegraph_stop_scenario($game, $tokens, $check, $reject);
        $gid = (int)$game->id;
        $epoch = (int)$game->numgame;
        $store = mmogame_collaborative_store::class;
        $transport = \mod_mmogame\local\backup\history_transport::class;
        $provider = $transport::provider($game);
        $reject(fn() => $provider->export_report_history($game, null), 'Enabled terminal source rejected');
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $gid]);
        $game->enabled = 0;
        $before = serialize($this->snapshot($gid));
        $legacy = $store::arguegraph_archive_history($gid);
        $this->assertTrue($legacy['current_session_omitted']);
        $this->assertSame([], $legacy['sessions']);
        $json = $provider->export_report_history($game, null);
        $archive = $provider->decode_report_history($json, true);
        $this->assertFalse($archive['current_session_omitted']);
        $this->assertSame([$epoch], array_column($archive['sessions'], 'epoch'));
        $this->assertSame('collaborative_complete', $archive['sessions'][0]['phase']);
        $this->assertSame(1, $archive['sessions'][0]['report']['teacherstopped']);
        $this->assertSame(6, $archive['sessions'][0]['report']['totals']['unresolved']);
        $this->assertSame($json, $transport::unpack($transport::pack($json, $game), $game));
        foreach ($tokens as $token) {
            $this->assertStringNotContainsString($token, $json);
        }
        $reject(fn() => $provider->export_report_history($game, $archive), 'Cannot merge with restored archive');
        $this->assertSame($before, serialize($this->snapshot($gid)));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Whole-context approval erases terminal native history and local files, but not global GUIDs.
     */
    public function test_approved_arguegraph_context_erasure(): void {
        global $DB, $CFG;
        $CFG->maintenance_enabled = 0;
        [$game, $tokens, $check, $reject] = $this->scenario_fixture(['stop']);
        \arguegraph_stop_scenario($game, $tokens, $check, $reject);
        $gid = (int)$game->id;
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $gid]);
        $cm = get_coursemodule_from_instance('mmogame', $gid, $game->course, false, MUST_EXIST);
        $context = \core\context\module::instance($cm->id);
        $before = $this->snapshot($gid);
        $this->assertNotEmpty($before[mmogame_collaborative_store::ARGROSTER]);
        $this->assertNotEmpty($before['mmogame_aa_users']);
        $this->assertNotEmpty($before['guid']);
        $fs = get_file_storage();
        $file = ['contextid' => $context->id, 'component' => 'mod_mmogame', 'filearea' => 'restoredhistory',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'history.json'];
        $fs->create_file_from_string($file, 'Synthetic local archive');
        $fs->create_file_from_string(array_replace($file, ['filearea' => 'intro']), 'Intro content');
        \mod_mmogame\privacy\provider::delete_data_for_all_users_in_context($context);
        \mod_mmogame\privacy\provider::delete_data_for_all_users_in_context($context);
        $after = $this->snapshot($gid);
        foreach ($after as $key => $rows) {
            if (in_array($key, ['game', 'guid'], true)) {
                $this->assertEquals($before[$key], $rows);
            } else {
                $this->assertSame([], $rows, $key);
            }
        }
        $this->assertFalse($fs->file_exists($context->id, 'mod_mmogame', 'restoredhistory', 0, '/', 'history.json'));
        $this->assertTrue($fs->file_exists($context->id, 'mod_mmogame', 'intro', 0, '/', 'history.json'));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Disabling an unfinished ArgueGraph activity is not enough to authorize its context purge.
     */
    public function test_approved_arguegraph_nonterminal_erasure_blocked(): void {
        global $DB, $CFG;
        $CFG->maintenance_enabled = 0;
        $game = $this->create_game();
        $gid = (int)$game->id;
        $teacher = static fn($action, $p = []) => mmogame_arguegraph_browser::teacher(
            $game,
            $action,
            $p + ['epoch' => (int)$game->numgame]
        );
        $teacher('configure', ['stations' => 2, 'questions' => 2, 'strategy' => mmogame_arguegraph_matching::MIN_MOVES]);
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $gid]);
        $cm = get_coursemodule_from_instance('mmogame', $gid, $game->course, false, MUST_EXIST);
        $context = \core\context\module::instance($cm->id);
        $before = $this->snapshot($gid);
        try {
            \mod_mmogame\privacy\provider::delete_data_for_all_users_in_context($context);
            $this->fail('Nonterminal ArgueGraph erasure unexpectedly succeeded');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:operationpending', $e->errorcode);
        }
        $this->assertEquals($before, $this->snapshot($gid));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Disabled nonterminal, mixed or opaque source data must not be silently omitted.
     */
    public function test_current_report_transport_rejects_live_and_mixed_state(): void {
        global $DB;
        $game = $this->create_game();
        $gid = (int)$game->id;
        $epoch = (int)$game->numgame;
        $transport = \mod_mmogame\local\backup\history_transport::class;
        $provider = $transport::provider($game);
        [, $reject] = $this->callbacks($gid);
        $teacher = static fn($action, $p = []) => mmogame_arguegraph_browser::teacher($game, $action, $p + ['epoch' => $epoch]);
        $teacher('configure', ['stations' => 2, 'questions' => 2, 'strategy' => mmogame_arguegraph_matching::MIN_MOVES]);
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $gid]);
        $reject(fn() => $provider->export_report_history($game, null), 'Nonterminal source rejected even when disabled');
        $DB->set_field('mmogame', 'enabled', 1, ['id' => $gid]);
        $teacher('abort', ['revision' => $teacher('status')['revision'], 'reason' => 'time']);
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $gid]);
        $game->enabled = 0;
        $json = $provider->export_report_history($game, null);
        $archive = $provider->decode_report_history($json, true);
        $this->assertSame('initial_cancelled', $archive['sessions'][0]['phase']);
        $scope = ['mmogameid' => $gid, 'numgame' => $epoch];
        $row = $DB->get_record('mmogame_aa_states', $scope);
        if (!$row) {
            $DB->insert_record('mmogame_aa_states', (object)($scope + ['hashcompute' => '', 'info' => 'opaque']));
        } else {
            $DB->set_field('mmogame_aa_states', 'info', 'opaque', ['id' => $row->id]);
        }
        $reject(fn() => $provider->export_report_history($game, null), 'Opaque state rejected');
        $DB->set_field('mmogame_aa_states', 'info', null, $scope);
        $DB->insert_record('mmogame_aa_users_code', (object)['mmogameid' => $gid, 'code' => 99, 'enabled' => 0]);
        $reject(fn() => $provider->export_report_history($game, null), 'Mixed legacy participant data rejected');
    }

    /**
     * Construct real Moodle audit events and check their strictly scoped metadata.
     */
    public function test_audit_event_construction(): void {
        $game = $this->create_game();
        $gid = (int)$game->id;
        $epoch = (int)$game->numgame;
        $cm = get_coursemodule_from_instance('mmogame', $gid, $game->course, false, MUST_EXIST);
        $cmid = (int)$cm->id;
        $context = \core\context\module::instance($cmid);
        $admin = get_admin();
        [$check] = $this->callbacks($gid);
        $this->assertTrue(has_capability('mod/mmogame:manage', $context));
        $before = serialize($this->snapshot($gid));
        $samples = [
            'configure' => ['stations' => 2, 'questions' => 2, 'strategy' => 'max_disagreement_min_moves'],
            'freeze' => ['revision' => 1], 'match' => ['revision' => 2], 'release' => ['revision' => 3],
            'collaborate' => ['revision' => 4], 'recover' => ['revision' => 5, 'station' => 1],
            'unresolved' => ['revision' => 6, 'station' => 1, 'entryid' => 1],
            'withdraw' => ['revision' => 7, 'station' => 2, 'seat' => 1], 'stop' => ['revision' => 8],
            'abort' => ['revision' => 1, 'reason' => 'time'], 'restart' => ['revision' => 9],
        ];
        foreach ($samples as $action => $p) {
            $args = $p + ['epoch' => $epoch];
            $e = mmogame_arguegraph_audit::change_event($context, $gid, $action, $args);
            $data = $e->get_data();
            $check($e instanceof \mod_mmogame\event\arguegraph_session_updated && $data['crud'] === 'u', 'change classification');
            $check((int)$data['userid'] === (int)$admin->id, 'actor from Moodle user');
            $check((int)$data['contextid'] === (int)$context->id && (int)$data['contextinstanceid'] === $cmid &&
                (int)$data['courseid'] === (int)$cm->course && (int)$data['objectid'] === $gid, 'module context and object');
            $check($data['other'] === mmogame_arguegraph_audit::change_data($action, $args), 'exact metadata');
            $check(str_contains($e->get_description(), $action) && $e->get_name() !== '', 'event name and description');
            $check((string)$e->get_url()->get_param('id') === (string)$cmid, 'safe activity link');
            $check(
                str_ends_with($e->get_url()->out_omit_querystring(), '/mod/mmogame/type/quiz/arguegraph_teacher.php'),
                'Quiz teacher route'
            );
        }
        foreach (['players', 'pairs', 'questions', 'responses', 'initial'] as $dataset) {
            $e = mmogame_arguegraph_audit::export_event($context, $gid, $epoch, $dataset);
            $data = $e->get_data();
            $check($e instanceof \mod_mmogame\event\arguegraph_results_exported && $data['crud'] === 'r', 'export classification');
            $check((int)$data['userid'] === (int)$admin->id && (int)$data['contextinstanceid'] === $cmid &&
                (int)$data['objectid'] === $gid, 'export actor and context');
            $check($data['other'] === ['epoch' => $epoch, 'dataset' => $dataset], 'export whitelist');
            $check(str_contains($e->get_description(), $dataset) && $e->get_name() !== '', 'export description');
            $check(
                str_ends_with($e->get_url()->out_omit_querystring(), '/mod/mmogame/type/quiz/arguegraph_results.php'),
                'Quiz results route'
            );
            $check((string)$e->get_url()->get_param('epoch') === (string)$epoch, 'safe results epoch');
        }
        $check($before === serialize($this->snapshot($gid)), 'plugin records unchanged');
    }

    /**
     * Real activity deletion removes only the target game, preserving other sessions and shared tables.
     */
    public function test_activity_deletion(): void {
        global $DB;
        require_once(__DIR__ . '/fixtures/olg_flexible_history_scenario.php');
        $game = $this->create_game();
        $other = $this->create_game();
        $gid = (int)$game->id;
        $otherid = (int)$other->id;
        [$check, $reject] = $this->callbacks($gid);
        \olg_flexible_history_scenario($game, $this->tokens(), $check, $reject);
        // Give the surviving activity its own roster and player records.
        $store = mmogame_collaborative_store::class;
        $store::phase1_configure($otherid, 1, 2, 1);
        $tokens = $this->tokens();
        $store::roster_enrol($otherid, 1, $tokens[0], true);
        $delete = \mod_mmogame\local\lifecycle\activity_deletion::class;
        $this->assertGreaterThan(0, $DB->count_records($store::ARGROSTER, ['mmogameid' => $gid]));
        $this->assertGreaterThan(0, $DB->count_records('mmogame_aa_users', ['mmogameid' => $gid]));
        $before = serialize($this->snapshot($otherid));
        $shared = [];
        foreach ($delete::SHARED as $table) {
            $shared[$table] = serialize($DB->get_records($table, null, 'id ASC'));
        }
        $children = [];
        foreach ($delete::INDIRECT as $table => [$parent, $key]) {
            $children[$table] = [$key, array_keys($DB->get_records($parent, ['mmogameid' => $gid], 'id ASC'))];
        }
        // Moodle's module deletion callback delegates to this kernel. Core context/recycle-bin tests remain separate.
        $this->assertTrue($delete::delete($gid));
        $this->assertFalse($DB->record_exists('mmogame', ['id' => $gid]));
        foreach (array_merge($delete::DIRECT, $delete::PARENTS) as $table) {
            $this->assertFalse($DB->record_exists($table, ['mmogameid' => $gid]), $table);
        }
        foreach ($children as $table => [$key, $ids]) {
            foreach ($ids as $id) {
                $this->assertFalse($DB->record_exists($table, [$key => $id]), $table);
            }
        }
        foreach ($shared as $table => $records) {
            $this->assertSame($records, serialize($DB->get_records($table, null, 'id ASC')), $table);
        }
        $this->assertSame($before, serialize($this->snapshot($otherid)));
        $this->assertTrue($delete::delete($gid), 'Repeat deletion is a no-op');
        $this->assertSame($before, serialize($this->snapshot($otherid)));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Settings format must preserve only allowed fields and require mapped question category IDs.
     */
    public function test_backup_settings_projection(): void {
        $game = $this->create_game();
        $settings = \mod_mmogame\local\backup\settings::class;
        $before = serialize($this->snapshot((int)$game->id));
        $projection = $settings::project($game, false);
        $this->assertSame(array_merge(['id', 'backupformat'], $settings::FIELDS), array_keys(get_object_vars($projection)));
        $this->assertFalse(property_exists($projection, 'pin'));
        $this->assertFalse(property_exists($projection, 'numgame'));
        $this->assertFalse(property_exists($projection, 'enabled'));
        $categories = $settings::categories($game->qbankparams);
        $this->assertCount(1, $categories);
        $target = $this->getDataGenerator()->create_course();
        $category = $this->getDataGenerator()->get_plugin_generator('mod_mmogame')->create_bank_category((int)$target->id);
        $restored = $settings::restore(
            $projection,
            (int)$target->id,
            static fn(int $old) => $old === $categories[0] ? (int)$category->id : 0
        );
        $this->assertSame((int)$target->id, $restored->course);
        $this->assertSame((string)$category->id, $restored->qbankparams);
        $this->assertSame(1, $restored->numgame);
        $this->assertSame(0, $restored->enabled);
        $this->assertSame(1, (int)$game->specificfeedback);
        $this->assertSame(1, $restored->specificfeedback);
        $projection->specificfeedback = 0;
        $optout = $settings::restore($projection, (int)$target->id, static fn() => (int)$category->id);
        $this->assertSame(0, $optout->specificfeedback);
        unset($projection->specificfeedback);
        $legacy = $settings::restore($projection, (int)$target->id, static fn() => (int)$category->id);
        $this->assertSame(0, $legacy->specificfeedback);
        $this->assertGreaterThanOrEqual(100000, $restored->pin);
        $this->assertLessThanOrEqual(999999, $restored->pin);
        [, $reject] = $this->callbacks((int)$game->id);
        $reject(fn() => $settings::restore($projection, (int)$target->id, static fn() => 0), 'missing category mapping');
        $reject(fn() => $settings::project($game, true), 'settings-only format must refuse userinfo');
        $unsafe = clone $game;
        $unsafe->modeparams = json_encode(['idea' => true, 'sessionkey' => 'synthetic-secret'], JSON_THROW_ON_ERROR);
        $reject(fn() => $settings::project($unsafe, false), 'unsupported mode setting must not enter backup');
        $invalid = clone $projection;
        $invalid->backupformat = 999;
        $reject(fn() => $settings::restore($invalid, (int)$target->id, static fn() => 1), 'unsupported backup format');
        $this->assertSame($before, serialize($this->snapshot((int)$game->id)));
    }

    /**
     * Select all eligible frozen question snapshots in deterministic bank order.
     *
     * @param stdClass $game Activity record.
     */
    private function bank_snapshots(stdClass $game): array {
        $used = $out = [];
        while (($question = mmogame_collaborative_bank::next($game, $used)) !== null) {
            $out[] = $question;
            $used[] = $question['entryid'];
        }
        return $out;
    }

    /**
     * Run Moodle core backup and restore, with a real bank and nonempty source history, but no user data.
     */
    public function test_settings_only_backup_restore(): void {
        $this->backup_restore_roundtrip(false);
    }

    /**
     * Empty activities must not block a real backup with user information enabled.
     */
    public function test_empty_userinfo_backup_restore(): void {
        $this->backup_restore_roundtrip(true);
    }

    /**
     * Run a real Moodle backup and restore, including the empty userinfo case.
     *
     * @param bool $userinfo Whether to request user information from an empty activity.
     */
    private function backup_restore_roundtrip(bool $userinfo): void {
        global $DB, $CFG, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        require_once(__DIR__ . '/fixtures/olg_flexible_history_scenario.php');
        $game = $this->create_game();
        $gid = (int)$game->id;
        if (!$userinfo) {
            [$check, $reject] = $this->callbacks($gid);
            \olg_flexible_history_scenario($game, $this->tokens(), $check, $reject);
        } else {
            // Enrolled Moodle users are not necessarily OLG participants.
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $game->course);
        }
        $game = $DB->get_record('mmogame', ['id' => $gid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('mmogame', $gid, $game->course, false, MUST_EXIST);
        $target = $this->getDataGenerator()->create_course();
        $settings = \mod_mmogame\local\backup\settings::class;
        $deletion = \mod_mmogame\local\lifecycle\activity_deletion::class;
        $before = serialize($this->snapshot($gid));
        $sourcequestions = $this->bank_snapshots($game);
        $this->assertCount(2, $sourcequestions);
        // Compare content, not database IDs, since core may map or copy questions.
        $signature = static function (array $questions): array {
            $out = [];
            foreach ($questions as $question) {
                $answers = [];
                foreach ($question['options'] as $option) {
                    $answers[] = [$option['text'], $option['id'] === $question['correctid']];
                }
                sort($answers);
                $out[] = [$question['text'], $answers];
            }
            sort($out);
            return $out;
        };
        $bc = $rc = $file = null;
        try {
            $bc = new \backup_controller(
                \backup::TYPE_1ACTIVITY,
                $cm->id,
                \backup::FORMAT_MOODLE,
                \backup::INTERACTIVE_YES,
                \backup::MODE_GENERAL,
                (int)$USER->id
            );
            $bc->get_plan()->get_setting('users')->set_value($userinfo);
            $bc->get_plan()->get_setting('filename')->set_value('olg-phpunit-' . bin2hex(random_bytes(8)) . '.mbz');
            $bc->finish_ui();
            $this->assertSame($userinfo, (bool)$bc->get_plan()->get_setting('users')->get_value());
            $bc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $bc->get_status());
            $file = $bc->get_results()['backup_destination'] ?? null;
            $this->assertInstanceOf(\stored_file::class, $file);
            $mbz = make_request_directory() . '/olg-phpunit.mbz';
            $this->assertTrue($file->copy_content_to($mbz));
            $bc->destroy();
            $bc = null;
            $backupdir = \restore_controller::get_tempdir_name(SITEID, (int)$USER->id);
            $path = make_backup_temp_directory($backupdir);
            $this->assertNotFalse(get_file_packer('application/vnd.moodle.backup')->extract_to_pathname($mbz, $path));
            $xmls = glob($path . '/activities/mmogame_*/mmogame.xml');
            $this->assertCount(1, $xmls);
            $xml = simplexml_load_file($xmls[0], 'SimpleXMLElement', LIBXML_NONET);
            $this->assertNotFalse($xml);
            $this->assertCount(1, $xml->mmogame);
            $this->assertSame('1', (string)$xml->mmogame->backupformat);
            foreach ($xml->mmogame->children() as $key => $value) {
                $this->assertContains($key, array_merge(['backupformat'], $settings::FIELDS));
            }
            $rc = new \restore_controller(
                $backupdir,
                $target->id,
                \backup::INTERACTIVE_NO,
                \backup::MODE_GENERAL,
                (int)$USER->id,
                \backup::TARGET_EXISTING_ADDING
            );
            $this->assertSame($userinfo, (bool)$rc->get_plan()->get_setting('users')->get_value());
            $this->assertTrue($rc->execute_precheck());
            $rc->execute_plan();
            $this->assertSame(\backup::STATUS_FINISHED_OK, $rc->get_status());
            $rc->destroy();
            $rc = null;
            $restored = $DB->get_records('mmogame', ['course' => $target->id]);
            $this->assertCount(1, $restored);
            $restored = reset($restored);
            $this->assertNotEquals($gid, $restored->id);
            $this->assertEquals(1, $restored->numgame);
            $this->assertEquals(0, $restored->enabled);
            foreach (['type', 'mode', 'kinduser', 'qbank', 'language', 'subcategories', 'striptags'] as $field) {
                $this->assertSame((string)$game->$field, (string)$restored->$field, $field);
            }
            $categories = $settings::categories($restored->qbankparams);
            $this->assertCount(1, $categories);
            $this->assertTrue($DB->record_exists('question_categories', ['id' => $categories[0]]));
            $questions = $this->bank_snapshots($restored);
            $this->assertCount(2, $questions);
            $this->assertSame($signature($sourcequestions), $signature($questions));
            foreach (array_merge($deletion::DIRECT, $deletion::PARENTS) as $table) {
                $this->assertFalse($DB->record_exists($table, ['mmogameid' => $restored->id]), $table);
            }
            $newcm = get_coursemodule_from_instance('mmogame', $restored->id, $target->id, false, MUST_EXIST);
            $ctx = \core\context\module::instance($newcm->id);
            $this->assertEmpty(get_file_storage()->get_area_files($ctx->id, 'mod_mmogame', 'restoredhistory', false, 'id', false));
            $this->assertSame($before, serialize($this->snapshot($gid)));
            $this->assertFalse($DB->is_transaction_started());
        } finally {
            if ($rc !== null) {
                $rc->destroy();
            }
            if ($bc !== null) {
                $bc->destroy();
            }
            if ($file instanceof \stored_file) {
                $file->delete();
            }
        }
    }

    /**
     * A private archive or opaque state must never be treated as an empty activity.
     */
    public function test_empty_userinfo_scope_rejects_private_data(): void {
        global $DB;
        $game = $this->create_game();
        $gid = (int)$game->id;
        $cm = get_coursemodule_from_instance('mmogame', $gid, $game->course, false, MUST_EXIST);
        $context = \core\context\module::instance($cm->id);
        $project = static fn() => \mod_mmogame\local\backup\empty_userinfo::project($gid, (int)$cm->id);
        $this->assertSame(1, $project()->backupformat);
        $state = $DB->insert_record('mmogame_aa_states', (object)[
            'mmogameid' => $gid, 'numgame' => 999, 'state' => 0, 'hashcompute' => '', 'countqueries' => 0,
        ]);
        $this->assertSame(1, $project()->backupformat);
        [, $reject] = $this->callbacks($gid);
        $DB->set_field('mmogame_aa_states', 'info', 'synthetic private state', ['id' => $state]);
        $reject($project, 'Opaque state must block empty userinfo');
        $DB->delete_records('mmogame_aa_states', ['id' => $state]);
        $file = get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_mmogame', 'filearea' => 'restoredhistory',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'history.json',
        ], 'synthetic private archive');
        $reject($project, 'Archive must block empty userinfo');
        $this->assertTrue($file->delete());
        $this->assertSame(1, $project()->backupformat);
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Recycle-bin mode backup with user data must fail closed, without deleting the activity.
     */
    public function test_recyclebin_userinfo_refused(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/admin/tool/recyclebin/lib.php');
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        $game = $this->create_game();
        $gid = (int)$game->id;
        require_once(__DIR__ . '/fixtures/olg_flexible_history_scenario.php');
        [$check, $reject] = $this->callbacks($gid);
        \olg_flexible_history_scenario($game, $this->tokens(), $check, $reject);
        $game = $DB->get_record('mmogame', ['id' => $gid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('mmogame', $gid, $game->course, false, MUST_EXIST);
        set_config('coursebinenable', 1, 'tool_recyclebin');
        set_config('backup_auto_activities', 1, 'backup');
        set_config('backup_auto_users', 1, 'backup');
        $this->assertFalse(\mod_mmogame\local\backup\history_transport::enabled());
        $bin = new \tool_recyclebin\course_bin($game->course);
        $before = serialize($this->snapshot($gid));
        $rejected = false;
        $bc = null;
        $forcedsettings = $CFG->forced_plugin_settings ?? null;
        try {
            // Mirror the recycle-bin automated backup settings, but own the controller.
            // The core hook does not destroy its controller when execute_plan throws.
            // Keep the actual hook rejection in olg_recyclebin_batch_selftest.php.
            $CFG->forced_plugin_settings['backup']['backup_auto_storage'] = 0;
            $CFG->forced_plugin_settings['backup']['backup_auto_files'] = 1;
            $bc = new \backup_controller(
                \backup::TYPE_1ACTIVITY,
                $cm->id,
                \backup::FORMAT_MOODLE,
                \backup::INTERACTIVE_NO,
                \backup::MODE_AUTOMATED,
                (int)get_admin()->id
            );
            $plan = $bc->get_plan();
            $this->assertTrue((bool)$plan->get_setting('activities')->get_value());
            $this->assertTrue((bool)$plan->get_setting('users')->get_value());
            if ($plan->setting_exists('badges')) {
                $plan->get_setting('badges')->set_value(false);
            }
            $bc->execute_plan();
        } catch (\Throwable $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \moodle_exception && $cause->errorcode === 'mmogameuserinfobackupunsupported') {
                    $rejected = true;
                    break;
                }
            }
            if (!$rejected) {
                throw $e;
            }
        } finally {
            try {
                if ($bc !== null) {
                    $bc->destroy();
                }
            } finally {
                if ($forcedsettings === null) {
                    unset($CFG->forced_plugin_settings);
                } else {
                    $CFG->forced_plugin_settings = $forcedsettings;
                }
                unset($bc, $plan, $cause, $e);
                gc_collect_cycles();
            }
        }
        $this->assertTrue($rejected, 'Unsupported user-data backup must be explicitly rejected');
        $this->assertEmpty($bin->get_items());
        $this->assertSame($before, serialize($this->snapshot($gid)));
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $cm->id]));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Settings-only synchronous deletion and recovery with a nonempty historical source.
     */
    public function test_recyclebin_roundtrip(): void {
        $this->recyclebin_roundtrip(false);
    }

    /**
     * Verify queueing and execution of just the synthetic module's asynchronous deletion.
     */
    public function test_async_deletion_roundtrip(): void {
        $this->recyclebin_roundtrip(true);
    }

    /**
     * Delete an activity via the native lifecycle API available on this Moodle branch.
     *
     * @param int $courseid Course ID.
     * @param int $cmid Course module ID.
     * @param bool $async Whether to request asynchronous deletion.
     */
    private function delete_course_module(int $courseid, int $cmid, bool $async): void {
        global $CFG;
        $actions = \core_courseformat\formatactions::cm($courseid);
        if (method_exists($actions, 'delete')) {
            $actions->delete($cmid, $async);
        } else {
            require_once($CFG->dirroot . '/course/lib.php');
            course_delete_module($cmid, $async);
        }
    }

    /**
     * Exercise the real core lifecycle and verify the restored activity has no learner data.
     *
     * @param bool $async Whether to exercise asynchronous deletion.
     */
    private function recyclebin_roundtrip(bool $async): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/admin/tool/recyclebin/lib.php');
        require_once(__DIR__ . '/fixtures/olg_flexible_history_scenario.php');
        $game = $this->create_game();
        $gid = (int)$game->id;
        [$check, $reject] = $this->callbacks($gid);
        \olg_flexible_history_scenario($game, $this->tokens(), $check, $reject);
        $game = $DB->get_record('mmogame', ['id' => $gid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('mmogame', $gid, $game->course, false, MUST_EXIST);
        $ctx = \core\context\module::instance($cm->id);
        $other = $this->create_game();
        $otherbefore = $DB->get_record('mmogame', ['id' => $other->id], '*', MUST_EXIST);
        $categories = \mod_mmogame\local\backup\settings::categories($game->qbankparams);
        $this->assertCount(1, $categories);
        $questions = $this->bank_snapshots($game);
        $this->assertCount(2, $questions);
        $deletion = \mod_mmogame\local\lifecycle\activity_deletion::class;
        $orphans = $deletion::orphan_counts();
        set_config('coursebinenable', 1, 'tool_recyclebin');
        set_config('backup_auto_activities', 1, 'backup');
        set_config('backup_auto_users', 0, 'backup');
        $bin = new \tool_recyclebin\course_bin($game->course);
        $this->assertEmpty($bin->get_items());
        $this->assertTrue((bool)\tool_recyclebin\course_bin::is_enabled());
        $this->assertFalse((bool)get_config('backup', 'backup_auto_users'));
        if ($async) {
            $oldqueue = $DB->get_records('task_adhoc', null, 'id ASC');
            $before = serialize($this->snapshot($gid));
            $uid = (int)$USER->id;
            $this->delete_course_module((int)$game->course, (int)$cm->id, true);
            $this->assertEquals(1, $DB->get_field('course_modules', 'deletioninprogress', ['id' => $cm->id]));
            $this->assertSame($before, serialize($this->snapshot($gid)));
            $this->assertEmpty($bin->get_items());
            $queued = $DB->get_records('task_adhoc', null, 'id ASC');
            $this->assertEquals($oldqueue, array_intersect_key($queued, $oldqueue));
            $new = array_diff_key($queued, $oldqueue);
            $this->assertCount(1, $new);
            $row = reset($new);
            $this->assertSame('core_course\\task\\course_delete_modules', ltrim($row->classname, '\\'));
            $data = json_decode($row->customdata, false, 512, JSON_THROW_ON_ERROR);
            $this->assertCount(1, $data->cms);
            $target = reset($data->cms);
            $this->assertEquals($cm->id, $target->id);
            $this->assertEquals($gid, $target->instance);
            $this->assertEquals($game->course, $target->course);
            $this->assertEquals($uid, $data->userid);
            $this->assertEquals($uid, $data->realuserid);
            // Execute the exact queued task body, not the global cron queue.
            // The test deliberately does not claim coverage of the scheduler's lock/ack layer.
            $task = \core\task\manager::adhoc_task_from_record($row);
            $this->assertInstanceOf(\core_course\task\course_delete_modules::class, $task);
            $task->execute();
            if (method_exists(\core\task\manager::class, 'delete_adhoc_task')) {
                \core\task\manager::delete_adhoc_task((int)$row->id);
            } else {
                // Moodle 4.5: remove only the fixture task after executing its body.
                $DB->delete_records('task_adhoc', ['id' => (int)$row->id]);
            }
            $this->assertFalse($DB->record_exists('task_adhoc', ['id' => $row->id]));
            $this->setAdminUser();
        } else {
            $this->delete_course_module((int)$game->course, (int)$cm->id, false);
        }
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $cm->id]));
        $this->assertFalse($DB->record_exists('mmogame', ['id' => $gid]));
        $this->assertFalse($DB->record_exists('context', ['id' => $ctx->id]));
        $this->assertFalse($DB->record_exists('files', ['contextid' => $ctx->id]));
        foreach (array_merge($deletion::DIRECT, $deletion::PARENTS) as $table) {
            $this->assertFalse($DB->record_exists($table, ['mmogameid' => $gid]), $table);
        }
        $items = $bin->get_items();
        $this->assertCount(1, $items);
        $item = reset($items);
        $this->assertEquals($game->course, $item->courseid);
        $this->assertSame($game->name, $item->name);
        $coursectx = \core\context\course::instance($game->course);
        $fs = get_file_storage();
        $files = $fs->get_area_files($coursectx->id, 'tool_recyclebin', 'recyclebin_course', $item->id, 'id', false);
        $this->assertCount(1, $files);
        $this->assertGreaterThan(0, reset($files)->get_filesize());
        $bin->restore_item($item);
        $this->assertEmpty($bin->get_items());
        $this->assertEmpty($fs->get_area_files($coursectx->id, 'tool_recyclebin', 'recyclebin_course', $item->id, 'id', false));
        $restored = $DB->get_records('mmogame', ['course' => $game->course]);
        $this->assertCount(1, $restored);
        $restored = reset($restored);
        $this->assertNotEquals($gid, $restored->id);
        $this->assertEquals(1, $restored->numgame);
        $this->assertEquals(0, $restored->enabled);
        foreach (['name', 'type', 'mode', 'kinduser', 'qbank', 'language', 'subcategories', 'striptags'] as $field) {
            $this->assertSame((string)$game->$field, (string)$restored->$field, $field);
        }
        $newquestions = $this->bank_snapshots($restored);
        $this->assertCount(2, $newquestions);
        $texts = static function (array $snapshots): array {
            $result = [];
            foreach ($snapshots as $question) {
                $answers = [];
                foreach ($question['options'] as $option) {
                    $answers[] = [$option['text'], $option['id'] === $question['correctid']];
                }
                sort($answers);
                $result[] = [$question['text'], $answers];
            }
            sort($result);
            return $result;
        };
        $this->assertSame($texts($questions), $texts($newquestions));
        foreach (array_merge($deletion::DIRECT, $deletion::PARENTS) as $table) {
            $this->assertFalse($DB->record_exists($table, ['mmogameid' => $restored->id]), $table);
        }
        $newcm = get_coursemodule_from_instance('mmogame', $restored->id, $restored->course, false, MUST_EXIST);
        $newctx = \core\context\module::instance($newcm->id);
        $this->assertEmpty($fs->get_area_files($newctx->id, 'mod_mmogame', 'restoredhistory', false, 'id', false));
        $this->assertEquals($otherbefore, $DB->get_record('mmogame', ['id' => $other->id], '*', MUST_EXIST));
        $this->assertSame($orphans, $deletion::orphan_counts());
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Reject malformed archives and every invalid scalar in a real two-session report.
     */
    public function test_history_validator_mutations(): void {
        require_once(__DIR__ . '/fixtures/olg_flexible_history_scenario.php');
        $game = $this->create_game();
        $gid = (int)$game->id;
        $tokens = $this->tokens();
        [$check, $reject] = $this->callbacks($gid);
        \olg_flexible_history_scenario($game, $tokens, $check, $reject);
        $before = serialize($this->snapshot($gid));
        $validator = \mod_mmogame\local\backup\arguegraph_history_validator::class;
        $archive = mmogame_collaborative_store::arguegraph_archive_history($gid);
        $json = $validator::encode($archive);
        $this->assertSame($archive, $validator::decode($json));
        foreach ($tokens as $token) {
            $this->assertStringNotContainsString($token, $json);
        }
        foreach (
            ['entryid', 'questionid', 'sessionkey', 'requestkey', 'guid', 'nickname', 'auserid', 'instanceid',
            'lastip'] as $field
        ) {
            $this->assertStringNotContainsString('"' . $field . '":', $json);
        }
        // These are pure validation calls; check the database once at the end, not for each mutation.
        $invalid = function (callable $call, string $label): void {
            try {
                $call();
            } catch (\LogicException | \JsonException $e) {
                $this->addToAssertionCount(1);
                return;
            }
            $this->fail($label . ': invalid archive accepted');
        };
        foreach (
            ['', '{}', '[]', 'null', 'true', $json . ' ', ' ' . $json, substr($json, 0, -1),
                str_replace('"format":1', '"format":1,"format":1', $json),
                str_replace('"format":1', '"format":1.0', $json),
                str_replace('"format":1', '"format":"1"', $json),
                str_replace('"current_session_omitted":false', '"current_session_omitted":0', $json),
                str_repeat('x', $validator::MAX_DOCUMENT_BYTES + 1), "\xff"] as $i => $bad
        ) {
            $invalid(fn() => $validator::decode($bad), 'Malformed JSON ' . $i);
        }
        $paths = static function (array $data, array $prefix = []) use (&$paths): iterable {
            foreach ($data as $key => $value) {
                $path = [...$prefix, $key];
                if (is_array($value)) {
                    yield from $paths($value, $path);
                } else if (
                    !in_array($key, ['text', 'epoch', 'current_session_omitted', 'strategy', 'reason', 'phase',
                    'teacherstopped'], true)
                ) {
                    yield $path;
                }
            }
        };
        foreach ($paths($archive) as $path) {
            $bad = $archive;
            $ref = &$bad;
            foreach ($path as $key) {
                $ref = &$ref[$key];
            }
            // Option captions are free text: a different nonempty string is valid. Test a non-string instead.
            $ref = in_array('options', $path, true) ? 123 : 'invalid-value';
            unset($ref);
            $invalid(fn() => $validator::encode($bad), implode('.', $path));
        }
        foreach (
            [
            static function (&$a) {
                $a['sessions'][1]['epoch'] = $a['sessions'][0]['epoch'];
            },
            static function (&$a) {
                $a['sessions'] = array_reverse($a['sessions']);
            },
            static function (&$a) {
                $a['sessions'][0]['extra'] = 'secret';
            },
            static function (&$a) {
                $a['sessions'][0]['bank'][0]['text'] = '';
            },
            static function (&$a) {
                $a['sessions'][0]['report']['responses'][0]['initial_choice'] = 99;
            },
            static function (&$a) {
                $a['sessions'][0]['report']['totals']['finalcorrect']++;
            },
            static function (&$a) {
                $a['sessions'][0]['report']['responses'][1] = $a['sessions'][0]['report']['responses'][0];
            },
            static function (&$a) {
                array_pop($a['sessions'][0]['report']['players']);
            },
            static function (&$a) {
                $a['sessions'][1]['report']['termination']['reason'] = 'unknown';
            },
            ] as $i => $mutate
        ) {
            $bad = $archive;
            $mutate($bad);
            $invalid(fn() => $validator::encode($bad), 'Semantic mutation ' . $i);
        }
        $this->assertSame($before, serialize($this->snapshot($gid)));
    }

    /**
     * Offline report import/export must remain inaccessible in ordinary test configuration.
     */
    public function test_history_offline_guard(): void {
        global $DB;
        $game = $this->create_game();
        $gid = (int)$game->id;
        $cm = get_coursemodule_from_instance('mmogame', $gid, $game->course, false, MUST_EXIST);
        $transport = \mod_mmogame\local\backup\history_transport::class;
        $restored = \mod_mmogame\local\backup\restored_history::class;
        $this->assertFalse($transport::enabled());
        [, $reject] = $this->callbacks($gid);
        $reject(fn() => $transport::backup($game, (int)$cm->id), 'Offline backup disabled');
        $reject(fn() => $transport::prepare_restore($game, true, (int)$game->course), 'Offline restore disabled');
        $reject(fn() => $restored::store((int)$cm->id, '{}', $gid), 'Offline import disabled');
        $reject(fn() => $restored::read((int)$cm->id), 'Offline read disabled');
        $reject(fn() => $restored::remove((int)$cm->id), 'Offline cleanup disabled');
        $ctx = \core\context\module::instance($cm->id);
        $this->assertEmpty(get_file_storage()->get_area_files($ctx->id, 'mod_mmogame', 'restoredhistory', false, 'id', false));
        $this->assertFalse($DB->is_transaction_started());
    }

    /**
     * Neither generic PIN gate can bypass the experimental collaborative access policy.
     */
    public function test_dedicated_guid_gate_boundary(): void {
        $game = $this->create_game();
        $gid = (int)$game->id;
        $before = serialize($this->snapshot($gid));
        $access = \mod_mmogame\local\legacy_access::class;
        foreach (['require_guid_gate', 'require_dedicated_guid_gate'] as $method) {
            try {
                $access::$method($gid, (int)$game->pin);
                $this->fail('A shared collaboration activity entered a generic PIN gate');
            } catch (\moodle_exception $e) {
                $this->assertSame('collaborationaccessdenied', $e->errorcode);
            }
        }
        $this->assertSame($before, serialize($this->snapshot($gid)));
    }
}
