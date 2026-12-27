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

namespace mod_mmogame;

use core_privacy\local\request\approved_userlist;
use mod_mmogame\privacy\account_export;
use mod_mmogame\privacy\provider;

/**
 * Shared acceptance assertions for real private gameplay in each installed type.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class private_type_privacy_scenario {
    /**
     * Assert that an approved request fails without modifying any owned records.
     *
     * @param \advanced_testcase $test Test instance.
     * @param approved_userlist $approval Approved parent scope.
     * @param string $table Type-owned table.
     * @param array $scope Activity scope.
     */
    private static function blocked(\advanced_testcase $test, approved_userlist $approval, string $table, array $scope): void {
        global $DB;
        $before = $DB->get_records($table, $scope, 'id ASC');
        $actors = $DB->get_records('mmogame_aa_users', $scope, 'id ASC');
        try {
            provider::delete_data_for_users($approval);
            $test->fail('Ambiguous or enabled private history was erased');
        } catch (\moodle_exception $e) {
            $test->assertSame('privacy:operationpending', $e->errorcode);
        }
        $test->assertEquals($before, $DB->get_records($table, $scope, 'id ASC'));
        $test->assertEquals($actors, $DB->get_records('mmogame_aa_users', $scope, 'id ASC'));
        $test->assertFalse($DB->is_transaction_started());
    }

    /**
     * Exercise approved export/erasure on two real independently admitted pupils.
     *
     * @param \advanced_testcase $test Test instance.
     * @param \stdClass $game Disabled activity.
     * @param int $cmid Activity context ID.
     * @param int $userid Approved Moodle pupil.
     * @param int $survivorid Unapproved pupil.
     * @param string $table Type-owned table.
     * @param string $label Result summary key.
     */
    public static function check(
        \advanced_testcase $test,
        \stdClass $game,
        int $cmid,
        int $userid,
        int $survivorid,
        string $table,
        string $label
    ): void {
        global $DB;
        $scope = ['mmogameid' => $game->id];
        $context = \core\context\module::instance($cmid);
        $approval = new approved_userlist($context, 'mod_mmogame', [$userid]);
        $actor = $DB->get_record('mmogame_aa_users', $scope + ['kind' => 'moodle', 'instanceid' => $userid], '*', MUST_EXIST);
        $survivor = $DB->get_record(
            'mmogame_aa_users',
            $scope + ['kind' => 'moodle', 'instanceid' => $survivorid],
            '*',
            MUST_EXIST
        );
        $own = $scope + ['auserid' => $actor->id];
        $other = $scope + ['auserid' => $survivor->id];
        $owned = $DB->get_records($table, $own, 'id ASC');
        $otherrows = $DB->get_records($table, $other, 'id ASC');
        $test->assertNotEmpty($owned);
        $test->assertNotEmpty($otherrows);
        $test->assertNotEmpty($DB->get_records('mmogame_aa_grades', $own));
        $export = account_export::collect($context, $userid);
        $test->assertCount(1, $export['actors']);
        $entry = $export['actors'][0];
        $test->assertSame('account_linked_individual', $entry['attribution']);
        $test->assertArrayHasKey('grades', $entry);
        $test->assertArrayHasKey('statistics', $entry);
        $test->assertNotEmpty($entry[$label]);
        $test->assertCount($entry['record_counts'][$label], $entry[$label]);
        foreach ($entry[$label] as $i => $item) {
            $row = array_values($owned)[$i];
            $test->assertEquals($row->numattempt, $item['numattempt']);
            $secretfields = ['id', 'auserid', 'layout', 'roundid', 'numteam', 'devicehash', 'definition', 'concept', 'attemptkey'];
            foreach ($secretfields as $key) {
                $test->assertArrayNotHasKey($key, $item);
            }
        }
        $encoded = json_encode($export, JSON_THROW_ON_ERROR);
        foreach (array_merge(array_values($owned), array_values($otherrows)) as $row) {
            $test->assertStringNotContainsString($row->attemptkey, $encoded);
        }
        $test->assertStringNotContainsString($actor->sessionkey, $encoded);
        $test->assertStringNotContainsString($survivor->sessionkey, $encoded);

        // Enabled games may be exported but cannot be erased.
        $DB->set_field('mmogame', 'enabled', 1, ['id' => $game->id]);
        self::blocked($test, $approval, $table, $scope);
        $DB->set_field('mmogame', 'enabled', 0, ['id' => $game->id]);

        // A shared marker in the other pupil's history blocks even the approved private actor.
        $peer = reset($otherrows);
        $field = $game->type === 'hangman' ? 'numteam' : 'roundid';
        $original = $peer->$field;
        $first = reset($owned);
        $DB->set_field($table, $field, $game->type === 'hangman' ? 999 : $first->id, ['id' => $peer->id]);
        self::blocked($test, $approval, $table, $scope);
        $restricted = account_export::collect($context, $userid)['actors'][0];
        $test->assertSame('shared_or_ambiguous', $restricted['attribution']);
        $test->assertArrayNotHasKey($label, $restricted);
        $test->assertArrayNotHasKey('grades', $restricted);
        $DB->set_field($table, $field, $original, ['id' => $peer->id]);

        // A second seat makes historical ownership ambiguous, even if it is not the approved actor.
        $DB->set_field('mmogame_aa_users', 'splitnum', 1, ['id' => $survivor->id]);
        self::blocked($test, $approval, $table, $scope);
        $DB->set_field('mmogame_aa_users', 'splitnum', 0, ['id' => $survivor->id]);
        $survivor = $DB->get_record('mmogame_aa_users', ['id' => $survivor->id], '*', MUST_EXIST);

        $grade = $DB->get_records('mmogame_aa_grades', $other, 'id ASC');
        $stats = $DB->get_records('mmogame_aa_stats', $other, 'id ASC');
        $irt = $DB->get_records('mmogame_as_irt', $scope, 'id ASC');
        if ($game->selection === 'irt') {
            $test->assertNotEmpty($irt);
        }
        $aggregate = $DB->get_records('mmogame_as_heuristic', $scope, 'id ASC');
        if ($game->selection === 'heuristic' && $game->type !== 'pwn') {
            $test->assertNotEmpty($aggregate);
        }
        // Verify approved individual deletion, not a settings reset or whole-activity purge.
        provider::delete_data_for_users($approval);
        foreach ([$table, 'mmogame_aa_grades', 'mmogame_aa_stats'] as $name) {
            $test->assertFalse($DB->record_exists($name, $own));
        }
        $test->assertFalse($DB->record_exists('mmogame_aa_users', ['id' => $actor->id]));
        $test->assertEquals($survivor, $DB->get_record('mmogame_aa_users', ['id' => $survivor->id]));
        $test->assertEquals($otherrows, $DB->get_records($table, $other, 'id ASC'));
        $test->assertEquals($grade, $DB->get_records('mmogame_aa_grades', $other, 'id ASC'));
        $test->assertEquals($stats, $DB->get_records('mmogame_aa_stats', $other, 'id ASC'));
        $test->assertEquals($irt, $DB->get_records('mmogame_as_irt', $scope, 'id ASC'));
        $test->assertTrue($DB->record_exists('mmogame', ['id' => $game->id]));
        foreach ($DB->get_records('mmogame_as_heuristic', $scope, 'id ASC') as $row) {
            $expected = $DB->get_record('mmogame_aa_stats', $other + ['numgame' => $row->numgame, 'queryid' => $row->queryid]);
            $test->assertEquals($expected->countused ?? 0, $row->countused);
            $test->assertEquals($expected->countcorrect ?? 0, $row->countcorrect);
        }
        $test->assertNull(account_export::collect($context, $userid));
        provider::delete_data_for_users($approval);
        $test->assertEquals($otherrows, $DB->get_records($table, $other, 'id ASC'));
        $test->assertFalse($DB->is_transaction_started());
    }
}
