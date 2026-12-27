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

/**
 * Strict, versioned settings-only interchange. No player or runtime fields.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class settings {
    /**
     * Version of the serialised data format.
     */
    public const FORMAT = 1;
    /**
     * Activity settings included in the exported settings record.
     */
    public const FIELDS = ['name', 'intro', 'introformat', 'language', 'qbank', 'qbankparams',
        'subcategories', 'modeparams', 'selection', 'selectionsort', 'type', 'mode', 'kinduser', 'striptags', 'specificfeedback'];

    /**
     * Parse configured category IDs, never accept an arbitrary expression or old numeric reference.
     *
     * @param string|null $value Input value to process.
     */
    public static function categories(?string $value): array {
        if ($value === null || $value === '') {
            return [];
        }
        $ids = [];
        foreach (explode(',', $value) as $part) {
            if (!preg_match('/^[1-9][0-9]*$/D', $part) || (string)(int)$part !== $part) {
                throw new \LogicException('Invalid question category configuration');
            }
            $ids[(int)$part] = (int)$part;
        }
        return array_values($ids);
    }

    /**
     * Produce an explicit allowlist. Reject userinfo archives until the history format exists.
     *
     * @param \stdClass $game Activity record.
     * @param bool $userinfo Whether user information is included.
     */
    public static function project(\stdClass $game, bool $userinfo): \stdClass {
        if ($userinfo) {
            throw new \LogicException('User-data backup is not supported yet');
        }
        try {
            $provider = \mod_mmogame\local\type_registry::get((string)($game->type ?? ''));
            $mode = \mod_mmogame\local\type_registry::mode($game);
        } catch (\moodle_exception $e) {
            throw new \LogicException('Unsupported activity configuration', 0, $e);
        }
        if (
            !in_array($game->qbank ?? '', ['moodlequestion', ''], true) ||
                !in_array($game->qbank ?? '', $mode->sources, true) ||
                !in_array($game->kinduser ?? '', $mode->identities, true)
        ) {
            throw new \LogicException('Unsupported activity configuration');
        }
        $result = (object)['id' => (int)$game->id, 'backupformat' => self::FORMAT];
        if ($result->id <= 0) {
            throw new \LogicException('Invalid activity identifier');
        }
        foreach (self::FIELDS as $field) {
            if (!property_exists($game, $field)) {
                throw new \LogicException('Missing activity setting');
            }
            $result->$field = $game->$field;
        }
        $result->qbank = (string)($result->qbank ?? '');
        $result->qbankparams = implode(',', self::categories($game->qbankparams));
        if (($game->qbank ?? '') === '' && $result->qbankparams !== '') {
            throw new \LogicException('Unexpected categories for source-less activity');
        }
        $result->modeparams = $provider->portable_params($game);
        return $result;
    }

    /**
     * Build a fresh disabled instance; no source PIN, epoch, identities or runtime state.
     *
     * @param \stdClass $data Input data for the operation.
     * @param int $courseid Course identifier.
     * @param callable $mapcategory Callback to map the source question category.
     */
    public static function restore(\stdClass $data, int $courseid, callable $mapcategory): \stdClass {
        if ((string)($data->backupformat ?? '') !== (string)self::FORMAT || $courseid <= 0) {
            throw new \LogicException('Unsupported backup format');
        }
        // XML parsers may represent nullable empty fields as absent or null.
        foreach (['name', 'intro', 'language', 'qbank', 'qbankparams', 'modeparams', 'selection', 'selectionsort'] as $field) {
            if (!property_exists($data, $field)) {
                $data->$field = null;
            }
        }
        // Old backups did not include this opt-in setting.
        $data->specificfeedback = (int)!empty($data->specificfeedback);
        $result = self::project($data, false);
        $mapped = [];
        foreach (self::categories($result->qbankparams) as $oldid) {
            $newid = $mapcategory($oldid);
            if (!is_int($newid) || $newid <= 0) {
                throw new \LogicException('Missing question category mapping');
            }
            $mapped[$newid] = $newid;
        }
        $result->qbankparams = implode(',', $mapped);
        unset($result->id, $result->backupformat);
        $result->course = $courseid;
        $result->numgame = 1;
        $result->enabled = 0;
        // Do not use zero: the legacy gate compares PINs directly.
        $result->pin = random_int(100000, 999999);
        return $result;
    }
}
