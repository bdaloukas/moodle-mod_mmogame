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
 * Shared regression scenario for arguegraph scoring on disposable game fixtures.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if (PHP_SAPI !== 'cli') {
    exit(1);
}
use mod_mmogame\local\mode\mmogame_arguegraph_browser as ScoreBrowser;
use mod_mmogame\local\mode\mmogame_collaborative_guid as ScoreGuid;
use mod_mmogame\local\mode\mmogame_collaborative_store as ScoreStore;

/**
 * Independent verification from the frozen DB state, including moved identities and skipped items.
 *
 * @param stdClass $game Activity record.
 * @param array $tokens Synthetic station credentials for the scenario.
 * @param callable $check Callback for checking scenario assertions.
 * @param callable $reject Callback for asserting rejected operations.
 */
function arguegraph_check_scores(stdClass $game, array $tokens, callable $check, callable $reject): void {
    global $DB;
    $gid = (int)$game->id;
    $epoch = (int)$game->numgame;
    $args = ['epoch' => $epoch];
    $read = fn()=> $DB->get_record(ScoreStore::ARGROSTER, ['mmogameid' => $gid, 'numgame' => $epoch]);
    $before = serialize($read());
    $snapshot = json_decode($read()->rosterstate, true, 512, JSON_THROW_ON_ERROR);
    $scores = ScoreBrowser::teacher($game, 'scores', $args);
    $check($scores === ScoreBrowser::teacher($game, 'scores', $args), 'repeatable report');
    $check($before === serialize($read()), 'report leaves roster unchanged');
    $reject(fn()=>ScoreGuid::dispatch($game, $tokens[0], 'scores', $args), 'station cannot read teacher report');
    $reject(fn()=>ScoreBrowser::teacher($game, 'scores', ['epoch' => $epoch + 1]), 'stale report epoch');
    $bank = $snapshot['phase1']['bank'];
    $n = count($bank);
    $check($scores['questions'] === $n, 'common denominator');
    $check(count($scores['players']) === count($snapshot['origin']) * 2, 'every actor once');
    $check(count($scores['pairs']) === count($snapshot['current']), 'every pair once');
    $check(count($scores['items']) === $n, 'every snapshot item');
    $actors = [];
    foreach ($snapshot['origin'] as $i => $p) {
        foreach ($p['actors'] as $slot => $id) {
            $actors[$id] = 'S' . ($i + 1) . ($slot ? '-R' : '-L');
        }
    }
    $bylabel = array_column($scores['players'], null, 'player');
    $toti = $totf = $totg = $totd = $tota = 0;
    $expecteditems = array_fill(0, $n, ['initialcorrect' => 0, 'finalcorrect' => 0, 'groupcorrect' => 0, 'disagreements' => 0,
        'attempts' => 0, 'wrong_to_correct' => 0, 'correct_to_wrong' => 0, 'wrong_to_wrong' => 0, 'correct_to_correct' => 0]);
    foreach ($snapshot['current'] as $i => $pair) {
        $p = $scores['pairs'][$i];
        $g = $snapshot['phase2']['pairs'][$pair['station']];
        $check($p['left'] === $actors[$pair['actors'][0]] && $p['right'] === $actors[$pair['actors'][1]], 'new seat identity');
        $pairi = $pairf = 0;
        foreach ($pair['actors'] as $slot => $id) {
            $report = $bylabel[$actors[$id]];
            $check($report['station'] === $i + 1 && $report['seat'] === ($slot ? 'R' : 'L'), 'actor follows destination');
            $counts = ['initialcorrect' => 0, 'finalcorrect' => 0, 'wrong_to_correct' => 0, 'correct_to_wrong' => 0,
                'wrong_to_wrong' => 0, 'correct_to_correct' => 0];
            foreach ($bank as $k => $q) {
                $qid = $q['entryid'];
                $initial = $snapshot['initial'][$id][$qid];
                $agreed = $g['agreed'][$qid] ?? null;
                $final = $agreed ? $agreed['choice'] : $initial;
                $a = (int)($initial === $q['correctid']);
                $b = (int)($final === $q['correctid']);
                $transition = ($a ? 'correct' : 'wrong') . '_to_' . ($b ? 'correct' : 'wrong');
                $counts['initialcorrect'] += $a;
                $counts['finalcorrect'] += $b;
                ++$counts[$transition];
                $expecteditems[$k]['initialcorrect'] += $a;
                $expecteditems[$k]['finalcorrect'] += $b;
                    ++$expecteditems[$k][$transition];
                if (!$slot) {
                    $pairf += $b;
                    $expecteditems[$k]['groupcorrect'] += $b;
                    $expecteditems[$k]['disagreements'] += (int)($agreed !== null);
                    $expecteditems[$k]['attempts'] += $agreed['attempts'] ?? 0;
                }
            }
            foreach ($counts as $key => $v) {
                $check($report[$key] === $v, 'player ' . $key);
            }
            $check($report['change'] === $counts['finalcorrect'] - $counts['initialcorrect'], 'signed change');
            $toti += $counts['initialcorrect'];
            $totf += $counts['finalcorrect'];
            $pairi += $counts['initialcorrect'];
        }
        $attempts = array_sum(array_column($g['agreed'], 'attempts'));
        $d = count($g['queue']);
        $check($p['initialcorrect'] === $pairi && $p['finalcorrect'] === $pairf, 'pair correct totals');
        $check($p['disagreements'] === $d && $p['skipped'] === $n - $d, 'pair skip denominator');
        $check($p['attempts'] === $attempts && $p['retries'] === $attempts - $d, 'attempts and retries');
        $totd += $d;
        $tota += $attempts;
        $totg += $pairf;
    }
    foreach ($expecteditems as $i => $q) {
        foreach ($q as $k => $v) {
            $check($scores['items'][$i][$k] === $v, 'item ' . $k);
        }
    }
    $t = $scores['totals'];
    $check(
        $t['initialcorrect'] === $toti && $t['finalcorrect'] === $totf && $t['change'] === $totf - $toti,
        'class individual totals'
    );
    $check($t['groupcorrect'] === $totg && $totf === 2 * $totg, 'class group total');
    $check($t['disagreements'] === $totd && $t['attempts'] === $tota && $t['retries'] === $tota - $totd, 'class discussion totals');
    $check($t['moves'] === $snapshot['solution']['moves'], 'class movement');
    foreach (['wrong_to_correct', 'correct_to_wrong', 'wrong_to_wrong', 'correct_to_correct'] as $key) {
        $check($t[$key] === array_sum(array_column($scores['players'], $key)), 'class transition ' . $key);
    }
    $raw = json_encode($scores, JSON_THROW_ON_ERROR);
    $check(
        !preg_match('/"(?:correctid|credential|auserid|actors|pending|bank|choice)"\s*:/', $raw),
        'no raw IDs, choices or answer key'
    );
    $check($before === serialize($read()), 'no state changes after rejection');
}
