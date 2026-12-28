# Spec — the time budget of a series erasure, and no foreign key to an identity

Status: in-review

## Intent

Close what doc-9 left open, under the owner's decisions of 2026-12-02: a series erasure bounds its own time and answers
with what remains, and the repository stops stating how many foreign keys the database holds and asks instead whether
one references a person.

## Measured

FrankenPHP 1 with PHP 8.5 (ZTS) in the dev stack, through Caddy, with a throwaway route that waits:

| Question | Answer |
|---|---|
| Does `max_execution_time` (30 s) apply to a worker request, and to waiting? | Yes. `sleep()` and a `Process` wait die at 30.0 s; `pg_sleep(40)` returns and dies at 40 s. A fatal error, HTTP 500, worker restarted |
| Can a request arm its own? | Yes: `set_time_limit(5)` ends at 5.1 s; `set_time_limit(300)` lets 150 s through |
| Does Caddy cut a silent answer? | No: 75, 130 and 150 s answered 200, over HTTP/2 and HTTP/1.1 |
| Is Next on the path? | No: `/api` goes to PHP |
| How long does the PWA's client wait? | 30 s by default (`FetchHttpClient`), overridable per request; no PWA code calls the route |
| Does a request its client abandoned go on? | Yes, to its end |
| Longest one version may run by its own bounds | 125 s: ledger write 10, three locks at 5, ten statements at 10 |

## Decisions

1. **Budget 15 s, counted from before the closing.** 15 + a ledger write at its 10 s bound + one lock wait of 5 s is the
   client's 30 s. *Discarded:* 20 s (the target), which leaves nothing for the version that starts last.
2. **PHP's limit is armed per erasure**, past budget + 125 s + one 5 s lock wait + 30 s of margin (175 s for a series, 155 s for one
   document), because no start budget fits a version at
   its bounds under 30 s. The single-document route had the same defect (125 s of bounds under a 30 s fatal limit) and is
   repaired the same way. *Discarded:* `transaction_timeout`, which ends the connection and makes a slow success unknown.
3. **The first version is always started**, whatever the closing waited. It advances only if its ledger write lands within
   10 s; past that the adapter ends it and the run answers 503.
4. **A partial run is a 200 with a non-empty `remaining`**, the shape the contract already had. *Discarded:* a problem
   type, which would report an erasure that did what it said as a failure.
5. **A stopped run has its own problem type**, `document-series-erasure-stopped`. *Discarded:* keeping the single
   erasure's types with another title, since the Spanish catalogue holds one title per type and a `detail` would turn the
   translation off.
6. **The closing, the final closing and the reopening wait at most 5 s** for the series row (the director's decision), in
   the transaction of the closing; nothing else calls them.
7. **A version that keeps failing still comes first** (the director's decision): documented with its way out.
8. **The foreign-key test is functional**, not an artifact gate: its subject is the migrated schema.

## Acceptance criteria and evidence

| AC | Evidence |
|----|----------|
| No version is started once the budget is spent; what was erased is durable, the rest is whole, the series stays closed; a repeat finishes | `SeriesErasureBudgetFunctionalTest::aSeriesErasureStopsStartingVersionsOnceItsBudgetIsSpentAndARepeatFinishes` |
| Every call starts at least one version, whatever the closing waited | `…::everySeriesErasureStartsOneVersionHoweverLongTheClosingWaited` |
| The closing's wait is spent from the budget | `…::theTimeTheClosingWaitsIsSpentFromTheBudget` |
| A held series row stops the closing at its bound, with nothing erased | `VersionSlotPairsFunctionalTest::aSeriesErasureMeetingATakeInFlightStopsAtItsLockWaitAndARepeatListsTheVersionTheTakeFiled` |
| A stopped run says so in English and Spanish | `DocumentVersionRoutesFunctionalTest::aStoppedSeriesErasureSaysThatVersionsMayRemainInBothLanguages` |
| A partial run is logged as a warning | `SeriesErasureBudgetFunctionalTest::aRunThatLeavesVersionsIsLoggedAsAWarningAndAFinishedOneIsNot` |
| A repeat whose ledger fails does not reopen the series | `…::aRepeatWhoseFirstLedgerEntryFailsLeavesTheSeriesClosed` |
| The route answers 200 with `remaining`, then finishes | `DocumentVersionRoutesFunctionalTest::aSeriesErasureItsBudgetCutShortAnswersWhatRemainsAndARepeatFinishes` |
| Both erasure routes arm PHP's limit past their longest run, after the password and before the erasure | `DocumentVersionRoutesFunctionalTest::anErasureArmsPhpsLimitPastTheLongestItCanRunAfterTheProofAndBeforeItStarts` |
| The budget fits what it is derived from | `ErasureLimitsTest` |
| No foreign key references `identity_user`; the query sees keys; a planted one is named | `NoForeignKeyToAnIdentityFunctionalTest` (three cases) |
| No count of foreign keys remains | `git grep`; `CLAUDE.md`, `docs/rules/database.md`, `api/.person-reference-policy` |

## Verification

| Check | Exit |
|---|---|
| `make php.unit` whole (7844 tests, 19 skipped) | 0 |
| `make php.behat` whole (772 scenarios) | 0 |
| `make php.stan` | 0 |
| `make -k php.quality`, `make -k php.quality.dry-run` | 2: the only red is `composer.check.missing-deps`, which this container cannot run (no `apcu`); CI decides it, and no new package is imported |
| `make bmad.status.audit` | 0 |

Mutations run and seen red, each then restored: the `$position > 0` guard dropped; the budget read moved below the
closing; the closing's `lock_timeout` removed, against a series row held by a second connection; the two log messages
swapped; the time limit armed after the erasure, on each route. Not run: the PWA suites (no `pwa/` change), a slow
`restic`, and the armed limit through the real erasure route under FrankenPHP (a test double records it; a throwaway
route measured the mechanism).

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor read the pull request (#1466) at `0b4ba959`. Their consolidated
findings were ten, two of them decided by the director (decisions 6 and 7); all ten were applied in the same pull request.
