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
 * Regression tests migrated from the standalone selftests.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame\local\mode;

use mod_mmogame\local\mode\mmogame_collaborative_http as Http;
use LogicException;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\mode\mmogame_collaborative_http::class)]
/**
 * Regression coverage for arguegraph results http.
 *
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_http
 */
final class arguegraph_results_http_test extends \basic_testcase {
    /**
     * Check read and export requests for historical ArgueGraph results.
     */
    public function test_results_request(): void {
        // Request envelopes: strict GET and POST with no action-bearing query string.
        $server = ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_ORIGIN' => 'http://localhost', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        $root = 'http://localhost/moodle53';
        $get = ['id' => '97'];
        $post = ['id' => '97', 'epoch' => '1', 'command' => 'export', 'dataset' => 'players', 'sesskey' => 'local-test'];
        $read = ['REQUEST_METHOD' => 'GET'];
        $this->assertTrue(Http::results_request($read, $root, ['id' => '97', 'epoch' => '1'], []) === ['id' => 97, 'epoch' => 1,
            'dataset' => null], 'GET selection');
        $this->assertTrue(
            Http::results_request($read, $root, ['id' => '97', 'epoch' => '1', 'lang' => 'el'], [])['epoch'] === 1,
            'language accepted'
        );
        foreach (['players', 'pairs', 'questions', 'responses'] as $d) {
            $this->assertTrue(Http::results_request($server, $root, $get, array_replace($post, ['dataset' => $d])) === ['id' => 97,
                'epoch' => 1, 'dataset' => $d], 'export ' . $d);
        }
        $initial = $post;
        unset($initial['dataset']);
        $initial['command'] = 'exportinitial';
        $initial['epoch'] = '2';
        $this->assertTrue(Http::results_request($server, $root, $get, $initial) === ['id' => 97, 'epoch' => 2,
            'dataset' => 'initial'], 'partial export');
        foreach (['0', '-1', '1.0', '01', '999999999999999999999999', [], null] as $v) {
            $this->assert_rejected(fn()=>Http::results_request($read, $root, ['id' => '97', 'epoch' => $v], []), 'bad GET epoch');
            $this->assert_rejected(
                fn()=>Http::results_request($server, $root, $get, array_replace($post, ['epoch' => $v])),
                'bad POST epoch'
            );
        }
        foreach (['command', 'dataset', 'sesskey', 'station', 'page', 'credential', 'pin'] as $field) {
            $this->assert_rejected(
                fn()=>Http::results_request($read, $root, ['id' => '97', 'epoch' => '1', $field => 'x'], []),
                'GET extra ' . $field
            );
            $this->assert_rejected(
                fn()=>Http::results_request($server, $root, $get + [$field => 'x'], $post),
                'POST query extra ' . $field
            );
        }
        foreach (['id', 'epoch', 'command', 'dataset', 'sesskey'] as $field) {
            $bad = $post;
            unset($bad[$field]);$this->assert_rejected(
                fn()=>Http::results_request($server, $root, $get, $bad),
                'missing ' . $field
            );
        }
        foreach (['restart', 'configure', 'recover', 'stop', 'scores', 'status'] as $action) {
            $this->assert_rejected(
                fn()=>Http::results_request($server, $root, $get, array_replace($post, ['command' => $action])),
                'mutation or non-export ' . $action
            );
        }
        foreach (['initial', 'unknown', '../players', ''] as $d) {
            $this->assert_rejected(
                fn()=>Http::results_request($server, $root, $get, array_replace($post, ['dataset' => $d])),
                'bad dataset'
            );
        }
        $this->assert_rejected(fn()=>Http::results_request($server, $root, ['id' => '98'], $post), 'conflicting module');
        $this->assert_rejected(fn()=>Http::results_request(
            array_replace($server, ['HTTP_ORIGIN' => 'http://evil.example']),
            $root,
            $get,
            $post
        ), 'cross origin');
        $this->assert_rejected(fn()=>Http::results_request(
            array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']),
            $root,
            $get,
            $post
        ), 'cross site');
        $this->assert_rejected(fn()=>Http::results_request($read, $root, ['id' => '97', 'epoch' => '1'], $post), 'GET with body');
        $this->assert_rejected(
            fn()=>Http::results_request(['REQUEST_METHOD' => 'DELETE'], $root, $get, $post),
            'unsupported method'
        );
    }

    /**
     * Preserve the source-level report boundary regression checks.
     */
    public function test_report_page_guards(): void {
        $page = file_get_contents(dirname(__DIR__, 3) . '/type/quiz/arguegraph_results.php');
        foreach (
            ["require_login(", "require_capability('mod/mmogame:view'", "require_capability('mod/mmogame:manage'",
            "require_sesskey();", "Guid::activity("] as $guard
        ) {
            $this->assertTrue(strpos($page, $guard) !== false && strpos($page, $guard) < strpos(
                $page,
                'Store::arguegraph_results('
            ), 'boundary before report ' . $guard);
        }
        $this->assertTrue(strpos($page, 'Results::csv(') < strpos($page, 'Audit::export_event('), 'CSV generated before audit');
        $this->assertTrue(!str_contains($page, 'Browser::teacher('), 'no mutation dispatcher in report page');
    }

    /**
     * Verify rejection without ending a multi-case regression test.
     *
     * @param callable $operation Operation expected to fail.
     * @param string $label Failure context.
     */
    private function assert_rejected(callable $operation, string $label): void {
        try {
            $operation();
        } catch (LogicException $e) {
            $this->assertTrue(true, $label);
            return;
        }
        $this->fail($label . ': expected exception was not thrown');
    }
}
