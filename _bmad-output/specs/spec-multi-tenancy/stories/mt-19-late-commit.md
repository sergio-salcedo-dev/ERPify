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

**Approach:** the insert announces, before its event is numbered and to the end of its transaction, the last `sequence` given out; a page of the log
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
| an insert takes its floor itself, before its event is numbered, so not even an append in autocommit loses it | `EventLogBoundFunctionalTest`, `EventLogWriterGateTest` |
| the floors are looked for after the last `sequence` is read | `EventLogBoundConditionsFunctionalTest`, on the plan |
| a page is refused under an isolation that keeps the old snapshot | `EventLogBoundConditionsFunctionalTest` |
| the sequence has `CACHE 1` | the same |
| nothing reads the sequence with a `SELECT` | `EventLogWriterGateTest` |
| the first event of an empty log, or of one restarted, is held back too; a `sequence` above 32 bits as well | `EventLogBoundFunctionalTest` |
| no other advisory lock is read as a floor: of one part, of another class, not shared, of another database | the same, asked as `erpify_app` |
| the tick never waits for a projection somebody holds, and the alarm then reports the transaction | `EventStoreLateCommitFunctionalTest`, `ProjectionRunnerTest` |
| what was held back is projected without another event | `HandledDomainEventMaintenanceScheduleTest`, `EventStoreLateCommitFunctionalTest` through the handler |
| a transaction that holds the projections is reported | `ReportEventLogHoldHandlerTest`, `EventLogBoundFunctionalTest` |

`projection_checkpoint` is still written by its one store.

## Verification

- **Under load, with the application's own `DbalEventStore`,** ten writers with pauses and rollbacks and one reader, on PostgreSQL 19 and a
  throwaway database: 9,572 events lost of 17,662 on the code before; none of 4,214 on this one. A sample, not a proof.
- **Amplified load**: two sessions looping `nextval`, a `CHECKPOINT` every 3 s, four writers, and any transaction with a bad floor (not below
  its own event) kept open 20 ms. The first version, which read `last_value` with a `SELECT`: 30 bad floors in 14,116 appends here, none
  lost; in the adversarial pass, 59 in 59,920 and one event lost, then another in a second run. With `pg_sequence_last_value()`: 0 bad floors
  in 10,262 here and in 62,106 there, none lost.
- **A `SELECT` of `last_value`** was ahead of the function 368 times in 8.5 million reads, by at most 32.
- **Append**, 3,000 of an organization a round, connected as the owner: median of eight alternating rounds 1.01 ms before, 1.25 ms after.
- **The ceiling of locks**: one transaction failed after 8,703 appends of different aggregates, at 128 locks by 100 connections.
- **A rebuild** of 21,000 events: 15.4 and 11.0 s.
- **The candidates**, in SQL alone: snapshot's `xmin` 19,103 lost of 24,652; floor 0 of 31,079. Append with 20 ms of work after it and 32
  clients: exclusive lock 724 ms, floor 23 ms, none 25 ms.
- **The ticks** ran and were acknowledged in the worker of the development stack.
- **Mutations shown red**, one at a time: the page without its bound; the floor removed; the event numbered before its floor; the floors
  looked for with no regard to the last `sequence`; the first version's SQL; the tick that waits, by either
  statement; the schedule that repeats missed runs; the newest hold reported in place of the oldest; an insert that hides its table; the high bits
  dropped; the filters by database, mode and number of parts removed; the session's own floors counted; the isolation not checked.

Not shown: PostgreSQL's order of commit is cited, not tested. No test waits for the race of `last_value`; a gate refuses the read. A prepared
transaction is not tested, because the server has them off. The guide's repair was not run over a production stack.

## Where the review layers ran

The three layers and the adversarial pass ran on PR #1482, at `447ac7bd` and `da450fa4`. All twelve items were applied there.

1. **Grave: the last `sequence` could be read ahead of the truth**, so a floor could stand above its own event and the event be lost. Raised by a
   review layer from `sequence.c` and confirmed by experiment in the adversarial pass.
2. **Major: the tick waited behind the transaction the alarm has to report**, in the one worker of the schedules. It now skips a projection that
   is held.
3. The guide, the ADR and the message said no write waits. 4. One run stands for all the missed ones. 5. The two hand-kept lists of ticks.
6. A prepared transaction has no process. 7. The ceiling of locks and the count a page keeps showing are in the ADR. 8. One more place said a
   client chooses its correlation id. 9. Two cases that could not fail. 10. An insert that hides its table is refused. 11. The wording of the
   pull request. 12. This section.
