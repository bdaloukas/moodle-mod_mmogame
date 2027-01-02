# WordSearch

**English** | [Ελληνικά](README.el.md)

> Included in Octopus Learning Games **2027010205** (Stable), subplugin version **2027010202**, targeting Moodle 4.5–5.3. See the [installation guide](../../README.md) and [validation record](../../docs/release_validation.md).

## Choose a mode

| Mode | Players per device | How to play |
|---|---:|---|
| Alone | 1 | Solve a personal grid at your own pace. |
| ADuel | 1 | Two separate players solve the same grid at different times; bonus points for words solved exclusively by one of them. |
| SplitRace | 2–8 | Identical starting grids on one screen with individual scores. |
| Cooperative | 2–8 | One group grid and shared score; each pupil is assigned clues. |
| SplitRelay | 2–8 | One team grid; one pupil plays until finding or revealing a word, then the turn passes. |
| SplitTeamRace | 4–8 | Two teams race on identical grids on one screen, sharing clues within teams. |
| Split | 1–9 | Independent grids on one screen; each player advances after finishing. |

For a two-pupil race on a computer choose SplitRace with two seats. Choose Cooperative to solve a word search together, or ADuel to play at different times.

## First activity

1. Create a course question-bank category; import the [Greek eight-word example](docs/wordsearch_demo_el.txt) in GIFT format or use your own questions.
2. Add Octopus Learning Games, select WordSearch – Cooperative, the Moodle question bank, category and admission method. Enable it and start with two seats and four words.
3. Save and open as the teacher. Check the eligible word count, select In progress and open the game. Pupils with Moodle accounts can enter from the course.
4. Players choose avatars/colours and play. In Cooperative, the number beside a clue identifies its assigned seat. Select the seat card or the number beside the clue, then the endpoints of the word.
5. The teacher can set Waiting, In progress, Show results, Next session or Previous session. A new session starts in Waiting; player state is checked after the next action or every five seconds. Refresh the teacher page for aggregate results.

After attempts have been recorded, create a new activity to change mode, admission policy or seat count in shared rounds. In Split the teacher sets the initial count, which pupils can change at entry; other modes determine it from activity settings.

## Words and grid

- The question text provides the clue; use short-answer or single-answer multiple-choice questions. The first suitable full-credit answer is used. Prefer self-contained plain-text clues.
- Answers require 3–16 Greek or 3–16 Latin letters after removing accents, diaereses, spaces, hyphens and apostrophes. Final sigma becomes Σ. Numbers and wildcard characters are excluded. A word and its reverse count once.
- Select 1–8 words (default 4). Cooperative and SplitRelay need one eligible word per seat, SplitTeamRace one per member of the larger team. The setting is automatically raised to the minimum; insufficient material triggers a warning.
- Grids range from 8×8 to 16×16. Two directions permit right/down; three add down-right diagonals (default); eight permit all directions.
- Heuristic and IRT selection are supported. In shared rounds, the seat determining the grid rotates. New word/direction settings apply to new grids; the second ADuel player gets the original challenge grid.

## Scores and rounds

Select both endpoints in either order or drag across a word. A found word gives **+1** once. An incorrect line is recorded and allows retry without penalty. Confirm reveal using the eye icon; this gives 0 and is recorded as unsuccessful. Reveals count towards clue progress but not the found-word count.

**ADuel.** The first player can continue immediately after finishing. The oldest eligible completed attempt of another identity in the same activity/session is matched. The second player gets a clean grid. After both finish, each gets an extra point for each word found only by them. If they find 3 and 2 words with one shared, the result is 5–3. Equal scores draw. The last completed duel appears even after advancing.

**SplitRace and SplitTeamRace.** Most correct words wins; ties use server-recorded finish order. Reveal closes a clue for zero, and its solution appears after all finish. Odd seats 1/3/5/7 are team A, even 2/4/6/8 team B (five players means 3 versus 2).

**Cooperative and SplitTeamRace.** Members find or reveal only their assigned words. Assignments rotate each round and team score sums individual contributions.

**SplitRelay.** The active player chooses any unsolved word; success or confirmed reveal passes the turn. Incorrect selection keeps the same turn. The starting seat rotates each round.

When all complete their clues, Next round advances the whole station. Alone, ADuel and Split advance individually. Points accumulate until the session changes.

## Controls

| Action | Seat 1 | Seat 2 | Gamepad |
|---|---|---|---|
| Move | W A S D | Arrows | Stick or D-pad |
| Endpoint, confirm or next grid | Enter | Right Shift / Num Enter | A |
| Cancel | Esc / 0 | Num 0 | B |
| Previous/next clue | Q / E | U / O | LB / RB |
| Request reveal | R | P | X |

The top number row belongs to seat 1 and the keypad to seat 2 (8 up, 2 down, 4 left, 6 right, 1/3/7/9 diagonals, 5 select). Physical key positions also work on the Greek layout. With one seat, both sets work.

Other seats use mouse, touch or browser-recognised gamepads, one controller per seat. At entry, D-pad selects the avatar and Start begins play for the device. For 5–8 independent grids at width at least 940 px, each seat shows one clue at a time with navigation arrows; narrow screens stack the grids vertically.

## Progress and data

Seats use QuizSplit sessions. The server verifies device credentials, seat, grid, move version and clue/turn authorisation. Unsolved words arrive with clue and length. Resume with the same identity and seat. Withdrawn or replaced questions cause a new grid when eligible material exists.

PIN/GUID uses the parent visibility rules: visible course, section and activity, no group/availability restrictions, HTTPS outside loopback and no enforced login. Test ADuel with separate Moodle accounts or browser profiles with distinct GUIDs.

Settings backup and whole-activity deletion checks are supported. Participant-history transfer is supported only for disabled Alone activities using Moodle accounts and Heuristic or IRT. Grids and recorded progress are retained, with new keys. Valid question-version mapping and consistent scores/counters are required; incompatible history is rejected as a whole. Other modes, GUID and individual erasure remain outside this scope. Scores belong to seats in the session.

See the [validation record](../../docs/release_validation.md) for isolated PHPUnit/Behat testing.

## Citation

Please see [Citing Octopus Learning Games](../../README.md#citing-octopus-learning-games) for the relevant scholarly publications.
