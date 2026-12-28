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
2. **PHP's limit is armed per erasure**, past budget + 125 s + 30 s of margin, because no start budget fits a version at
   its bounds under 30 s. The single-document route had the same defect (125 s of bounds under a 30 s fatal limit) and is
   repaired the same way. *Discarded:* `transaction_timeout`, which ends the connection and makes a slow success unknown.
3. **The first version is always started**, so a repeat advances whatever the ledger costs.
4. **A partial run is a 200 with a non-empty `remaining`**, the shape the contract already had. *Discarded:* a problem
   type, which would report an erasure that did what it said as a failure.
5. **The foreign-key test is functional**, not an artifact gate: its subject is the migrated schema.

## Acceptance criteria and evidence

| AC | Evidence |
|----|----------|
| No version is started once the budget is spent; what was erased is durable, the rest is whole, the series stays closed; a repeat finishes | `SeriesErasureBudgetFunctionalTest::aSeriesErasureStopsStartingVersionsOnceItsBudgetIsSpentAndARepeatFinishes` |
| Every call starts at least one version | `…::everySeriesErasureStartsOneVersionHoweverLongTheFirstOneTakes` |
| A repeat whose ledger fails does not reopen the series | `…::aRepeatWhoseFirstLedgerEntryFailsLeavesTheSeriesClosed` |
| The route answers 200 with `remaining`, then finishes | `DocumentVersionRoutesFunctionalTest::aSeriesErasureItsBudgetCutShortAnswersWhatRemainsAndARepeatFinishes` |
| Both erasure routes arm PHP's limit past their longest run, after the password | `…::anErasureArmsPhpsLimitPastTheLongestItCanRunOnceThePasswordIsProven` |
| The budget fits what it is derived from | `ErasureLimitsTest` |
| No foreign key references `identity_user`; the query sees keys; a planted one is named | `NoForeignKeyToAnIdentityFunctionalTest` (three cases) |
| No count of foreign keys remains | `git grep`; `CLAUDE.md`, `docs/rules/database.md`, `api/.person-reference-policy` |

## Verification

| Check (tree with `origin/main` 0b62868a merged) | Exit |
|---|---|
| `make php.unit` (7838 tests, 19 skipped) | 0 |
| `make php.behat` (772 scenarios) | 0 |
| `make php.stan` | 0 |
| `make -k php.quality`, `make -k php.quality.dry-run` | 2: the only red is `composer.check.missing-deps`, which this container cannot run (no `apcu`); CI decides it, and no new package is imported |
| `make bmad.status.audit` | 0 |

The three budget tests, the route test and the time-limit test were red before the code. Not run: the PWA suites (no `pwa/` change), the through-Caddy probes beyond the measurement, and a real slow `restic`.

## Where the review layers ran

Pending.
