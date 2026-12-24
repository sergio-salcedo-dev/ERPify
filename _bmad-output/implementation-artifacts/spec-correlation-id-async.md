---
title: One correlation id from the request to its last queued consequence
status: in-review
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

All taken by the implementing agent; none is a persistence-strategy or aggregate-boundary call.

- **One reader, `CorrelationContext`** (`Shared/Correlation/Application`), resolved delivery → main request → process.
  Discarded: moving the request's id into a stateful holder — the attribute dies with its request, and the ownership
  gate already pins who names it.
- **A `CorrelationIdStamp`, added by a dispatch middleware only when absent.** That single rule gives inheritance
  (a handler's dispatch is a new envelope), and persistence across delivery, retry and `failed` (a stamped one is left
  alone). Discarded: a field on `DomainEvent` (domain payload carrying transport lineage; misses non-event messages).
- **The delivery scope follows worker events, not a receiving middleware** — the brief proposed a middleware. The
  retry decision, the hand-over to `failed` and the Sentry capture run on `WorkerMessageFailedEvent`, after the bus
  returned; a middleware's `finally` closes the scope before their records are written. Opened on
  `WorkerMessageReceivedEvent`, closed on `WorkerRunningEvent`, which follows every delivery.
- **An inbound header stays ignored.** The brief's "strict validation, otherwise mint" is weaker than what the tree
  already decided and gates; nothing reopens it.
- **No causation id.** Every member of a chain shares the correlation id and nothing reads a parent pointer.
- **`event_store`: the reserved `metadata.correlation_id` key, no schema change, no index, no backfill.**
- **A carried stamp is held to the canonical shape before adoption**, else a fresh id.
- **Every log record gets `extra.correlation_id`** (a processor on every channel); emitters' contexts are unchanged,
  so no pinned context moves.
- **Sentry: a `correlation_id` tag set in `SentryBeforeSend`.** Discarded: a scope tag per request and per delivery —
  two writers and a leak to reason about in worker mode, where one read at send time has neither.
- **`getMainRequest()` rather than `getCurrentRequest()`** — a sub-request now answers its parent's id.

## Acceptance criteria

1. A handler runs under the id of the request that published its message — in-memory (serialised) and Doctrine.
2. An audit entry sealed inside a handler carries that id.
3. A message a handler publishes carries and runs under the same id.
4. Consecutive deliveries never share an id they were not published under; an unstamped one gets its own.
5. A retry and the dead letter keep the id; the worker's own failure records carry it.
6. A scheduler tick runs under an id of its own, distinct per tick and from the worker's.
7. The default bus stamps what it queues.
8. An `event_store` row records the publisher's id.
9. Every channel's logger carries the processor; a Sentry event is tagged.
10. One kernel serving several requests carries nothing from one into the next.
11. A request attribute or a carried stamp that is not a canonical UUIDv7 is not adopted.
12. `messenger:failed:status` reports each dead letter's id.

## AC → test matrix

| AC | Test |
|----|------|
| 1, 2 | `CorrelationPropagationFunctionalTest::aHandlerRunsUnderTheIdOfTheRequestThatPublishedItsMessage` (×2 transports) |
| 3 | `…::aMessageAHandlerPublishesInheritsTheIdOfItsCause` (×2); `StampCorrelationIdMiddlewareTest` |
| 4 | `…::eachDeliveryRunsUnderItsOwnIdAndNoneInheritsThePreviousOnes` (×2); `CorrelateWorkerDeliveryListenerTest` |
| 5 | `…::aRetryAndTheDeadLetterKeepTheIdAndSoDoTheWorkersOwnRecords` (×2) |
| 6 | `…::aSchedulerTickRunsUnderAnIdOfItsOwn` (a real `SchedulerTransport`) |
| 7 | `…::theDefaultBusStampsWhatItQueuesWithTheRequestsId` |
| 8 | `…::anEventStoreRowRecordsTheIdOfTheRequestThatPublishedIt`; `PrimitivesDomainEventSerializerTest`; `features/shared/correlation/event_log.feature` |
| 9 | `…::everyChannelsRecordsCarryTheCurrentId`; `CorrelationIdProcessorTest`; `SentryBeforeSendTest` |
| 10 | `CorrelationScopeResetFunctionalTest`; `ScopedCorrelationContextTest::aResetForgetsBothTheDeliveryAndTheProcessId` |
| 11 | `ScopedCorrelationContextTest` (six attribute shapes; a non-canonical stamp) |
| 12 | `MessengerDeadLetterReaderTest`; `FailedMessagesStatusCommandTest` |
| scope order | `…::onlyTheClockIsSetBeforeTheDeliveryScopeOpens` |

## Falsification

Each planted on the tree, the two functional classes and the two unit classes re-run, then reverted:

| Mutation | Result |
|----------|--------|
| the listener's `WorkerMessageReceivedEvent` subscription removed | 10 failures |
| the scope never closed (`leaveDelivery()` removed from the listener) | 3 failures |
| the middleware removed from `messenger.bus.default` | 1 failure |
| `reset()` keeps the process id | 2 failures |
| the received priority lowered to `-2048` | 1 failure |

The first version of the priority case asserted that the listener was first of all; it was red on the unmutated tree,
because `SystemClockInitializer` runs at 4096. The claim was wrong, not the wiring: the case now pins that the clock
initialiser is the only listener ahead of the scope.

## Records kept elsewhere

- Decision and its consequences: `docs/adr/event-driven-architecture.md` D8; `docs/adr/event-store-and-projections.md`
  D9 amendment.
- Residual (the id as a join key in four sinks no erasure reaches): `PRODUCTION_SECURITY_CHECKLIST.md` §7.
- Current state: `docs/architecture-api.md` → *Async & messaging*; `docs/api-error-contract.md` → *Observability*.

## Verification

On the tree merged with `origin/main`, in this order, each from a fresh run in the worktree's own stack:

| Check | Exit | Result |
|-------|------|--------|
| `make php.stan` | 0 | no errors |
| `make -k php.quality` (apply) | 2 | two reds: `composer.check.missing-deps` (`Extension "apcu" does not exist`, the local image) and `php.cs.dry-run` on one 124-character docblock line, reflowed before the next row |
| `make -k php.quality.dry-run` | 2 | one red: `composer.check.missing-deps` (apcu); deptrac `Violations 0, Uncovered 0` |
| `make php.unit` | 0 | 6975 tests, 70964 assertions, 19 skipped |
| `make php.behat` | 0 | 701 scenarios, 7130 steps |

The docblock reflow is the one edit made after `php.stan` ran; it is a comment. Not run: the PWA suites (no `pwa/`
change), `make php.scanner.integration`, and no migration exists to verify.

Two things the first push got wrong, both found by CI and fixed at their cause. The delivery-order case read the
Doctrine transport's order, which sorts on `available_at` at one-second resolution, so four messages queued in the same
second arrived in no promised order; it is keyed by step now. And `#[AsEventListener]` inferred its event from a
parameter the fixers remove as unused, which left the container unable to compile under `php.quality`; both events are
named in the attribute.

`composer.check.missing-deps` is the one gate the local image cannot run (it stops at the missing `apcu` extension), and
CI found what it would have: `ScopedCorrelationContext` imports `Symfony\Contracts\Service\ResetInterface`, and
`symfony/service-contracts` was installed only transitively. It is now in `require` at `^3.8.1`, the locked version, so
no installed version moves. The container's Composer cannot reach Packagist here, so the lock was not rewritten by it:
its `content-hash` is the one the host's older Composer computed for the new `composer.json`, set by hand on the
otherwise untouched lock (letting that older Composer write the file stripped every `published-time`). The container's
Composer 2.11.4 then reports `composer.json is valid` and `install --dry-run` reports nothing to install.

An earlier whole-suite run on the pre-merge tree had one failure, `ConstantTimeAuthBranchingBenchmarkTest`, a timing
ratio: its subject (`Shared/ErrorContract`) is byte-identical to `main`, it passed three of four isolated re-runs on
the same tree, and it passed in the final run above. The machine was shared with other suites at the time.

## Where the review layers ran

Pending: none of the three layers (Blind Hunter, Edge Case Hunter, Acceptance Auditor) has run on this change.
