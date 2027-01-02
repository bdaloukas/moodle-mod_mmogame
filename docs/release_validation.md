# Release validation — 2027010205

## Current release (2027010205) — documentation and CI corrections

GitHub Actions run [144069919298](https://github.com/bdaloukas/moodle-mod_mmogame/actions/runs/144069919298) for 2027010204 (logs_144069919298.zip, 2 January 2027) completed:

- All 11 Moodle/PHP/database combinations: 443/443 PHPUnit tests and 38,201 assertions each (4,873 test executions and 420,211 assertions total); 78/78 Behat scenarios and 913 steps each (858 scenarios and 10,043 steps total).
- JavaScript/browser job: 66 Node regression cases, 58 gate layout checks and four MultiInput integration runs.
- Windows job: successful native compilation, self-tests and native status protocol.
- The 11 Moodle jobs nevertheless failed due to strict coding standards (22 language ordering/comment warnings in each of the two language files) and AMD ESLint (keyboard complexity, nested ternary, receive complexity and comment capitalisation). No native functional-test failure was reported. This run was not a successful full CI run.

2027010205 corrects these warnings: sort existing strings without changing their contents; split the native event receiver and virtual keyboard handling into bounded functions, preserve validation and routing, remove the nested ternary, and regenerate the AMD build and map. Required lint limits are unchanged. The updated GitHub workflow publishes a verified Moodle installation archive only after all the pre-existing CI jobs succeed.

Local checks rerun on 2027010205: 353/353 PHP syntax, complete Moodle-CS, all 66 Node regression cases, 58 Chromium gate cases and four MultiInput integration runs. The Moodle 4.5 and 5.2 Grunt toolchains produced identical updated AMD files and maps; explicit strict ESLint checking of the reported rules passed without warnings. Both language files retain every key/value and have no out-of-order keys. The new packaging step was exercised locally on a staged Git snapshot and verified every installation ZIP member against that snapshot. This does not claim that the new GitHub Actions run has already passed.

This release also adds bilingual game guides, scholarly citation metadata and citation sections in the root and MultiInput documentation. All game-type versions, dependencies, game logic, schema, native source, extension and installer remain unchanged. The renewed full GitHub CI run is still required.

## Previous release (2027010204) — stable promotion

The developer confirmed on 2 January 2027 that 2027010203 and its optional
Windows MultiInput 1.4.0 work on the tested workstation: independent
keyboards, an identified USB mouse plus opt-in touchpad, and local assignment
reuse. The stable release is a promotion of that tested package. No runtime
code, database schema, compiled AMD, native helper, extension, or game
asset has changed. Only the root version/release advances to 2027010204; all
eight game-type numerical versions, release labels and dependencies remain
unchanged. All nine components declare `MATURITY_STABLE` as release metadata.

Local checks rerun successfully on 2027010204: 353/353 PHP syntax checks,
complete Moodle-CS (no findings), 66/66 Node checks, 58/58 Chromium gate
layout checks and four Chromium MultiInput source/build English/Greek
integration runs (simulated native transport and pointer lock). See
[multi-input validation](multiinput.md) for precise coverage. The hardware
acceptance is the developer's report for the tested workstation, not an
independent test on all Windows/browser/device combinations.

The new GitHub Actions Windows job compiles the exact bundled C# source,
runs the native self-tests (mouse packet parsing, anonymous source isolation
and pseudonym generation), and verifies the framed native-messaging status
response, without installing the extension or registering a native host.
The 2027010204 Windows compilation and status job subsequently passed; the historical full matrix results and remaining warnings are reported in the current-release section. The corrected 2027010205 full matrix must pass before broad deployment. Full public HTTPS deployment,
site-specific production acceptance, independent security/accessibility
review and media redistribution permission checks remain outstanding.
MATURITY_STABLE is the developer's release designation, not Moodle
directory approval or certification.

## Historical candidate (2027010101)

Collaborative Quiz modes are selectable without development constants. Direct public HTTPS GUID admission, bounded peer/activity rate limiting, six-digit minimum PIN and rejection of the old Split test route require renewed native Moodle, browser, deployment and security validation. Previous results below are evidence for the prior build only. Maturity remains Alpha pending acceptance. Report-history transport and individual shared-station data erasure remain limited; no full participant restore or GDPR compliance claim is made.

### Local candidate checks (1 January 2027)

- 351/351 PHP files passed PHP 8.5.14 CLI syntax checking (WebAssembly runtime).
- 52/52 source/build Node regression checks passed.
- 58/58 Chromium 158 mocked-admission layout checks passed.
- Four network and rate-policy test methods passed in an isolated PHP CLI
  harness (5,471 explicit assertions; this is not native Moodle PHPUnit).
  These cover HTTPS domain/IP authority, forged forwarding metadata,
  IPv4/IPv6 address normalisation, bounded buckets, invalid/corrupt state,
  throttling, expiry and distributed failure limits.
- Collaboration development configuration references are absent from the
  packaged code, tests, CI and documentation. All three modes are selectable.
- Source/build JavaScript notice literals and localization keys were
  synchronized; the existing AMD identifier is retained for compatibility.
  Source maps were updated. Official Moodle Grunt freshness, Moodle-CS,
  Moodle PHPDoc, the 11 native Moodle/PHP/database combinations, native
  PHPUnit and Behat, real public HTTPS concurrency, security and manual
  classroom acceptance remain to be checked before live deployment.
- No database schema change or automatic PIN reset. Existing GUID activities
  with a PIN shorter than six digits must be edited before play. Public GUID
  access is restricted to direct TLS; Moodle reverse-proxy/SSL-proxy mode
  and forwarding headers remain deliberately unsupported. File-lock based
  throttling requires reliable shared file locking for multiple workers.
  A rate-limit collision or repeated failed credentials may temporarily deny
  legitimate access (fail-closed).

## Previous release (2026122706) — required CI checks passed

Validation date: 27 December 2026. Evidence: GitHub Actions archive
`logs_140906414346.zip`, [run 140906414346](https://github.com/bdaloukas/moodle-mod_mmogame/actions/runs/140906414346),
commit `26073bfa8d4f123d2592c83d21cca15ab3c90cea`. All twelve jobs have complete
logs without GitHub error markers. Every one of the eleven Moodle jobs
completed 439 PHPUnit tests (33,188 assertions) and 78 Behat scenarios
(913 passed steps); the separate JavaScript/browser job passed all checks.

| Moodle | PHP | Database | PHPUnit | Behat | Required checks |
| --- | --- | --- | --- | --- | --- |
| 4.5 | 8.1 | PostgreSQL 17 | 439/439 | 78/78 | Passed |
| 4.5 | 8.3 | MariaDB 11.4 | 439/439 | 78/78 | Passed |
| 5.0 | 8.3 | PostgreSQL 17 | 439/439 | 78/78 | Passed |
| 5.1 | 8.2 | PostgreSQL 17 | 439/439 | 78/78 | Passed |
| 5.1 | 8.4 | MariaDB 11.4 | 439/439 | 78/78 | Passed |
| 5.2 | 8.3 | PostgreSQL 17 | 439/439 | 78/78 | Passed |
| 5.2 | 8.4 | MariaDB 11.4 | 439/439 | 78/78 | Passed |
| 5.3 | 8.3 | MariaDB 11.4 | 439/439 | 78/78 | Passed |
| 5.3 | 8.3 | PostgreSQL 17 | 439/439 | 78/78 | Passed |
| 5.3 | 8.4 | MariaDB 11.4 | 439/439 | 78/78 | Passed |
| 5.3 | 8.4 | PostgreSQL 17 | 439/439 | 78/78 | Passed |

Totals: 4,829 PHPUnit test executions, 365,068 assertions, 858 Behat
scenario executions and 10,043 steps. Separate job: 52/52 JavaScript
regression checks and 58/58 Chromium layout checks. PHP syntax, Moodle-CS
(351 PHP files), PHPDoc, plugin validation, upgrade savepoints, Mustache,
Grunt, ESLint, Gherkin and Stylelint passed their required checks.
PHPMD reports 845 advisory findings per Moodle job; it is configured as a
non-blocking diagnostic, not a clean complexity report.

The PHPDoc result uses the narrowly scoped Moodlecheck 1.3.2
SensitiveParameter parser correction in the CI workflow, not an exemption
from PHPDoc checking. The credential attribute remains intact in plugin
code; a separate service using the original checker may still report
the false positive. The previous automated test configuration enabled experimental collaboration flags; the current candidate removes that prerequisite. Moodle 5.0 is tested for legacy compatibility only.

The submission packaging pass updates five Markdown documents and
retains all 713 archive members, the original code, builds, source maps,
database schema, tests, media and version metadata. No runtime change or
database upgrade is introduced by this packaging pass. Manual acceptance,
asset rights confirmation, independent accessibility/security evaluation
and classroom pilot evaluation have not been completed. Maturity remains
Alpha. This is not a declaration of Marketplace approval.

### Earlier preparation of 2026122706

The GitHub Actions archive logs_140895830015.zip for 2026122705 confirms
439 PHPUnit tests (33,188 assertions) and 78 Behat scenarios (913 steps)
in each of the eleven Moodle 4.5–5.3 / PHP / database configurations
listed below. Totals: 4,829 tests, 365,068 assertions, 858 scenarios and
10,043 steps. Separate jobs passed 52 JavaScript and 58 Chromium checks.
PHP syntax, Moodle-CS, ESLint, Stylelint, Gherkin and the other required
checks passed apart from PHPDoc and Grunt's generated-file freshness check.
PHPMD remained advisory (845 findings).

2026122706 local validation:

- Official Moodle 5.3 Grunt, Node 22.24.0, lockfile matching the current
  stable branch: all five shared AMD modules and all five source maps
  rebuilt; identical hashes after a second run. ESLint, Gherkin and
  Stylelint passed with no findings.
- Official Moodle 4.5 and 5.2 AMD tasks with their matching dependency
  locks generated identical bytes for all ten artifacts. The AMD task,
  Babel module-naming plugin, package.json and npm-shrinkwrap.json match
  across the 4.5, 5.0 and 5.1 branches. Subsequent native GitHub CI results
  are recorded above.
- All source-map sourcesContent entries exactly match their source files.
  52/52 Node regression checks and 58/58 Chromium layout checks passed
  using the new shared AMD builds.
- The unmodified Moodlecheck 1.3.2 parses the credential's declared type
  as attribute tokens plus string, which causes the false positive.
  The separate CI workflow corrects only the simple SensitiveParameter
  token sequence in the parser of that specific checker version, leaving
  the plugin untouched. All five Moodlecheck rule callbacks passed on
  351 PHP files after the correction; an intentionally incorrect
  documented credential type still failed the relevant rule. The
  unpatched external checker may still report this false positive.
  All actual PHPDoc tags and the original SensitiveParameter attribute
  are unchanged. Strict max-warnings=0 and the complete CI matrix remain.
- All nine component versions are synchronised to 2026122706. No
  changes to gameplay source, PHP business logic, database schema, or
  regression test source. Manual acceptance and media permission checks
  are still pending.

## Compatibility candidate (2026122705) — native revalidation pending

The GitHub Actions archive logs_140811781274(1).zip for 2026122704 contains
complete results for every tested Moodle/PHP/database configuration.

| Moodle | PHP | Database | PHPUnit | Behat |
| --- | --- | --- | --- | --- |
| 4.5 | 8.1 | PostgreSQL | 439/439 | 78/78 |
| 4.5 | 8.3 | MariaDB | 439/439 | 78/78 |
| 5.0 | 8.3 | PostgreSQL | 439/439 | 78/78 |
| 5.1 | 8.2 | PostgreSQL | 439/439 | 78/78 |
| 5.1 | 8.4 | MariaDB | 439/439 | 78/78 |
| 5.2 | 8.3 | PostgreSQL | 439/439 | 78/78 |
| 5.2 | 8.4 | MariaDB | 439/439 | 78/78 |
| 5.3 | 8.3 | PostgreSQL | 439/439 | 78/78 |
| 5.3 | 8.3 | MariaDB | 439/439 | 78/78 |
| 5.3 | 8.4 | PostgreSQL | 439/439 | 78/78 |
| 5.3 | 8.4 | MariaDB | 439/439 | 78/78 |

All eleven jobs passed 33,188 assertions and 913 Behat steps each.
Totals: 4,829 tests, 365,068 assertions, 858 scenarios and 10,043 steps.
PHP syntax and Moodle-CS passed in all eleven jobs. Separate JavaScript and
browser jobs passed 48 and 58 checks respectively. All Hangman scenarios passed.

The 2026122704 matrix was still red because PHPDoc reported one incomplete
parameter list at the offline GUID erasure method and Grunt reported 113
JavaScript (39 errors, 74 warnings) and 20 CSS lint findings. PHPMD reported
845 advisory violations. The erasure method's documented parameters are
complete; its SensitiveParameter annotation must be preserved. The PHPDoc
checker has a known parameter-attribute support issue (upstream
moodlehq/moodle-local_moodlecheck PR #148); the exact cause must be verified
with the actual checker.

For 2026122705 the source and build variants pass 52 Node regression checks,
including the two additional shared Split avatar navigation cases and the two
additional collaborative UI rendering/input cases. The new tests run through
the existing CI scripts. AST-based JavaScript parsing/complexity checks,
source-map content and ZIP comparisons are local checks only, not Moodle
ESLint/Stylelint validation. CSS is unchanged except for precise per-line
stylelint directives documenting supported modern syntax and intentional
Bootstrap overrides. No blanket linter disable, no PHPDoc suppression and no
change to the CI requirements. The collaboration AMD builds are compact named
modules with token source maps; the two existing compiled modules are changed
in place and their source maps updated. The native Moodle matrix, Chromium,
official PHPDoc and Grunt must be rerun before claiming a green CI. PHP was not
available in the local environment used to prepare this candidate.

## Compatibility candidate (2026122704) — previous preparation and native results above

GitHub Actions run 140801679201 completed all eleven Moodle configurations
for 2026122703. The previous MariaDB DELETE failure and all Moodle-CS
coverage warnings were resolved. PHPUnit and Behat results:

| Moodle | PHP | Database | PHPUnit | Behat |
| --- | --- | --- | --- | --- |
| 4.5 | 8.1 | PostgreSQL | 437/439 | 78/78 |
| 4.5 | 8.3 | MariaDB | 438/439 | 78/78 |
| 5.0 | 8.3 | PostgreSQL | 439/439 | 78/78 |
| 5.1 | 8.2 | PostgreSQL | 439/439 | 78/78 |
| 5.1 | 8.4 | MariaDB | 439/439 | 78/78 |
| 5.2 | 8.3 | PostgreSQL | 439/439 | 78/78 |
| 5.2 | 8.4 | MariaDB | 439/439 | 78/78 |
| 5.3 | 8.3 | PostgreSQL | 439/439 | 77/78 |
| 5.3 | 8.3 | MariaDB | 439/439 | 77/78 |
| 5.3 | 8.4 | PostgreSQL | 439/439 | 77/78 |
| 5.3 | 8.4 | MariaDB | 439/439 | 77/78 |

Nine full PHPUnit successes (33,188 assertions each), 4,826/4,829
test executions passed overall, and 854/858 distinct scenario executions
passed across the matrix (excluding retries). In Moodle 4.5 the remaining
unit errors were a newer task-manager helper and, on PHP 8.1, Randomizer.
All four Moodle 5.3 jobs reproduced the same Hangman player-entry failure:
the page remained in confirmation after the Play click. The other seven
jobs passed all 78 scenarios. The precise root cause inside the Moodle
5.3 browser environment is not established by the logs alone.

2026122704 introduces portable test cleanup and sampling, a sticky
Hangman Play button and a scroll/hit-test/native click Behat step.
Local PHP syntax checks: 351 files, PHP 8.4.28. The isolated pure
matching suite passed 4 tests and 5,763 assertions both using modern
Randomizer and a forced legacy fallback (not a native PHP 8.1 runtime).
48 Node checks passed. Chromium 158 passed all 58 layout/start checks
with mock AJAX, including real Play/guess actions on Hangman for both
source/build at 390x500 with vertical scrolling. These checks do not
replace native Behat on Moodle 5.3.

PHPDoc still reports an incomplete parameter list at the sensitive
offline erasure method; preserve the attribute rather than weaken
credential protection. Grunt still reports 113 AMD lint findings
(39 errors, 74 warnings) and 20 CSS findings. Gherkin passes and PHPMD
remains advisory. No required check has been suppressed. The existing
2026122703 GitHub workflow can be reused unchanged.

## Compatibility candidate (2026122703) — prior local validation and original scope

The GitHub Actions run 140794222610 for 2026122702 installed all eleven
Moodle/PHP/database combinations successfully and passed PHP lint in all
eleven. Full PHPUnit completed in four jobs:

| Moodle | PHP | Database | Tests |
| --- | --- | --- | --- |
| 4.5 | 8.3 | MariaDB | 436/439; three errors |
| 5.1 | 8.2 | PostgreSQL | 437/439; two errors |
| 5.1 | 8.4 | MariaDB | 436/439; three errors |
| 5.3 | 8.3 | PostgreSQL | 439/439; 33,166 assertions |

The other seven PHPUnit jobs and Behat stages were cancelled before
completion. The separate JavaScript job passed 48 Node checks and 54
browser layout checks. The functional errors concerned a MariaDB DELETE
alias and an unavailable course-module deletion API in older Moodle.
The 2026122703 changes address both and add assertions to an existing
ADuel test (expected full test count remains 439).

Local checks for 2026122703: PHP syntax (351 files), Moodle-CS in 405 and
503 branch modes (zero findings), and four Node scripts (48 checks).
Native Moodle tests on the corrected candidate have not yet been run.
The GitHub-only workflow is supplied separately and disables cancellation
of an active run by a newer run. All required checks remain strict.

Remaining static analysis: the prior GitHub run reported PHPDoc parameter
parsing at erase_offline (the return annotation is now present; the
SensitiveParameter attribute is retained), existing AMD ESLint and CSS
lint findings, and advisory PHPMD complexity findings. The Gherkin
extra blank line was removed. PHPDoc and Grunt must be rerun before a
fully green CI result can be claimed.

## Compatibility candidate (2026122702) — original scope and local checks

All nine component versions are 2026122702. Minimum core version 2024100700
(Moodle 4.5). Target branches: 4.5, 5.1, 5.2 and 5.3; 5.0 receives a
legacy compatibility check but is end of life. The new candidate must
not be described as validated for any branch until its native tests pass.

Local checks on this candidate: PHP syntax (351/351 files; PHP 8.4.28),
four Node regression scripts (48 PASS lines), Moodle-CS (PHP_CodeSniffer
4.0.4, standard moodle: zero reported findings, exit 0 on all 351 PHP files),
15 isolated bank-policy checks using stubbed Moodle APIs, and static
version/fixture checks. PHP 8.1/8.2/8.3, Moodle-native PHPUnit, Behat and real
Chromium layout checks are pending. Expected full native PHPUnit count is 439 (437 prior
cases + two additional tests) and 78 functional Behat scenarios. The Anagram
parameterised cases remain separate tests on PHPUnit 9 and 11.

Moodle 4.5 legacy backup limitation: if an ancestor category outside the chosen
pool has entries, the plugin rejects the backup instead of including unrelated
questions. Legacy restoration relies on the native category and question mappings.
This guard and real activity backup/restore need native verification on each branch.
Installation path: `mod/mmogame` on 4.5/5.0; `public/mod/mmogame` on 5.1+.

## Previous release (2026122701) — automated validation complete

Parent 2026122701, Quiz and Snakes 2026122604; six other types 2026122601.
The consolidated privacy inventory and its independent field-count assertion
now include the configuration field (218 fields), and the Snakes typed
response fixture uses only integer conditions to retrieve/update answers.
The 29 Moodle-CS formatting errors and two language-order warnings from
2026122606 have been addressed. No assessment, scoring or schema changes.

Validation date: 27 December 2026. Native environment: Moodle 5.3.2+
(build 20261215), PHP 8.4.15, mysqli 9.1.0, Windows NT 10.0 AMD64,
PHPUnit 11.5.56, Node.js v26.15.1.

| Check | Observed outcome |
| --- | --- |
| Version, exact icon/form bytes, Quiz relocation layout and selected PHP syntax preflight | Passed |
| Moodle upgrade and isolated PHPUnit / Behat preparation | Successful; core OpenSSL key-export warning during PHPUnit setup did not prevent completion |
| Focused PHPUnit | 2/2 tests, 1,067 assertions |
| Full PHPUnit | 437/437 tests, 33,157 assertions; 22m 46.537s |
| Node | 48/48 checks, native and packaging environment |
| Moodle-CS | Exit 0; timing and memory summary only; zero reported findings |
| Anagram Behat smoke | 1/1 scenario, 18/18 steps; 2m 17.33s |
| Full Behat | 75/78 scenarios passed; 867 steps passed, 46 skipped; 36m 16.80s |
| ArgueGraph targeted retry | 1/1 scenario, 11/11 steps; 1m 53.36s |
| PWN targeted retry | 1/1 scenario, 17/17 steps; 1m 10.79s |
| Distinct Behat coverage across runs | 78/78 scenarios and 913/913 steps passed |

The full Behat run recorded three failed BeforeStep hooks, each with a
Windows Moodle-core file-cache rename access-denied warning (code 5).
The Anagram player scenario had already passed the smoke test; the
interrupted ArgueGraph flexible-session and PWN next-turn scenarios passed
targeted retries on the same installed build. The Windows runner correctly
recorded combined exit 1 for the original full invocation, not exit 0.
The combined evidence is successful coverage, not an uninterrupted
all-green full-suite run. The exact underlying file-lock/access condition
on Windows has not been independently diagnosed.

Evidence retained privately by the maintainer: versioned summary, preflight,
init, focused/full PHPUnit, Moodle-CS, Node, Behat init/smoke/full logs,
plus retry_arguegraph.txt and retry_pwn.txt. Raw logs are not in the
public package.

Only documentation was updated after this validation. All executable
files, tests, media, schema and version metadata in the documentation-only
package are byte-for-byte identical to the validated build. Alpha maturity,
manual acceptance and pre-submission media rights checks remain unchanged.

The accompanying Windows runner first checks the two previously unsuccessful
PHPUnit tests and uses an Anagram smoke scenario before running the full
Behat suite. If either initial check fails, its full suite is not launched.

## Previous candidate (2026122606)

Parent version 2026122606; Quiz and Snakes remain 2026122604, and the other
six subplugins remain 2026122601. The default feedback setting remains Yes
for new activities. Two ArgueGraph test assertions were reformatted in
response to the six native Moodle-CS findings from 2026122603 (no logical
change); the associated Windows runner also corrects the summary log's
redirection of numeric statuses. No additional database or gameplay changes.
All 48 local Node checks passed. Native Moodle validation remains pending:
437 PHPUnit tests, 78 Behat scenarios and a clean Moodle-CS run are expected.
Native run on 27 December 2026: version and PHP syntax preflight passed;
Moodle and both test initializers exited 0. Native Node v26.15.1: 48/48.
PHPUnit 437 tests, 32,100 assertions, 1 error (Snakes test fixture comparing
a text column in a DML condition) and 1 failure (stale consolidated privacy
inventory), so 435 tests without error/failure. Moodle-CS reported 29
formatting errors and 2 language-order warnings, all fixable. Behat
reported all 78 scenarios and 913 steps skipped: BeforeSuite warnings
about missing cache/temp files, a wait for another test execution, and
BeforeScenario missing default cache configuration errors. This indicates
a test environment problem, not completed scenario coverage; the precise
cause is unverified. Do not run overlapping test processes against the same
isolated test data. Recreate the isolated Behat environment if needed (only
after confirming the test database/dataroot are separate from live data).
The native runner correctly recorded the stage statuses and combined exit 1.

## Previous candidate (2026122605)

Parent version 2026122605; Quiz and Snakes remain 2026122604, and the other
six subplugins remain 2026122601. New activities default to Yes for
answer-specific feedback in both the form and the database. Upgrading
changes the database default without changing existing activity records.
Activities predating 2026122604 and legacy backups lacking the setting
retain No. The existing settings backup regression now verifies the new
default, explicit opt-out and legacy fallback.

48 local Node checks passed. Expected native coverage: 437 PHPUnit tests
and 78 Behat scenarios. PHP CLI and a native Moodle/Behat environment are
unavailable here, so native syntax, upgrade, Moodle-CS and acceptance
checks remain pending.

## Previous candidate (2026122604)

Parent, Quiz and Snakes are version 2026122604. Other six subplugins remain
2026122601. New activity setting defaults to off and is included in settings
backup/restore. Upgrade adds one integer configuration field. The Moodle
display name is Octopus Learning Games; component ID and access routes are
unchanged. No question-bank feedback is sent ahead of the normal online
review barrier. Offline Snakes exports the authorised choice explanations
with its offline deck when enabled.

48 Node checks passed locally (42 existing + 6 feedback checks, including
source and served AMD files). PHP CLI and a working browser/Moodle test
installation are unavailable here. Expected: 437 PHPUnit tests and 78 Behat
scenarios; Moodle-CS and native syntax/upgrade/backup/visual acceptance remain
pending. Do not treat this candidate as a validated production release.

## Previous candidate (2026122603)

Parent and Quiz are version 2026122603; the other seven subplugins remain 2026122601. The five ArgueGraph pages moved into `type/quiz/` in candidate 2026122602. This candidate completes the presentation layout with the ArgueGraph AMD source/build, Quiz output renderer, four aid SVGs, dedicated CSS and reorganised test fixtures. The common gate and GUID AJAX routes, event classes, game rules, permissions and database schema are unchanged. Existing direct bookmarks to the old root pages need updating. Replace the module directory rather than merging files; keep the old code backup outside the web root.

All 42 local Node.js checks passed: the 37 previous gate/Split checks plus five relocation checks covering Quiz file paths, stylesheet registration, both ArgueGraph AMD versions and GUID transport, and all 12 affected aid references in source and build. The two affected source maps were updated to match the changed source/build URLs. The four moved SVGs and the other media are byte-for-byte identical. Native test logs for 2026122603 were received on 26 December 2026.
The installed versions and selected PHP syntax checks passed, and the
Moodle upgrade and isolated PHPUnit/Behat environment initialization
completed. PHPUnit passed 433/433 tests (32,980 assertions; 3h47m58s).
Behat reported 78 scenarios: 77 passed, 1 failed, 895 steps passed and
18 skipped; the Anagram player scenario was interrupted by a Windows
file-cache rename access-denied error (code 5) in a Moodle BeforeStep hook.
The underlying cause of the original request error, if any, is not
established by that log. The interrupted scenario still needs a successful
run. Moodle-CS reported six fixable formatting violations in the two
ArgueGraph audit assertions (lines 937–938 and 948–949); those were addressed
in 2026122606. The PHPUnit initializer emitted an OpenSSL key-export warning
but completed. Node was missing from PATH on the native machine, so the 42
checks were run locally in the packaging environment, not on Windows.
The runner summary did not retain all numeric statuses; the individual
logs supply the evidence above.

## Previous release baseline (2026122601)

### Scope and reproducible evidence

Baseline validation date: 26 December 2026. Baseline package contains the eight real game
types and no Contract Check fixture. The public release label and parent
build are 2026122601; Quiz remains at its independently built version
2026122600. Maturity remains Alpha.

Native environment: Moodle 5.3.2+ (build 20261215), PHP 8.4.15, mysqli
9.1.0, Windows NT 10.0 AMD64 and PHPUnit 11.5.56.

| Check | Observed outcome |
| --- | --- |
| Installed version / static icon and form preflight | Correct parent version/release and expected icon/form bytes |
| Upgrade | Parent and all eight subplugins installed/upgraded successfully |
| PHPUnit | 432/432 tests, 32,929 assertions; 33m 20s |
| Moodle-CS | Timing/memory summary only; no reported findings |
| Full Behat | 76/77 scenarios passed; 895 steps total (882 passed, 13 skipped); 40m 17s |
| Targeted Quiz gate Behat retry | 5/5 scenarios and 69/69 steps passed; 5m 28s |
| Nine-seat Quiz Split | Passed in the full Behat run and retry |
| Node JavaScript | 37/37 mock-DOM/routing/render/selection checks passed in packaging environment; not repeated on Windows because Node was absent from PATH |
| Manual check | Maintainer confirmed the enlarged choice screen worked after purging caches |

The one unsuccessful full-run Behat scenario (Quiz Alone GUID) was
interrupted in a BeforeStep hook by Moodle core's Windows file-cache rename
failure (access denied, code 5). It passed in the five-scenario retry.
Together the runs cover all 77 successful scenarios; this is not a claim
that a single uninterrupted 77/77 run occurred. The earlier attempt to select
a feature by path and line matched no scenarios and provided no test evidence.

PHPUnit environment installation completed despite a core OpenSSL key-export
warning. The Behat environment installation completed. The runner's combined
summary was incomplete; the actual individual test logs are the evidence.
The optional real-Chromium choice-layout script has not run in the packaging
environment because its Chromium binary was unavailable.

The 2026122601 documentation-only package was compared file by file with the tested
deployment archive. PHP, JavaScript sources and builds, source maps, styles,
XML, JSON, feature files, test code, GIFT samples, language files, license,
media and version metadata are retained byte-for-byte. The updated
documentation and removed historical development documents in 2026122601 did not require a
database upgrade or a new numerical build. Historical originals are
preserved in a separate maintainer archive, not in the installation ZIP.

## Avatar and palette chooser

Request sizes for the responsive card-based gates (subject to installed
catalogue and existing seat limits):

| Seats | Avatars per seat | Shared palettes | Per-seat palettes |
| ---: | ---: | ---: | ---: |
| 1 | 48 | 24 | 24 |
| 2 | 32 | 24 | 24 |
| 3 | 24 | 24 | 16 |
| 4 | 20 | 24 | 16 |
| 5 | 16 | 24 | 12 |
| 6 | 14 | 24 | 12 |
| 7–9 | 12 | 24 | 12 |

Anagram, Crossword and Hangman use the shared palette chooser. PWN, Snakes,
Syllable and WordSearch show the available per-seat palettes plus their
existing default colour. Quiz uses its own full-window chooser. Hangman
remains limited to one or two seats in Alone/ADuel and one in Step.
Other shared and competitive modes use their existing seat constraints.
Vertical scrolling is available on small displays.

## Supported workflow and exclusions

| Capability | Reviewed scope |
| --- | --- |
| Settings-only backup, format 1 | Supported settings for all eight games; no participant history |
| Participant backup, format 3 | Quiz with Moodle-account admission in a disabled activity: Alone, ADuel, Split (heuristic and IRT), terminal Majority/Unanimity (heuristic); Anagram, Crossword, Hangman, Snakes, Syllable, WordSearch Alone (heuristic and online IRT); bank-free PWN Alone, Step, Marathon, Puzzle, Sprint (heuristic) |
| Account-linked personal summary export/approved erasure | Reviewed Quiz solo/paired/unused voting registrations and the documented private participant configurations of the other seven games; reject shared, active, ambiguous or unsupported scopes |
| Whole-context erasure | Reviewed disabled activities, including validated terminal voting and ArgueGraph; no global GUID registry or external copies |
| Report history format 2 | Explicitly enabled isolated offline ArgueGraph report transport; not full participant/session restoration |
| IRT | Stored calibration preserved during approved personal erasure; supported saved reports remain subject to prior independent validation; no automatic recalculation |
| Provider contracts | Eight installed types; installed PHP is trusted code, not sandboxed |

See [type architecture](type_architecture.md) for the detailed contracts and historical implementation boundaries. Unsupported data must fail closed instead of silently being dropped.
No full GUID participant restoration, shared-station individual erasure,
complete historical move replay, stable-release certification or classroom
pilot is claimed. Shared-station data attribution needs a separate policy.
These tests do not establish GDPR compliance or complete security assurance.

## Running the tests

Use only a separate disposable Moodle site, with its own PHPUnit and Behat
databases and dataroots. Never initialise tests on a production database.
After installing/upgrading, purge caches and initialise PHPUnit and Behat
using Moodle's CLI tools. No collaboration development flags are required.

From the Moodle project root, with the appropriate PHP, Composer dependencies
and test configuration already in place:

```sh
php vendor/bin/phpunit --testsuite mod_mmogame_testsuite,mmogametype_anagram_testsuite,mmogametype_crossword_testsuite,mmogametype_hangman_testsuite,mmogametype_pwn_testsuite,mmogametype_quiz_testsuite,mmogametype_snakes_testsuite,mmogametype_syllable_testsuite,mmogametype_wordsearch_testsuite --display-warnings --display-phpunit-deprecations --display-deprecations
php vendor/bin/behat --config "/path/to/behatrun/behat/behat.yml" --tags=@mod_mmogame --format=pretty
php vendor/bin/behat --config "/path/to/behatrun/behat/behat.yml" --tags=@mmogame_quiz_gate --format=pretty
```

With a Moodle-CS installation, run its PHPCS with `--standard=moodle` and
the branch appropriate for the Moodle installation against
`public/mod/mmogame`. From the module directory, optional Node.js
regressions:

```sh
node tests/js/quiz_gate_regression.cjs
node tests/js/split_nine_regression.cjs
node tests/js/quiz_relocation_regression.cjs
node tests/js/specific_feedback_regression.cjs
node tests/js/multiinput_seat_regression.cjs
```

The optional `tests/js/gate_layout_browser.cjs` and
`tests/js/multiinput_browser.cjs` require Playwright and Chromium (or set
`CHROMIUM_PATH` to an installed executable). They use mocked admission or
native transport and do not replace Moodle Behat or physical hardware tests.

## Remaining acceptance and submission checks

- Complete the [manual acceptance checklist](manual_acceptance_el.md),
  including fresh install, upgrade from previous supported versions,
  uninstall on disposable data, genuine concurrent game sessions,
  keyboard/gamepad/mobile accessibility, interruption/recovery and
  data-handling boundaries across the installed games.
- Confirm compatibility on additional supported database engines and
  environments before making claims beyond the tested site.
- Confirm the redistribution permissions of all media, especially the
  two MP3 feedback sounds; see [media credits](media_credits.md).
- Require the renewed GitHub Actions matrix and target-site acceptance
  before broad deployment. No full classroom pilot, full real concurrent-game
  load test, stable-release certification, complete security certification
  or comprehensive GDPR compliance claim is made.
