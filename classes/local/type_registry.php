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

namespace mod_mmogame\local;

/**
 * Resolve installed game types through Moodle subplugin discovery, never through request paths.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class type_registry {
    /**
     * Resolve an installed provider, including retired types for existing records.
     *
     * @param string $type Stored type identifier.
     * @return type_provider
     */
    public static function get(string $type): type_provider {
        $plugins = \core_component::get_plugin_list('mmogametype');
        if (!preg_match('/\A[a-z][a-z0-9_]*\z/D', $type) || !isset($plugins[$type])) {
            throw new \moodle_exception('unknowngametype', 'mod_mmogame');
        }
        $class = 'mmogametype_' . $type . '\\local\\provider';
        if (!class_exists($class) || !is_subclass_of($class, type_provider::class)) {
            throw new \moodle_exception('unknowngametype', 'mod_mmogame');
        }
        if (!get_config('mmogametype_' . $type, 'version')) {
            throw new \moodle_exception('unknowngametype', 'mod_mmogame');
        }
        return new $class();
    }

    /**
     * Resolve a stored mode; unknown modes never fall back to another type.
     *
     * @param \stdClass $game Activity configuration.
     * @return mode_definition
     */
    public static function mode(\stdClass $game): mode_definition {
        $modes = self::get((string)($game->type ?? ''))->modes();
        $mode = $modes[$game->mode ?? ''] ?? null;
        if (!$mode instanceof mode_definition) {
            throw new \moodle_exception('unknowngametype', 'mod_mmogame');
        }
        self::assert_mode_ownership((string)$game->type, $mode);
        return $mode;
    }

    /**
     * Reject dispatch into another subplugin while allowing shared parent routes and services.
     * Installed PHP remains trusted code; this is a declaration check, not a sandbox.
     *
     * @param string $type Owning game type.
     * @param mode_definition $mode Declared mode.
     */
    public static function assert_mode_ownership(string $type, mode_definition $mode): void {
        foreach ([$mode->playerpage, $mode->teacherpage] as $page) {
            if ($page !== null && str_starts_with($page, 'type/') && !str_starts_with($page, 'type/' . $type . '/')) {
                throw new \moodle_exception('unknowngametype', 'mod_mmogame');
            }
        }
        $component = 'mmogametype_' . $type;
        $class = ltrim($mode->gameclass ?? '', '\\');
        if (str_starts_with(strtolower($class), 'mmogametype_') && !str_starts_with(strtolower($class), $component . '\\')) {
            throw new \moodle_exception('unknowngametype', 'mod_mmogame');
        }
        $amd = $mode->amdmodule ?? '';
        if (str_starts_with($amd, 'mmogametype_') && !str_starts_with($amd, $component . '/')) {
            throw new \moodle_exception('unknowngametype', 'mod_mmogame');
        }
    }

    /**
     * List installed providers; lifecycle calls require every installed type to be understood.
     *
     * @param bool $strict Fail when an installed type has no compatible provider.
     * @return array Installed providers keyed by type.
     */
    public static function all(bool $strict = false): array {
        $result = [];
        $plugins = \core_component::get_plugin_list('mmogametype');
        if ($strict) {
            $installed = \core_plugin_manager::instance()->get_installed_plugins('mmogametype');
            if (array_diff_key($installed, $plugins)) {
                throw new \moodle_exception('unknowngametype', 'mod_mmogame');
            }
        }
        foreach ($plugins as $type => $path) {
            if (!get_config('mmogametype_' . $type, 'version')) {
                continue;
            }
            try {
                $result[$type] = self::get($type);
            } catch (\moodle_exception $e) {
                if ($strict) {
                    throw $e;
                }
                // An unsupported provider is not offered for new activities.
                continue;
            }
        }
        return $result;
    }

    /**
     * Refuse cross-activity or cross-type dependencies before a destructive operation.
     *
     * @param \stdClass $game Stored activity.
     */
    public static function assert_data_boundary(\stdClass $game): void {
        self::mode($game);
        foreach (self::all(true) as $type => $candidate) {
            $candidate->assert_activity_boundary((int)$game->id);
            if ($type !== $game->type && $candidate->has_activity_data((int)$game->id)) {
                throw new \LogicException('Unexpected data owned by a different game type');
            }
        }
    }

    /**
     * Validate the common mode and source contract and delegate specific validation.
     *
     * @param \stdClass $game Proposed activity settings.
     * @return array Field-to-language-string mapping.
     */
    public static function validate(\stdClass $game): array {
        $mode = self::mode($game);
        $errors = self::get($game->type)->validate($game);
        if (!in_array($game->kinduser ?? '', $mode->identities, true)) {
            $errors['kinduser'] = $errors['kinduser'] ?? 'unknowngametype';
        }
        if (!in_array($game->qbank ?? '', $mode->sources, true)) {
            $errors['qbank'] = $errors['qbank'] ?? 'unknowngametype';
        }
        return $errors;
    }
}
