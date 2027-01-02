# Changes

## 2027010205 — 2 January 2027 (documentation and CI corrections)

- Add English and Greek README files for all eight game types. English is the default GitHub view; the original Greek guides retain their content. Add reciprocal language links and links to the central scholarly citations.
- Add a Citing Octopus Learning Games section and CITATION.cff, with both research publications and the shared-screen article as the preferred citation. Add the publications to the MultiInput documentation and the README inside the optional Windows download.
- Resolve the 2027010204 GitHub CI language-string ordering warnings by alphabetising the existing MultiInput strings without changing their values. Refactor native-event handling into smaller functions, remove the nested ternary and correct the comment; regenerate the matching AMD build and source map. No gameplay rules or protocol changes.
- Add a gated GitHub Actions packaging job that uploads the verified Moodle installation ZIP only after the eleven Moodle, JavaScript/browser and Windows companion jobs succeed.
- Increment only the main release version. All eight game-type version numbers, releases and dependencies remain unchanged. The MultiInput 1.4.0 archive contains a README-only change; the native host, browser extension and installer are byte-for-byte unchanged. No database or API changes.

## 2027010204 — 2 January 2027 (stable release preparation)

- Promote the main plugin and all bundled game types to `MATURITY_STABLE` after the developer reported successful MultiInput operation in 2027010203. The declaration is not a certification or a substitute for the full CI matrix.
- Increment only the root plugin version/release to 2027010204. The eight bundled game types retain their existing numeric versions, release labels and dependencies; only maturity metadata changes in their version.php files.
- Keep gameplay, schema, privacy logic, JavaScript builds, assets and the exact MultiInput Windows 1.4.0 archive unchanged. Existing companion installations and local assignments remain compatible.
- Refresh the README and release/acceptance documentation. Add a Windows GitHub Actions job to compile the packaged companion and run its native self-tests and status-protocol check without installing it. Retain the eleven Moodle configurations and JavaScript/browser job.
- Complete the renewed GitHub Actions matrix, site-specific acceptance and media redistribution review before wider public distribution.

## 2027010203 — 2 January 2027

- Add Load last assignment (MultiInput 1.4.0), restoring the last completed device-to-seat mapping for the current number of seats after Esc or page reload, without requiring repeated calibration.
- Use site-scoped device pseudonyms and a live native inventory instead of reusing ephemeral device numbers. Restore the input mode and explicit anonymous-touchpad opt-in; abort if a required identified device is missing or ambiguous.
- Store only local device pseudonyms and settings in the browser, never student, answer, activity or raw hardware identifiers; preserve manual capture activation. No new database fields, endpoints or browser permissions.
- Update only the main mod_mmogame component version; all game-type subplugin versions and dependencies remain unchanged.

## 2027010202 — 2 January 2027

- Bundle MultiInput 1.3.0: explicitly allow one merged anonymous pointing source (e.g., a Windows precision touchpad reported with zero device handle) alongside individually identified USB mice. Unidentified input is ignored by default.
- Confirm companion support before starting the opt-in touchpad session; preserve keyboard-only and ordinary multi-mouse behavior and the extension identity.

## 2027010201 — 2 January 2027

- Bundle MultiInput 1.2.0 with independent absolute and relative mouse report decoding, aggregate mouse-assignment diagnostic counts, and a Windows installer parser self-test.
- Rename the browser extension to Octopus Learning Games - MultiInput; keep its established extension identity, native host and installation folder.
- Keep the Moodle string-cache fix and existing keyboard routing.

## 2027010200 — 2 January 2027

- Register MultiInput translations via Moodle strings_for_js and pass only string identifiers and compact download configuration to the AMD initializer. Fix the developer-debugging 1024-byte argument warning on supported game pages.
- Preserve the bundled MultiInput 1.1.0 Windows companion and existing capture protocol.

## 2027010103

- Bundle the optional Windows MultiInput 1.1.0 source and installer archive with mmoGame.
- Offer local download on supported game pages and in administration settings; no extension is required for downloading.
- Check browser extension and native helper versions after manual extension activation, without starting input capture.
- Keep ordinary controls and previous compatible bridge available; installation and updates are manual.

## 2027010102 — 1 January 2027 (experimental multi-input candidate)

- Add an optional local multi-device adapter for individual Split panels and collaborative voting. Separate Windows companion and Chrome/Edge extension; no server or database changes.
- Assign independent mice and keyboards to existing seat positions; colored bounded cursors and per-seat keyboard routing. Stop on focus/pointer-lock loss or known device disconnect. Existing ordinary controls remain unchanged outside capture.
- Synchronize component versions. Native Windows compilation and physical-device acceptance remain pending. See [multi-input documentation](docs/multiinput.md).

## 2027010101 — 1 January 2027 (production-oriented collaboration candidate)

- Make Quiz Majority, Unanimity and ArgueGraph normal selectable modes without development configuration; remove collaboration flag checks and the old Split browser-test route.
- Require direct HTTPS outside loopback for GUID access, with matching host, no proxy-header trust, at least six-digit PIN, bounded peer and activity rate limits, and up to 256 GUID voting stations per period.
- Retain Moodle capabilities, forced-login, visibility, group, availability, station credential and teacher-command protections. No database or scoring change.
- Remove configuration-dependent test skips, update CI, language strings and documentation; retain Alpha maturity pending renewed native, browser and public deployment validation.

## 2026122706 — 27 December 2026 (CI-validated Alpha)

- Record the 2026122705 GitHub Actions functional results: 439 PHPUnit tests and 78 Behat scenarios passed in each of eleven environments, with 52 Node and 58 Chromium checks and no Moodle-CS, ESLint, Stylelint or Gherkin findings.
- Rebuild all five shared AMD modules and source maps using the official Moodle Grunt toolchain. Identical artifacts were produced by the Moodle 4.5, 5.2 and 5.3 toolchains; Moodle 5.0 and 5.1 share the 4.5 AMD configuration and dependency lock.
- Confirm the Moodlecheck 1.3.2 false positive by reproducing its token parsing. In the separate GitHub workflow only, correct the exact SensitiveParameter token sequence in that checker version; keep the strict PHPDoc check and all plugin PHPDoc and sensitive-parameter protection intact.
- Local validation: 52 Node checks, 58 Chromium checks, official Grunt including ESLint, Gherkin and Stylelint, and all five patched Moodlecheck rules on 351 PHP files passed. GitHub Actions revalidation completed: all 11 Moodle jobs (4,829 PHPUnit tests, 365,068 assertions, 858 Behat scenarios, 10,043 steps) and the separate job (52 Node checks, 58 Chromium checks) passed all required checks; PHPMD remained advisory (845 findings per job). [Run 140906414346](https://github.com/bdaloukas/moodle-mod_mmogame/actions/runs/140906414346). Manual acceptance and media permission checks remain pending.
- Synchronise all nine component versions; no gameplay source, database schema, scoring, privacy code or test source changes.

## 2026122705 — 27 December 2026 (compatibility candidate)

- Record the full 2026122704 functional compatibility matrix: 439 PHPUnit tests and 78 Behat scenarios passed in all eleven jobs.
- Add JSDoc, simplify complex collaborative rendering and polling functions, and handle a rejected asynchronous profile-load task without logging credentials.
- Fix shared Split avatar navigation: avoid a shadowed count variable which triggered a ReferenceError; add source/build regression for skipping occupied avatars and wraparound.
- Keep modern responsive CSS and required Bootstrap utility overrides unchanged; document precise per-line validator exceptions for older CSS grammar and intentional priority.
- Refresh the four affected AMD builds and source maps. Reuse the existing CI workflow; add collaborative rendering and local-input regression coverage to its existing Node scripts.
- Preserve the sensitive-parameter attribute and its existing correct PHPDoc; PHPDoc checker compatibility with attributes remains unresolved. No database or scoring change. Native PHP/Moodle, browser and official linter revalidation is pending.

## 2026122704 — 27 December 2026 (compatibility candidate)

- Support Moodle 4.5 in the asynchronous deletion test by removing only the already executed fixture task when the newer task-manager deletion method is unavailable.
- Use the existing deterministic local PHP 8.1 fallback in both exhaustive ArgueGraph matching tests; retain all 439 test cases.
- Keep the Hangman Play button visible within the vertically scrollable avatar/palette confirmation view. Make the native Behat click explicitly scroll and hit-test the control before clicking; do not use a synthetic click.
- Extend the Chromium layout test to press Play, verify a playable board and guess a letter using mocked Moodle AJAX responses, on source and build variants, including short viewports.
- No game-server logic, schema, JavaScript runtime or workflow changes. Native Moodle revalidation is pending; strict PHPDoc and Grunt findings remain.

## 2026122703 — 27 December 2026 (compatibility candidate)

- Make Quiz reset orphan cleanup portable across MariaDB and PostgreSQL, including null activity IDs. Extend ADuel regression coverage to verify removal of both kinds of orphan records and preservation of another activity's records.
- Exercise the native deletion/recycle-bin lifecycle on older Moodle branches via the legacy course API, retaining the synchronous and asynchronous round-trip assertions.
- Provide matching PHPUnit 9 docblock and PHPUnit 11 attribute coverage metadata on all 29 test classes; keep both Moodle-CS branch checks strict.
- Document the return value of the offline GUID erasure method without changing its sensitive-parameter protection. Remove one extra Gherkin blank line.
- Retain the Moodle 4.5 minimum and the unified component version. No schema or JavaScript changes. Native revalidation is pending.

## 2026122702 — 27 December 2026 (compatibility candidate)

- Declare Moodle 4.5 as the minimum on the activity and all eight game types. Native compatibility validation is pending.
- Select authorised legacy course/ancestor question banks on Moodle 4.5; preserve activity-bank access on Moodle 5.x.
- Adapt legacy backup category annotation and native restore mapping; fail closed if an unselected ancestor contains questions.
- Use version-aware test bank fixtures, portable PHPUnit assertions and explicit individual tests in place of PHPUnit 10+ TestWith attributes. Add two regression tests for bank discovery and legacy backup scope.
- No database schema, scoring, identity, game or JavaScript changes.

## 2026122701 — 27 December 2026

- Synchronise the consolidated privacy metadata inventory and expected count (218 fields) with the current provider and XMLDB.
- Fix the Snakes short-answer test fixture to update feedback by numeric answer ID rather than filtering a text column in Moodle DML.
- Address all 29 reported formatting errors and both language-order warnings; no changes to grading or game behaviour.
- Record native 2026122606 results and Behat environment blocker. Parent version 2026122701; Quiz and Snakes remain 2026122604.
- Document the completed 2026122701 automated regression: 437 PHPUnit tests (33,157 assertions), 48 Node checks, zero Moodle-CS findings and all 78 distinct Behat scenarios passed across the full run, smoke run and targeted retries. No executable files changed in the documentation-only package.

## 2026122606 — 26 December 2026

- Reformat two assertions in the ArgueGraph integration test to address the six Moodle-CS findings reported for 2026122603. No change to assertion logic, gameplay, database schema or saved preferences.
- Record the 2026122603 native regression evidence (433 PHPUnit tests passed; 77 of 78 Behat scenarios passed; one file-cache access failure before the Anagram scenario).
- Parent version 2026122606; Quiz and Snakes remain 2026122604. Native validation of the current candidate is pending.

## 2026122605 — 26 December 2026

- Default answer-specific feedback to Yes for new activities, both in the form and the database.
- Change only the database field default on upgrade; preserve stored settings and the No fallback for legacy backups and activities predating 2026122604.
- Extend the existing settings backup regression check to verify the new default, explicit opt-out and legacy fallback.
- Parent version 2026122605; Quiz and Snakes remain 2026122604. Native Moodle validation pending.

## 2026122604 — 26 December 2026

- Use Octopus Learning Games as the Moodle display name in English and Greek; keep mod_mmogame, data, URLs and icon unchanged.
- Add opt-in, per-activity answer-specific feedback (default off) and preserve it in settings backups. Upgrade adds one configuration field.
- Show the exact selected wrong answer explanation in Quiz and Snakes, with mode-specific review barriers; native Snakes short-answer matching online. Split sends a seat-specific ordered feedback flush and does not grade replays twice. Offline Snakes supports choice feedback.
- Extend collaborative and ArgueGraph practice/final review. Use plain text, no embedded content. Add four PHPUnit tests and six Node checks; native Moodle validation pending. Parent, Quiz and Snakes version 2026122604.

## 2026122603 — 26 December 2026

- Complete Quiz presentation ownership: move the ArgueGraph AMD source/build, report renderer and four Quiz aid SVGs into the Quiz subplugin. Update AMD ID, class namespace, URLs and both affected source maps.
- Extract ArgueGraph-only report and player CSS to the Quiz stylesheet, retaining the shared layout and original short-fullscreen font-size behavior. Load the dedicated stylesheet on the ArgueGraph player and report pages.
- Move 15 reusable scenario helpers into `tests/local/mode/fixtures/` and remove the empty upgrade.txt. Retain all fixtures, game rules, database schema, permissions, avatars and audio files.
- Add five Node relocation checks; strengthen the existing route and anonymous-station Behat checks without increasing native test counts. Parent and Quiz builds are 2026122603; other seven subplugins remain 2026122601. Native validation pending.

## 2026122602 — 26 December 2026

- Move the five ArgueGraph PHP entry points to `type/quiz/` and update provider, inter-page navigation, audit event URLs and test references.
- Move the ArgueGraph guide to `type/quiz/docs/arguegraph.md`. The shared parent gate and GUID AJAX endpoint remain unchanged.
- Bump parent and Quiz build numbers only; no database/schema, game-rule, permission or media changes. Existing direct ArgueGraph URLs must be updated. Replace the previous module directory rather than overlaying files.
- Add a dedicated route test and a station-gate Behat scenario; extend report navigation, historical session deletion and audit URL checks. Native regression pending.

## 2026122601 — 26 December 2026

- Expand avatar and colour-palette choices in Anagram, Crossword, Hangman,
  PWN, Snakes, Syllable and WordSearch; use the full available display width.
- Request up to 48 avatars per player for a single seat and up to 24 colour
  palettes, with adaptive limits for shared screens and available assets.
- Preserve the existing Quiz chooser and the nine-player independent Split.
- Synchronise JavaScript sources, builds and available source maps.
- Maintain maturity Alpha; no database schema or authorization change.
- Public-package documentation: align the README, game guides, manual
  acceptance checklist and validation record with the completed regression
  run. Keep all functional files, media and automated tests unchanged.
  Historical development documents were retained separately.

## 2026122600 — 26 December 2026

- Support up to nine independent Split seats in Quiz, Anagram, Crossword,
  PWN, Snakes, Syllable and WordSearch. Use a 3 × 3 layout on sufficiently
  wide screens. Mode-specific limits for other variants are unchanged.

## 2026122400 — 24 December 2026

- Limit the isolated legacy mount to Quiz; keep Moodle-owned DOM elements.
- Make the Anagram gate a scrollable viewport without obstruction from
  Moodle's fixed navigation.

## 2026122303 — 23 December 2026

- Isolate the legacy Quiz game container while preserving Moodle-owned DOM.

## 2026122302 — 23 December 2026

- Display release labels using the numerical Moodle build convention.
- Retain the individual version of each game-type subplugin.

## 2026122301 — 23 December 2026

- Use the Octopus Learning Games icon.
- Default new activities to Quiz – Alone; retain existing activity modes.

## 2026122300 — 23 December 2026

- Repair the legacy Quiz gate's Moodle translations and GUID AJAX routing.
- Preserve server authorization and session access rules.

Earlier implementation and validation history is retained in the maintainer's
documentation archive.
