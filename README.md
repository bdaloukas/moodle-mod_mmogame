# Octopus Learning Games for Moodle

**Component:** `mod_mmogame` · **Release:** `2027010205` · **Maturity:** Stable

Octopus Learning Games is a Moodle activity for game-based practice. Teachers
create educational games from their Moodle question banks, manage play and
review progress. Students can play individually or, where the selected mode
supports it, compete or cooperate on a shared screen.

## Games included

| Game | Activity | Question source |
| --- | --- | --- |
| [Anagram](type/anagram/README.md) | Rearrange letters to find a word | Short answer |
| [Crossword](type/crossword/README.md) | Complete a crossword using clues | Short answer |
| [Hangman](type/hangman/README.md) | Guess letters to discover a word | Short answer |
| [PWN](type/pwn/README.md) | Mental addition using falling number tiles | No question bank required |
| [Quiz](type/quiz/README.md) | Practise multiple-choice questions with feedback | Multiple choice |
| [Snakes](type/snakes/README.md) | Answer questions to move around a snakes-and-ladders board | Multiple choice, short answer, true/false |
| [Syllable](type/syllable/README.md) | Build words from syllables | Short answer, multiple choice |
| [WordSearch](type/wordsearch/README.md) | Find words in a letter grid | Short answer, multiple choice |

The independent Split mode supports up to nine players per device in Quiz,
Anagram, Crossword, PWN, Snakes, Syllable and WordSearch. Other modes retain
their specific seat limits; Hangman supports one or two players in Alone and
ADuel and one in Step. The avatar and palette chooser adapts to the number of
players and the available display area. The existing Quiz chooser is retained.

## Answer-specific feedback

In the activity settings, set **Show answer-specific feedback** to Yes
(default: Yes for new activities). Existing saved choices are preserved on
upgrade; activities created before the setting was introduced retain No. Edit the Moodle
question and enter the explanation in the feedback field of each incorrect
answer. Quiz and Snakes show only the submitted incorrect answer's
explanation; without an explanation the usual review remains unchanged.
Collaborative Quiz rounds expose feedback after agreement, and ArgueGraph
after the relevant review barrier. Split uses a server-confirmed seat-specific
submission before showing feedback. Snakes supports native short-answer
matching online; offline practice supports choice explanations only.
Feedback is rendered as plain text, not embedded media. The activity
setting is included in backups and old backups default to No.

## Requirements and installation

- Previous release 2026122706 (Alpha) passed the required GitHub CI checks in
  eleven tested Moodle 4.5–5.3 / PHP 8.1–8.4 / database combinations
  using MariaDB 11.4 and PostgreSQL 17. The full CI matrix must be rerun for
  the current release before public deployment. The minimum declared Moodle version
  is 4.5. See the [exact compatibility matrix](docs/release_validation.md).
  Not every PHP version is supported by every Moodle branch.
  Moodle 5.0 is included only as a historical compatibility check; use
  a maintained Moodle release for new deployments.
- Moodle 4.5 uses shared course and ancestor question-bank contexts; Moodle
  5.x uses shared question-bank activities. Both require the operator to have
  permission to view and use all questions in the configured pool.
- On Moodle 4.5, activity backup is refused if a nonselected ancestor category
  contains questions, because core backup serialises all entries of included
  categories. Select that category only if intended, or reorganise the bank.
  This prevents silent export of unrelated questions.
- The eight game-type subplugins are included in this single archive. No
  separate download, Node.js or client-side build is required to install it.
  Use the Moodle installation ZIP, not the GitHub repository snapshot (which
  has the repository contents at its root and includes the Actions workflow).
  After all CI jobs pass, the GitHub Actions **Package Moodle installation ZIP**
  job publishes a verified installation archive from the tested commit. Download
  that artifact and extract the inner Moodle ZIP, or attach it to a GitHub Release.
- Back up the website and its data before an upgrade. Install the ZIP using
  **Site administration → Plugins → Install plugins**, or extract the single
  `mmogame/` directory into `mod/` on Moodle 4.5/5.0 or `public/mod/`
  on Moodle 5.1 and later, and complete the
  upgrade using **Site administration → Notifications**. Do not uninstall a
  previous live instance of the activity merely to upgrade its files.
- For an upgrade from 2026122602 or earlier, replace the module directory with the complete new package; do not merge files or leave the old PHP, AMD, asset or test helper paths in place. Keep the previous code backup outside the web root and never uninstall the activity to update its files. Existing direct ArgueGraph bookmarks need to be updated; the normal activity and gate links are unchanged.
- Purge Moodle caches after installation or upgrade. Reload the player page
  to pick up the current JavaScript and styles.
- Verify the upgrade in a staging installation with synthetic data before
  deploying to a live site. The test-only Contract Check subplugin is not
  included in this distribution.

## Getting started

1. Prepare a question bank category (not needed for PWN). Select appropriate
   question types and review each game's eligible answer formats.
2. Add **Octopus Learning Games** to a course. New activities default to
   **Quiz – Alone**. Select the game, mode, identity protocol and applicable
   options, then save.
3. Open the activity as a teacher and start play using its management page.
   Share the permitted player link. Students choose their avatar and colour
   palette and start the game.
4. Use the teacher management page to monitor progress and control the
   current period. Consult the specific game guide for scoring, controls and
   shared-screen roles.

Moodle-account admission is recommended for attributable participation.
GUID/PIN entry must comply with the site's login policy and the activity's
visibility, group and availability rules. Non-loopback GUID entry requires
HTTPS and a valid positive PIN. A site with forced login must use an allowed
authenticated admission method instead of bypassing its policy. Shared
station seats do not automatically identify individual pupils.

## Data handling and release status

2027010205 adds bilingual game guides and scholarly citations, and addresses the language-string ordering and ESLint warnings reported by GitHub Actions for 2027010204. MultiInput event handling is split into smaller equivalent functions; both AMD source and build are refreshed. Gameplay rules, all eight game-type version numbers and the MultiInput 1.4.0 Windows software remain unchanged. The companion archive has only a README update.

Settings-only Moodle backup/restore is supported across all eight types.
Participant backup/restore, Privacy API discovery, export and approved
erasure are intentionally limited to documented, validated configurations.
Unsupported or ambiguous scopes must not silently discard data. See the
[current validation and data handling scope](docs/release_validation.md)
and [architecture and contracts](docs/type_architecture.md) for precise
boundaries. Retain the original activity and backups until an upgrade or
restore has been verified.

Quiz Majority, Unanimity and ArgueGraph are normal selectable modes in
this release, with no collaboration development configuration required. See
[ArgueGraph technical notes](type/quiz/docs/arguegraph.md). The latest changes
still require native Moodle and public HTTPS deployment validation.
Collaborative GUID access requires at least a six-digit PIN, direct HTTPS (or
loopback HTTP), matching site authority, and no forwarded headers or configured
reverse/TLS proxy. Moodle account access remains available for Majority and
Unanimity. ArgueGraph uses GUID stations. Rate limits apply per peer and activity;
GUID voting permits up to 256 new stations per period. Do not bypass forced-login,
visibility, group or availability policies. Use fresh high-entropy PINs and protect
server logs containing entry URLs. For existing collaborative GUID activities
with shorter PINs, edit the activity and set a new PIN of at least six digits
before playing; the upgrade does not reset existing PINs or history. The
bounded file-based rate limiter requires one server or a shared filesystem
with reliable cross-worker file locking.

The previous 2026122701 native regression on Moodle 5.3.2+ passed all 437
PHPUnit tests (33,157 assertions), all 48 Node checks and Moodle-CS
with no reported errors or warnings. The main Behat run passed 75 of
78 scenarios; the three interrupted by a Windows file-cache rename
failure passed separately in the Anagram smoke run and the two
targeted ArgueGraph and PWN retries. All 78 distinct Behat scenarios
therefore passed at least once on the same build. This is not a claim
of a single uninterrupted 78/78 run. The manual acceptance and media
permission checks remain pending.
The subsequent 2026122704 GitHub Actions run confirmed native functional
compatibility with the tested Moodle 4.5–5.3 combinations (4,829 PHPUnit and
858 Behat executions passed), plus 48 Node and 58 browser-layout checks.
The 2026122705 GitHub Actions run again passed all eleven native functional
jobs (4,829 PHPUnit tests, 365,068 assertions, 858 Behat scenarios and
10,043 steps), 52 Node and 58 browser-layout checks. ESLint, Stylelint,
Gherkin and Moodle-CS reported no findings. The only required CI failures
were stale AMD builds and a Moodlecheck 1.3.2 attribute-parser false positive.
For 2026122706, the official Moodle Grunt toolchains for 4.5, 5.2 and 5.3
produced identical AMD builds and maps; 5.0 and 5.1 use the same locked AMD
toolchain as 4.5. Local Node and Chromium tests passed 52/52 and 58/58.
The separate GitHub workflow includes a narrowly scoped checker parser
correction; the actual SensitiveParameter attribute remains intact.
Native Moodle revalidation of 2026122706 completed in
[GitHub Actions run 140906414346](https://github.com/bdaloukas/moodle-mod_mmogame/actions/runs/140906414346):
all eleven Moodle jobs and the separate JavaScript/browser job passed
their required checks. PHPMD is advisory (845 findings per Moodle job).
For 2027010204, the developer reported successful operation of the preceding
2027010203 MultiInput release on the tested Windows workstation. This stable
promotion changes release metadata and documentation, not the tested runtime
code or bundled MultiInput 1.4.0. All eight game-type version numbers and
dependencies are retained. Local checks on the stable package passed: 353 PHP files, complete Moodle-CS,
66 Node cases, 58 Chromium gate cases and four MultiInput integration runs.
The GitHub workflow includes a Windows compilation and native self-test job;
the 2027010204 full matrix completed with all functional tests passing, but
strict language-order and AMD lint warnings failed the Moodle jobs. See the
validation record for details. The corrected 2027010205 commit must pass CI. Wider
manual acceptance and asset redistribution permissions remain outstanding.
These checks are evidence of regression coverage,
not a blanket guarantee of security, accessibility, compatibility or GDPR
compliance. See the [validation record](docs/release_validation.md) and
[manual acceptance checklist (Greek)](docs/manual_acceptance_el.md).

### IRT reporting

The Quiz activity IRT report covers the current period of Alone, ADuel or
Split using a Moodle question bank. Filters narrow that scope; group
activities require access to all groups. Recalculation requires the manage
capability and a valid session key, and runs in a delegated transaction.
Item and person results are separate views. If historical and current
person-results tables coexist after an upgrade, neither is automatically
deleted or merged; review their contents before production use.

## Citing Octopus Learning Games

If you use Octopus Learning Games in your research or refer to the software in a scholarly publication, please cite one or both of the following studies, as relevant to the focus of your work. Your citations help support the continued development of the software and its associated educational research.

- Daloukas, V., Karatrantou, A., Koutromanos, G., & Panagiotakopoulos, C. (2026). Practice package design in computer-assisted learning: Intrinsic interest and delayed retention. *International Journal on Integrating Technology in Education, 15*(3), 15–28. [https://doi.org/10.5121/ijite.2026.15302](https://doi.org/10.5121/ijite.2026.15302)
- Daloukas, V., Karatrantou, A., Koutromanos, G., & Panagiotakopoulos, C. (2026). Sharing screens during individualised digital game-based practice: Delayed performance and pupil experience in primary classrooms. *International Journal on Integrating Technology in Education, 15*(4), 1–18. [https://doi.org/10.5121/ijite.2026.15401](https://doi.org/10.5121/ijite.2026.15401)

The [citation metadata](CITATION.cff) provides a preferred citation for the shared-screen study; choose the study or studies most relevant to your research. Citation is encouraged, not a condition of the software licence.

## Licensing and credits

Copyright (C) Vasilis Daloukas, 2024–2026
([author profile](https://scholar.google.com/citations?user=jFFbeLsAAAAJ)).
Code is released under the GNU General Public License, version 3 or later;
see [LICENSE](LICENSE). Contributions and ideas from Moodle and other Moodle
modules are acknowledged in the source files.

See [media credits and licence review](docs/media_credits.md) for the visual
and audio assets. The existing Greek and English language packs are retained.

See [CHANGES.md](CHANGES.md) for recent release history.

## Optional Windows multi-input

See [independent local input](docs/multiinput.md) for optional multi-mouse and multi-keyboard support with the Windows companion bundled in this release. The tested configuration was reported working by the developer; validate any additional hardware and browser configuration locally. Download it from a supported game page or the Octopus Learning Games administration settings.
