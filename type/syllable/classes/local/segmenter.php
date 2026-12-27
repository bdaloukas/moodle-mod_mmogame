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

namespace mmogametype_syllable\local;

/**
 * Deterministic classroom suggestions for plain words and explicit teacher-supplied breaks.
 *
 * @package mmogametype_syllable
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class segmenter {
    /** @var string One visible separator between teacher-specified units. */
    private const BREAKS = '/[-·‐‑]/u';

    /** @var string Modern Greek vowels, including stress and diaeresis. */
    private const VOWELS = 'αεηιουωάέήίόύώϊϋΐΰ';

    /** @var array Initial consonant combinations adapted from the original Greek Syllable. */
    private const INITIAL = [
        'βγ', 'βδ', 'βλ', 'βρ', 'γδ', 'γκ', 'γλ', 'γν', 'γρ', 'δρ', 'θλ', 'θν', 'θρ', 'κβ',
        'κλ', 'κν', 'κρ', 'κτ', 'μν', 'μπ', 'ντ', 'πλ', 'πν', 'πρ', 'πτ', 'σβ', 'σγ', 'σθ',
        'σκ', 'σλ', 'σμ', 'σν', 'σπ', 'στ', 'σφ', 'σχ', 'τζ', 'τμ', 'τρ', 'τσ', 'φθ', 'φλ',
        'φρ', 'φτ', 'χθ', 'χλ', 'χν', 'χρ', 'χτ',
    ];

    /** @var array Frequent words whose spoken boundaries are hard to infer from vowel groups. */
    private const SPECIAL = [
        'φώκια' => 'φώ-κια', 'ψάρια' => 'ψά-ρια', 'μαχαίρια' => 'μα-χαί-ρια',
        'παιδί' => 'παι-δί', 'παιδιά' => 'παι-διά', 'παιχνίδι' => 'παι-χνί-δι', 'ήλιος' => 'ή-λιος',
        'μάτια' => 'μά-τια', 'χέρια' => 'χέ-ρια', 'αστέρια' => 'α-στέ-ρια', 'καρδιά' => 'καρ-διά',
        'θρανίο' => 'θρα-νί-ο', 'βιβλίο' => 'βι-βλί-ο', 'φωτιά' => 'φω-τιά', 'λουλούδια' => 'λου-λού-δια',
        'σπίτια' => 'σπί-τια', 'σχολειό' => 'σχο-λειό', 'οικογένεια' => 'οι-κο-γέ-νεια',
        'σχολειο' => 'σχο-λει-ο', 'ρολοι' => 'ρο-λο-ι', 'μαιος' => 'μα-ι-ος',
        'animal' => 'an-i-mal', 'apple' => 'ap-ple', 'beautiful' => 'beau-ti-ful', 'bicycle' => 'bi-cy-cle',
        'butterfly' => 'but-ter-fly', 'camera' => 'cam-er-a', 'chocolate' => 'choc-o-late',
        'elephant' => 'el-e-phant', 'family' => 'fam-i-ly', 'flower' => 'flow-er', 'happy' => 'hap-py',
        'lemon' => 'lem-on', 'lion' => 'li-on', 'mother' => 'moth-er', 'orange' => 'or-ange',
        'ocean' => 'o-cean', 'pencil' => 'pen-cil', 'picture' => 'pic-ture', 'people' => 'peo-ple',
        'robot' => 'ro-bot', 'schoolbag' => 'school-bag', 'science' => 'sci-ence', 'seven' => 'sev-en',
        'student' => 'stu-dent', 'syllable' => 'syl-la-ble', 'teacher' => 'teach-er',
        'together' => 'to-geth-er', 'water' => 'wa-ter', 'window' => 'win-dow', 'yellow' => 'yel-low',
    ];

    /**
     * Identify explicit segmentation before the answer is normalised.
     * @param string $answer Plain-text answer.
     */
    public static function marked(string $answer): bool {
        return preg_match(self::BREAKS, $answer) === 1;
    }

    /**
     * Remove the acute accent and retain the diaeresis on either vowel.
     * @param string $text Greek or English text.
     */
    private static function unstressed(string $text): string {
        $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
        return \Normalizer::normalize(str_replace("\u{0301}", '', $decomposed), \Normalizer::FORM_C);
    }

    /**
     * Recognise common words when an entire question bank is already in unaccented capitals.
     * Keep explicit dictionary spellings first, as in ΣΧΟΛΕΙΟ and σχολειό.
     * @param string $word Original word in lowercase.
     */
    private static function exception(string $word): ?string {
        static $forms = null;
        if ($forms === null) {
            $forms = self::SPECIAL;
            foreach (self::SPECIAL as $key => $breaks) {
                $forms[self::unstressed($key)] ??= self::unstressed($breaks);
            }
        }
        return $forms[$word] ?? null;
    }

    /**
     * Prefer explicit boundaries, never auto-repair malformed markup. Lowercase before
     * composing accents so capital iota and upsilon with diaeresis and tonos form one character.
     *
     * @param string $answer One word, optionally divided with hyphens or middle dots.
     * @param bool $manualonly Require an explicit division.
     * @return string[] Two to eight uppercase, unstressed tiles, or an empty list if not playable.
     */
    public static function split(string $answer, bool $manualonly = false): array {
        $text = \Normalizer::normalize(mb_strtolower(trim($answer), 'UTF-8'), \Normalizer::FORM_C);
        if (!$text || mb_strlen($text) > 39 || ($manualonly && !self::marked($text))) {
            return [];
        }
        $pieces = preg_split(self::BREAKS, $text);
        $word = implode('', $pieces);
        $greek = preg_match('/\A[α-ωάέήίόύώϊϋΐΰ]{2,32}\z/u', $word);
        if (!$greek && !preg_match('/\A[a-z]{2,32}\z/D', $word)) {
            return [];
        }
        if ($greek) {
            $word = preg_replace('/σ$/u', 'ς', str_replace('ς', 'σ', $word));
        }
        if (count($pieces) > 1) {
            $parts = [];
            $offset = 0;
            foreach ($pieces as $piece) {
                $length = mb_strlen($piece);
                $parts[] = mb_substr($word, $offset, $length);
                $offset += $length;
            }
        } else if (($breaks = self::exception($word)) !== null) {
            $parts = explode('-', $breaks);
        } else {
            $parts = $greek ? self::greek($word) : self::english($word);
        }
        if (count($parts) < 2 || count($parts) > 8 || implode('', $parts) !== $word) {
            return [];
        }
        foreach ($parts as $part) {
            if (mb_strlen($part) > 10 || !preg_match('/[' . ($greek ? self::VOWELS : 'aeiouy') . ']/u', $part)) {
                return [];
            }
        }
        // Stress affects division. Remove it only after finding the breaks and keep the diaeresis.
        return array_map(static fn(string $part): string => mb_strtoupper(self::unstressed($part)), $parts);
    }

    /**
     * Form vowel nuclei, then assign the intervening consonants to adjacent syllables.
     * Stress on the first vowel or a diaeresis on the second prevents a digraph.
     *
     * @param string $word Greek lowercase word.
     * @return string[]
     */
    private static function greek(string $word): array {
        $letters = mb_str_split($word);
        $last = -1;
        $start = 0;
        $parts = [];
        foreach ($letters as $i => $letter) {
            if (!str_contains(self::VOWELS, $letter) || $i <= $last) {
                continue;
            }
            if ($last >= 0) {
                $cut = $last + 1;
                if ($i - $cut >= 2 && !in_array($letters[$cut] . $letters[$cut + 1], self::INITIAL, true)) {
                    $cut++;
                }
                $parts[] = mb_substr($word, $start, $cut - $start);
                $start = $cut;
            }
            $next = strtr($letters[$i + 1] ?? '', ['ί' => 'ι', 'ύ' => 'υ']);
            $pairs = ['αι', 'ει', 'οι', 'υι', 'ου', 'αυ', 'ευ', 'ηυ'];
            $last = $i + (int)in_array($letter . $next, $pairs, true);
        }
        $parts[] = mb_substr($word, $start);
        return $parts;
    }

    /**
     * Approximate English boundaries from vowel groups, common onsets, silent e and final consonant-le.
     * The teacher preview and marked answers handle pronunciation-dependent words.
     *
     * @param string $word English lowercase word.
     * @return string[]
     */
    private static function english(string $word): array {
        $onsets = [
            'bl', 'br', 'ch', 'cl', 'cr', 'dr', 'fl', 'fr', 'gl', 'gr', 'ph', 'pl', 'pr', 'sh',
            'sk', 'sl', 'sm', 'sn', 'sp', 'st', 'sw', 'th', 'tr', 'wh', 'scr', 'spl', 'spr', 'str',
        ];
        preg_match_all('/[aeiou]+|(?<=[^aeiou])y/', $word, $matches, PREG_OFFSET_CAPTURE);
        $groups = $matches[0];
        $le = preg_match('/[^aeiouy]le$/D', $word);
        if (count($groups) > 1 && !$le && preg_match('/[^aeiouy]e$/D', $word)) {
            array_pop($groups);
        }
        $parts = [];
        $start = 0;
        foreach ($groups as $i => [$vowel, $at]) {
            if ($i > 0) {
                $cut = max($end, $at - 1);
                if ($le && $at === strlen($word) - 1) {
                    $cut = max($end, $at - 2);
                } else {
                    foreach ([3, 2] as $len) {
                        if ($at - $end >= $len && in_array(substr($word, $at - $len, $len), $onsets, true)) {
                            $cut = $at - $len;
                            break;
                        }
                    }
                }
                $parts[] = substr($word, $start, $cut - $start);
                $start = $cut;
            }
            $end = $at + strlen($vowel);
        }
        $parts[] = substr($word, $start);
        return $parts;
    }
}
