# Anagram

**English** | [Ελληνικά](README.el.md)

> Included in Octopus Learning Games **2027010205** (Stable), subplugin version **2027010202**, targeting Moodle 4.5–5.3. See the [installation guide](../../README.md) and [validation record](../../docs/release_validation.md) for installation, upgrade, backup, Privacy API and acceptance limits.

## Create a game

1. Create a Moodle short-answer question. For example, use the clue “What fruit grows on an apple tree?” with “apple” as a 100%-credit answer. Optionally add a hint to the general feedback; the player can read it before answering.
2. Add Octopus Learning Games, select the category and mode. Subcategories can be included; other question types in mixed categories are ignored.
3. Choose Moodle accounts or PIN admission and enable the activity. PIN follows the parent's access restrictions, including enforced site login. Create a new activity to change mode after the first player registration so data remain separate.
4. Save and start on the teacher page. Players open the activity or game link, select avatars and colours and start. In Split, Split Race, Split Coop, Split Relay, Unanimity, Majority and Split Team Race they also choose the number of seats.

## Choose a mode

| Mode | What happens after an answer |
|---|---|
| Alone (`anagram-alone`) | One pupil. Retry the same word after an error; after a correct answer or skip, select a new question using the activity's Heuristic or IRT method. |
| ADuel (`anagram-aduel`) | Two pupils at different times in separate sessions, one answer per word of the shared round. |
| Split (`anagram-split`) | 1–9 on one device; independent rounds of up to four words, scores and progress. Errors allow retry. |
| Split Race (`anagram-splitrace`) | 2–8 simultaneous competitors on one device, same clue and starting scrambled letters, one attempt per player per word. |
| Split Coop (`anagram-splitcoop`) | 2–8 share one word, screen and score. Each places only their own letters. |
| Split Relay (`anagram-splitrelay`) | 2–8 take turns with the full letters; the team receives one point when anyone finds the solution. |
| Unanimity (`anagram-unanimity`) | 2–8 propose words individually, discuss disagreements and repeat voting until everyone agrees. |
| Majority (`anagram-majority`) | 2–8 vote; a word or pass becomes the team decision when it receives more than half the votes. |
| Split Team Race (`anagram-splitteamrace`) | Two teams, 4–8 players total, solve the same word on one screen. Each controls only their assigned letters. |

## Split Team Race

1. Create Anagram – Split Team Race with a short-answer category and start on the teacher page.
2. Select 4–8 players per computer. Odd-numbered seats form team A, even-numbered seats team B. Each team sees its own answer sequence beside its score.
3. Both teams receive the same clue and full set of scrambled letters. Members place letters belonging to their seats in the correct order. Before the final letter, each can undo their own last letter.
4. The last letter submits the team's answer. To pass, every member of that team must vote to skip; votes can be withdrawn. Placing or undoing a letter cancels pending skip votes only for the team making the move.
5. On answer or pass, the finished team locks and its word is hidden; the other team continues. Moves before submission are visible on the shared display.
6. After both teams finish, the solution, answers, round points and totals appear. Select Next word to continue.

| Players | Team A seats | Team B seats | Minimum letters |
|---|---|---|---:|
| 4 | 1, 3 | 2, 4 | 2 |
| 5 | 1, 3, 5 | 2, 4 | 3 |
| 6 | 1, 3, 5 | 2, 4, 6 | 3 |
| 7 | 1, 3, 5, 7 | 2, 4, 6 | 4 |
| 8 | 1, 3, 5, 7 | 2, 4, 6, 8 | 4 |

Each member receives at least one real letter. Spaces and punctuation are distributed after letters. The seat getting the first letter rotates from word to word in each team. For equal teams choose 4, 6 or 8 players; landscape display is recommended.

### Scoring and example

| Team result | Points |
|---|---:|
| First or only correct answer | 2 |
| Second correct answer | 1 |
| Both correct in the same station request | 2 each |
| Wrong answer or pass | 0 |

For a clue asking for a pedal-powered two-wheel vehicle, if A submits the correct word first and B later, the score becomes 2–1. If A is wrong next and B correct, B earns 2 and leads 3–2. Priority depends on server request arrival; order within the same request confers no advantage.

### Storage and teacher report

- The server verifies session, seat, attempt key, revision and tile ownership. A request containing an invalid move is rejected in its entirety. Each team has separate letter sequences and skip votes.
- Refresh restores accepted moves, even when only one team has finished. Finish the current word before changing seat count. Scores belong to team A or B in that station and period; start a new period to reset.
- The teacher sees completed words solved by at least one team. A word solved by both counts once; individual marks, correctness and IRT fields stay empty. Moodle backup transfers settings without team attempts.

## Majority

1. Create Anagram – Majority and select a short-answer category; start on the teacher page.
2. Choose 2–8 players on one computer. Each seat receives its own copy of the same scrambled letters. The display shows the number of matching votes required and proposals submitted.
3. Each player forms a word or passes. The last letter submits the proposal. The completed vote is hidden until all vote, including when a majority has already been reached. Other pupils may see the placement of letters during play.
4. If no option exceeds half, proposals appear without correctness feedback. Discuss and vote again on the same word; each can keep the previous choice, form another word or pass.
5. When a majority is achieved, the decision, supporting vote count and solution appear. Correct decision gives the team **1 point**; wrong or pass gives 0. Select Next word.

| Players | Matching votes required |
|---|---:|
| 2 or 3 | 2 |
| 4 or 5 | 3 |
| 6 or 7 | 4 |
| 8 | 5 |

Two players require agreement from both. With three or more, a decision can occur despite disagreement; the absolute-majority rule also applies to a pass.

**Four-player example.** The Greek clue “Ήθελα να βγω, ___ έβρεχε” (I wanted to go out, ___ it was raining) requires “αλλά” (but), not “άλλα” (other things). Two votes for “αλλά”, one for “άλλα” and one pass do not suffice. If the second vote is 3–1 for “αλλά”, the team earns one point. Unanimity would require another ballot.

### Controls and records in Majority

- Controls, word comparison and recovery of pending votes are the same as Unanimity. A new period starts a new team score.
- The server computes the threshold and compares formed words rather than tile IDs; identical tiles are interchangeable. Accents remain significant, and different accepted words are distinct proposals.
- Each completed word counts once in the teacher report. The joint decision and supporting vote count remain; individual proposals are removed and individual marks remain empty.

## Unanimity

1. Create Anagram – Unanimity with a short-answer question category and start play.
2. Choose 2–8 players on one computer. All see the same clue and letter arrangement. Each controls a full copy and can use the hint.
3. The final letter submits a proposal; Pass proposes skipping. The proposal locks and is hidden until all have voted. During letter placement the shared screen shows progress.
4. If proposals differ, each seat shows its previous vote. Discuss and vote again. Keep my choice repeats a word, or produce another word or pass. The preceding ballot remains visible until all vote anew. Repeat as needed.
5. Once everyone agrees, the solution and result appear. Correct joint word earns one team point; incorrect joint word or unanimous pass earns zero. Select Next word.

**Example.** For the Greek clue asking which fruit grows on an apple tree, two pupils submit “μήλο” and the third “λομή”. All three proposals appear without correctness feedback. In the next ballot two keep their choices and the third forms “μήλο”. One team point is earned; the teacher sees one solved word out of one completed.

### Controls and records in Unanimity

- Touch, mouse and gamepads work for each seat. On a controller, arrows select a letter, A places it, B undoes, X repeats the previous word and Y passes. Start or Enter advances after the result.
- The server compares words according to the question's case-sensitivity setting. Swapping identical tiles does not change agreement. Even if two different words are accepted, all must agree on one.
- Refresh restores seat count, saved votes, the last completed disagreement ballot and team score. Partial placements are local until submission.
- Each ballot has its own submission keys. When the word closes, the common answer, result and ballot count remain; individual proposals are removed from word state. Scoring is by station and period, with no individual marks or IRT updates.

## Split Relay

1. Create Anagram – Split Relay with a short-answer category and start play.
2. Each team uses one device with a separate PIN session or Moodle account. Choose 2–8 seats and avatars; arrow, colour and number show whose turn it is.
3. The active player has the full letter set, can reorder, request help or pass. The final letter submits automatically. An incorrect word or pass transfers the same clue and original shuffled tiles to the next player without revealing the solution. Each seat has one attempt per word.
4. A correct answer earns one team point, even on the last attempt. If everyone fails, reveal for zero. The next player selects Next word; the turn order is circular.
5. Reconnecting restores active seat, submitted attempts, initial arrangement and group score. Unsubmitted placements are cleared by refresh. The original seat count is restored while a word is open; after finishing, changing seats starts from seat 1 and preserves the station score.

Example: three players receive the apple-tree clue. First forms “λομή”, second finds “μήλο” with the same scrambled letters. One team point is awarded, then the third begins the next word.

### Relay controls and records

- The common keyboard controls the active seat: letters, 1–9, arrows/Enter, Backspace to undo, Esc to pass; Enter after results. Touch/mouse also work.
- Standard gamepad: directions and A to select, B undo, Y pass. After a word closes, the next player's controller advances with Start or A.
- The server verifies seat and attempt key. Seats are not proof of which physical pupil holds the controller or operates the keyboard.
- Less-frequent station questions are preferred; immediate repetition is avoided if possible. Even a word with only two distinct letters can be played by eight pupils.
- The teacher sees solved/completed words, each counted once. Scores belong to station and period, with no individual grades or IRT updates. A new period starts from seat 1 at zero.

## Split Coop

1. Create Anagram – Split Coop. Each team uses its own device with a distinct PIN session or Moodle account. After the teacher starts, choose 2–8 seats and one avatar per seat.
2. All see one clue and common answer slots. For example, the Greek solution ΘΑΛΑΣΣΑ (sea) may give one pupil Σ, Α, Θ, Α and another Λ, Σ, Α. They place their own tiles in the required order, without mandatory alternation.
3. Each seat controls only its own tiles. The number and colour of placed letters identify their source seat. Undo removes the last letter from that seat and preserves the order of other letters.
4. The game checks automatically. Correct gives one team point; incorrect returns all tiles to their owners for retry without penalty or revealing the solution. A skip vote remains until withdrawn or someone changes the word. Unanimous skip reveals for zero. Select Next word.
5. Resume accepted moves using the same station identity. An open word requires the original seat count. Changing size after completion preserves station points. Use a new period or different session for a fresh group score.

### Word selection and records

- At least one real letter is needed per player; spaces, digits and punctuation do not count towards the minimum. For eight players, “ποδήλατο” (bicycle) is an example of a suitable Greek answer. If material is insufficient, reduce seats or add longer words.
- Tile counts differ by at most one; the first recipient rotates. Less-frequent questions in the period are preferred for the station, excluding the previous question if alternatives exist.
- Shared scoring applies regardless of the activity's Heuristic/IRT setting. Individual correctness, marks and IRT parameters remain empty. Teachers see solved/completed words for groups, counting each completed word once regardless of seat count.
- The server verifies session, seat, attempt key, revision and tile ownership on every update. The game distinguishes seats but does not individually identify the person operating them.

### Split Coop controls

| Action | Keyboard | Standard controller |
|---|---|---|
| Select tile | 1–9 top row for seat 1; numeric keypad 1–9 for seat 2 | Arrows/stick + A |
| Undo | 0 on corresponding row, or Backspace on active seat | B |
| Vote or withdraw | Tab and Enter on seat button | Y |
| Continue after result | Enter | Start or A |

Touch and mouse work in all seats. Letter keys and arrows/Enter apply to the active seat. Open Help below the clue for general feedback.

## Split Race

1. Create Anagram – Split Race and share the link. Each group uses one device, 2–8 players and a separate PIN session or Moodle account.
2. All start with identical shuffled tiles. Each can reshuffle and correct until placing the last letter, which submits automatically, or select Skip.
3. Submission locks the seat and hides its word. The display shows the submitted count. Solution, points and progress appear only after everyone answers or skips.
4. The first correct answer earns 2 points. If initial correct answers arrive in the same request, each receives 2; later correct answers earn 1. Errors/skips get 0. Rank uses accumulated points among seats on the shared screen.
5. Next word starts a new race. With at least two eligible questions, immediate repetition is avoided.

Refresh restores submissions and the last completed result. Finish the current word before changing seats; if someone leaves, skip their seat, then select players and choose the new count. Seat scores remain in the same period; for a fresh group score start a new period. Example: the first player is incorrect, the third correct first and the second correct later; points are 0, 1 and 2 for seats 1, 2 and 3.

## ADuel

- The first player solves up to four distinct questions. After completion the round is available to another player in the same activity and period. The player can start the next round without waiting.
- The second player gets identical words in the same order and the initial letter arrangement, may reshuffle locally, and cannot play against themself.
- Final-letter placement submits automatically; corrections are permitted before submission. An error/skip reveals the solution and advances; there is no time limit.
- Each word solved by both gives one point each. Solved exclusively gives two to the successful player; neither gets zero. The first player's extra point appears after the second player's corresponding answer.
- The second sees the opponent's score only for already answered words. The final result updates and the last completed duel appears in the next round.
- Test PIN with distinct browser profiles or devices; tabs in the same profile share identity. Use separate Moodle accounts when logged in.
- For example, A solves words 1, 2, 3 and B solves 2, 3, 4. A starts with three points; final score is 4–4.
- A changed or withdrawn question before matching prevents an old round being used for comparison. Teachers see completed duels and waiting challenges.

## Common rules

- Letters come from the first eligible 100%-credit answer. Other full-credit answers formed from the same letters are accepted. Question case sensitivity applies.
- Answers require at least one letter and two distinct characters, up to 100 characters after Unicode normalisation. Asterisk patterns, backslash, inequality symbols and control characters are excluded. Accents and repeated letters are preserved; space appears as ␣. Clues and hints are plain text.
- Select letters in order. In Split Coop and Split Team Race use the seat's Undo; otherwise click a placed letter to return it. The last letter submits automatically. Unanimity and Majority score only after all votes and a decision.
- In Alone and Split correct answers award one point. Wrong answers reshuffle the same word without penalty; skip reveals for zero.
- Points accumulate across repetitions. In the four individually scored modes, progress counts distinct questions with a correct latest answer. An error or skip can reduce the counter until the next correct answer.
- Refresh restores pending word and saved seat score. Split Coop and Split Team Race store accepted moves on the server; in other modes incomplete moves remain local until submitted.
- Teachers can pause, display results and change period; each period has separate progress.

## Controls

Use touch, mouse or keyboard. Clicking a panel selects the active seat; Backspace undoes; arrows and Enter navigate/select letters. In Split, Split Race, Split Coop, Split Team Race, Unanimity and Majority the top number row 1–9 belongs to the first seat and numeric keypad numbers to the second, when present. A compatible gamepad supports directional selection, select/undo, the top button for skip/pass/vote and Start to begin.

For verification, run corresponding PHPUnit/Behat suites in the separate environment described in the [validation record](../../docs/release_validation.md).

## Citation

Please see [Citing Octopus Learning Games](../../README.md#citing-octopus-learning-games) for the relevant scholarly publications.
