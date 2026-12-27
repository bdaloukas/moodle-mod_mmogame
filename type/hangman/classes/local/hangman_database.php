<?php
// This file is part of Moodle - https://moodle.org/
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
 * Hangman for Octopus Learning Games.
 *
 * @package mmogametype_hangman
 * @copyright 2026 Vasilis Daloukas
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mmogametype_hangman\local;

/**
 * Defaults missing in some parent builds on strict SQL installations.
 */
final class hangman_database extends \mod_mmogame\local\database\mmogame_database_moodle {
    /**
     * Supply missing values for non-nullable columns before inserting a record.
     *
     * @param string $table Target table.
     * @param array $a Record fields.
     * @return int|null
     */
    public function insert_record(string $table, array $a): ?int {
        if ($table === 'mmogame_aa_states' || $table === 'mmogame_aa_users') {
            $a += ['hashcompute' => ''];
        }
        if ($table === 'mmogame_aa_users') {
            $a += ['lastip' => ''];
        } else if ($table === 'mmogame_aa_grades') {
            $a += ['nickname' => '', 'countmastered' => 0, 'countalone' => 0];
        } else if ($table === 'mmogame_aa_stats' && ($a['randkey'] ?? 0) > 2147483647) {
            $a['randkey'] = random_int(1, 2147483647);
        }
        return parent::insert_record($table, $a);
    }
}
