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

use mod_mmogame\event\arguegraph_session_updated;
use mod_mmogame\event\arguegraph_results_exported;

/**
 * Audit adapter for the authenticated teacher page only. No raw request/response data is logged.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mmogame_arguegraph_audit {
    /**
     * Construct an allowlisted, typed payload before running a teacher operation.
     *
     * @param string $action Operation identifier.
     * @param array $args Operation arguments.
     */
    public static function change_data(string $action, array $args): array {
        $fields = match ($action) {
            'delete_session' => ['currentepoch'],
            'configure' => ['stations', 'questions', 'strategy'],
            'abort' => ['revision', 'reason'],
            'recover' => ['revision', 'station'],
            'withdraw' => ['revision', 'station', 'seat'],
            'unresolved' => ['revision', 'station', 'entryid'],
            'freeze', 'match', 'release', 'collaborate', 'stop', 'stoplatest', 'restart' => ['revision'],
            default => throw new \InvalidArgumentException('Invalid audit action'),
        };
        $fields = array_merge(['epoch'], $fields);
        if (count($args) !== count($fields) || array_diff($fields, array_keys($args))) {
            throw new \InvalidArgumentException('Invalid audit fields');
        }
        $other = ['command' => $action];
        foreach ($fields as $field) {
            $v = $args[$field];
            $ok = match ($field) {
                'strategy' => in_array($v, ['max_disagreement', 'max_disagreement_min_moves'], true),
                'reason' => in_array($v, ['time', 'withdrawal', 'other'], true),
                'revision' => is_int($v) && $v >= 0,
                'stations' => is_int($v) && $v >= 2 && $v <= 100,
                'questions' => is_int($v) && $v >= 0 && $v <= 100,
                'station' => is_int($v) && $v >= 1 && $v <= 100,
                'seat' => $v === 1 || $v === 2,
                default => is_int($v) && $v > 0,
            };
            if (!$ok) {
                throw new \InvalidArgumentException('Invalid audit value');
            }
            $other[$field] = $v;
        }
        if ($action === 'delete_session' && $other['epoch'] >= $other['currentepoch']) {
            throw new \InvalidArgumentException('Invalid deleted session');
        }
        if ($action === 'restart') {
            if ($other['epoch'] >= 2147483647) {
                throw new \InvalidArgumentException('Invalid next session');
            }
            $other['nextepoch'] = $other['epoch'] + 1;
        }
        return $other;
    }

    /**
     * CSV contents, names, credentials and recovery codes are deliberately absent.
     *
     * @param int $epoch Game session number.
     * @param string $dataset Requested export dataset identifier.
     */
    public static function export_data(int $epoch, string $dataset): array {
        if ($epoch < 1 || !in_array($dataset, ['players', 'pairs', 'questions', 'responses', 'initial', 'practice'], true)) {
            throw new \InvalidArgumentException('Invalid audit export');
        }
        return ['epoch' => $epoch, 'dataset' => $dataset];
    }

    /**
     * Construct an audit event describing a session change.
     *
     * @param \context_module $context Moodle context for the operation.
     * @param int $gameid Activity instance identifier.
     * @param string $action Operation identifier.
     * @param array $args Operation arguments.
     * @return arguegraph_session_updated The resulting object.
     */
    public static function change_event(
        \context_module $context,
        int $gameid,
        string $action,
        array $args
    ): arguegraph_session_updated {
        if ($gameid < 1) {
            throw new \InvalidArgumentException('Invalid activity');
        }
        return arguegraph_session_updated::create(['context' => $context, 'objectid' => $gameid,
            'other' => self::change_data($action, $args)]);
    }

    /**
     * Construct an audit event for a results export.
     *
     * @param \context_module $context Moodle context for the operation.
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param string $dataset Requested export dataset identifier.
     * @return arguegraph_results_exported The resulting object.
     */
    public static function export_event(
        \context_module $context,
        int $gameid,
        int $epoch,
        string $dataset
    ): arguegraph_results_exported {
        if ($gameid < 1) {
            throw new \InvalidArgumentException('Invalid activity');
        }
        return arguegraph_results_exported::create(['context' => $context, 'objectid' => $gameid,
            'other' => self::export_data($epoch, $dataset)]);
    }

    /**
     * Emit only after success. A logging exception cannot turn a committed operation into an apparent failure.
     *
     * @param \core\event\base $event Moodle audit event to dispatch.
     */
    public static function emit(\core\event\base $event): bool {
        try {
            $event->trigger();
            return true;
        } catch (\Throwable $e) {
            // Never log the exception or an entire event/request (may contain sensitive values).
            // Keep a server-side warning without adding output to the committed response.
            // phpcs:ignore moodle.PHP.ForbiddenFunctions.FoundWithAlternative
            error_log('mmogame: ArgueGraph Moodle event dispatch failed after successful operation.');
            return false;
        }
    }

    /**
     * Only the authorized, confirmed deletion page calls this adapter.
     *
     * @param \context_module $context Moodle context for the operation.
     * @param int $gameid Activity instance identifier.
     * @param int $epoch Game session number.
     * @param int $currentepoch Current game session number.
     */
    public static function delete_session(\context_module $context, int $gameid, int $epoch, int $currentepoch): array {
        $event = self::change_event($context, $gameid, 'delete_session', ['epoch' => $epoch, 'currentepoch' => $currentepoch]);
        $result = mmogame_collaborative_store::arguegraph_delete_session($gameid, $epoch, $currentepoch);
        return ['result' => $result, 'auditok' => self::emit($event)];
    }

    /**
     * Trusted caller must already enforce login, module capabilities, POST, sesskey and confirmations.
     *
     * @param \context_module $context Moodle context for the operation.
     * @param \stdClass $game Activity record.
     * @param string $action Operation identifier.
     * @param array $args Operation arguments.
     */
    public static function change(\context_module $context, \stdClass $game, string $action, array $args): array {
        // Prepare the event first, so an invalid event cannot cause an unaudited mutation.
        $event = self::change_event($context, (int)$game->id, $action, $args);
        $result = mmogame_arguegraph_browser::teacher($game, $action, $args);
        return ['result' => $result, 'auditok' => self::emit($event)];
    }
}
