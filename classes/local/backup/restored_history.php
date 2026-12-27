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

namespace mod_mmogame\local\backup;

use core\context\module;
use core\lock\lock_config;
use mod_mmogame\local\lifecycle\activity_deletion;
use mod_mmogame\local\type_registry;

/**
 * Private, development-only storage for validated report archives, never playable state.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class restored_history {
    /**
     * Component owning the restored history file.
     */
    public const COMPONENT = 'mod_mmogame';
    /**
     * File area for restored history.
     */
    public const AREA = 'restoredhistory';
    /**
     * Name of the restored history file.
     */
    public const NAME = 'history.json';

    /**
     * Offline prototype: no web, restore callback, or production privacy request may call it.
     */
    private static function offline(): void {
        global $CFG, $DB;
        if (
            PHP_SAPI !== 'cli' || !defined('MMOGAME_RESTORED_HISTORY_OFFLINE_DEV') ||
                MMOGAME_RESTORED_HISTORY_OFFLINE_DEV !== true || empty($CFG->maintenance_enabled) ||
                $DB->is_transaction_started()
        ) {
            throw new \LogicException('Offline report storage is not enabled');
        }
    }

    /**
     * Resolve canonical context from CM, then recheck activity under its existing lock.
     *
     * @param int $cmid Course module identifier.
     * @param bool $write Callback or flag controlling writes.
     * @param callable $fn Callback to execute.
     */
    private static function scoped(int $cmid, bool $write, callable $fn) {
        global $DB;
        self::offline();
        if ($cmid <= 0 || !($cm = get_coursemodule_from_id('mmogame', $cmid))) {
            throw new \LogicException('Invalid report destination');
        }
        $gameid = (int)$cm->instance;
        if ($gameid <= 0 || (int)$cm->id !== $cmid) {
            throw new \LogicException('Invalid report destination');
        }
        $factory = lock_config::get_lock_factory('mod_mmogame_collaboration');
        $lock = $factory->get_lock('game_' . $gameid, 10);
        if (!$lock) {
            throw new \RuntimeException('Report destination is busy');
        }
        try {
            $cm = get_coursemodule_from_id('mmogame', $cmid);
            if (!$cm || (int)$cm->id !== $cmid || (int)$cm->instance !== $gameid) {
                throw new \LogicException('Invalid report destination');
            }
            $context = module::instance($cmid);
            if ((int)$context->instanceid !== $cmid || (int)$context->id <= 0) {
                throw new \LogicException('Invalid report destination');
            }
            require_capability('mod/mmogame:viewreports', $context);
            if ($write) {
                require_capability('mod/mmogame:manage', $context);
            }
            $game = $DB->get_record('mmogame', ['id' => $gameid]);
            if (
                !$game || (int)$game->course !== (int)$cm->course || !empty($cm->deletioninprogress)
            ) {
                throw new \LogicException('Invalid report destination');
            }
            $provider = history_transport::provider($game);
            return $fn(get_file_storage(), (int)$context->id, $game, $provider);
        } finally {
            $lock->release();
        }
    }

    /**
     * A single canonical file per module context; fail closed on unexpected file entries.
     *
     * @param \file_storage $fs Moodle file storage instance.
     * @param int $contextid Moodle context identifier.
     */
    private static function existing($fs, int $contextid) {
        $files = $fs->get_area_files(
            $contextid,
            self::COMPONENT,
            self::AREA,
            false,
            'itemid, filepath, filename',
            false
        );
        if (!$files) {
            return null;
        }
        if (count($files) !== 1) {
            throw new \LogicException('Invalid stored report area');
        }
        $file = reset($files);
        if (
            (int)$file->get_contextid() !== $contextid || $file->get_component() !== self::COMPONENT ||
                $file->get_filearea() !== self::AREA || (int)$file->get_itemid() !== 0 ||
                $file->get_filepath() !== '/' || $file->get_filename() !== self::NAME || $file->is_external_file()
        ) {
            throw new \LogicException('Invalid stored report area');
        }
        return $file;
    }

    /**
     * Import once into a disabled, initial-epoch destination; no actor/roster/grade writes.
     *
     * @param int $cmid Course module identifier.
     * @param string $json JSON-encoded payload.
     * @param int|null $expectedgameid Expected activity instance identifier.
     */
    public static function store(int $cmid, string $json, ?int $expectedgameid = null): void {
        self::offline();
        self::scoped($cmid, true, static function ($fs, int $contextid, $game, $provider) use ($json, $expectedgameid) {
            global $DB;
            if (strlen($json) > $provider->report_history_max_bytes()) {
                throw new \LogicException('Invalid stored report size');
            }
            $provider->decode_report_history($json, false);
            if (
                ($expectedgameid !== null && (int)$game->id !== $expectedgameid) ||
                    (int)$game->enabled !== 0 || (int)$game->numgame !== 1 || self::existing($fs, $contextid)
            ) {
                throw new \LogicException('Report destination is not eligible or already has an archive');
            }
            $scope = ['mmogameid' => (int)$game->id];
            foreach (array_merge(activity_deletion::DIRECT, activity_deletion::PARENTS) as $table) {
                if ($table !== 'mmogame_aa_states' && $DB->record_exists($table, $scope)) {
                    throw new \LogicException('Report destination contains gameplay data');
                }
            }
            foreach ($DB->get_records('mmogame_aa_states', $scope, 'id ASC', 'id,info,param1') as $state) {
                if ((string)$state->info !== '' || (int)$state->param1 !== 0) {
                    throw new \LogicException('Report destination contains opaque state');
                }
            }
            type_registry::assert_data_boundary($game);
            foreach (type_registry::all(true) as $candidate) {
                if ($candidate->has_activity_data((int)$game->id)) {
                    throw new \LogicException('Report destination contains type-owned gameplay data');
                }
            }
            $fs->create_file_from_string(['contextid' => $contextid, 'component' => self::COMPONENT,
                'filearea' => self::AREA, 'itemid' => 0, 'filepath' => '/', 'filename' => self::NAME,
                'userid' => 0, 'mimetype' => 'application/json'], $json);
        });
    }

    /**
     * Return validated report data, never a file URL. Consumers must escape untrusted text.
     *
     * @param int $cmid Course module identifier.
     */
    public static function read(int $cmid): ?array {
        return self::scoped($cmid, false, static function ($fs, int $contextid, $game, $provider) {
            $file = self::existing($fs, $contextid);
            if (!$file) {
                return null;
            }
            $size = (int)$file->get_filesize();
            if ($size <= 0 || $size > $provider->report_history_max_bytes()) {
                throw new \LogicException('Invalid stored report size');
            }
            $json = $file->get_content();
            if (strlen($json) !== $size || sha1($json) !== $file->get_contenthash()) {
                throw new \LogicException('Invalid stored report content');
            }
            return $provider->decode_report_history($json, false);
        });
    }

    /**
     * Explicit whole-area fixture cleanup, not individual privacy erasure.
     *
     * @param int $cmid Course module identifier.
     */
    public static function remove(int $cmid): void {
        self::scoped($cmid, true, static function ($fs, int $contextid) {
            if (!$fs->delete_area_files($contextid, self::COMPONENT, self::AREA)) {
                throw new \RuntimeException('Report cleanup failed');
            }
        });
    }
}
