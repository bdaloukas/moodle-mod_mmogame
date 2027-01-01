# ArgueGraph — flexible phase one and correct-count matching

**Release 2027010101: regular Quiz mode (production-oriented candidate).** GUID stations require direct HTTPS (or local loopback), a PIN of at least six digits and the site/activity access rules. Renew native and public-HTTPS validation before deployment. The mode is included as part of the full plugin; historical patch installation steps do not apply. See [current release validation](../../../docs/release_validation.md) for data-handling limits. Previously configured fixed-count sessions retain their matching rules.

The ArgueGraph entry points, player AMD module, Quiz report renderer and dedicated stylesheet are located in the Quiz subplugin. The shared engine, GUID service and persistent audit-event identities retain their parent-plugin locations.

Configuration: 0 (default) = teacher decides when to close phase one. Positive count retains the old fixed-count option. The frozen bank is limited to 100 eligible distinct questions and 1,000,000 bytes of JSON; the teacher need not set a target. All stations must enrol before start. At least one left and one right player must have answered before matching. The teacher closure runs under the existing game lock; accepted initial votes are immutable and late submissions are rejected. Only common submitted items are compared or enter discussion. The raw count of correct submitted answers is computed exclusively from the frozen server answer key. Matching maximises total common-item Hamming distance, then total absolute correct-count gap, then (MIN_MOVES strategy) minimises moves. Raw correct counts reflect opportunity and speed as well as accuracy; they are not a pure ability estimate. Empty answers are not counted as wrong. A pair with no common answers has no discussion queue. Partial scores use actual answered/comparable denominators; change is unavailable when denominators differ or unresolved items remain.

For regression coverage use the Moodle PHPUnit and Behat suites described in the current release validation record. Existing history Format 2 and privacy features remain experimental. The flexible history projection has additional fields; do not assume interchange with older builds.

## Additional collaborative practice

After the initial disagreement queue is processed, each pair receives one fresh eligible
question at a time, excluding entries answered individually by either member. Correctly
answered extra items are retired; a previously incorrect consensus may be scheduled again. The initial snapshots are not modified. Candidate snapshots
are frozen when collaboration starts (at most 100 additional entries and 1,000,000 bytes).
The session completes automatically if every pair exhausts its queue and eligible pool, including
eligible incorrect repeats. Teacher termination remains available at every active point.

After both players submit an extra ballot, show individual correctness immediately on the shared
display. If choices differ, discussion continues with a new bilateral ballot; only consensus updates
the pair model. Original disagreements still do not reveal correctness during collaboration.
Incorrect consensuses can be repeated after 5 further extra consensuses (heuristic) or 5/7 (IRT,
depending on current difficulty and ability). Fresh questions fill the interval where available;
if the fresh pool is exhausted, eligible incorrect items may return earlier. At most 10 presentations
per item and pair are allowed as a safety bound. Previous incorrect consensuses stay in
the compact optional `previous` history, including when a teacher stops during a repeat. The final
extra score uses the latest completed consensus per distinct item: an interrupted retry is marked
unresolved in the item record, but its earlier completed answer still counts in the score.
The practice CSV includes prior incorrect choices, their ballot counts and the scored choice. Old archives without `previous` stay readable.

The activity selection setting chooses heuristic or online IRT. The shared ranking priorities
and Rasch gradient are reused from Quiz; additional practice uses independent session-local
observations and no legacy player, attempt or grade records. Initial individual answers seed
the estimates; a consensus supplies one pair observation. No answer is invented for unresolved
questions. Additional results are separate from the original ArgueGraph indicators and available
in pair feedback, the teacher report, CSV and optional historical-report archive fields.

The authorised teacher can confirm End collaboration and show results at any point in the
collaborative phase. The latest revision of that same epoch is stopped under the activity lock;
completed agreements are retained and pending/queued questions close without scores.
Active sessions started before this upgrade do not acquire a new candidate pool. Report
archives remain report-only and subject to existing size limits; full playable collaborative
participant restore and individual shared-data erasure are not enabled.
