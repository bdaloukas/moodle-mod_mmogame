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

namespace mod_mmogame\local\mode;

/**
 * Strict transport boundary for the experimental collaborative endpoints.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogame_collaborative_http {
    /**
     * Maximum request body size in bytes.
     */
    public const MAX_BODY = 16384;

    /**
     * Browser-origin defence in depth; non-browser local clients may omit these headers.
     *
     * @param array $server Server request variables.
     * @param string $wwwroot Moodle site base URL.
     */
    public static function same_origin(array $server, string $wwwroot): void {
        $url = parse_url($wwwroot);
        if (!$url || !isset($url['scheme'], $url['host']) || !in_array($url['scheme'], ['http', 'https'], true)) {
            throw new \LogicException('Invalid site origin');
        }
        $origin = $url['scheme'] . '://' . strtolower($url['host']);
        $default = $url['scheme'] === 'https' ? 443 : 80;
        if (isset($url['port']) && $url['port'] !== $default) {
            $origin .= ':' . $url['port'];
        }
        if (
            (isset($server['HTTP_ORIGIN']) && $server['HTTP_ORIGIN'] !== $origin) ||
                (isset($server['HTTP_SEC_FETCH_SITE']) && !in_array(
                    $server['HTTP_SEC_FETCH_SITE'],
                    ['same-origin', 'none'],
                    true
                ))
        ) {
            throw new \LogicException('Invalid request origin');
        }
    }

    /**
     * Require the request to contain exactly the expected field names.
     *
     * @param array $actual Actual field values.
     * @param array $expected Expected field names.
     * @return void
     */
    private static function fields(array $actual, array $expected): void {
        $keys = array_keys($actual);
        sort($keys);
        sort($expected);
        if ($keys !== $expected) {
            throw new \InvalidArgumentException('Unexpected request fields');
        }
    }

    /**
     * Validate before any database dispatch. Preserve the existing two client envelopes.
     *
     * @param array $server Server request variables.
     * @param string $wwwroot Moodle site base URL.
     * @param string $raw Raw request content.
     */
    public static function decode(array $server, string $wwwroot, string $raw): array {
        self::same_origin($server, $wwwroot);
        if (
            ($server['REQUEST_METHOD'] ?? '') !== 'POST' ||
                strtolower(trim(explode(';', $server['CONTENT_TYPE'] ?? '')[0])) !== 'application/json' ||
                strlen($raw) > self::MAX_BODY
        ) {
            throw new \LogicException('Invalid HTTP request');
        }
        $object = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
        if (!$object instanceof \stdClass || !isset($object->args) || !$object->args instanceof \stdClass) {
            throw new \InvalidArgumentException('Invalid JSON envelope');
        }
        $p = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        self::fields($p, ['cmid', 'pin', 'credential', 'action', 'args']);
        if (
            !is_int($p['cmid']) || $p['cmid'] <= 0 || !is_int($p['pin']) || $p['pin'] <= 0 ||
                !is_string($p['credential']) || !preg_match('/\A[0-9a-f]{64}\z/D', $p['credential']) ||
                !is_string($p['action'])
        ) {
            throw new \InvalidArgumentException('Invalid request');
        }
        $fields = match ($p['action']) {
            'arg_status', 'arg_enrol', 'arg_feedback', 'arg_confirm_seats', 'arg_withdraw_seats', 'arg_profiles' => ['epoch'],
            'arg_recover' => ['epoch', 'code'],
            'arg_vote' => ['epoch', 'slot', 'entryid', 'answerid'],
            'arg_discuss' => ['epoch', 'slot', 'entryid', 'attempt', 'answerid'],
            'arg_save_profiles' => ['epoch', 'token', 'profiles'],
            'start' => ['cmid', 'mode', 'count'],
            'read', 'question', 'advance', 'profiles' => ['cmid', 'roundid'],
            'vote' => ['cmid', 'roundid', 'slot', 'answerid', 'expectedrevision', 'requestkey'],
            'save_profiles' => ['cmid', 'roundid', 'token', 'profiles'],
            default => throw new \InvalidArgumentException('Unknown station command'),
        };
        self::fields($p['args'], $fields);
        if (array_key_exists('cmid', $p['args']) && $p['args']['cmid'] !== $p['cmid']) {
            throw new \InvalidArgumentException('Conflicting module ID');
        }
        return $p;
    }

    /**
     * Read-only page requests must never carry an action or session key in the URL.
     *
     * @param array $server Server request variables.
     * @param array $get GET request parameters.
     */
    public static function teacher_request(array $server, array $get): void {
        if (!in_array($server['REQUEST_METHOD'] ?? '', ['GET', 'POST'], true)) {
            throw new \LogicException('Invalid teacher method');
        }
        foreach (
            ['command', 'sesskey', 'epoch', 'dataset', 'stations', 'questions', 'strategy', 'revision', 'reason',
                'station', 'seat', 'entryid', 'confirmunresolved', 'confirmexception', 'confirmstop', 'confirmrecover',
                    'confirmrestart'] as $name
        ) {
            if (array_key_exists($name, $get)) {
                throw new \LogicException('Teacher parameters must be in POST');
            }
        }
    }

    /**
     * Dedicated read-only history page. No commands or sesskeys in its URL.
     *
     * @param array $server Server request variables.
     * @param array $get GET request parameters.
     * @param array $post POST request parameters.
     */
    public static function history_request(array $server, array $get, array $post): array {
        if (
            ($server['REQUEST_METHOD'] ?? '') !== 'GET' || $post || !isset($get['id']) ||
                array_diff(array_keys($get), ['id', 'page', 'lang'])
        ) {
            throw new \LogicException('Invalid history request');
        }
        $values = [];
        foreach (['id' => 1, 'page' => 0] as $name => $minimum) {
            $value = $get[$name] ?? '0';
            if (
                !is_string($value) || !preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $value) ||
                    filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]) === false
            ) {
                throw new \LogicException('Invalid history parameter');
            }
            $values[$name] = (int)$value;
        }
        if (isset($get['lang']) && (!is_string($get['lang']) || !preg_match('/\A[a-zA-Z0-9_-]{1,32}\z/D', $get['lang']))) {
            throw new \LogicException('Invalid language');
        }
        return $values;
    }

    /**
     * Separate report boundary: GET selects a terminal period, POST only generates a CSV.
     * The selected epoch is not an authorization credential. Page enforces login and capabilities.
     *
     * @param array $server Server request variables.
     * @param string $wwwroot Moodle site base URL.
     * @param array $get GET request parameters.
     * @param array $post POST request parameters.
     */
    public static function results_request(array $server, string $wwwroot, array $get, array $post): array {
        if (($server['REQUEST_METHOD'] ?? '') === 'GET') {
            if (!isset($get['epoch']) || array_diff(array_keys($get), ['id', 'epoch', 'lang'])) {
                throw new \LogicException('Invalid report request');
            }
            $history = self::history_request($server, array_diff_key($get, ['epoch' => true]) + ['page' => $get['epoch']], $post);
            if ($history['page'] < 1) {
                throw new \LogicException('Invalid report period');
            }
            return ['id' => $history['id'], 'epoch' => $history['page'], 'dataset' => null];
        }
        if (
            array_diff(array_keys($get), ['id', 'lang']) ||
                !in_array($post['command'] ?? null, ['export', 'exportinitial'], true)
        ) {
            throw new \LogicException('Invalid report export');
        }
        self::teacher_post($server, $wwwroot, $get, $post);
        $dataset = $post['command'] === 'exportinitial' ? 'initial' : $post['dataset'];
        if (
            $post['command'] === 'export' &&
            !in_array($dataset, ['players', 'pairs', 'questions', 'responses', 'practice'], true)
        ) {
            throw new \LogicException('Invalid report dataset');
        }
        return ['id' => (int)$post['id'], 'epoch' => (int)$post['epoch'], 'dataset' => $dataset];
    }

    /**
     * Separate destructive endpoint. Never accept deletion via report, teacher or station actions.
     *
     * @param array $server Server request variables.
     * @param string $wwwroot Moodle site base URL.
     * @param array $get GET request parameters.
     * @param array $post POST request parameters.
     */
    public static function delete_session_request(array $server, string $wwwroot, array $get, array $post): array {
        self::same_origin($server, $wwwroot);
        if (
            ($server['REQUEST_METHOD'] ?? '') !== 'POST' ||
                strtolower(trim(explode(';', $server['CONTENT_TYPE'] ?? '')[0])) !== 'application/x-www-form-urlencoded' ||
                array_diff(array_keys($get), ['id']) || ($post['command'] ?? null) !== 'delete_session' ||
                ($post['confirmdelete'] ?? null) !== '1' || !is_string($post['sesskey'] ?? null) || $post['sesskey'] === ''
        ) {
            throw new \LogicException('Invalid deletion request');
        }
        self::fields($post, ['id', 'epoch', 'currentepoch', 'command', 'sesskey', 'confirmdelete']);
        $values = [];
        foreach (['id', 'epoch', 'currentepoch'] as $name) {
            $v = $post[$name];
            if (
                !is_string($v) || !preg_match('/\A[1-9][0-9]*\z/D', $v) ||
                    filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
            ) {
                throw new \LogicException('Invalid deletion identifier');
            }
            $values[$name] = (int)$v;
        }
        if ((array_key_exists('id', $get) && $get['id'] !== $post['id']) || $values['epoch'] >= $values['currentepoch']) {
            throw new \LogicException('Invalid deletion scope');
        }
        return $values;
    }

    /**
     * Strict form envelope; Moodle still owns capability and session-key validation.
     *
     * @param array $server Server request variables.
     * @param string $wwwroot Moodle site base URL.
     * @param array $get GET request parameters.
     * @param array $post POST request parameters.
     */
    public static function teacher_post(array $server, string $wwwroot, array $get, array $post): void {
        self::teacher_request($server, $get);
        self::same_origin($server, $wwwroot);
        if (
            ($server['REQUEST_METHOD'] ?? '') !== 'POST' ||
                strtolower(trim(explode(';', $server['CONTENT_TYPE'] ?? '')[0])) !== 'application/x-www-form-urlencoded' ||
                !isset($post['id'], $post['command'], $post['sesskey'], $post['epoch']) ||
                !is_string($post['command']) || !is_string($post['sesskey']) || $post['sesskey'] === ''
        ) {
            throw new \LogicException('Invalid teacher request');
        }
        $extra = match ($post['command']) {
            'configure' => ['stations', 'questions', 'strategy'],
            'export' => ['dataset'],
            'exportinitial' => [],
            'abort' => ['revision', 'reason', 'confirmexception'],
            'withdraw' => ['revision', 'station', 'seat', 'confirmexception'],
            'recover' => ['revision', 'station', 'confirmrecover'],
            'unresolved' => ['revision', 'station', 'entryid', 'confirmunresolved'],
            'stop', 'stoplatest' => ['revision', 'confirmstop'],
            'restart' => ['revision', 'confirmrestart'],
            'freeze', 'match', 'release', 'collaborate' => ['revision'],
            default => throw new \LogicException('Unknown teacher command'),
        };
        self::fields($post, array_merge(['id', 'command', 'sesskey', 'epoch'], $extra));
        foreach ($post as $name => $value) {
            if (!is_string($value) || $value === '') {
                throw new \LogicException('Invalid teacher field');
            }
            if (in_array($name, ['id', 'epoch', 'stations', 'questions', 'station', 'seat', 'entryid', 'revision'], true)) {
                // A zero question count selects the teacher-ended ArgueGraph phase.
                $minimum = in_array($name, ['revision', 'questions'], true) ? 0 : 1;
                if (
                    !preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $value) ||
                        filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]) === false
                ) {
                    throw new \LogicException('Invalid teacher integer');
                }
            }
            if (str_starts_with($name, 'confirm') && $value !== '1') {
                throw new \LogicException('Explicit confirmation required');
            }
        }
        if (isset($get['id']) && $get['id'] !== $post['id']) {
            throw new \LogicException('Conflicting teacher module ID');
        }
    }
}
