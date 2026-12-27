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

namespace mod_mmogame\local\backup;

use mod_mmogame\local\qbank\question_pool_access;
use mod_mmogame\local\type_registry;

/**
 * Resolve references against the destination activity; never use unmapped archive IDs.
 *
 * @package mod_mmogame
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class participant_mapping {
    /**
     * @var array<int, int> Source to destination actor IDs.
     */
    private array $actors = [];
    /**
     * @var array<int, array> Registered pair identities and mapped members.
     */
    private array $pairs = [];
    /**
     * @var array<int, array> Completed attempts by pair, member and round.
     */
    private array $pairattempts = [];
    /**
     * @var array<string, bool> Unique per-period attempt sequence numbers.
     */
    private array $pairsequences = [];
    /**
     * @var array<int, int> Source to destination user IDs.
     */
    private array $users = [];
    /**
     * @var array<int, int> Source to destination question-bank entry IDs.
     */
    private array $questions = [];
    /**
     * @var array<int, int> Source to destination question-version record IDs.
     */
    private array $versions = [];
    /**
     * @var array<int, int> Latest question record IDs keyed by destination entry.
     */
    private array $latest = [];
    /**
     * @var array<int, array> Captured metadata for validated destination bank entries.
     */
    private array $metadata = [];
    /**
     * @var array<int, bool>|null Declared source query IDs during restore.
     */
    private ?array $expected = null;
    /**
     * @var array<int, int> Source to destination answer IDs.
     */
    private array $answers = [];
    /**
     * @var int[] Allowed category IDs in the activity's actual question pool.
     */
    private array $categories;
    /**
     * @var \Closure Core mapping callback.
     */
    private \Closure $mapper;
    /**
     * @var \stdClass Activity configuration.
     */
    private \stdClass $game;

    /**
     * Establish the activity's actual question pool.
     *
     * @param \stdClass $game Activity configuration.
     * @param callable $mapper Mapping callback accepting item name and source ID.
     */
    public function __construct(\stdClass $game, callable $mapper) {
        $this->game = $game;
        $this->mapper = \Closure::fromCallable($mapper);
        $mode = type_registry::mode($game);
        $roots = settings::categories($game->qbankparams);
        $this->categories = $mode->include_descendants($game) ? question_pool_access::descendant_ids($roots) : $roots;
    }

    /**
     * Validate a canonical nonnegative integer stored by Moodle DML or in JSON.
     *
     * @param mixed $value Raw value.
     * @param int $minimum Minimum permitted value.
     * @return int
     */
    public static function integer(mixed $value, int $minimum = 0): int {
        if (
            (!is_int($value) && !is_string($value)) || !preg_match('/\A(?:0|[1-9][0-9]*)\z/D', (string)$value) ||
            (string)(int)$value !== (string)$value || (int)$value < $minimum
        ) {
            throw new \LogicException('Invalid participant integer');
        }
        return (int)$value;
    }

    /**
     * Read only declared fields, excluding database primary keys and credentials unless explicitly listed.
     *
     * @param \stdClass $row Database row.
     * @param string[] $fields Allowed fields.
     * @return array
     */
    public static function project(\stdClass $row, array $fields): array {
        $result = [];
        foreach ($fields as $field) {
            if (!property_exists($row, $field)) {
                throw new \LogicException('Missing participant field');
            }
            $result[$field] = $row->$field;
        }
        return $result;
    }

    /**
     * Require an exact scalar record schema, not arbitrary archive columns.
     *
     * @param mixed $row Archive record.
     * @param string[] $fields Allowed fields.
     * @param string[] $nested Fields explicitly validated by the caller.
     * @return array
     */
    public static function record(mixed $row, array $fields, array $nested = []): array {
        if (!is_array($row) || count($row) !== count($fields) || array_diff($fields, array_keys($row))) {
            throw new \LogicException('Invalid participant record fields');
        }
        foreach ($row as $key => $value) {
            if (
                !in_array($key, $nested, true) && $value !== null && !is_string($value) && !is_int($value) &&
                (!is_float($value) || !is_finite($value))
            ) {
                throw new \LogicException('Invalid participant record value');
            }
        }
        return $row;
    }

    /**
     * Validate a list of records, never an associative mapping from an archive.
     *
     * @param mixed $rows Input data.
     * @return array
     */
    public static function records(mixed $rows): array {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 20000) {
            throw new \LogicException('Invalid participant record list');
        }
        return $rows;
    }

    /**
     * Validate a period within the source activity's historical range.
     *
     * @param mixed $value Period identifier.
     * @return int
     */
    public function period(mixed $value): int {
        $period = self::integer($value);
        if ($period > (int)$this->game->numgame) {
            throw new \LogicException('Unexpected future participant period');
        }
        return $period;
    }

    /**
     * Resolve a core mapping without accepting identity fallback or collapsed identities.
     *
     * @param string $kind Mapping item name.
     * @param mixed $old Source identifier.
     * @param array $cache Verified mappings.
     * @return int
     */
    private function mapped(string $kind, mixed $old, array &$cache): int {
        $old = self::integer($old, 1);
        if (isset($cache[$old])) {
            return $cache[$old];
        }
        $new = self::integer(($this->mapper)($kind, $old), 1);
        if (in_array($new, $cache, true)) {
            throw new \LogicException('Distinct participant references collapsed during restore');
        }
        return $cache[$old] = $new;
    }

    /**
     * Resolve a real, nondeleted Moodle account.
     *
     * @param mixed $old Source Moodle user ID.
     * @return int
     */
    public function user(mixed $old): int {
        global $DB;
        $id = $this->mapped('user', $old, $this->users);
        if (!$DB->record_exists('user', ['id' => $id, 'deleted' => 0]) || isguestuser($id)) {
            throw new \LogicException('Participant account unavailable');
        }
        return $id;
    }

    /**
     * Register a local actor mapping after validating its identity and creating the row.
     *
     * @param mixed $old Source actor ID.
     * @param int $new Destination actor ID.
     */
    public function register_actor(mixed $old, int $new): void {
        $old = self::integer($old, 1);
        if ($new <= 0 || isset($this->actors[$old]) || in_array($new, $this->actors, true)) {
            throw new \LogicException('Duplicate participant actor');
        }
        $this->actors[$old] = $new;
    }

    /**
     * Resolve only an actor already registered for this destination activity.
     *
     * @param mixed $old Source actor ID.
     * @return int
     */
    public function actor(mixed $old): int {
        $id = self::integer($old, 1);
        if (!isset($this->actors[$id])) {
            throw new \LogicException('Unknown participant actor');
        }
        return $this->actors[$id];
    }

    /**
     * Register a validated pair record owned by the activity.
     *
     * @param mixed $old Source pair ID.
     * @param int $new Destination pair ID.
     * @param array $row Mapped pair record.
     */
    public function register_pair(mixed $old, int $new, array $row): void {
        $old = self::integer($old, 1);
        if ($new <= 0 || isset($this->pairs[$old])) {
            throw new \LogicException('Duplicate participant pair');
        }
        $this->pairs[$old] = ['id' => $new, 'period' => $row['numgame'],
            'duel' => paired_backup::policy($this->game) === 'duel',
            'members' => array_values(array_filter([$row['auserid1'], $row['auserid2']]))];
    }

    /**
     * Resolve a pair for an attempt, recording its sequence for integrity checks.
     *
     * @param mixed $old Source pair ID.
     * @param int $actor Mapped actor.
     * @param int $period Historical period.
     * @param int $sequence Attempt sequence.
     * @param int $round Question number in the round (zero for single groups).
     * @param int $query Mapped question entry.
     * @return int
     */
    public function pair_attempt(mixed $old, int $actor, int $period, int $sequence, int $round, int $query): int {
        $old = self::integer($old, 1);
        $pair = $this->pairs[$old] ?? null;
        if (!$pair || $pair['period'] !== $period || !in_array($actor, $pair['members'], true)) {
            throw new \LogicException('Attempt refers to a foreign pair or member');
        }
        $duel = $pair['duel'];
        $position = $duel ? $round : $sequence;
        $key = $period . ':' . $actor . ':' . $sequence;
        if (($duel && $round === 0) || isset($this->pairattempts[$old][$actor][$position]) || isset($this->pairsequences[$key])) {
            throw new \LogicException('Duplicate or missing pair question position');
        }
        $this->pairattempts[$old][$actor][$position] = $query;
        $this->pairsequences[$key] = true;
        return $pair['id'];
    }

    /**
     * Every closed pair must contain completed attempts; duel sides must share questions by round.
     */
    public function assert_pair_attempts(): void {
        foreach ($this->pairs as $old => $pair) {
            $first = null;
            foreach ($pair['members'] as $actor) {
                $attempts = $this->pairattempts[$old][$actor] ?? [];
                if (!$attempts) {
                    throw new \LogicException('Completed pair is missing member attempts');
                }
                ksort($attempts);
                if ($pair['duel'] && array_keys($attempts) !== range(1, count($attempts))) {
                    throw new \LogicException('Incomplete duel question sequence');
                }
                if ($first !== null && $first !== $attempts) {
                    throw new \LogicException('Duel question rounds do not match');
                }
                $first = $attempts;
            }
        }
    }

    /**
     * Describe the exact current question of a bank entry, for same-site identity checks.
     * The fingerprint is not a security signature; it checks for question/answer changes.
     *
     * @param int $entryid Question-bank entry ID.
     * @return array
     */
    public static function describe_query(int $entryid): array {
        global $DB;
        $sql = 'SELECT q.id, q.qtype, q.stamp, q.questiontext, q.questiontextformat, q.generalfeedback, ' .
            'q.defaultmark, q.penalty, q.timemodified, e.questioncategoryid, v.version, v.status ' .
            'FROM {question} q JOIN {question_versions} v ON v.questionid = q.id ' .
            'JOIN {question_bank_entries} e ON e.id = v.questionbankentryid WHERE e.id = ? ' .
            'AND v.version = (SELECT MAX(v2.version) FROM {question_versions} v2 WHERE v2.questionbankentryid = e.id)';
        $q = $DB->get_record_sql($sql, [$entryid]);
        if (!$q || (string)$q->stamp === '' || (int)$q->version !== 1) {
            throw new \LogicException('Participant question entry is unavailable or has historical versions');
        }
        $answers = $DB->get_records(
            'question_answers',
            ['question' => $q->id],
            'id ASC',
            'id,answer,answerformat,fraction,feedback,feedbackformat'
        );
        $identity = [get_object_vars($q), array_values($answers)];
        $content = [$q->qtype, $q->questiontext, (int)$q->questiontextformat, $q->generalfeedback,
            (float)$q->defaultmark, (float)$q->penalty];
        $answerhashes = [];
        foreach ($answers as $answer) {
            $answerhashes[] = hash('sha256', json_encode([$answer->answer, (int)$answer->answerformat,
                (float)$answer->fraction, $answer->feedback, (int)$answer->feedbackformat], JSON_THROW_ON_ERROR));
        }
        return [
            'entryid' => $entryid, 'categoryid' => (int)$q->questioncategoryid, 'questionid' => (int)$q->id,
            'qtype' => $q->qtype, 'stamp' => $q->stamp, 'version' => (int)$q->version,
            'fingerprint' => hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)),
            'answerids' => array_map('intval', array_keys($answers)),
            'contenthash' => hash('sha256', json_encode($content, JSON_THROW_ON_ERROR)), 'answerhashes' => $answerhashes,
        ];
    }

    /**
     * Map a query (question-bank entry ID, NOT a question-version record ID).
     * Verify the latest version and its accessible configured category.
     *
     * @param mixed $old Source question-bank entry ID.
     * @return int
     */
    public function question(mixed $old): int {
        $old = self::integer($old, 1);
        if ($this->expected !== null && !isset($this->expected[$old])) {
            throw new \LogicException('Undeclared participant question');
        }
        $id = $this->mapped('question_bank_entry', $old, $this->questions);
        if (isset($this->latest[$id])) {
            return $id;
        }
        $meta = self::describe_query($id);
        if (
            !in_array($meta['categoryid'], $this->categories, true) ||
            !in_array($meta['qtype'], type_registry::mode($this->game)->qtypes, true) ||
            !question_pool_access::can_use_category($meta['categoryid'])
        ) {
            throw new \LogicException('Participant question is outside the accessible pool');
        }
        $this->latest[$id] = $meta['questionid'];
        $this->metadata[$id] = $meta;
        return $id;
    }

    /**
     * Resolve the latest question record for an already checked destination bank entry.
     *
     * @param int $entryid Destination bank entry ID.
     * @return int
     */
    public function latest_question(int $entryid): int {
        if (!isset($this->latest[$entryid])) {
            throw new \LogicException('Unknown participant question entry');
        }
        return $this->latest[$entryid];
    }

    /**
     * Map the captured question record and refuse version drift during restore.
     *
     * @param mixed $old Source question record ID.
     * @param int $entryid Destination bank entry ID.
     * @return int
     */
    public function version(mixed $old, int $entryid): int {
        $id = $this->mapped('question', $old, $this->versions);
        if ($id !== $this->latest_question($entryid)) {
            throw new \LogicException('Participant question version changed');
        }
        return $id;
    }

    /**
     * Map an answer only if it belongs to the mapped question.
     *
     * @param mixed $old Source answer ID.
     * @param int $questionid Destination question ID.
     * @return int
     */
    public function answer(mixed $old, int $questionid): int {
        global $DB;
        $id = $this->mapped('question_answer', $old, $this->answers);
        if (!$DB->record_exists('question_answers', ['id' => $id, 'question' => $questionid])) {
            throw new \LogicException('Participant answer is outside its mapped question');
        }
        return $id;
    }

    /**
     * Validate the exact portable query metadata without reading destination rows.
     *
     * @param mixed $rows Metadata list.
     * @return array
     */
    public static function validate_metadata(mixed $rows): array {
        $out = [];
        $fields = ['entryid', 'categoryid', 'questionid', 'qtype', 'stamp', 'version', 'fingerprint', 'answerids',
            'contenthash', 'answerhashes'];
        foreach (self::records($rows) as $row) {
            $row = self::record($row, $fields, ['answerids', 'answerhashes']);
            foreach (['entryid', 'categoryid', 'questionid', 'version'] as $field) {
                $row[$field] = self::integer($row[$field], 1);
            }
            if (
                !is_string($row['qtype']) || !is_string($row['stamp']) || $row['stamp'] === '' ||
                !is_string($row['fingerprint']) || !preg_match('/\A[0-9a-f]{64}\z/D', $row['fingerprint'])
            ) {
                throw new \LogicException('Invalid participant question identity');
            }
            if (!is_string($row['contenthash']) || !preg_match('/\A[0-9a-f]{64}\z/D', $row['contenthash'])) {
                throw new \LogicException('Invalid participant question content');
            }
            foreach (self::records($row['answerhashes']) as $hash) {
                if (!is_string($hash) || !preg_match('/\A[0-9a-f]{64}\z/D', $hash)) {
                    throw new \LogicException('Invalid participant answer content');
                }
            }
            $row['answerids'] = array_map(static fn($id): int => self::integer($id, 1), self::records($row['answerids']));
            if (
                count($row['answerids']) !== count($row['answerhashes']) ||
                count($row['answerids']) !== count(array_unique($row['answerids'])) || isset($out[$row['entryid']])
            ) {
                throw new \LogicException('Duplicate participant question identity');
            }
            $out[$row['entryid']] = $row;
        }
        return $out;
    }

    /**
     * Validate all declared entries and their versions/answers against the final Moodle mappings.
     *
     * @param array $rows Portable metadata list.
     */
    public function bind_metadata(array $rows): void {
        $metadata = self::validate_metadata($rows);
        $this->expected = array_fill_keys(array_keys($metadata), true);
        foreach ($metadata as $oldid => $row) {
            $entryid = $this->question($oldid);
            $dest = $this->metadata[$entryid];
            $categoryid = self::integer(($this->mapper)('question_category', $row['categoryid']), 1);
            $questionid = $this->version($row['questionid'], $entryid);
            if (
                $dest['categoryid'] !== $categoryid || $dest['qtype'] !== $row['qtype'] ||
                $dest['contenthash'] !== $row['contenthash']
            ) {
                throw new \LogicException('Participant question category or type changed');
            }
            $answers = [];
            $desthashes = array_combine($dest['answerids'], $dest['answerhashes']);
            foreach ($row['answerids'] as $index => $answerid) {
                $mappedanswer = $this->answer($answerid, $questionid);
                if (($desthashes[$mappedanswer] ?? null) !== $row['answerhashes'][$index]) {
                    throw new \LogicException('Participant answer content changed');
                }
                $answers[] = $mappedanswer;
            }
            sort($answers);
            if ($answers !== $dest['answerids']) {
                throw new \LogicException('Participant question answer set changed');
            }
        }
    }

    /**
     * Return source bank entry IDs for Moodle's native backup annotations.
     *
     * @return int[]
     */
    public function question_ids(): array {
        return array_keys($this->questions);
    }

    /**
     * Return captured source query metadata for final category/entry/version validation.
     *
     * @return array
     */
    public function source_metadata(): array {
        return array_values($this->metadata);
    }
}
