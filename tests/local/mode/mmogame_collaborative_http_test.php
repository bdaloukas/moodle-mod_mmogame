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
use JsonException;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_mmogame\local\mode\mmogame_collaborative_http::class)]
/**
 * Regression coverage for mmogame collaborative http.
 *
 * @covers \mod_mmogame\local\mode\mmogame_collaborative_http
 */
final class mmogame_collaborative_http_test extends \basic_testcase {
    /**
     * Check HTTP envelopes, origin, commands and teacher POST validation.
     */
    public function test_request_validation(): void {
        $root = 'http://localhost/moodle53';
        $server = ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json; charset=UTF-8',
            'HTTP_ORIGIN' => 'http://localhost', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        $base = ['cmid' => 16, 'pin' => 123, 'credential' => str_repeat('a', 64), 'action' => 'arg_status',
            'args' => ['epoch' => 1]];
        $decode = fn($p, $s = null, $url = null)=>Http::decode($s ?? $server, $url ?? $root, json_encode($p, JSON_THROW_ON_ERROR));
        $commands = [
            'arg_status' => ['epoch' => 1], 'arg_enrol' => ['epoch' => 1], 'arg_feedback' => ['epoch' => 1],
            'arg_confirm_seats' => ['epoch' => 1], 'arg_withdraw_seats' => ['epoch' => 1], 'arg_profiles' => ['epoch' => 1],
            'arg_recover' => ['epoch' => 1, 'code' => str_repeat('b', 32)],
            'arg_vote' => ['epoch' => 1, 'slot' => 0, 'entryid' => 1, 'answerid' => 2],
            'arg_discuss' => ['epoch' => 1, 'slot' => 1, 'entryid' => 1, 'attempt' => 1, 'answerid' => 2],
            'arg_save_profiles' => ['epoch' => 1, 'token' => str_repeat('c', 64), 'profiles' => []],
            'start' => ['cmid' => 16, 'mode' => 'majority', 'count' => 2],
            'read' => ['cmid' => 16, 'roundid' => 3], 'question' => ['cmid' => 16, 'roundid' => 3],
            'advance' => ['cmid' => 16, 'roundid' => 3], 'profiles' => ['cmid' => 16, 'roundid' => 3],
            'vote' => ['cmid' => 16, 'roundid' => 3, 'slot' => 0, 'answerid' => 1, 'expectedrevision' => 0, 'requestkey' => 'key'],
            'save_profiles' => ['cmid' => 16, 'roundid' => 3, 'token' => str_repeat('c', 64), 'profiles' => []],
        ];
        foreach ($commands as $cmd => $args) {
            $p = array_replace($base, ['action' => $cmd, 'args' => $args]);
            $this->assertTrue($decode($p) === $p, $cmd . ' current browser payload');
            $this->assert_rejected(
                fn()=>$decode(array_replace($p, ['args' => $args + ['actorid' => 9]])),
                $cmd . ' foreign actor field'
            );
            $missing = $args;
            array_pop($missing);
            $this->assert_rejected(fn()=>$decode(array_replace($p, ['args' => (object)$missing])), $cmd . ' missing field');
        }
        foreach (
            ['configure', 'status', 'scores', 'export', 'exportinitial', 'recover', 'freeze', 'match', 'release',
            'collaborate', 'stop', 'abort', 'withdraw', 'unresolved', 'close', 'restart'] as $cmd
        ) {
            $this->assert_rejected(fn()=>$decode(array_replace($base, ['action' => $cmd])), 'teacher/unknown command ' . $cmd);
        }
        foreach (['GET', 'OPTIONS', 'PUT', 'DELETE'] as $method) {
            $this->assert_rejected(
                fn()=>$decode($base, array_replace($server, ['REQUEST_METHOD' => $method])),
                'method ' . $method
            );
        }
        foreach (['text/plain', 'application/x-www-form-urlencoded', 'multipart/form-data', 'application/jsonp', ''] as $type) {
            $this->assert_rejected(
                fn()=>$decode($base, array_replace($server, ['CONTENT_TYPE' => $type])),
                'content type ' . $type
            );
        }
        foreach (
            ['null', 'http://127.0.0.1', 'http://localhost:81', 'https://localhost', 'http://localhost.evil.invalid',
            'http://localhost/moodle53', ''] as $origin
        ) {
            $this->assert_rejected(fn()=>$decode($base, array_replace($server, ['HTTP_ORIGIN' => $origin])), 'different origin');
        }
        foreach (['cross-site', 'same-site', 'unknown'] as $site) {
            $this->assert_rejected(
                fn()=>$decode($base, array_replace($server, ['HTTP_SEC_FETCH_SITE' => $site])),
                'fetch site ' . $site
            );
        }
        $this->assertTrue(
            $decode($base, ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json']) === $base,
            'local CLI without browser headers'
        );
        $this->assertTrue($decode($base, $server, 'http://localhost:80/moodle53') === $base, 'default port');
        $this->assertTrue($decode(
            $base,
            array_replace($server, ['HTTP_ORIGIN' => 'http://localhost:8080']),
            'http://localhost:8080/moodle53'
        ) === $base, 'custom port');
        $this->assertTrue($decode(
            $base,
            array_replace($server, ['HTTP_ORIGIN' => 'http://[::1]']),
            'http://[::1]/moodle53'
        ) === $base, 'IPv6 origin');
        foreach (
            ['cmid' => [0, -1, '16', 16.5, true], 'pin' => [0, -1, '123', true], 'credential' => ['', str_repeat('a', 63),
            str_repeat('G', 64), 1], 'action' => [null, 1], 'args' => [[], null, 1]] as $key => $values
        ) {
            foreach ($values as $v) {
                $this->assert_rejected(fn()=>$decode(array_replace($base, [$key => $v])), 'invalid ' . $key);
            }
        }
        $this->assert_rejected(fn()=>$decode($base + ['teacher' => true]), 'unexpected envelope field');
        $this->assert_rejected(
            fn()=>$decode(array_replace($base, ['action' => 'read', 'args' => ['cmid' => 17, 'roundid' => 1]])),
            'conflicting cmid'
        );
        $this->assert_rejected(fn()=>$decode(array_replace($base, ['action' => 'read', 'args' => ['cmid' => null,
            'roundid' => 1]])), 'null nested cmid');
        $raw = json_encode($base, JSON_THROW_ON_ERROR);
        $this->assertTrue(Http::decode($server, $root, str_pad($raw, Http::MAX_BODY)) === $base, 'body at limit');
        $this->assert_rejected(fn()=>Http::decode($server, $root, str_pad($raw, Http::MAX_BODY + 1)), 'body too large');
        foreach (['', '{', '[]', 'null', str_repeat('[', 33) . str_repeat(']', 33)] as $raw) {
            $this->assert_rejected(fn()=>Http::decode($server, $root, $raw), 'invalid JSON');
        }
        $server['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $post = ['id' => '16', 'command' => 'export', 'sesskey' => 'not-a-real-session', 'epoch' => '1', 'dataset' => 'players'];
        Http::teacher_post($server, $root, ['id' => '16'], $post);
        $this->assertTrue(true, 'teacher form shape');
        foreach (['sesskey', 'command'] as $key) {
            $bad = $post;
            unset($bad[$key]);
            $this->assert_rejected(
                fn()=>Http::teacher_post($server, $root, [$key => $post[$key]], $bad),
                'teacher query-only ' . $key
            );
            $this->assert_rejected(
                fn()=>Http::teacher_post($server, $root, [], array_replace($post, [$key => ['x']])),
                'teacher array ' . $key
            );
        }
        foreach (
            ['sesskey', 'command', 'epoch', 'dataset', 'revision', 'station', 'confirmrecover', 'confirmstop',
            'confirmrestart'] as $key
        ) {
            $this->assert_rejected(fn()=>Http::teacher_post($server, $root, [$key => '1'], $post), 'teacher URL ' . $key);
        }
        $this->assert_rejected(fn()=>Http::teacher_post($server, $root, ['id' => '17'], $post), 'teacher conflicting id');
        $this->assert_rejected(
            fn()=>Http::teacher_post($server, $root, [], array_replace($post, ['id' => ['16']])),
            'teacher array id'
        );
        $this->assert_rejected(
            fn()=>Http::teacher_post(array_replace($server, ['HTTP_ORIGIN' => 'null']), $root, [], $post),
            'teacher origin'
        );
        $this->assert_rejected(
            fn()=>Http::teacher_post(array_replace($server, ['REQUEST_METHOD' => 'GET']), $root, [], $post),
            'teacher GET'
        );
        $teachercommands = [
            'configure' => ['stations' => '2', 'questions' => '2', 'strategy' => 'max_disagreement'],
            'export' => ['dataset' => 'players'], 'exportinitial' => [],
            'abort' => ['revision' => '0', 'reason' => 'time', 'confirmexception' => '1'],
            'withdraw' => ['revision' => '1', 'station' => '2', 'seat' => '1', 'confirmexception' => '1'],
            'recover' => ['revision' => '1', 'station' => '2', 'confirmrecover' => '1'],
            'unresolved' => ['revision' => '1', 'station' => '2', 'entryid' => '3', 'confirmunresolved' => '1'],
            'stop' => ['revision' => '1', 'confirmstop' => '1'],
            'restart' => ['revision' => '1', 'confirmrestart' => '1'],
            'freeze' => ['revision' => '0'], 'match' => ['revision' => '1'], 'release' => ['revision' => '1'],
                'collaborate' => ['revision' => '1'],
        ];
        foreach ($teachercommands as $cmd => $fields) {
            $form = ['id' => '16', 'command' => $cmd, 'sesskey' => 'test', 'epoch' => '1'] + $fields;
            Http::teacher_post($server, $root, ['id' => '16', 'lang' => 'el'], $form); $this->assertTrue(
                true,
                'teacher ' . $cmd . ' form'
            );
            $this->assert_rejected(
                fn()=>Http::teacher_post($server, $root, [], $form + ['actorid' => '4']),
                'extra teacher field ' . $cmd
            );
            foreach ($fields as $key => $value) {
                $bad = $form;
                unset($bad[$key]);
                $this->assert_rejected(fn()=>Http::teacher_post($server, $root, [], $bad), 'missing teacher ' . $cmd . ' ' . $key);
                $this->assert_rejected(
                    fn()=>Http::teacher_post($server, $root, [], array_replace($form, [$key => [$value]])),
                    'array teacher ' . $cmd . ' ' . $key
                );
                if (str_starts_with($key, 'confirm')) {
                    $this->assert_rejected(
                        fn()=>Http::teacher_post($server, $root, [], array_replace($form, [$key => '0'])),
                        'unconfirmed ' . $cmd
                    );
                }
            }
        }
        // The flexible ArgueGraph form sends questions=0. Only this field and revision
        // accept zero; all identity and station boundaries remain strictly positive.
        $config = ['id' => '16', 'command' => 'configure', 'sesskey' => 'test', 'epoch' => '1',
            'stations' => '2', 'questions' => '0', 'strategy' => 'max_disagreement_min_moves'];
        foreach (['max_disagreement_min_moves', 'max_disagreement'] as $strategy) {
            foreach (['0', '1', '100'] as $questions) {
                $form = array_replace($config, ['questions' => $questions, 'strategy' => $strategy]);
                Http::teacher_post($server, $root, ['id' => '16'], $form);
                $this->assertTrue(true, 'configure accepts flexible or fixed question count ' . $questions);
            }
        }
        foreach (
            ['-1', '00', '01', '+0', '-0', '0.0', ' 0', '0 ', '0e0', '',
                '99999999999999999999999999', 0, ['0'], null] as $value
        ) {
            $this->assert_rejected(
                fn()=>Http::teacher_post($server, $root, [], array_replace($config, ['questions' => $value])),
                'malformed flexible question count'
            );
        }
        foreach (['id', 'epoch', 'stations'] as $field) {
            $this->assert_rejected(
                fn()=>Http::teacher_post($server, $root, [], array_replace($config, [$field => '0'])),
                'zero still refused for ' . $field
            );
        }
        $this->assert_rejected(
            fn()=>Http::teacher_post($server, $root, ['questions' => '0'], $config),
            'flexible count in query refused'
        );
        $this->assert_rejected(
            fn()=>Http::teacher_post($server, $root, [], $post + ['questions' => '0']),
            'flexible count not allowed on export'
        );
        $this->assert_rejected(
            fn()=>Http::teacher_post(array_replace($server, ['HTTP_ORIGIN' => 'null']), $root, [], $config),
            'flexible configure origin remains restricted'
        );
        $this->assert_rejected(
            fn()=>Http::teacher_post($server, $root, ['id' => '17'], $config),
            'flexible configure conflicting id refused'
        );
        foreach (['0', '-1', '1x', '1.2', '01', '99999999999999999999999999'] as $value) {
            $this->assert_rejected(
                fn()=>Http::teacher_post($server, $root, [], array_replace($post, ['epoch' => $value])),
                'invalid teacher epoch'
            );
        }
        $this->assert_rejected(
            fn()=>Http::teacher_post($server, $root, [], array_replace($post, ['command' => 'scores'])),
            'unknown teacher command'
        );
        $this->assert_rejected(fn()=>Http::teacher_post(
            array_replace($server, ['CONTENT_TYPE' => 'application/json']),
            $root,
            [],
            $post
        ), 'teacher content type');
        Http::teacher_request(['REQUEST_METHOD' => 'GET'], ['id' => '16', 'lang' => 'el']); $this->assertTrue(
            true,
            'teacher read-only GET'
        );
        foreach (['command', 'sesskey', 'epoch', 'revision', 'dataset'] as $key) {
            $this->assert_rejected(
                fn()=>Http::teacher_request(['REQUEST_METHOD' => 'GET'], [$key => '1']),
                'GET action field ' . $key
            );
        }
        foreach (['PUT', 'HEAD', 'OPTIONS', 'DELETE'] as $method) {
            $this->assert_rejected(fn()=>Http::teacher_request(['REQUEST_METHOD' => $method], []), 'teacher method ' . $method);
        }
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
        } catch (LogicException | JsonException $e) {
            $this->assertTrue(true, $label);
            return;
        }
        $this->fail($label . ': expected exception was not thrown');
    }
}
