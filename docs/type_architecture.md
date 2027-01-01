# Game type architecture and historical contracts

Current compatibility candidate: **2026122706**. The design and implementation notes below retain historical milestones for maintainers. For the current tested scope and remaining acceptance checks see [release validation](release_validation.md). The optional development fixture described in the historical notes is not distributed.

## Contract

Moodle discovers `mmogametype` subplugins using its normal component and installation mechanisms. Each installed type supplies `mmogametype_<name>\local\provider`, implementing `mod_mmogame\local\type_provider`. The registry rejects unknown names/modes rather than falling back to Quiz. The current Quiz provider preserves its six stored mode keys. The three collaborative Quiz modes are selectable without development configuration.

A provider declares `mode_definition` objects: translated name, optional game class and AMD entry point, supported question types and sources, permitted identities, maximum legacy seats per device, optional player/teacher routes and selectability. It owns form controls, default values, validation, portable parameters and client strings. `prepare()` is for `modeparams` and must not perform writes. Common form controls expose Moodle question banks or the empty source according to installed providers. Category counts are candidate counts per declared policy, not a guarantee of renderable items; the current form does not live-refresh counts when changing mode. The shared question candidate query selects the latest ready version and can filter to single-choice questions. Quiz retains historical descendant inclusion.

For lifecycle operations the mandatory `type_data_provider` contract supplies activity boundary checks, type-owned record presence, deletion, actor-level cleanup and orphan counts. Whole-activity deletion invokes providers under the existing lock and transaction, refuses cross-type records, and deletes the common records only after type-specific cleanup. Missing installed provider code stops strict lifecycle discovery. The older `delete_auser()` helper delegates instead of recursively resolving an inherited static method; callers still need the relevant transaction and lock. Do not use it as an approved personal-data erasure endpoint. The uninstall hook refuses to remove a type with activity references. A change of an existing activity's type is blocked; a migration would require a separately defined data conversion.

`report_provider`, `irt_provider` and `type_privacy_provider` are optional. The first two provide report/IRT dispatch; the last provides explicitly permitted account projections and scoped attempt counts and shared markers. The common account export still applies the existing conservative ownership rules. This contract does not by itself prove the identity of children sharing a login.

Settings-only backup keeps format 1, delegates the allowlist for mode parameters, maps question category IDs when present and creates disabled activities with a new PIN. An empty userinfo request is accepted when the existing empty-data checks and type checks establish that no participant data would be lost. Format 3 supports a restricted subset of participant history (see below); full all-mode transport is not implemented. Unsupported or ambiguous historical data are not silently copied.

The reviewed XMLDB inventory is now split between `docs/privacy_inventory.json` and `type/<name>/docs/privacy_inventory.json`. For any type with an install.xml, maintain an inventory of its tables, fields, ownership and export/deletion classifications, including the normalized XML SHA-256. PHPUnit compares each inventory against XMLDB and the installed DB columns. The original consolidated inventory is retained for compatibility with existing developer tooling.

## Remaining work / boundaries

This is a continued migration to the contract, not certification of arbitrary new games. The common collaborative controllers implement specific shared protocols rather than arbitrary game rules. The experimental report-history transport now delegates format-specific policy to the owning provider. Full participant history transport and the individual deletion of ambiguous/shared data must be completed and exercised before claiming isolation over the entire lifecycle. The legacy shared services support up to nine seats in variable-size Split modes; other modes retain their declared seat limits and identity mechanisms; new mechanisms may need new common services. A source-less game may omit use of the bank; a direct call to `get_qbank()` then raises a clear error. Dedicated GUID pages must be protected by the owning type; the common dedicated GUID gate is an admission check and does not issue or authenticate type-owned session credentials. Existing settings-only backups of valid Quiz activities remain readable; historical unsupported identity/mode combinations may require review.

No new educational game is included in the main package. The separate contract fixture was installed on the development site in 14x and passed five native tests for discovery, settings, scoped storage/deletion, cross-type isolation and backup policy/roundtrip. Real gameplay and optional advanced provider contracts are not certified by a source-less fixture. Further types must pass their own create/edit/play/backup/restore/export/delete checks, isolation and rollback tests.

## Approved erasure contract (14h)

`type_erasure_provider` is optional and separate from the mandatory lifecycle data contract. It owns mode-level policy, direct-reference diagnostics, attempt-specific historical eligibility, shared-history checks and deletion of type-owned actor records. The parent still controls the approved lists, identity resolution, lock, transaction, derived common statistics and shared-data safeguards. Providers must not acquire conflicting locks, commit, delete shared records or invoke the parent erasure recursively. A type without the optional contract cannot enter the individual or context privacy-erasure pipeline. The parent checks all installed type boundaries before approved deletion. Existing Quiz restrictions remain: reviewed solo accounts in disabled activities, offline-only individual GUID erasure, and conservative context-wide cleanup. From 14r, the parent can validate and purge a whole disabled activity using the shared voting or ArgueGraph protocol, with terminal state and ownership checks. It retains global GUID rows. The protocol is resolved through the type provider; individual shared-station erasure remains blocked. Compatibility discovery uses a trusted provider SQL predicate with fixed aliases `g` (activity) and `au` (actor), never a client-supplied SQL fragment.

## Validation

Base: 14h, confirmed by the user: 108 PHPUnit tests, 19,489 assertions; no Moodle-CS findings. This version adds four integration/contract tests for history dispatch, protocol opt-in, dedicated GUID admission and route validation, and extends the existing archive transport test. Run the entire PHPUnit suite and Moodle-CS, and then Behat and actual player workflows on a clean test site. Production deployment and release submission remain pending.

## Optional report history contract (14i)

`type_history_provider` separates the archive codec and mode eligibility from common file storage and transport. Format 2 retains its original XML representation and existing ArgueGraph canonical bytes. The parent chooses the handler from the stored activity or the restore settings, never from the contents of the archive. `history_transport::pack` and `unpack` now require the activity configuration as their second argument. Existing report-only archives remain readable for supported ArgueGraph GUID activities. Other providers must validate a distinct type-specific archive discriminator and must not accept another type's format.

The parent enforces the offline flags, capabilities, payload limit, file scope, disabled destination, empty common and type-owned data and activity lock. The provider implements the stricter transport-specific archive eligibility. This does not implement full participant backup/restore or enable production report imports. The older CLI-only ArgueGraph archive codec and shared-history operations are still present as reusable specialised code; generic lifecycle certification remains pending. No new game is included.

## Shared collaboration protocol (14i)

`type_collaboration_provider` is an optional explicit opt-in to the existing voting or ArgueGraph engines. The stored mode must match the declared protocol. A different game with a mode named `arguegraph` or `majority` is not automatically accepted by these controllers. The existing engine, storage format and phase rules remain unchanged; the historical Split browser-test route is removed. Low-level calls to the shared engine now also require a compatible declared protocol. Privacy policy callbacks receive complete stored activity settings rather than fixed field subsets. Other types may provide entirely separate controllers and services under their own directories. Dedicated page declarations reject non-relative routes, traversal and URL parameters. The common gate now supports a non-shared dedicated GUID page via `legacy_access::require_dedicated_guid_gate`; that page must repeat the admission check and enforce its own session authentication. Dedicated routes never qualify as legacy session endpoints. Moodle-account launch also checks the play capability before redirecting learners.


## Optional participant transport contract (14j–14l)

`type_participant_provider` is an optional contract. A provider explicitly opts in for an activity configuration,
projects its own records, validates/remaps references through `participant_mapping`, and restores them in the
parent's activity lock and participant transaction. Providers must not acquire conflicting locks, commit the
transaction, or write another type's data. The parent owns the format-3 envelope, userinfo permissions, common
actor/grade/statistics/state allowlists, native user and bank-entry annotations, destination emptiness, period
bounds and shared-resource identity mapping. A type without the contract cannot transport populated activities
through format 3. Formats 1 and 2 retain their existing meanings.

The initial implementation supports disabled Moodle-account Alone with heuristic selection and completed
single-choice attempts. It preserves periods, maps bank entry IDs separately from question-version IDs and
answer IDs, and remaps layout permutations. Current bank mappings and matching question/answer content are required; entries with multiple historical versions, ambiguous
identities, shared/opaque/IRT data, missing resources and unfinished attempts are refused. Same-site external
banks require verified original question identity and a native mapping. Session and attempt credentials are
regenerated, sessions expired, and IP addresses and caches omitted. The decoded payload limit is 2 MiB and
individual lists are limited to 20,000 records. This is not full participant-history transport for all modes.

The 14i base has 112 confirmed tests and no Moodle-CS findings. Four new tests cover direct mapping, rollback,
unsupported data and real native backup/restore. Run the entire suite and Moodle-CS on Moodle 5.3 before use.
Shared individual erasure, all-mode history, real second-type installation and Behat remain pending. No new game.

### Online IRT extension (14k)

The existing format 3 heuristic schema is unchanged. For activities whose selection is exactly `irt`, the parent
requires one additional common table list, `mmogame_as_irt`. It validates question and period references, finite
numeric estimates, validity flags and uniqueness of each period/question pair. Online person and attempt
estimates already belong to the common grade and type-owned attempt records, respectively. All records are
restored in the same participant transaction. Archives cannot be switched between heuristic and IRT selection.
Saved report keys/results and nonzero `thetafull`, `difficultyfull` or `irtrank` values in IRT activities are refused;
no filters or offline report data are copied. The existing heuristic aggregate checks still apply to any historical
heuristic rows. The transport does not establish that estimates are causally attributable or enable individual IRT
erasure. No additional game, database schema or production privacy policy is introduced.

14j passed 116 Moodle tests (19,591 assertions). Four new tests cover IRT direct mapping, rejection of duplicate
or offline estimates and cross-algorithm payloads, native controller roundtrip, and rollback of malformed IRT
payloads. Run the entire suite (120 expected tests) and Moodle-CS before considering this candidate validated.

### Saved IRT report extension (14l)

The optional `savedirt` member of participant format 3 transports completed report headers, item estimates and
person estimates from the common IRT tables. It is available only if the installed participant provider also
implements `irt_provider` and declares support for IRT. The selection algorithm may be heuristic or online IRT.
Old format-3 envelopes remain valid without this member. All report owners (including teachers who never played)
are annotated as Moodle users. Restore never uses archive IDs as destination database IDs: it remaps report
owners, persons and question entries and allocates new report keys. Item and person rows must agree on matrix totals,
periods, unique identities, contiguous positions and finite estimates; uncomputed reports are refused.

The existing report filter compiler is used to canonicalize portable predicates. Equality/IN on actor or activity IDs
is remapped; foreign activity IDs, missing actors, ID inequalities and invalid syntax are refused. Period predicates
retain their meaning. Filters are not executed during transport. Historical question labels and estimates are preserved
as report snapshots, not recomputed. The shared participant lock and transaction cover report writes and rollback.
The report extension has an additional 20,000 total row cap; the full payload remains capped at 2 MiB.
Nonzero offline/full common estimates and IRT ranks in IRT selection remain unsupported because their attribution is
not established by the saved report tables. Shared participation and all-mode privacy erasure are still pending.
No database schema changes or additional games. Four new Moodle integration tests (124 expected in total).
14k passed 120 tests, 19,656 assertions and zero Moodle-CS findings; run Moodle 5.3 integration and Moodle-CS for 14l.

### Completed legacy pair transport (14p)

The optional `type_pair_participant_provider` extends `type_participant_provider` without changing the existing
contract for other types. Providers declare a `duel` (two completed sides) or `single` (one completed side)
policy for the common legacy pair table. The parent preserves the portable `pairs` list and actor slots 0–7,
remaps pair identities before restoring type-owned attempts, and verifies the pair membership and period of
all attempts. The Quiz provider opts in for Aduel and QuizSplit with Moodle accounts and heuristic or online
IRT selection. QuizSplit's implicit natural answer layout is converted to explicit mapped positions. A duel
requires matching contiguous question-round sequences for both actors; duplicate attempt numbers are refused.
Unmatched duels, unfinished groups or attempts, and unknown pair references fail closed. Shared positive
`numteam` values in common grade/statistics rows remain unsupported. Session keys and attempt keys are not
transported. Existing Alone and voting payload schemas remain unchanged. No new database table or game is added.
Five integration tests (143 expected in total) cover direct transport, rejection and rollback and the native
Moodle backup/restore controllers. 14o passed 138 tests and 20,364 assertions; real 14p tests remain pending.


### Terminal ArgueGraph report transport (14q)

The existing report provider can capture a disabled current terminal roster together with previous terminal
sessions, without advancing the epoch. Ordinary historical projection keeps its old default of omitting the
current roster. Transport rejects nonterminal rosters and mixed or opaque gameplay under the activity lock.
Format 2 retains its existing schema, pseudonymous session-local player labels and offline-only guard. No actor,
GUID, profile or request credentials are transported; restore still creates a private report archive, not playable
state. Reports are not equivalent to full user-data backup or guaranteed anonymous data. Full ArgueGraph GUID
participant transport needs an explicit identity and revocation model; it remains unsupported.

14p's two fixture errors were caused by duplicate global session keys across test activities. Fixture keys now
use the activity, slot and period, and tests verify that restore does not reuse source keys. Direct pair roundtrip
coverage includes both algorithms for both modes. Two additional report integration tests (145 expected).

### Approved paired-account erasure (14s)

The optional `type_pair_erasure_provider` combines the existing erasure and pair participant contracts and adds
read-only `validate_pair_erasure`. The core validates terminal pair envelopes and independently attributable
Moodle accounts, then the provider checks its complete attempt history (pair membership, period, sequence,
terminal answers and foreign references) without requiring the original question version or answer content.
The parent groups approvals by activity, locks all activities before validation, requires both sides of every
affected duel to be approved, and subtracts verified heuristic contributions before removing account rows.
Single-player groups can be removed separately. Other participants and unrelated pairs are retained. The whole
batch fails before mutation or rolls back. Multi-slot accounts, GUID, IRT, shared statistics and nonterminal
or ambiguous data are still unsupported. This is not a new HTTP or CLI deletion endpoint. No schema changes.
Six new Moodle integration tests (157 expected); 14r passed 151 tests and 21,067 assertions.


### Historical pair detachment (14t)

The approved paired-erasure planner may detach a terminal historical duel when precisely one independent Moodle
account is approved and the activity uses heuristic selection. The parent still validates all affected scopes and
complete provider-owned attempts before writing. It removes the approved actor's direct data and subtracts verified
heuristic contributions in the same transaction. The canonical pair keeps its ID and period, places the survivor in
`auserid1`, sets `auserid2` to NULL, sets both closed flags, and clears the second-side timing/tools, shared timing,
time limit and original rank. The survivor's own pair timing/tools, responses and grades are retained. A subsequent
approved erasure of the survivor removes this pair. There is no synthetic actor or retained opponent identifier.
This is scoped deletion and direct unlinking, not an assurance of irreversible anonymisation; existing copies
and indirect contextual inference are outside the operation.

Format 3 validates detached historical pairs and retains duel-specific contiguous round checks for one surviving
side. Normal two-sided pairs still require both members and equal question rounds. The settings path and legacy
teacher controls guard the historical period floor and protocol under the same activity lock. Current-period
joint erasure rules remain unchanged. No new tables, fields or type-specific dependency on the Quiz implementation
are required. Four additional Moodle integration tests (161 expected), with 14s confirmed at 157 tests.


### GUID voting context erasure (14w)

The existing voting protocol validator now accepts the Moodle and hashed collaboration GUID namespaces,
using the provider-declared mode protocol and the stored identity kind. It verifies actor slots, existence
of the identity, the station key, question snapshot and terminal event replay under the existing lifecycle
lock and transaction. Only context-wide approval is supported. Shared GUID registry rows remain untouched.
No GUID identity is treated as a Moodle user ID, and no new backup policy or individual erasure endpoint
is introduced. Mixed or nonterminal history still fails closed. Approved context lists are resolved before
mutation to avoid partial erasure or an unhandled TypeError on a missing context.


### Approved context resolution and independent type fixture (14x)

Approved Moodle context IDs are resolved explicitly before any user export or erasure. Missing IDs fail closed without
using the core context-list iterator, which recursed in the 14w Moodle 5.3 regression. Existing foreign context filtering
and per-component approvals remain unchanged. The mode registry now checks declarations that dispatch into a subplugin:
a private `type/<name>/` page, `mmogametype_<name>` class namespace or AMD module must belong to the owning type.
Common parent pages and services remain available. This does not sandbox installed PHP or establish that a provider is safe.

The separately distributed `contractfixture` test subplugin has a dedicated read-only page, an independent synthetic
counter table and no bank, IRT, collaboration or participant transport. Its five PHPUnit methods exercise native discovery,
settings and empty-userinfo projection, scoped deletion and cross-type protection, refusal of unsupported userinfo data,
and an empty source-less activity's native Moodle backup/restore controller roundtrip. It is intentionally excluded from
production archives. Install and uninstall it through Moodle only on an isolated test site; remove fixture activities first.
The base suites expect 173 tests; the optional fixture adds five. All real Moodle tests remain pending for 14x.


### Locked export and snapshot selection (14y)

The account export projector now reuses the shared activity lock before reading actor, report and attempt rows. It rechecks the course module scope and refuses a nested request for a different activity. The Moodle writer receives a detached projection after the lock is released; an export is a snapshot, not an atomic transaction spanning all approved activities. Ordinary backup dispatch chooses format 1 or 3 while holding one activity lock, including the empty-userinfo check and the supported participant projection. The captured user and question IDs remain the basis of native annotations. Offline format 2 retains its separate eligibility and lock handling and requires an isolated operator-controlled site. Recycle-bin settings-only backups remain allowed for modules with deletion pending. No archive schema or IRT parameters are changed.

14x: 178/178 native Moodle tests, 21,524 assertions; 18 Moodle-CS findings only in the optional fixture. 14y adds two native tests, fixes fixture documentation/layout, and provides a separate two-process synthetic counter probe. See `docs/release_validation.md`.


### Unused voting registration erasure and acceptance boundary (14z)

The shared voting erasure validator is reused under the existing ordered activity locks and batch transaction. An
approved Moodle account can remove its station registration rows only if all activity/type dependencies validate,
all voting rounds are terminal, no target round or membership/event/profile exists, no portable restored history is
present, and the station has no active legacy session. The account itself, other stations, the question bank and the
GUID registry are retained. The whole batch is planned before the first write. This is not individual erasure of
learners sharing a populated station, and does not add an independent GUID approval or authentication mechanism.

The additional native tests exercise both voting modes, preservation of populated stations, batch refusal, profiles
and the settings-only/userinfo distinction for populated GUID voting. 14y passed 180 tests and 21,539 assertions;
14z expects 179 main tests or 184 including the separate fixture. The fixture's worker completion wait is bounded
and both exit statuses are checked. Final database and browser acceptance remain separate from the provider contract.

See [release validation](release_validation.md) for the current release and supported scope.
