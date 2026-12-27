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

namespace mmogametype_anagram\local;

/**
 * One-time transition from the joint Quiz storage used through Anagram 14f.
 *
 * @package mmogametype_anagram
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class legacy_attempts {
    /**
     * Copy only verifiable Anagram data in insertion order. A retry sees only untransferred rows.
     * Each new ID is local to Anagram. References use the original activity, actor and pair IDs.
     */
    public static function migrate(): void {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            $sql = "SELECT a.*, u.mmogameid AS ownergame
                      FROM {mmogame_quiz_attempts} a
                      JOIN {mmogame} g ON g.id = a.mmogameid
                 LEFT JOIN {mmogame_aa_users} u ON u.id = a.auserid
                     WHERE g.type = ? AND a.id > ?
                  ORDER BY a.id";
            $last = 0;
            while ($rows = $DB->get_records_sql($sql, ['anagram', $last], 0, 250)) {
                foreach ($rows as $row) {
                    $board = json_decode((string)$row->layout);
                    if (
                        (int)$row->ownergame !== (int)$row->mmogameid || !empty($row->useranswerid) ||
                        !is_int($board->version ?? null) || !is_array($board->letters ?? null) || !$board->letters
                    ) {
                        throw new \LogicException('Unverified Anagram attempt during upgrade, ID ' . $row->id);
                    }
                    $last = (int)$row->id;
                    unset($row->id, $row->ownergame);
                    $DB->insert_record('mmogame_anagram_attempts', $row, false);
                }
                $DB->delete_records_list('mmogame_quiz_attempts', 'id', array_keys($rows));
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
            throw $e;
        }
    }
}
