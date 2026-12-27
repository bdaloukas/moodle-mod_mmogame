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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_mmogame\local\irt;

/**
 * Restricted SQL filter compiler for the activity IRT report.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class report_filter {
    /**
     * Compile a restricted WHERE snippet into safe SQL with placeholders and params.
     * Allowed fields: a.auserid, a.mmogameid, a.numgame
     * Allowed ops: =, !=, <>, <, <=, >, >=, IN
     * Allowed logic: AND, OR, parentheses
     * Integers only for values.
     *
     * @param string $snippet
     * @param array  $outparams Filled with integer params for the ? placeholders
     * @return string Safe SQL fragment (without leading WHERE)
     * @throws \moodle_exception
     */
    public static function compile(string $snippet, array &$outparams): string {
        $s = trim($snippet);
        $outparams = [];

        if (strlen($s) > 4000) {
            throw new \moodle_exception('invalidfilter', 'mod_mmogame');
        }
        if ($s === '') {
            return '';
        }

        $s = preg_replace('/[\x{00A0}\x{2007}\x{202F}]/u', ' ', $s); // NBSPs -> space.
        if ($s === null) {
            throw new \moodle_exception('invalidfilter', 'mod_mmogame');
        }
        $s = trim(preg_replace('/\s+/u', ' ', $s)); // Normalize whitespace.
        if ($s === '') {
            return '';
        }

        // Disallow quotes, semicolons and SQL comments.
        if (preg_match('/[;\'"]|--|\/\*/u', $s)) {
            throw new \moodle_exception('invalidfilter', 'mod_mmogame');
        }

        $len = strlen($s);
        $i = 0;
        $parts = [];
        $parens = 0;

        // Added: IN and comma (,) as tokens.
        $re = '/(*UTF8)(*UCP)\G(?:\h|\v)*(?:'
            . '(?<field>a\.(?:auserid|mmogameid|numgame))'
            . '|(?<op><=|>=|<>|!=|=|<|>)'
            . '|(?<in>IN)'
            . '|(?<lp>\()'
            . '|(?<rp>\))'
            . '|(?<comma>,)'
            . '|(?<logic>AND|OR)'
            . '|(?<num>-?\d+)'
            . ')(?:\h|\v)*/Ai';    // State machine values.
        $expectfieldorlp = 0;
        $expectop = 1;
        $expectnum = 2;
        $expectlogicorrp = 3;

        // Extra states for IN (...).
        $expectlpforin = 4;
        $expectnumin = 5;
        $expectcommanorclosein = 6;

        $state = $expectfieldorlp;

        // Temporary buffer for '?' placeholders inside IN.
        $inqmarks = null; // The null => not inside IN, array => collecting placeholders.

        while ($i < $len) {
            if (!preg_match($re, $s, $m, 0, $i)) {
                throw new \moodle_exception('invalidfilter', 'mod_mmogame');
            }
            if (!empty($m['field'])) {
                if ($state !== $expectfieldorlp) {
                    throw new \moodle_exception('invalidfilter', 'mod_mmogame');
                }
                $parts[] = strtolower($m['field']);
                $state = $expectop;
            } else if (!empty($m['op'])) {
                if ($state !== $expectop) {
                    throw new \moodle_exception('invalidfilter', 'mod_mmogame');
                }
                $op = $m['op'];
                if ($op === '!=') {
                    $op = '<>'; // Canonicalize.
                }
                $parts[] = $op;
                $state = $expectnum;
            } else if (!empty($m['in'])) {
                if ($state !== $expectop) {
                    throw new \moodle_exception('invalidfilter', 'mod_mmogame');
                }
                // Enter IN(...) mode.
                $inqmarks = [];
                $state = $expectlpforin;
            } else if (isset($m['num']) && $m['num'] !== '') {
                if ($state === $expectnum) {
                    // Normal comparison with a single number.
                    $parts[] = '?';
                    $outparams[] = (int)$m['num'];
                    $state = $expectlogicorrp;
                } else if ($state === $expectnumin) {
                    // Number inside IN(...).
                    $outparams[] = (int)$m['num'];
                    $inqmarks[] = '?';
                    $state = $expectcommanorclosein;
                } else {
                    throw new \moodle_exception('invalidfilter', 'mod_mmogame');
                }
            } else if (!empty($m['lp'])) {
                if ($state === $expectfieldorlp) {
                    // Outer grouping parenthesis.
                    $parts[] = '(';
                    $parens++;
                    $state = $expectfieldorlp;
                } else if ($state === $expectlpforin) {
                    // Opening parenthesis of IN(...).
                    // Does not affect $parens (only grouping parentheses count).
                    $state = $expectnumin;
                } else {
                    throw new \moodle_exception('invalidfilter', 'mod_mmogame');
                }
            } else if (!empty($m['comma'])) {
                if ($state !== $expectcommanorclosein) {
                    throw new \moodle_exception('invalidfilter', 'mod_mmogame');
                }
                // Expect another number in IN(...).
                $state = $expectnumin;
            } else if (!empty($m['rp'])) {
                if ($state === $expectlogicorrp && $parens > 0) {
                    // Closing outer grouping parenthesis.
                    $parts[] = ')';
                    $parens--;
                    $state = $expectlogicorrp;
                } else if ($state === $expectcommanorclosein && is_array($inqmarks)) {
                    // Closing IN list.
                    if (count($inqmarks) === 0) {
                        // Disallow empty IN().
                        throw new \moodle_exception('invalidfilter', 'mod_mmogame');
                    }
                    $parts[] = 'IN (' . implode(',', $inqmarks) . ')';
                    $inqmarks = null;
                    $state = $expectlogicorrp;
                } else {
                    throw new \moodle_exception('invalidfilter', 'mod_mmogame');
                }
            } else if (!empty($m['logic'])) {
                if ($state !== $expectlogicorrp) {
                    throw new \moodle_exception('invalidfilter', 'mod_mmogame');
                }
                $parts[] = strtoupper($m['logic']);
                $state = $expectfieldorlp;
            }

            $i += strlen($m[0]);
        }

        // Final checks.
        if ($parens !== 0 || $state !== $expectlogicorrp || $inqmarks !== null) {
            throw new \moodle_exception('invalidfilter', 'mod_mmogame');
        }

        return implode(' ', $parts);
    }
}
