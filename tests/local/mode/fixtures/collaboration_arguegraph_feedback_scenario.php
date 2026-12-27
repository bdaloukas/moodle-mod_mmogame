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
 * Shared regression scenario for arguegraph feedback on disposable game fixtures.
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
use mod_mmogame\local\mode\mmogame_collaborative_store as FeedbackStore;
use mod_mmogame\local\mode\mmogame_collaborative_guid as FeedbackGuid;
use mod_mmogame\local\mode\mmogame_arguegraph_browser as FeedbackBrowser;

/**
 * Verify ArgueGraph feedback against the frozen session state.
 *
 * @param stdClass $game Activity record.
 * @param array $tokens Station credential tokens.
 * @param callable $check Assertion callback.
 * @param callable $reject Expected rejection callback.
 * @return void
 */
function arguegraph_check_feedback(stdClass $game, array $tokens, callable $check, callable $reject): void {
    global $DB;
    $gid = (int)$game->id;
    $epoch = (int)$game->numgame;
    $args = ['epoch' => $epoch];
    $read = fn()=> $DB->get_record(FeedbackStore::ARGROSTER, ['mmogameid' => $gid, 'numgame' => $epoch]);
    $before = serialize($read());
    $state = json_decode($read()->rosterstate, true, 512, JSON_THROW_ON_ERROR);
    $scores = FeedbackBrowser::teacher($game, 'scores', $args);
    $labels = [];
    foreach ($state['origin'] as $i => $p) {
        foreach ($p['actors'] as $slot => $actor) {
            $labels[$actor] = 'S' . ($i + 1) . ($slot ? '-R' : '-L');
        }
    }
    $by = array_column($scores['players'], null, 'player');
    foreach ([0, 1] as $i) {
        $f = FeedbackGuid::dispatch($game, $tokens[$i], 'arg_feedback', $args);
        $check($f === FeedbackGuid::dispatch($game, $tokens[$i], 'arg_feedback', $args), 'repeatable local feedback');
        $check(
            array_keys($f) === ['questions', 'players', 'groupcorrect', 'groupanswered', 'items', 'teacherstopped'],
            'strict projection'
        );
        $p = $state['current'][$i];
        $g = $state['phase2']['pairs'][$p['station']];
        $check(count($f['players']) === 2 && count($f['items']) === $f['questions'], 'only two current players and all items');
        foreach ($p['actors'] as $j => $actor) {
            $report = $by[$labels[$actor]];
            $check($f['players'][$j] === array_intersect_key($report, array_flip(['player', 'initialcorrect', 'finalcorrect',
                'change', 'unresolved', 'finalanswered'])), 'current seat player and scores');
        }
        $check($f['groupcorrect'] === $scores['pairs'][$i]['finalcorrect'], 'same pair score');
        foreach ($state['phase1']['bank'] as $j => $q) {
            $item = $f['items'][$j];
            $ids = array_column($q['options'], 'id');
            $a = $state['initial'][$p['actors'][0]][$q['entryid']];
            $b = $state['initial'][$p['actors'][1]][$q['entryid']];
            $ag = $g['agreed'][$q['entryid']] ?? null;
            $index = fn($id)=>array_search($id, $ids, true) + 1;
            $check($item === ['question' => $j + 1, 'text' => $q['text'], 'options' => array_column($q['options'], 'text'),
                'correct_choice' => $index($q['correctid']), 'initial_choices' => [$index($a), $index($b)],
                'final_choice' => $index($ag['choice'] ?? $a), 'skipped' => (int)($a === $b), 'attempts' => $ag['attempts'] ?? 0,
                    'resolution' => $a === $b ? 'initial_agreement' : 'agreed'], 'frozen local question result');
        }
        $reject(
            fn()=>FeedbackGuid::dispatch($game, $tokens[$i], 'arg_feedback', $args + ['station' => 2 - $i]),
            'target station argument denied'
        );
    }
    $reject(fn()=>FeedbackGuid::dispatch($game, $tokens[2], 'arg_feedback', $args), 'unknown station denied');
    $reject(fn()=>FeedbackGuid::dispatch($game, $tokens[0], 'arg_feedback', ['epoch' => $epoch + 1]), 'stale epoch denied');
    $reject(fn()=>FeedbackBrowser::teacher($game, 'arg_feedback', $args), 'not a teacher command');
    $check($before === serialize($read()), 'feedback read-only');
}
