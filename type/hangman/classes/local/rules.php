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
 * Pure rules. The same normalisation is used for pool validation and guesses.
 */
final class rules {
    /** @var int Number of wrong guesses before a word is lost. */
    public const LIMIT = 6;
    /** @var int Words per full set. */
    public const BATCH = 4;
    /** @var string English keyboard letters. */
    public const EN = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    /** @var string Greek keyboard letters. */
    public const EL = 'ΑΒΓΔΕΖΗΘΙΚΛΜΝΞΟΠΡΣΤΥΦΧΨΩ';

    /**
     * Map accents, case and final sigma to common letter keys.
     *
     * @param string $value Original text.
     * @return string
     */
    public static function fold(string $value): string {
        $value = strtr($value, ['ά' => 'α', 'έ' => 'ε', 'ή' => 'η', 'ί' => 'ι', 'ό' => 'ο', 'ύ' => 'υ',
            'ώ' => 'ω', 'ς' => 'σ', 'ϊ' => 'ι', 'ϋ' => 'υ', 'ΐ' => 'ι', 'ΰ' => 'υ',
            'Ά' => 'Α', 'Έ' => 'Ε', 'Ή' => 'Η', 'Ί' => 'Ι', 'Ό' => 'Ο', 'Ύ' => 'Υ',
            'Ώ' => 'Ω', 'Ϊ' => 'Ι', 'Ϋ' => 'Υ']);
        return mb_strtoupper(preg_replace('/[\x{0300}-\x{036f}]/u', '', $value), 'UTF-8');
    }

    /**
     * Accept a literal Greek or English answer, excluding wildcard patterns.
     *
     * @param string $answer Original answer.
     * @return string|null
     */
    public static function language(string $answer): ?string {
        if (
            !preg_match("/\A[\p{L}\p{M} .,\x{2019}'\x{2013}\-!?]+\z/u", $answer) ||
                mb_strlen($answer, 'UTF-8') > 80
        ) {
            return null;
        }
        $letters = preg_replace('/[^\p{L}]/u', '', self::fold($answer));
        if (preg_match('/^[A-Z]+$/D', $letters) && !preg_match('/[^\x00-\x7F\x{2019}\x{2013}]/u', $answer)) {
            return 'en';
        }
        return preg_match('/^[Α-ΡΣ-Ω]+$/uD', $letters) ? 'el' : null;
    }

    /**
     * Reveal all occurrences of selected letters while preserving separators.
     *
     * @param string $answer Original answer.
     * @param string $used Previously chosen letters.
     * @return string
     */
    public static function mask(string $answer, string $used): string {
        return preg_replace_callback('/\p{L}/u', static fn($match) =>
            str_contains($used, $match[0]) ? $match[0] : '_', self::fold($answer));
    }

    /**
     * Apply one new letter, scoring only when the word ends.
     *
     * @param \stdClass $row Attempt state.
     * @param string $input Proposed letter.
     * @return bool
     */
    public static function guess(\stdClass $row, string $input): bool {
        $letter = self::fold($input);
        $alphabet = $row->lang === 'el' ? self::EL : self::EN;
        if (
            $row->timeanswer || mb_strlen($letter, 'UTF-8') !== 1 || !str_contains($alphabet, $letter) ||
                str_contains($row->letters, $letter)
        ) {
            return false;
        }
        $row->letters .= $letter;
        if (!str_contains(self::fold($row->concept), $letter)) {
            $row->errors++;
        }
        $won = !str_contains(self::mask($row->concept, $row->letters), '_');
        if ($won || $row->errors >= self::LIMIT) {
            $row->timeanswer = time();
            $row->iscorrect = (int)$won;
            $row->score = $won ? self::LIMIT - $row->errors : 0;
        }
        return true;
    }

    /**
     * Award the duel bonus to the higher base score.
     *
     * @param int $own Player base score.
     * @param int $other Opponent base score.
     * @return int
     */
    public static function bonus(int $own, int $other): int {
        return $own > $other ? 2 : 0;
    }

    /**
     * Return the public state, revealing the solution only when permitted.
     *
     * @param \stdClass $row Attempt state.
     * @param bool $reveal Whether a finished word may be revealed.
     * @return array
     */
    public static function display(\stdClass $row, bool $reveal): array {
        return [
            'attemptkey' => $row->attemptkey, 'lang' => $row->lang, 'clue' => $row->definition,
            'word' => $row->timeanswer && $reveal ? $row->concept : self::mask($row->concept, $row->letters),
            'used' => $row->letters, 'errors' => (int)$row->errors, 'done' => (bool)$row->timeanswer,
            'won' => (bool)$row->iscorrect, 'points' => (int)$row->score, 'bonus' => (int)$row->bonus,
            'position' => (int)$row->positionnum, 'length' => (int)$row->batchsize,
        ];
    }
}
