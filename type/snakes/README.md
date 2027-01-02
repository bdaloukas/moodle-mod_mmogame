# Snakes

**English** | [Ελληνικά](README.el.md)

> Included in Octopus Learning Games **2027010205** (Stable), subplugin version **2027010202**, targeting Moodle 4.5–5.3. See the [installation guide](../../README.md) and [validation record](../../docs/release_validation.md).

## First trial

1. Create a course question-bank category; import the [Greek](docs/snakes_demo_el.txt) or [English](docs/snakes_demo_en.txt) GIFT sample (12 questions each). Separate categories allow language selection.
2. Add Octopus Learning Games, choose Snakes – Alone, Moodle accounts, the category, a green 6×6 board and a 10-question limit. Enable and save.
3. On the teacher page preview the board and questions/solutions, select In progress and open the game. Players choose an avatar and play.

## Rules

Square 1 is at bottom left and direction alternates each row. A correct answer moves the token by the die value; landing on the bottom of a ladder climbs immediately. The route, solution and feedback appear before the next question.

| Setting | Behaviour |
|---|---|
| Snake on incorrect answer (default) | Landing on the head leaves the token there. A correct next answer moves onwards; an incorrect answer descends to the tail. Elsewhere, an error leaves the token in place. |
| Immediate descent | Landing on the head descends immediately. An incorrect answer stays in place. |
| Reach or exceed last square (default) | Reaching the final square, including via a ladder, or exceeding it ends the round. |
| Exceed last square | Original mod_game rule: one more correct answer is needed after reaching the final square. |
| Question limit | Unlimited, or 10/15/20/30/50 questions. Reaching the limit closes the round even without a finisher. |

For classic mod_game rules choose descent after an error on the head, exceed-to-finish and unlimited questions. On the 6×6 board, for instance, a ladder takes square 2 to 25; an incorrect next answer on 23 takes the player down to 4.

Each correct answer earns one individual point, even when the token is shared. The die, snakes and ladders affect board position. Rank is determined by finishing, then higher position, fewer moves and more correct answers. Equal results share rank. The next board resets round points but preserves session totals.

## Modes

| Mode | Seats | Behaviour |
|---|---:|---|
| ADuel | 1 | The first player completes a round; the opponent later receives identical question, option and die sequences. The result appears after both finish. |
| Alone | 1 | Individual board, saving each move and resuming with the same identity. |
| Cooperative | 2–8 | All answer the same question. The shared token moves if more than half are correct; with two, both must be correct. |
| Split | 1–9 | Independent boards and pace; the teacher sets initial seats, changeable at entry. |
| SplitRace | 2–8 | One token per player, common question/die; all finish the move before the result. |
| SplitRelay | 2–8 | One shared token, rotating answerer after every response, even an error. |
| SplitTeamRace | 4–8 | Odd seats team A, even team B, one token per team and rotating answerer. |

Synchronised rounds wait for all active seats. Submitting locks the choice; solutions, correctness and points appear after everyone answers. Pupils sharing a screen can see one another typing.

## Board selection and configuration

Four existing Game boards are provided: 6×6 with three snakes and ladders each, 8×8 with four each, both in original and green graphics. Questions appear alongside when width permits; select a fixed position above or below the board if desired.

Choose a custom board of 3–12 columns and 3–12 rows. A 7×5 example:

~~~text
L2-13,S6-18,L14-26,S20-33,L22-30
~~~

- Write the smaller square first for both types. `L2-13` climbs from 2 to 13; `S6-18` descends from 18 to 6.
- Each endpoint may be used once. Square 1 cannot be a ladder base; the last square cannot be a snake head. Routes can be empty.
- With no image Snakes draws numbers, snakes and ladders. Or upload PNG/JPEG up to 2 MiB already containing numbering and routes. Position validation uses route fields, not image pixels.
- Image sides must be 60–4096 px, total at most 10 million pixels. PHP GD re-encodes to compressed JPEG up to 44,000 bytes in settings. White areas are not automatically cropped.
- Image margins are integer percentages 0–30 in left, top, right, bottom order. `2,3,2,3` means 2% horizontally and 3% vertically. Drawn boards have zero margins.

## Questions and glossary

The game uses the current ready question versions. Prefer plain-text prompts up to 800 characters; embedded files and media are unsupported.

- Multiple choice: one answer, 2–8 distinct options up to 350 characters, exactly one 100% solution. Moodle's shuffle setting is respected.
- True/false: Moodle's labels in the display language.
- Short answer: at least one literal 100% answer up to 250 characters with no wildcard. Online grading uses the native Moodle question type; the first eligible correct answer appears as an example.
- Heuristic or IRT selection runs at the start of a round, selecting up to 100 questions or the smaller round limit. The question cycle repeats when exhausted. A changed/withdrawn selected question can start a new board; old submissions are not regraded.

For an existing glossary, use Download GIFT next to a same-course glossary on the teacher page. Approved textual definitions become prompts and terms become correct short answers. Review and import into a question-bank category. Viewing/export permissions are required; import creates an independent copy. Later glossary changes require another export and review.

## Controls and supervision

- All seats support click/touch. Seat 1 uses the top number row or W/S and Enter; seat 2 the numeric keypad or arrows and Num Enter/right Shift. For short answers, type in the field and select Enter or Check.
- One controller per seat: Start begins, stick/D-pad selects, A submits. Text entry requires a keyboard.
- Waiting pauses submissions; Show results displays seat points. Refresh the teacher page for totals. Next/previous session switches separate progress; new sessions start waiting.
- After the first attempt, create another activity to change geometry, rules, limit, admission or fixed team composition. Settings backup covers custom boards, not attempts.
- Moodle accounts and PIN/GUID follow the parent admission rules. Game state and answer outcome are stored; the board table does not store the pupil's raw typed text.

## Offline practice

Download standalone HTML on the teacher page. It opens in a modern browser and includes graphics, accessible questions and **answers**; share only authorised material.

The export is individual, with the same movement rules, board and question limit. Questions are shuffled locally; short answers are checked against literal full-credit solutions and case settings. Moodle IRT and wildcard rules do not run. Refresh loses state and results are not sent to Moodle. Old mod_game or 2023 mmoGame activities/attempts are not migrated automatically.

Use the isolated PHPUnit/Behat suites in the [validation record](../../docs/release_validation.md).

## Provenance

The four `fidaki*.jpg` files, two routes and L/S syntax originated in Vasilis Daloukas's `mod_game` build `2026100800`. Rules were adapted from `db/importsnakes.php` and `snakes/play.php`; the original standalone export `export/exporthtml_snakes.php` credits Maria Rigkou. The new standalone edition shares board-drawing code with Moodle. GNU GPL v3 or later.

## Answer-specific feedback

Enable the activity setting. For choice and true/false questions, the explanation of the particular incorrect choice is displayed. Moodle matches online short answers without saving raw typed text. The standalone HTML export provides choice feedback, not free-text feedback.

## Citation

Please see [Citing Octopus Learning Games](../../README.md#citing-octopus-learning-games) for the relevant scholarly publications.
