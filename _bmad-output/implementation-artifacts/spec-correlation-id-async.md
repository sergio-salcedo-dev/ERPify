---
title: One correlation id from the request to its last queued consequence
status: done
branch: feat/shared-correlation-id-async-oqrd
---

# Quick spec — correlation id propagation into async messages (roadmap 0.4)

## Intent

The roadmap says of module 0.4: "Stamped on audit_log rows; propagation into async messages is unverified". Measure
what the id reaches, then make one user action followable end to end: request, queued message, handler, retry, dead
letter, and whatever the handler itself publishes.

## Measured state before the change

| Question | Measured on `origin/main` (`cfcc6f9`) |
|----------|----------------------------------------|
| Where is the id minted? | `CorrelationIdListener`, `kernel.request` priority 1024: a UUIDv7 per main request, on the `_correlation_id` request attribute. |
| Is an inbound header accepted? | No. `X-Correlation-Id` is ignored, not validated, by decision; `CorrelationIdOwnershipGateTest` pins that one file names the header. |
| Response header / problem body | Yes — `X-Correlation-Id` on every main response, `correlation-id` in every problem body. |
| Log records | Two emitters only, in their own context: `ExceptionResponder`'s error line and `SearchObservabilityListener`'s lines. No Monolog processor; every other record had none. |
| `audit_log` rows in a request | Yes — `SealedAuditEntryFactory` read the attribute of the CURRENT request, so a sub-request minted a second id. |
| `audit_log` rows off-request | A fresh id PER ROW: two rows written by one handler, command or tick shared nothing. |
| Sentry | Nothing: no tag, no scope use anywhere in `api/src`. |
| `event_store` row | `metadata` always `{}`; the key was reserved by ADR D9 and never written. |
| Message dispatched to `async` | No stamp. The envelope carried no trace of its request. |
| Handled by `messenger_worker` | No id in scope. Worker records had none; an audit row minted its own. |
| A handler that dispatches further messages | Nothing to inherit. |
| Retry / `failed` | Nothing carried; `messenger:failed:status` listed no correlation id. |
| Scheduler tick, console command | No id for the unit of work; each audit row its own. |
| FrankenPHP worker mode | No state to leak: the only holder was the request object. |
| PWA | Reads the header and the problem body; sends nothing. No defect, no change. |

## Decisions

All taken by the implementing agent or applied from the review below; none is a persistence-strategy or
aggregate-boundary call. The one decision left to the owner is the §7 item under *Records kept elsewhere*.

- **One reader, `CorrelationContext`** (`Shared/Correlation/Application`), resolved delivery → main request → process.
  The audit seal, the `event_store` envelope, the log processor, the Sentry hooks, the stamping middleware, the error
  responder and the search listener all ask it. Discarded: one stateful holder written by `CorrelationIdListener` — the
  attribute stays the request's source of truth and the ownership gate pins who names it.
- **The request scope lasts through `kernel.terminate`.** The kernel pops the request first; the context remembers the
  id from just after it is minted until the bottom of the terminate phase. Discarded: leaving those records on the
  process id, a different value that joins them to nothing of their request.
- **A `CorrelationIdStamp`, added by a dispatch middleware only when absent.** That single rule gives inheritance
  (a handler's dispatch is a new envelope), and persistence across delivery, retry and `failed` (a stamped one is left
  alone). Discarded: a field on `DomainEvent` (domain payload carrying transport lineage; misses non-event messages).
- **The delivery scope follows worker events, not a receiving middleware** — the brief proposed a middleware. The
  retry decision, the hand-over to `failed`, the Sentry capture and the leaked-transaction report run after the bus
  returned. Opened on `WorkerMessageReceivedEvent`, closed on `WorkerRunningEvent` at `-1000`: below every application
  listener of that event, above Messenger's service reset.
- **A delivery is stamped on receipt with the id it runs under** when it arrived unstamped or with a non-canonical
  stamp, so a failure ahead of the stamping middleware cannot retry under a new id each time.
- **An inbound header stays ignored.** The brief's "strict validation, otherwise mint" is weaker than what the tree
  already decided and gates.
- **No causation id.** Every member of a chain shares the correlation id and nothing reads a parent pointer.
- **`event_store`: the reserved `metadata.correlation_id` key, no schema change, no backfill.** The column's existing
  GIN index now takes a posting per append; measured below.
- **Every log record gets `extra.correlation_id`** (a processor on every channel); emitters' contexts are unchanged.
- **Sentry: a `correlation_id` tag set at send time** on errors and on transactions. Discarded: scope tags per request
  and per delivery.
- **`getMainRequest()` rather than `getCurrentRequest()`** — a sub-request answers its parent's id.

## Acceptance criteria

1. A handler runs under the id of the request that published its message — in-memory (serialised) and Doctrine.
2. An audit entry sealed inside a handler carries that id.
3. A message a handler publishes carries and runs under the same id.
4. Consecutive deliveries never share an id they were not published under; an unstamped one gets its own.
5. A retry and the dead letter keep the id; the worker's own failure records carry it.
6. A scheduler tick runs under an id of its own, distinct per tick and from the worker's.
7. The default bus stamps what it queues.
8. An `event_store` row records the publisher's id.
9. Every channel's logger carries the processor; a Sentry error and a Sentry transaction are tagged.
10. One kernel serving several requests carries nothing from one into the next, a delivery scope left open included.
11. A request attribute or a carried stamp that is not a canonical UUIDv7 is not adopted, and is never printed.
12. `messenger:failed:status` reports each dead letter's id, and `—` / `null` when it has none.
13. The report of a transaction a handler leaked carries the delivery's id; no application listener of the worker
    moving on runs after the scope closes.
14. An unstamped delivery that fails ahead of the stamping middleware keeps one id through its retry to its dead letter.
15. A message brought back from the failure queue runs under its original id.
16. A message handled in process runs inside its publisher's scope and opens none.
17. The response header, the problem body, the per-error line and what the processor would stamp name one id; an
    exception in a sub-request reports its main request's.
18. What runs in a request's terminate phase answers that request's id, and the scope closes below every other
    listener of the phase.
19. A delivery is answered ahead of a request, and the request again once the delivery is left.
20. Only the middleware and the worker listener construct the stamp; only the worker listener opens a delivery scope;
    only the context reads the request attribute.

## AC → test matrix

`Propagation` = `CorrelationPropagationFunctionalTest`, `Boundary` = `CorrelationDeliveryBoundaryFunctionalTest`,
`Scope` = `CorrelationScopeResetFunctionalTest`; the first two drive a rig bus with the real middleware under a real
worker, with the application's delivery listeners read off the container's dispatcher.

| AC | Test |
|----|------|
| 1, 2 | `Propagation::aHandlerRunsUnderTheIdOfTheRequestThatPublishedItsMessage` (×2 transports) |
| 3 | `Propagation::aMessageAHandlerPublishesInheritsTheIdOfItsCause` (×2); `StampCorrelationIdMiddlewareTest` |
| 4 | `Propagation::eachDeliveryRunsUnderItsOwnIdAndNoneInheritsThePreviousOnes` (×2); `CorrelateWorkerDeliveryListenerTest` |
| 5 | `Propagation::aRetryAndTheDeadLetterKeepTheIdAndSoDoTheWorkersOwnRecords` (×2) |
| 6 | `Propagation::aSchedulerTickRunsUnderAnIdOfItsOwn` (a real `SchedulerTransport`) |
| 7 | `Propagation::theDefaultBusStampsWhatItQueuesWithTheRequestsId` (the container's bus) |
| 8 | `Propagation::anEventStoreRowRecordsTheIdOfTheRequestThatPublishedIt`; `PrimitivesDomainEventSerializerTest`; `features/shared/correlation/event_log.feature` |
| 9 | `Propagation::everyChannelsLoggerCarriesTheCorrelationProcessor` (every `monolog.logger*` service, public and private); `CorrelationIdProcessorTest`; `SentryBeforeSendTest`; `SentryUploadRedactionTest` (transaction); `Boundary::theErrorReportOfAFailedDeliveryIsTaggedWithItsId` |
| 10 | `Scope::aLongLivedKernelCarriesNoIdFromOneRequestIntoTheNext`; `ScopedCorrelationContextTest::aResetForgetsTheDeliveryTheRememberedRequestAndTheProcessId` |
| 11 | `ScopedCorrelationContextTest` (eight attribute shapes; a non-canonical stamp); `MessengerDeadLetterReaderTest::aStampThatIsNotACanonicalIdIsReportedAsAbsent`; `Boundary::aDeliveryCarryingAStampThatIsNotCanonicalDeadLettersUnderTheIdItRanWith` |
| 12 | `MessengerDeadLetterReaderTest`; `FailedMessagesStatusCommandTest` (with and without an id) |
| 13 | `Boundary::theReportOfATransactionAHandlerLeakedCarriesThatDeliverysId`; `Boundary::noApplicationListenerRunsAfterTheDeliveryScopeCloses` |
| 14 | `Boundary::anUnstampedDeliveryThatFailsBeforeTheBusStampsItKeepsOneIdToItsDeadLetter`; `CorrelateWorkerDeliveryListenerTest` |
| 15 | `Boundary::aMessageBroughtBackFromTheFailureQueueRunsUnderItsOriginalId` |
| 16 | `Boundary::aMessageHandledInProcessRunsInsideItsPublishersScope` |
| 17 | `Scope::theHeaderTheProblemBodyTheErrorLineAndTheContextNameOneId`; `Scope::anExceptionRaisedInASubRequestIsReportedUnderItsMainRequestsId` |
| 18 | `Scope::whatRunsInARequestsTerminatePhaseStillAnswersThatRequestsId`; `Scope::theScopeClosesBelowEveryOtherListenerOfTheTerminatePhase`; `RequestCorrelationScopeListenerTest` |
| 19 | `ScopedCorrelationContextTest::aDeliveryIsAnsweredAheadOfARequestAndTheRequestOnceItIsLeft` |
| 20 | `CorrelationIdOwnershipGateTest` (six assertions) |
| receive order | `Propagation::onlyTheClockIsSetBeforeTheDeliveryScopeOpens` |

AC 17's "what the processor would stamp" is read by a probe registered in the test container, because the test
environment gives the error responder a buffering logger that is not a Monolog one: the probe records what the context
answers just ahead of the responder, which is the value the processor reads.

## Falsification

Each planted on the tree, the correlation tests re-run, then reverted:

| Mutation | Result |
|----------|--------|
| the listener's `WorkerMessageReceivedEvent` subscription removed | 10 failures |
| the delivery scope never closed | 3 failures |
| the middleware removed from `messenger.bus.default` | 1 failure |
| `reset()` keeps the process id | 2 failures |
| the received priority lowered to `-2048` | 1 failure |
| the running priority back to `0` | 2 failures (the leak report, the structural case) |
| no stamp on receipt | 5 failures |
| the request read ahead of the delivery | 1 failure |
| the request never remembered | 4 failures |
| the terminate priority raised to `4096` | 1 failure (the structural case) |
| the dead-letter reader printing the raw stamp | 1 failure |
| a third `new CorrelationIdStamp(`, a second `enterDelivery(`, a third reader of the attribute | 1 failure each |

Two claims were wrong before a test said so. The first priority case asserted the listener was first of all and was
red on the unmutated tree, because `SystemClockInitializer` runs at 4096; it now pins that the clock initialiser is the
only listener ahead of the scope. And the first cut closed the scope at priority 0 beside the transaction boundary,
whose leak report then ran under the worker's id — found by review, not by a test of mine.

## Measurement — the `metadata` GIN index

`event_store_metadata_uuids_idx` indexed nothing while `metadata` was `{}` and now takes one posting per append.
PostgreSQL 19, the test database, inside one transaction rolled back at the end: 200 000 seeded rows, then five
alternating rounds of 20 000 appends per arm, both GIN pending lists flushed inside each round.

| Arm | min | median | max | median per row |
|-----|-----|--------|-----|----------------|
| `metadata = {}` | 2494 ms | 3553 ms | 5167 ms | 178 µs |
| `metadata = {"correlation_id": …}` | 2725 ms | 4254 ms | 4932 ms | 213 µs |

10 to 35 µs per append, inside the spread between rounds on a machine shared with other suites. Index 15 MB at
400 000 rows (300 000 correlated), payload index 21 MB, heap 87 MB. Not material; recorded in the ADR with what would
reopen it.

## Records kept elsewhere

- Decision and consequences, the rollback rule included: `docs/adr/event-driven-architecture.md` D8;
  `docs/deployment-guide.md` § Rollback; `docs/adr/event-store-and-projections.md` D9 amendment.
- **Open, for the project owner, before the first deployment:** the id joins an erased person's pseudonymised
  `audit_log` rows to un-erased records of the same act (logs, Sentry, the access log, which was measured to hold the
  request path beside the response header) — `PRODUCTION_SECURITY_CHECKLIST.md` §7, with its three options.
- Current state: `docs/architecture-api.md` → *Async & messaging*; `docs/api-error-contract.md` → *Observability*.

## Verification

Run in the worktree's own stack on the tree merged with `origin/main` at `0d705a05` — code head `cd8b88a5`:

| Check | Exit | Result |
|-------|------|--------|
| `make php.stan` | 0 | no errors |
| `make -k php.quality.dry-run` | 2 | three reds: `composer.check.missing-deps` (see below), and `php.cs-fixer.dry-run` and `php.md` on one test file, `RequestTransactionBoundaryListenerTest.php` — fixed, and that file then re-checked alone with PHPMD, PHP-CS-Fixer, PHPCS and Rector (each exit 0) and with `make php.stan` (exit 0) |
| `make php.deptrac` | 0 | `Violations 0`, `Uncovered 0` |
| `make php.unit` | 0 | 7152 tests, 75234 assertions, 19 skipped |
| `make php.behat` | 0 | 714 scenarios, 7255 steps |

`make -k php.quality` (apply) was last run whole one merge earlier (main at `31117cad`): exit 2, reds
`composer.check.missing-deps` and one PHPMD coupling finding on that same test file. It was not re-run after the
last merge; the dry-run above is the check of the final tree.

**`composer.check.missing-deps` cannot be verified in this container.** It stops at `Extension "apcu" does not
exist`, before it reads a single import, so a local red says nothing about the dependencies. The first record of this
change called that red environment noise, and it hid a real one: `ScopedCorrelationContext` imports
`Symfony\Contracts\Service\ResetInterface` and `symfony/service-contracts` was installed only transitively. It is
declared now, at the locked version. The gate is verified by CI: **"API Lint (PHP quality)" completed `success` on
head `cd8b88a5`**, as did "API Tests (PHPUnit)", "API Behat", "API Build (Docker)" and "Static".

On that same head "PWA (Node)" failed on one case, `RecordHistory.test.tsx › load more › … focuses the first new
entry` (`expect(element).toHaveFocus()`). This branch has no difference from `main` under `pwa/`, and the same job
passed on `main` at `0d705a05`; the case is not this change's and was not touched.

`api/composer.lock` was not written by Composer. The container's Composer cannot reach Packagist, and the host's is
an older release that rewrites the whole file. Its `content-hash` was set by hand to the value of Composer's own
formula over the merged `composer.json` — a formula checked first against both parents, whose known hashes it
reproduces — and the container's Composer 2.11.4 then reports `composer.json is valid` and nothing to install.

Three gates failed locally on a stale non-debug cache rather than on the change: `php.lint.prod-container` and
`php.lint.documents-ingest` boot a compiled prod container, which Symfony never freshness-checks, and a constructor
that gained an argument made the old one crash before `cache:clear` could replace it; the dev worker's private cache
did the same. Each passed after its cache directory was emptied. CI compiles from nothing and does not meet this.

Earlier in the work CI found two real defects of the first push — a case that read the Doctrine transport's delivery
order, which ties within a second, and an `#[AsEventListener]` that inferred its event from a parameter the fixers
remove — both fixed at the cause. Not run: the PWA suites (no `pwa/` change), `make php.scanner.integration`. No
migration.

## Where the review layers ran

All three ran on 2026-12-24 as parallel read-only subagents over head `cf60641`, launched by the coordinating session:
Blind Hunter (the recorded hostile pass), Edge Case Hunter and Acceptance Auditor. The pull request had no review
threads and no SonarCloud run on that head. Outcome, as consolidated by the coordinator:

| Finding | Outcome |
|---------|---------|
| G0 — the record called `composer.check.missing-deps` environment noise while it hid an undeclared `symfony/service-contracts` | applied: the package is declared; the checks tables say the gate cannot run locally and quote CI |
| C1 — the delivery scope closed before the transaction boundary's leak report (two layers) | applied: priority `-1000`, a rig case and a structural case |
| C2 — an unstamped delivery failing ahead of the stamping middleware retried under new ids | applied: stamped on receipt |
| C3 — a non-canonical stamp neither adopted nor replaced, and printable | applied: superseded on receipt; the reader reports it as none |
| C4 — the queue as a second entrance the ownership gate did not see | applied: two membership assertions, each planted and seen red |
| C5 — the responder and the search listener read the attribute themselves | applied: both read the context; the gate's reader list is down to one; the one remaining divergence is named in the error contract |
| C6 — records written at `kernel.terminate` carried the process id | applied as decided: remembered from `kernel.request` to the bottom of `kernel.terminate` |
| C7 — Sentry transactions untagged | applied: tagged |
| T1–T7 — unpinned precedence, redelivery from `failed`, the Sentry seam, `sync://`, the logger sweep, a dead letter without an id, the reset over a delivery | applied |
| D1 — the §7 entry claimed the person could not be read through the id | applied: restated with the real linkage, the access log measured, and left OPEN for the owner |
| D2 — "no index" was false | applied: corrected, measured, four falsified comments fixed |
| D3 — rollback and rolling-deploy hazard of the serialised stamp | applied: ADR D8 and the deployment guide |
| D4–D6 — the policy header, the remaining consequences, the module listings | applied |
| Dismissed by the coordinator | the processor overwriting an existing `extra.correlation_id`; a listener throwing on the failure event in a dying process; the merge commit on the branch |
