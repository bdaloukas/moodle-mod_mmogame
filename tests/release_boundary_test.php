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

namespace mod_mmogame;

use mod_mmogame\external\start_sessions;
use mod_mmogame\local\database\mmogame_database_moodle;
use mod_mmogame\local\legacy_access;
use mod_mmogame\local\lifecycle\activity_deletion;
use mod_mmogame\local\mmogame;
use mod_mmogame\local\type_registry;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
/**
 * Exercise the installed eight-type release as one system with real Moodle accounts.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @coversNothing
 */
final class release_boundary_test extends \advanced_testcase {
    /** @var string[] Shipped game types, excluding the optional test fixture. */
    private const TYPES = ['anagram', 'crossword', 'hangman', 'pwn', 'quiz', 'snakes', 'syllable', 'wordsearch'];

    /** @var string[] Game-type-specific attempt and board tables. */
    private const TABLES = [
        'mmogame_anagram_attempts', 'mmogame_crossword_boards', 'mmogame_hangman_attempts', 'mmogame_hangman_rounds',
        'mmogame_pwn_boards', 'mmogame_quiz_attempts', 'mmogame_snakes_boards', 'mmogame_syllable_boards',
        'mmogame_wordsearch_attempts',
    ];

    /**
     * Read repeatable before/after snapshots with no writes to the activities.
     *
     * @return array
     */
    private static function snapshot(): array {
        global $DB;
        $result = [];
        $tables = array_merge(
            activity_deletion::DIRECT,
            activity_deletion::PARENTS,
            array_keys(activity_deletion::INDIRECT),
            self::TABLES
        );
        foreach ($tables as $table) {
            $result[$table] = $DB->get_records($table, [], 'id ASC');
        }
        return $result;
    }

    /**
     * Call each real public player endpoint using its own protocol.
     *
     * @param string $type Game whose endpoint is invoked.
     * @param int $gameid Activity identifier for the Hangman protocol.
     * @param string $key Presented player key.
     * @return mixed
     */
    private static function call(string $type, int $gameid, string $key): mixed {
        return match ($type) {
            'quiz' => \mmogametype_quiz\external\get_attempt::execute($key),
            'anagram' => \mmogametype_anagram\external\get_attempt::execute($key),
            'crossword' => \mmogametype_crossword\external\get_attempts_split::execute($key),
            'hangman' => self::hangman($gameid, 'sync', $key),
            'pwn' => \mmogametype_pwn\external\play::execute($key, 'open'),
            'snakes' => \mmogametype_snakes\external\play::execute($key, 'open'),
            'syllable' => \mmogametype_syllable\external\play::execute($key, 'open'),
            'wordsearch' => \mmogametype_wordsearch\external\play::execute($key, 'open'),
        };
    }

    /**
     * Invoke Hangman's actual HMAC seat credential protocol.
     *
     * @param int $gameid Activity identifier.
     * @param string $action Browser action.
     * @param string $key Seat credential.
     * @param int $avatar Selected avatar.
     * @param int $palette Selected colour palette.
     * @return array
     */
    private static function hangman(
        int $gameid,
        string $action,
        string $key = '',
        int $avatar = 0,
        int $palette = 0
    ): array {
        $response = \mmogametype_hangman\external\play::execute(
            $gameid,
            123456,
            '12345678-56de-4ad0-88ef-42c10bf9ab10',
            $action,
            1,
            0,
            $key,
            '',
            '',
            $avatar,
            $palette
        );
        return json_decode($response['payload'], true, 16, JSON_THROW_ON_ERROR);
    }

    /**
     * Require the exact denial, with no dangling Moodle transaction.
     *
     * @param callable $operation Unauthorised call.
     * @param string $description Case under test.
     * @param string $errorcode Expected error, not an arbitrary failure.
     */
    private function denied(callable $operation, string $description, string $errorcode = 'collaborationaccessdenied'): void {
        global $DB;
        try {
            $operation();
            $this->fail('Unexpected access: ' . $description);
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode, $description);
        }
        $this->assertFalse($DB->is_transaction_started(), $description);
    }

    /**
     * Check real admission and cross-type, cross-account and disabled-activity access.
     */
    public function test_release_session_matrix(): void {
        global $DB;
        foreach (self::TYPES as $type) {
            if (!get_config('mmogametype_' . $type, 'version')) {
                $this->markTestSkipped('The complete eight-type release is required.');
            }
        }
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        $this->setAdminUser();
        $data = $this->getDataGenerator();
        $course = $data->create_course(['groupmode' => 0]);
        $pupil = $data->create_user();
        $other = $data->create_user();
        $data->enrol_user($pupil->id, $course->id, 'student');
        $data->enrol_user($other->id, $course->id, 'student');
        $ids = $keys = $rawkeys = [];
        foreach (self::TYPES as $type) {
            $component = $type === 'quiz' ? 'mod_mmogame' : 'mmogametype_' . $type;
            $activity = $data->get_plugin_generator($component)->create_browser_game([
                'course' => $course->shortname, 'name' => 'Release ' . $type, 'mode' => 'alone',
            ]);
            $id = (int)$activity->id;
            $ids[$type] = $id;
            $game = mmogame::create(new mmogame_database_moodle(), $id);
            if ($type === 'hangman') {
                $game->teacher('start', 0);
            } else {
                $game->update_state(1);
            }
        }
        $this->setUser($pupil);
        $post = $_POST;
        $_POST['sesskey'] = sesskey();
        try {
            foreach ($ids as $type => $id) {
                if ($type === 'hangman') {
                    $open = self::hangman($id, 'open');
                    $keys[$type] = $open['sessionkeys'][0];
                    $started = self::hangman(
                        $id,
                        'start',
                        $keys[$type],
                        (int)$open['avatarids'][0],
                        (int)$open['colorpaletteids'][0]
                    );
                    $this->assertSame('play', $started['state']);
                } else {
                    $open = start_sessions::execute($id, 'moodle', (string)$pupil->id, 1, 2, 4, 123456);
                    $keys[$type] = $open['sessionkeys'][0];
                    $this->assertNotEmpty(self::call($type, $id, $keys[$type]), $type);
                }
                $actor = $DB->get_record('mmogame_aa_users', [
                    'mmogameid' => $id, 'kind' => 'moodle', 'instanceid' => $pupil->id, 'splitnum' => 0,
                ], '*', MUST_EXIST);
                $rawkeys[$type] = $actor->sessionkey;
                $this->assertTrue(type_registry::get($type)->has_activity_data($id), $type);
                type_registry::assert_data_boundary($DB->get_record('mmogame', ['id' => $id], '*', MUST_EXIST));
            }
            $this->assertCount(count(self::TYPES), array_unique($rawkeys));
            $before = self::snapshot();
            // The same enrolled account does not make a credential valid at another type's endpoint.
            foreach ($ids as $target => $id) {
                foreach ($rawkeys as $source => $key) {
                    if ($source === $target) {
                        continue;
                    }
                    $case = $source . ' key at ' . $target;
                    if ($target === 'hangman') {
                        $this->denied(static fn() => self::call($target, $id, $key), $case, 'expired');
                        $this->denied(static fn() => self::call($target, $ids[$source], $key), $case, 'unavailable');
                    } else {
                        $this->denied(static fn() => self::call($target, $id, $key), $case);
                    }
                }
            }
            $this->assertEquals($before, self::snapshot());

            // Same course, another enrolled account: credentials must not authorise access.
            $this->setUser($other);
            $_POST['sesskey'] = sesskey();
            foreach ($ids as $type => $id) {
                $expected = $type === 'hangman' ? 'expired' : 'collaborationaccessdenied';
                $this->denied(static fn() => self::call($type, $id, $keys[$type]), $type, $expected);
            }
            $this->assertEquals($before, self::snapshot());

            // Even the original account's key must be refused when the activity is disabled.
            $this->setUser($pupil);
            $_POST['sesskey'] = sesskey();
            foreach ($ids as $type => $id) {
                $DB->set_field('mmogame', 'enabled', 0, ['id' => $id]);
                $expected = $type === 'hangman' ? 'unavailable' : 'collaborationaccessdenied';
                $this->denied(static fn() => self::call($type, $id, $keys[$type]), $type, $expected);
                $DB->set_field('mmogame', 'enabled', 1, ['id' => $id]);
            }
            $this->assertEquals($before, self::snapshot());

            // The failed calls must release the shared activity lock; normal play can resume.
            foreach ($ids as $type => $id) {
                legacy_access::with_game_lock($id, function () use ($id): void {
                    $this->assertSame($id, legacy_access::with_game_lock($id, static fn() => $id));
                });
                $this->assertNotEmpty(self::call($type, $id, $keys[$type]), $type);
            }
        } finally {
            $_POST = $post;
        }
    }
}
