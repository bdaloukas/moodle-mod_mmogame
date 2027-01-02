# Hangman

**English** | [Ελληνικά](README.el.md)

Included in Octopus Learning Games **2027010205** (Stable), Hangman subplugin version **2027010202**, targeting Moodle 4.5–5.3; see the parent validation record for prior and pending CI checks.
Install the full activity module using the [parent installation guide](../../README.md).
Hangman supports one or two seats in Alone and ADuel and one in Step.
The expanded full-width chooser supports the existing seat limits.

## Creating an activity

1. Choose a question bank category with ready short-answer questions. Each clue is the question text. Hangman takes a suitable full-credit literal Greek or English answer. Wildcards, numbers, mixed alphabets and duplicate words are excluded. The common form counts candidate questions. The teacher page gives the playable word count.
2. Select a Hangman mode, choose Moodle accounts or GUID with a positive PIN, enable the activity and save. Check the selection in new activities. Existing activities keep their stored type and mode.
3. On the teacher page, start the game. For a public GUID link, the parent requires an eligible visible activity, section and course, no enforced site login, no access restrictions or group mode and HTTPS outside loopback testing. Moodle accounts use the usual login and play permission.
4. Create a separate activity to change the mode or identity policy after play has begun. This prevents existing attempts or pairs from being reinterpreted under a new mode.

| Mode | Seats per device | Behaviour |
|---|---:|---|
| Alone / Split | 1 or 2 | Players choose their seat count at entry and play independently. Lowercase targets the left side, uppercase the right. Each side also has its own on-screen keyboard. |
| ADuel | 1 or 2 | Four distinct words per duel. A later opponent plays the same sequence. The two seats of a device cannot be paired against each other. |
| Step | 1 | The teacher starts, reveals and advances the shared word. A player who loses sees the answer after the teacher closes the round. |

A solved word scores six minus the number of incorrect letters. Six errors score zero. The higher ADuel word score receives two extra points. Ties receive no bonus. In split mode Enter advances the left seat and Shift+Enter or keypad Enter advances the right seat. The existing external keyboard bridge can send `mmogame:input` events. The browser does not distinguish physical keyboards on its own.

## Data handling and verification

For the supported backup, restore, Privacy API and deletion configurations,
see the [current release validation](../../docs/release_validation.md).
Do not assume individual attribution to pupils sharing a device. Native
Hangman regression coverage is part of the complete validated PHPUnit and
Behat suites. Use the dedicated test environment described in that document.

## Citation

Please see [Citing Octopus Learning Games](../../README.md#citing-octopus-learning-games) for the relevant scholarly publications.
