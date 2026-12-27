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

namespace mod_mmogame\local\mode;

/**
 * Development-only selection from the activity's configured Moodle bank.
 * @package mod_mmogame
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @copyright 2026 Vasilis Daloukas
 */
final class mmogame_collaborative_bank {
    /**
     * Match the existing bank's inclusion of descendant categories, with cycle protection.
     *
     * @param \stdClass $game Activity record.
     */
    public static function candidates(\stdClass $game): array {
        if ($game->qbank !== 'moodlequestion' || empty($game->qbankparams)) {
            throw new \LogicException('Configure Moodle question categories first');
        }
        $roots = array_values(array_unique(array_filter(
            array_map('intval', explode(',', $game->qbankparams)),
            static fn($id) => $id > 0
        )));
        if (!$roots) {
            throw new \LogicException('No configured categories');
        }
        return \mod_mmogame\local\qbank\question_pool::candidates($roots, ['multichoice'], true, true);
    }

    /**
     * Moodle format constants may be numeric strings; normalise both operands.
     *
     * @param int $format Requested data format.
     */
    public static function supports_format(int $format): bool {
        return in_array($format, [(int)FORMAT_HTML, (int)FORMAT_PLAIN], true);
    }

    /**
     * Select next unused eligible question, deterministic entry-ID order; no IRT yet.
     *
     * @param \stdClass $game Activity record.
     * @param array $used Previously used items.
     */
    public static function next(\stdClass $game, array $used): ?array {
        foreach (self::snapshots($game, $used) as $snapshot) {
            return $snapshot;
        }
        return null;
    }

    /**
     * Yield eligible, trusted snapshots without repeatedly querying the candidate list.
     *
     * @param \stdClass $game Activity record.
     * @param array $used Excluded entry IDs.
     * @return \Generator
     */
    public static function snapshots(\stdClass $game, array $used = []): \Generator {
        global $DB;
        foreach (self::candidates($game) as $rec) {
            if (in_array((int)$rec->id, $used, true)) {
                continue;
            }
            // Support HTML/plain-text bank questions only at this stage.
            if (!self::supports_format((int)$rec->questiontextformat)) {
                continue;
            }
            $answers = $DB->get_records('question_answers', ['question' => $rec->questionid], 'id ASC');
            foreach ($answers as $a) {
                if (!self::supports_format((int)$a->answerformat)) {
                    continue 2;
                }
            }
            try {
                yield mmogame_collaborative_question::snapshot(
                    (int)$rec->id,
                    (int)$rec->questionid,
                    $rec->questiontext,
                    $answers
                );
            } catch (\InvalidArgumentException $e) {
                // Unsupported format or grading; never force conversion.
                continue;
            }
        }
    }
}
