# Crossword

**English** | [Ελληνικά](README.el.md)

> Included in Octopus Learning Games **2027010205** (Stable), subplugin version **2027010202**, targeting Moodle 4.5–5.3. See the [installation guide](../../README.md) and [validation record](../../docs/release_validation.md) for installation, upgrades, backup, Privacy API and acceptance limits.

## Choose a mode

| Mode | Players | Objective and progression |
|---|---|---|
| Alone | 1 per device | Each player solves a personal crossword and decides when to start the next. |
| ADuel | 2 identities, 1 per device | Opponents solve the same grid at different times. Each word solved by only one opponent gives that opponent an extra point. |
| SplitRace | 2–8 on one screen | Identical grids start together. Most solved words wins; ties are broken by finishing order. |
| Cooperative | 2 on one screen | One shared grid: the first player solves across clues, the second down clues. Their contributions are added together. |
| Split | 1–9 on one screen | Independent grids and individual pace. |

## First activity

1. Create a Moodle question-bank category. For a quick trial, import the 16 Greek questions in [crossword_el.gift.txt](docs/crossword_el.gift.txt) using GIFT format.
2. Add Octopus Learning Games, select Crossword and a mode, the category, Moodle-account or GUID access, Heuristic or IRT selection and the target number of words per grid (default 4).
3. In SplitRace set the players per device. In Split set an initial number that pupils can change at entry. Other modes determine it automatically. Enable and save the activity.
4. Check the eligible word count on the teacher page, open the player link and start play. Players select colours and a distinct avatar for each seat.
5. Waiting pauses submissions; show results displays scores; in progress resumes the same period. Player screens update automatically.
6. Next period records scores, grids and statistics separately; previous period restores its saved state. After play begins, create a new activity to change mode, admission policy or SplitRace seat count.

## Rules and scoring

Each correctly solved word awards **one point**, once per grid. A wrong answer allows a retry. Confirming reveal fills the word without awarding a point. Crossing letters already known are locked. A round ends when every word is solved or revealed.

### ADuel

Use separate Moodle accounts or browser profiles for GUID identities. The first player completes a grid. The next eligible opponent receives the oldest compatible completed challenge from the same period, with identical cells and clues. The first player's answers remain hidden. If there is no completed challenge, a new one is created.

After both finish, bonuses are calculated once. For example, when both solve one common word, the first also solves two and the second one, the final score is **5–3**. The first can play another grid while waiting; the last result and overall score update even after moving on.

### SplitRace

All seats start simultaneously with independent copies. The server's receipt order for the last submission determines finishing order. A finished grid's letters are hidden until everyone finishes. The final round rank is displayed and any player can start the next round for everyone. Round rank differs from period ranking. Neighbouring screens remain visible during play.

### Cooperative

Players type simultaneously in separate input fields on one grid. A crossing shows both proposed letters if they differ until one word is locked. Players check or reveal only their assigned direction. The first to finish waits for the partner. Each word counts once towards the shared score; the teacher sees contributions from each direction and the period total.

## Clues and solutions

- Use short-answer questions (`shortanswer`). The question text becomes a plain-text clue (up to 1,000 characters); images and HTML formatting are omitted.
- Set one clear 100%-credit solution. If there are multiple full-credit answers, the first eligible distinct answer by answer ID is selected; each clue has a single grid solution.
- Solutions contain 2–15 Greek or Latin A–Z letters. Case, accents, diaereses, spaces, hyphens and apostrophes are ignored. Numbers, wildcard characters and mixed alphabets are rejected.
- At least two distinct intersecting solutions are needed. The target is 2–8 words, maximum grid 15 × 15 cells. Fewer words may be used if the available solutions do not fit.

## Controls

Select a word in the grid or use the clue arrows. A second click on an intersection switches direction in individual grids. Click the clue to enlarge it, complete letters and select Check. Each seat has a touch keyboard; with one player all keys operate that seat.

| Two-player action | Player 1 | Player 2 |
|---|---|---|
| Letters | Lowercase | Uppercase |
| Clue number | Top number row | Numeric keypad |
| Change clue | Arrows | Shift + arrows |
| Delete | Backspace | Shift + Backspace |
| Check or next grid | Enter | Shift + Enter or keypad Enter |

With more than two players, the physical keyboard controls the last clicked seat. Gamepads are mapped to seats in browser detection order.

| Standard gamepad | Action |
|---|---|
| D-pad / left stick | Select avatar or letter |
| Start | Start for the screen |
| A / B | Enter / delete letter |
| X | Check |
| Y, then Y | Confirm reveal |
| LB / RB | Previous / next clue |
| A after completion | Next grid |

## Progress and storage

- Adaptive selection uses only the first completed submission per word. Reveal before a check counts as failure. A later correction earns the game point without a second IRT observation. In Cooperative, the assigned direction's seat is recorded.
- The server checks the seat, period and grid version, storing layout, results, errors and scores. Unsubmitted typed letters are lost on refresh.
- Resume with the same identity and seat; for GUID use the same browser and its stored data. An avatar is a visual identifier, not personal identification. Start a new period before changing pupils on a shared computer.
- If a grid question is changed or removed, refresh creates a new grid from available words and preserves earned points. SplitRace and Cooperative update all seats together.
- Settings-only backup is supported; restore creates a disabled activity with a new PIN. Participant history is transferred only in explicitly supported configurations described in the validation record. Shared seats do not automatically identify individuals for export or erasure.

Use the corresponding PHPUnit/Behat suites in the isolated test environment described in the [validation record](../../docs/release_validation.md).

## Citation

Please see [Citing Octopus Learning Games](../../README.md#citing-octopus-learning-games) for the relevant scholarly publications.
