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

namespace mmogametype_snakes\local;

use mod_mmogame\local\qbank\question_pool_access;

/**
 * Self-contained solo practice, inspired by the HTML export from mod_game Snakes.
 *
 * @package mmogametype_snakes
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class offline {
    /**
     * Export authorised, playable questions only. Exclude bank IDs, credentials and participant data.
     * @param int $cmid Moodle course module.
     */
    public static function html(int $cmid): string {
        global $DB;
        $module = get_coursemodule_from_id('mmogame', $cmid, 0, false, MUST_EXIST);
        require_capability('mod/mmogame:manage', \core\context\module::instance($cmid));
        $record = $DB->get_record('mmogame', ['id' => $module->instance, 'type' => 'snakes'], '*', MUST_EXIST);
        $options = (new provider())->options($record, false);
        $map = board::describe($options);
        $allowed = $cards = [];
        foreach (question_bank::load($record) as $entry) {
            $allowed[$entry['category']] ??= question_pool_access::can_use_category($entry['category']);
            if ($allowed[$entry['category']]) {
                $card = array_intersect_key($entry, array_flip(['prompt', 'choices', 'solutions', 'shuffle', 'usecase']));
                if (!empty($record->specificfeedback) && $entry['choiceids']) {
                    $card['specificfeedback'] = array_map(
                        static fn($id) => \mod_mmogame\local\qbank\specific_feedback::for_answer($entry['version'], $id),
                        $entry['choiceids']
                    );
                }
                $cards[] = $card;
            }
        }
        if (!$cards) {
            throw new \moodle_exception('teacherempty', 'mmogametype_snakes');
        }

        // Reuse the PHP game engine for every reachable transition. Column zero represents a mistake.
        $moves = [];
        for ($square = 1; $square <= $map['end']; $square++) {
            for ($n = 0; $n <= 6; $n++) {
                $step = board::move($map, $options['rules'], $square, max(1, $n), $n > 0);
                $moves[$square][] = [$step['land'], $step['to'], $step['event'], $step['finished']];
            }
        }
        $root = dirname(__DIR__, 2);
        $picture = $options['picture'];
        if ($map['art']) {
            $file = 'fidaki' . ($map['art'] === 1 ? '' : $map['art']) . '.jpg';
            $picture = base64_encode(file_get_contents($root . '/pix/' . $file));
        }
        $strings = [];
        $keys = [
            'pluginname', 'offline', 'offlinenote', 'help', 'how', 'rule' . $options['rules'],
            'endrule' . $options['goalrule'], 'controls', 'close', 'score', 'accuracy', 'position', 'die', 'risk',
            'passhint', 'question', 'boardlabel', 'correct', 'miss', 'solution', 'next', 'again', 'complete',
            'limitreached', 'ladder', 'snake', 'move', 'stay', 'hinttext', 'submit', 'answer',
        ];
        foreach ($keys as $key) {
            $strings[$key] = get_string($key, 'mmogametype_snakes');
        }
        $payload = compact('cards', 'map', 'picture', 'moves', 'strings') + [
            'limit' => $options['limit'], 'rules' => $options['rules'], 'placement' => $options['placement'],
        ];
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        $css = file_get_contents($root . '/board.css');
        $player = file_get_contents($root . '/offline/player.js');
        $graphics = file_get_contents($root . '/amd/src/board.js');
        $title = s($strings['pluginname'] . ' · ' . $strings['offline']);
        $lang = s(str_replace('_', '-', current_language()));
        $policy = "default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data:; form-action 'none'";
        return '<!doctype html><html lang="' . $lang . '"><head><meta charset="utf-8">' .
            '<meta name="viewport" content="width=device-width,initial-scale=1">' .
            '<meta http-equiv="Content-Security-Policy" content="' . $policy . '">' .
            '<title>' . $title . '</title><style>' . $css . '</style></head><body class="snk-active">' .
            '<main class="snk-app"></main><script type="application/json" id="practice">' . $json . '</script>' .
            '<script type="module">' . $player . "\n" . $graphics . '</script></body></html>';
    }
}
