---
title: 'mt-19: No event is lost to a late commit'
type: 'bugfix'
created: '2026-12-29'
status: 'in-review'
baseline_commit: '93127990'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/docs/adr/event-store-and-projections.md'
---

## Intent

**Problem:** an event takes its `sequence` at the insert and is seen at the commit. One that commits after a later one was projected stays
below the checkpoint, and no projection ever applies it.

**Approach:** the append announces, before its insert and to the end of its transaction, the last `sequence` given out; a page of the log
stops at the lowest one announced. The mechanism, its conditions and what was discarded are in the ADR (D6). No migration, no event
rewritten, the persistence strategy unchanged.

**Approved by the director under the owner's delegation:** the floor, the tick of one minute on `maintenance`, and the rebuild as a step of
the guide. With conditions to state, enforce and test, which are the table below.

## Acceptance criteria and their tests

| Criterion | Test |
| --- | --- |
| two transactions that commit in the opposite order of their `sequence`, with a catch-up or a rebuild between them: the total is right with no rebuild after | `EventStoreLateCommitFunctionalTest`, red on the code before it |
| an append that is undone holds nothing back, with its transaction or with its savepoint | the same; `EventLogBoundFunctionalTest` |
| a transaction projects what it appended itself | `EventStoreLateCommitFunctionalTest` |
| an append is always in a transaction, and takes its floor before its insert | `DbalEventStoreAppendTest`, `EventLogWriterGateTest`, `EventLogBoundConditionsFunctionalTest` |
| a page is refused under an isolation that keeps the old snapshot | `EventLogBoundConditionsFunctionalTest` |
| the sequence has `CACHE 1` | the same |
| the first event of an empty log, or of one restarted, is held back too; a `sequence` above 32 bits as well | `EventLogBoundFunctionalTest` |
| no other advisory lock is read as a floor: of one part, of another class, not shared, of another database | the same, asked as `erpify_app` |
| what was held back is projected without another event | `HandledDomainEventMaintenanceScheduleTest`, `EventStoreLateCommitFunctionalTest` through the handler |
| a transaction that holds the projections is reported | `ReportEventLogHoldHandlerTest`, `EventLogBoundFunctionalTest` |

`projection_checkpoint` is still written by its one store.

## Verification

- **Under load, with the application's own `DbalEventStore`,** ten writers with pauses and rollbacks and one reader, on PostgreSQL 19 and a
  throwaway database: 3,923 events lost of 8,122 on the code before; 0 of 7,103 on this one.
- **Append**, 3,000 of an organization, connected as the owner: median 0.88 ms before, 1.03 ms after.
- **The candidates**, in SQL alone: snapshot's `xmin` 19,103 lost of 24,652; floor 0 of 31,079. Append with 20 ms of work after it and 32
  clients: exclusive lock 724 ms, floor 23 ms, none 25 ms.
- **The ticks** ran and were acknowledged in the worker of the development stack.
- **Mutations shown red**, one at a time: the page without its bound; each of the two floors removed; `is_called` ignored; the high bits
  dropped; the filters by database, mode and number of parts removed; the session's own floors counted; the isolation and the transaction not
  checked.

Not shown: PostgreSQL's order of commit is cited, not tested. The guide's repair was not run over a production stack.

## Where the review layers ran

Pending.
