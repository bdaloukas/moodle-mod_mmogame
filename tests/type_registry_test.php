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
 * Installed type contract regression tests.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame;

use mod_mmogame\local\type_registry;
use mod_mmogame\local\mode_definition;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
/**
 * Verify discovery, preserved modes and admission constraints.
 *
 * @coversNothing
 */
final class type_registry_test extends \advanced_testcase {
    /**
     * Verify that installed Quiz retains its stored mode names and legacy launch classes.
     */
    public function test_installed_modes(): void {
        $provider = type_registry::get('quiz');
        $this->assertInstanceOf(\mmogametype_quiz\local\provider::class, $provider);
        $this->assertSame(['alone', 'aduel', 'split', 'majority', 'unanimity', 'arguegraph'], array_keys($provider->modes()));
        foreach ($provider->modes() as $name => $mode) {
            $this->assertInstanceOf(mode_definition::class, $mode);
            $this->assertTrue($mode->selectable);
            $this->assertSame($mode->name, type_registry::mode((object)['type' => 'quiz', 'mode' => $name])->name);
            if ($mode->gameclass !== null) {
                $this->assertTrue(is_subclass_of($mode->gameclass, \mod_mmogame\local\mmogame::class));
                $this->assertTrue($mode->accepts_seats(1));
                $this->assertTrue($mode->accepts_seats(8));
            } else {
                $this->assertNotNull($mode->playerpage);
                $this->assertFalse($mode->accepts_seats(1));
            }
            $this->assertSame($name === 'split', $mode->accepts_seats(9));
            $this->assertFalse($mode->accepts_seats(10));
            $this->assertFalse($mode->accepts_seats(0));
        }
    }

    /**
     * ArgueGraph entry points belong to Quiz, not the parent module.
     */
    public function test_arguegraph_routes(): void {
        $mode = type_registry::mode((object)['type' => 'quiz', 'mode' => 'arguegraph']);
        $this->assertSame('type/quiz/arguegraph.php', $mode->playerpage);
        $this->assertSame('type/quiz/arguegraph_teacher.php', $mode->teacherpage);
        $root = dirname(__DIR__);
        $pages = [
            'arguegraph.php',
            'arguegraph_teacher.php',
            'arguegraph_history.php',
            'arguegraph_results.php',
            'arguegraph_delete.php',
        ];
        foreach ($pages as $name) {
            $this->assertFileExists($root . '/type/quiz/' . $name);
            $this->assertFileDoesNotExist($root . '/' . $name);
        }
        $moved = [
            'amd/src/arguegraph_phase1.js' => 'type/quiz/amd/src/arguegraph_phase1.js',
            'amd/build/arguegraph_phase1.min.js' => 'type/quiz/amd/build/arguegraph_phase1.min.js',
            'classes/local/mode/mmogame_arguegraph_report.php' => 'type/quiz/classes/output/mmogame_arguegraph_report.php',
            'assets/cutred.svg' => 'type/quiz/assets/cutred.svg',
            'assets/skip.svg' => 'type/quiz/assets/skip.svg',
            'assets/wizard.svg' => 'type/quiz/assets/wizard.svg',
            'assets/idea.svg' => 'type/quiz/assets/idea.svg',
        ];
        foreach ($moved as $old => $new) {
            $this->assertFileExists($root . '/' . $new);
            $this->assertFileDoesNotExist($root . '/' . $old);
        }
        $this->assertFileExists($root . '/type/quiz/styles.css');
        $this->assertTrue(class_exists(\mmogametype_quiz\output\mmogame_arguegraph_report::class));
        $this->assertCount(15, glob($root . '/tests/local/mode/fixtures/*scenario.php'));
        $this->assertSame([], glob($root . '/tests/*scenario.php'));
    }

    /**
     * Unknown types must never launch Quiz.
     */
    public function test_unknown_type(): void {
        $this->expectException(\moodle_exception::class);
        type_registry::get('notinstalledfixture');
    }

    /**
     * Unknown mode must never fall back to Alone.
     */
    public function test_unknown_mode(): void {
        $this->expectException(\moodle_exception::class);
        type_registry::mode((object)['type' => 'quiz', 'mode' => 'notinstalledfixture']);
    }

    /**
     * The type declares source and seat constraints independently of the mode name.
     */
    public function test_mode_contract(): void {
        $game = (object)['type' => 'quiz', 'mode' => 'alone', 'kinduser' => 'moodle', 'qbank' => 'moodlequestion'];
        $this->assertSame([], type_registry::validate($game));
        $game->qbank = '';
        $this->assertArrayHasKey('qbank', type_registry::validate($game));
        $game->kinduser = 'invalid';
        $this->assertArrayHasKey('kinduser', type_registry::validate($game));
        $definition = new mode_definition('Fixture', 'fixture_game', null, [], [''], ['moodle'], 2);
        $this->assertSame([''], $definition->sources);
        $this->assertTrue($definition->accepts_seats(2));
        $this->assertFalse($definition->accepts_seats(3));
        $this->assertFalse($definition->include_descendants((object)[]));
    }

    /**
     * Report history is an optional capability of a specific type and mode.
     */
    public function test_report_history_provider(): void {
        $game = (object)['type' => 'quiz', 'mode' => 'arguegraph', 'kinduser' => 'guid', 'qbank' => 'moodlequestion'];
        $provider = \mod_mmogame\local\backup\history_transport::provider($game);
        $this->assertInstanceOf(\mod_mmogame\local\type_history_provider::class, $provider);
        $this->assertTrue($provider->supports_report_history($game));
        $this->assertGreaterThan(0, $provider->report_history_max_bytes());
        $game->mode = 'alone';
        $this->assertFalse($provider->supports_report_history($game));
        $this->expectException(\LogicException::class);
        \mod_mmogame\local\backup\history_transport::provider($game);
    }

    /**
     * The old specially named Split activity cannot enter the voting browser path.
     */
    public function test_no_split_selftest_browser_access(): void {
        $game = (object)['type' => 'quiz', 'mode' => 'split', 'name' => 'COLLABORATION API SELFTEST',
            'kinduser' => 'moodle', 'qbank' => 'moodlequestion', 'enabled' => 1, 'numgame' => 1, 'pin' => 123456];
        $this->expectException(\LogicException::class);
        \mod_mmogame\local\mode\mmogame_collaborative_store::require_browser_game($game, 'majority');
    }

    /**
     * A mode name alone does not grant access to the shared collaboration engine.
     */
    public function test_collaboration_protocol_boundary(): void {
        $store = \mod_mmogame\local\mode\mmogame_collaborative_store::class;
        $game = (object)['type' => 'quiz', 'mode' => 'majority'];
        $this->assertSame(\mod_mmogame\local\type_collaboration_provider::VOTING, $store::protocol($game));
        $this->assertTrue($store::is_configured_game($game));
        $game->mode = 'arguegraph';
        $this->assertSame(\mod_mmogame\local\type_collaboration_provider::ARGUEGRAPH, $store::protocol($game));
        $game->mode = 'split';
        $this->assertNull($store::protocol($game));
        $this->assertFalse($store::is_configured_game($game));
        $game->mode = 'alone';
        $this->assertNull($store::protocol($game));
        $game->mode = 'arguegraph';
        $game->type = 'notinstalledfixture';
        $this->assertNull($store::protocol($game));
        $this->assertFalse($store::is_configured_game($game));
    }

    /**
     * Mode declarations cannot dispatch to another installed type's private entry points.
     */
    public function test_mode_ownership_boundary(): void {
        $valid = new mode_definition('Fixture', null, null, [], [''], ['moodle'], playerpage: 'type/fixture/play.php');
        type_registry::assert_mode_ownership('fixture', $valid);
        $shared = new mode_definition('Shared', null, null, [], [''], ['moodle'], playerpage: 'collaboration.php');
        type_registry::assert_mode_ownership('fixture', $shared);
        $this->assertSame('collaboration.php', $shared->playerpage);
        $foreign = [
            new mode_definition('Foreign', null, null, [], [''], ['moodle'], playerpage: 'type/quiz/play.php'),
            new mode_definition(
                'Foreign teacher',
                null,
                null,
                [],
                [''],
                ['moodle'],
                playerpage: 'type/fixture/play.php',
                teacherpage: 'type/quiz/teacher.php'
            ),
            new mode_definition('Foreign AMD', 'fixture_game', 'mmogametype_quiz/play', [], [''], ['moodle']),
            new mode_definition('Foreign class', 'mmogametype_quiz\\local\\provider', null, [], [''], ['moodle']),
        ];
        foreach ($foreign as $mode) {
            try {
                type_registry::assert_mode_ownership('fixture', $mode);
                $this->fail('Foreign subplugin dispatch accepted');
            } catch (\moodle_exception $e) {
                $this->assertSame('unknowngametype', $e->errorcode);
            }
        }
    }

    /**
     * Dedicated routes must be relative PHP paths without traversal or external destinations.
     */
    public function test_dedicated_route_validation(): void {
        $mode = new mode_definition('Fixture', null, null, [], [''], ['moodle'], playerpage: 'type/fixture/play.php');
        $this->assertSame('type/fixture/play.php', $mode->playerpage);
        foreach (['../play.php', 'https://example.invalid/play.php', 'play.php?x=1', '/play.php'] as $path) {
            try {
                new mode_definition('Fixture', null, null, [], [''], ['moodle'], playerpage: $path);
                $this->fail('Unsafe dedicated route accepted');
            } catch (\coding_exception $e) {
                $this->assertTrue(true);
            }
        }
    }

    /**
     * All seven variable Split modes support nine, without expanding other modes.
     */
    public function test_nine_split_seat_limits(): void {
        foreach (['quiz', 'anagram', 'crossword', 'pwn', 'snakes', 'syllable', 'wordsearch'] as $type) {
            foreach (type_registry::get($type)->modes() as $name => $definition) {
                $this->assertSame($name === 'split', $definition->accepts_seats(9), $type . '-' . $name);
                $this->assertFalse($definition->accepts_seats(10), $type . '-' . $name);
            }
        }
        foreach (type_registry::get('hangman')->modes() as $definition) {
            $this->assertFalse($definition->accepts_seats(9));
        }
    }
}
