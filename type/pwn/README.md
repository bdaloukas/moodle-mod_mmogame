# PWN — mental addition

**English** | [Ελληνικά](README.el.md)

> Included in Octopus Learning Games **2027010205** (Stable), subplugin version **2027010202**, targeting Moodle 4.5–5.3. See the [installation guide](../../README.md) and [validation record](../../docs/release_validation.md).

PWN practises mental addition. Select one of nine columns for the falling number. If consecutive numbers from the column's top sum to the target, those tiles disappear; each removed tile earns one point.

With target 9, a column containing 8, 2, 3 from bottom to top loses 2, 3, 4 when you drop 4: three points, with 8 remaining. A single 9 earns one point. If the column is already at maximum height, dropping into it ends the board before checking the sum.

## First classroom trial

1. Add Octopus Learning Games and select PWN – Step. The form automatically selects no question bank. Enable the activity and use Moodle accounts for the first trial.
2. Keep target 9 and select the fixed PWN 2025 sequence. Save and start from the teacher page.
3. Open the game, choose an avatar and play. The first number is 2. Drop it into column 4. On the next 7, select Help; column 4 is highlighted. Drop there to remove both tiles and score 2.
4. Try Split for two pupils on one computer, SplitRace for synchronised pace and identical numbers, or Majority for three pupils discussing on one screen.
5. The teacher can pause, resume, show results or move to another session. Refresh the teacher page for totals. Players check state about every four seconds and on each move.

## Modes

Seats refer to one device and a shared station. ADuel and ClassChallenge use distinct identities in the same activity and session.

| Mode | Seats | Rule |
|---|---:|---|
| ADuel | 1 | Asynchronous opponents use the same sequence from a completed round; tied scores favour the player who avoided overflow, otherwise a draw. |
| Alone | 1 | Classic automatic drop until overflow or move limit. |
| ClassChallenge | 1 | Common class sequence; one attempt per identity and session, restored on refresh. |
| Cooperative | 2–8 | Separate boards, shared objective. Each member receives the total points; active boards continue. |
| Majority | 2–8 | A column needs more than half the votes. Vote again on a deadlock; two seats require both votes. |
| Marathon | 1 | Every fifth move reduces drop time by 0.2 s, down to 0.8 s. |
| Puzzle | 1 | Clear five initial stacks in exactly five placements; every starting layout has a solution. |
| Split | 1–9 | Independent boards, drop times and restarts. Seat count can be chosen at entry. |
| SplitCoop | 2–4 | Shared board, separate regions. Each player places a tile; regions rotate and preview follows the player. |
| SplitRace | 2–8 | Same sequence on separate boards; all finish the current move before the result is assessed. |
| SplitRelay | 2–8 | One team board; the active player rotates after every number. |
| SplitSurvival | 2–8 | Increasing speed; last active player wins, with score deciding simultaneous eliminations. |
| SplitTeamRace | 4–8 | Odd seats form team A, even seats team B. One rotating member per team plays each move; teams get identical numbers. |
| Sprint | 1 | Reach the target with the fewest moves; best successful result in a session is saved. |
| Step | 1 | No time pressure; help highlights every immediately scoring column. |
| Unanimity | 2–8 | Every seat must choose the same column; disagreement prompts a new vote without charging a move. |

## Controls and settings

- Click or touch a column and select Drop. Side arrows move the tile one column; dashed outlines show landing position. During voting each seat uses its own arrows and confirms with Vote.
- Player 1 uses A, D, S or the top number row; player 2 uses left, right, down or the numeric keypad. Both sets work in solo play. Relay keys follow the active player and team race keys the corresponding team.
- For more than two seats use mouse, touch or gamepads. With a gamepad use the stick/D-pad, A or down to drop and Start to begin. Two seats per controller use its two sticks and top side buttons; mapping depends on device and browser Gamepad API support.
- Defaults: target 9, height 10, time 3 seconds per empty column, random sequence, hidden preview. Targets 5–20, heights 6/8/10/12, times 1.5–9 seconds are selectable. Values range from 1 to the smaller of 9 and target.
- Automatic ADuel and ClassChallenge length is 30 moves. Puzzle always has five. Marathon and SplitSurvival continue until elimination. Other modes may use a limit. Default point target where used is 20.
- Majority, Puzzle, Step and Unanimity wait for a choice. Shared-screen voting is not secret; submitted choices are hidden, and column vote counts appear at the end.

Data from the previous standalone PWN is not automatically migrated. See [validation and data handling](../../docs/release_validation.md) for supported transfer procedures and isolated PHPUnit/Behat tests.

## Citation

Please see [Citing Octopus Learning Games](../../README.md#citing-octopus-learning-games) for the relevant scholarly publications.
