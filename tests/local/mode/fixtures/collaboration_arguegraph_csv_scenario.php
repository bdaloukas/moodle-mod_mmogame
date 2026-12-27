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
 * Shared regression scenario for arguegraph csv on disposable game fixtures.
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
use mod_mmogame\local\mode\mmogame_arguegraph_csv as Csv;
use mod_mmogame\local\mode\mmogame_arguegraph_browser as CsvBrowser;
use mod_mmogame\local\mode\mmogame_collaborative_guid as CsvGuid;
use mod_mmogame\local\mode\mmogame_collaborative_store as CsvStore;

/**
 * Parse CSV rows into associative arrays indexed by the header fields.
 *
 * @param string $csv CSV document to parse.
 * @return array Operation result or validated data.
 */
function arguegraph_csv_parse(string $csv): array {
    $f = fopen('php://temp', 'w+b');
    fwrite($f, $csv);
    rewind($f);
    $head = fgetcsv($f, 0, ',', '"', '');
    $rows = [];
    while (($row = fgetcsv($f, 0, ',', '"', '')) !== false) {
        $rows[] = array_combine($head, $row);
    }
    fclose($f);
    return $rows;
}

/**
 * Verify the ArgueGraph CSV datasets against the stored scoring state.
 *
 * @param stdClass $game Activity record.
 * @param int $cmid Course module identifier.
 * @param array $tokens Station credential tokens.
 * @param callable $check Assertion callback.
 * @param callable $reject Expected rejection callback.
 * @return void
 */
function arguegraph_check_csv(stdClass $game, int $cmid, array $tokens, callable $check, callable $reject): void {
    global $DB;
    $gid = (int)$game->id;
    $epoch = (int)$game->numgame;
    $args = ['epoch' => $epoch];
    $read = fn()=> $DB->get_record(CsvStore::ARGROSTER, ['mmogameid' => $gid, 'numgame' => $epoch]);
    $before = serialize($read());
    $state = json_decode($read()->rosterstate, true, 512, JSON_THROW_ON_ERROR);
    $scores = CsvBrowser::teacher($game, 'scores', $args);
    $data = CsvBrowser::teacher($game, 'export', $args);
    $check(!isset($scores['responses']), 'normal scoring projection unchanged');
    $check(array_diff_key($data, ['responses' => true, 'strategy' => true]) === $scores, 'export uses same score calculation');
    $n = $scores['questions'];
    $np = count($scores['players']);
    $ng = count($scores['pairs']);
    $sets = [];
    foreach (['players' => $np, 'pairs' => $ng, 'questions' => $n, 'responses' => $np * $n] as $set => $count) {
        $csv = Csv::render($data, $set, $cmid, $epoch);
        $check($csv === Csv::render($data, $set, $cmid, $epoch), 'deterministic ' . $set);
        $check(str_ends_with($csv, "\r\n"), 'CSV line ending');
        $rows = arguegraph_csv_parse($csv);
        $sets[$set] = $rows;
        $check(count($rows) === $count, 'row count ' . $set);
        foreach ($rows as $row) {
            $check($row['cmid'] === (string)$cmid && $row['numgame'] === (string)$epoch && $row['n_questions'] === (string)$n
                && $row['n_players'] === (string)$np && $row['n_pairs'] === (string)$ng
                && $row['strategy'] === $state['phase1']['strategy'], 'run identifiers and denominators');
            $check(
                !array_intersect(['auserid', 'actors', 'pin', 'credential', 'nickname', 'correctid', 'text'], array_keys($row)),
                'no confidential columns'
            );
        }
        if ($set !== 'responses') {
            $source = $set === 'questions' ? 'items' : $set;
            foreach ($rows as $i => $row) {
                foreach ($scores[$source][$i] as $k => $v) {
                    $check($row[$k] === (string)$v, 'matches scoring ' . $set . ' ' . $k);
                }
            }
        }
    }
    $labels = [];
    foreach ($state['origin'] as $i => $pair) {
        foreach ($pair['actors'] as $slot => $actor) {
            $labels[$actor] = 'S' . ($i + 1) . ($slot ? '-R' : '-L');
        }
    }
    // Use independent snapshot lookup, with a row per original player and item.
    $by = []; foreach ($sets['responses'] as $r) {
        $key = $r['player'] . ':' . $r['entryid'];
        $check(!isset($by[$key]), 'unique response key');
        $by[$key] = $r;
    }
    foreach ($state['current'] as $i => $pair) {
        foreach ($pair['actors'] as $slot => $actor) {
            foreach ($state['phase1']['bank'] as $q) {
                $id = $q['entryid'];
                $label = $labels[$actor];
                $r = $by[$label . ':' . $id];
                $agreement = $state['phase2']['pairs'][$pair['station']]['agreed'][$id] ?? null;
                $initial = $state['initial'][$actor][$id];
                $final = $agreement['choice'] ?? $initial;
                $options = array_column($q['options'], 'id');
                $check($r['station'] === (string)($i + 1) && $r['seat'] === ($slot ? 'R' : 'L'), 'response follows player');
                $check($r['initial_choice'] === (string)(array_search($initial, $options, true) + 1)
                    && $r['final_choice'] === (string)(array_search($final, $options, true) + 1), 'frozen positions');
                $a = (int)($initial === $q['correctid']);
                $b = (int)($final === $q['correctid']);
                $check($r['initialcorrect'] === (string)$a && $r['finalcorrect'] === (string)$b
                    && $r['changed_choice'] === (string)(int)($initial !== $final), 'correctness and changed choice');
                $check($r['transition'] === ($a ? 'correct' : 'wrong') . '_to_' . ($b ? 'correct' : 'wrong'), 'transition');
                $d = (int)($agreement !== null);
                $attempts = $agreement['attempts'] ?? 0;
                $check($r['disagreement'] === (string)$d && $r['skipped'] === (string)(1 - $d)
                    && $r['attempts'] === (string)$attempts && $r['retries'] === (string)($attempts - $d), 'discussion metadata');
            }
        }
    }
    foreach (['initialcorrect', 'finalcorrect'] as $k) {
        $check(array_sum(array_column($sets['responses'], $k)) === $scores['totals'][$k], 'aggregate response ' . $k);
    }
    $check(
        array_sum(array_column($sets['responses'], 'attempts')) === 2 * $scores['totals']['attempts'],
        'pair attempts repeated exactly twice'
    );
    $reject(fn()=>CsvGuid::dispatch($game, $tokens[0], 'export', $args), 'station export denied');
    $reject(fn()=>CsvBrowser::teacher($game, 'export', ['epoch' => $epoch + 1]), 'stale export denied');
    $check($before === serialize($read()), 'export leaves roster unchanged');
}
