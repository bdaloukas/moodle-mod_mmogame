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

/**
 * Experimental GUID station AJAX endpoint with request and activity validation.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);
define('NO_DEBUG_DISPLAY', true);
// GUID endpoint validates request, activity PIN and station credentials.
// phpcs:ignore moodle.Files.RequireLogin.Missing
require_once(__DIR__ . '/../../config.php');
use mod_mmogame\local\mode\mmogame_collaborative_guid as Guid;
use mod_mmogame\local\mode\mmogame_collaborative_http as Http;
use mod_mmogame\local\mode\mmogame_collaborative_rate as Rate;
use mod_mmogame\local\mode\mmogame_collaborative_throttled as Throttled;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
try {
    Rate::request();
    // Validate method, origin, content type, size and exact station command fields.
    $raw = file_get_contents('php://input', false, null, 0, Http::MAX_BODY + 1);
    if ($raw === false) {
        throw new \LogicException('Invalid body');
    }
    $p = Http::decode($_SERVER, $CFG->wwwroot, $raw);
    [$game] = Rate::activity($p['cmid'], $p['pin']);
    $dispatch = static fn() => Guid::dispatch($game, $p['credential'], $p['action'], $p['args']);
    $data = $p['action'] === 'arg_recover' ? Rate::recovery($dispatch) : $dispatch();
    echo json_encode(
        ['ok' => true, 'data' => $data],
        JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
    );
} catch (Throttled $e) {
    http_response_code(429);
    header('Retry-After: ' . $e->retryafter);
    echo json_encode(['ok' => false, 'error' => 'Too many requests. Try again later.']);
} catch (\Throwable $e) {
    // Never return raw PHP errors, PINs, credentials or actor IDs to an unauthenticated client.
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'GUID request denied or failed.']);
}
