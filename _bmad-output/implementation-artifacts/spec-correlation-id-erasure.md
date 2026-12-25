---
title: A person's erasure clears the correlation id of the rows it anonymises
status: in-review
branch: fix/shared-correlation-id-survives-erasure-7qej
---

# Quick spec — the correlation id does not survive a person's erasure

## Intent

A request's correlation id rests in `audit_log`, in `event_store.metadata`, on every log record, in Sentry and in the
Caddy access log, whose line holds the request path beside it. An erasure pseudonymised the person's audit rows and kept
the id, so a pseudonym could be led back to its person through any un-erased line of the same request. The owner decided
on 2026-12-24 that the erasure clears it.

## Decisions

Tagged "owner" where the owner decided. The rest: (decision by director under the owner's delegation), the owner's
standing delegation of the full plan, implement, review and merge cycle, 2026-12-24.

- **Same statements, one more assignment** (decision by the owner). Both anonymising `UPDATE`s over `audit_log` set
  `correlation_id = NULL`; the lock contract and the sanctioned set are unchanged. The column becomes nullable.
- **`event_store`: the existing statement drops the key from the rows it already rewrites.** No new mutation.
- **Evidence rows are stored without the id.** Measured: the access-log line of `POST /users/<real id>/erase` carries the
  path and the id, and the evidence row holds the pseudonym. No self-service erasure route exists (self-targeting is 409).
- **An event that does not name the person, published by a request whose path does, is stored without the id.** The event
  declares it (`StoredUncorrelated`) and the serializer honours it. Of the events the `/backoffice/users/{id}…` routes
  publish, only `ImageDeletionRequested` qualifies: every other one names the person and is rewritten by the erasure.
- **Sibling rows keep theirs.** They hold no pseudonym. An administrator's recovery-code proof does keep the erase
  request's id; it adds nothing to the match by time and route the access log already allows, and is recorded in §7. Discarded: widening the `UPDATE` to every
  row sharing the id, which locks rows outside the ordered union and takes other people's pivot.
- **Backfill in the migration.** Rows already anonymised on both logs, evidence rows and image releases are cleared once. Migrations are outside the
  sanctioned-mutation gate by design; the statement completes the same policy and makes the detective predicate satisfiable.
  `down()` cannot restore a cleared id, so it writes the row's own id before restoring `NOT NULL`.
- **Detective half in `audit:gdpr:reconcile-erasures`**, one count per log, apart from the key divergence; its error names
  the repair in `docs/deployment-guide.md`.
- **Not taken, for the owner:** clearing the id of `event_store` rows that do not name the person. It needs a second
  mutation over that log. Recorded in `PRODUCTION_SECURITY_CHECKLIST.md` §7.

## Measured on the running stack

One person created, updated and deleted a bank, listed banks, was refused the users list and minted a recovery secret; an
administrator then erased them.

| Question | Answer |
|----------|--------|
| Surviving `audit_log` rows sharing an id with a cleared row (the person's own acts only) | 0 |
| Surviving `event_store` rows sharing an id with a cleared audit row | 3: `bank.created`, `bank.updated`, `bank.deleted` |
| Can those three be paired with the pseudonymised rows? | Yes, by resource and time (1 to 17 ms apart) |
| `audit_log` rows still holding the person's id anywhere | 0 |
| Access-log line of the erase request | holds the real id in the path and the correlation id in the response header |

## Acceptance criteria and tests

| # | Criterion | Test |
|---|-----------|------|
| 1 | The actor pass clears the id and leaves other actors' rows alone | `AuditActorAnonymiserFunctionalTest` |
| 2 | The resource pass clears it whoever acted | `AuditResourceAnonymiserFunctionalTest` |
| 3 | The event log pass drops the key from the rows it rewrites only | `EventStoreSubjectAnonymiserFunctionalTest` |
| 4 | Evidence is stored without an id, every other action with one | `AuditLogEntryErasureEvidenceTest` |
| 5 | Over HTTP, no anonymised or evidence row, and no row of the erase request, carries an id, the release of the avatar included | `features/backoffice/users/erase.feature` |
| 6 | The re-sweep clears a late row | `ResweepErasedSubjectsFunctionalTest` |
| 7 | The reconciler reports each kind of row that still has one, and nothing else | `CorrelatedErasureEntriesFunctionalTest`, `ReconcileSubjectErasuresHandlerTest`, `ReconcileSubjectErasuresCommandTest` |
| 8 | The read API serves `null` | `features/backoffice/audit/timeline.feature`, `AuditTimelineResourceMapperTest`, `AuditEventDetailResourceMapperTest` |
| 9 | The client accepts `null`, shows a dash and offers no pivot | `pwa/tests/context/backoffice/audit/infrastructure/**` |
| 10 | The release of a replaced avatar is stored without an id | `features/backoffice/users/avatar.feature`, `PrimitivesDomainEventSerializerTest` |
| 11 | The migration clears earlier rows of both logs and leaves the rest | By hand, on seeded rows: evidence, an event about a pseudonym, one naming it in its payload and an image release cleared; an unrelated event kept; down and up again |
| 12 | The sanctioned set is unchanged | `SanctionedLogMutationGateTest` |

## Verification

The whole suites ran on the tree merged with `origin/main` at `2ecc5649`. After merging `371230ef` (PWA, compose and deploy scripts, no `api/src`), these ran again: every PWA check, PHPStan, CS-Fixer, PHPCS, Rector, PHPMD and the gate, audit and erasure PHPUnit tests, all exit 0.

| Check | Result |
|-------|--------|
| `make php.stan` | exit 0 |
| `make -k php.quality`, `make -k php.quality.dry-run` | exit 2: `composer.check.missing-deps` alone in the final dry run (no local `apcu`; CI is the arbiter) |
| `make php.unit` | exit 0: 7243 tests, 19 skipped |
| `make php.behat` | exit 0: 717 scenarios |
| `make pwa.contract.dry-run` | exit 0 |
| `npm run lint`, `lint:graph`, `typecheck`, `format`, `npx vitest run` | exit 0 |
| Migration up, down, up; `make db.diff` | applied both ways; no changes detected |

Not run: Playwright.

## Where the review layers ran

All three ran on 2026-12-25 at `2dcc4f7f`, launched by the coordinating session: Blind Hunter (the hostile pass), Edge
Case Hunter and Acceptance Auditor. No GRAVE, one MAJOR (the release of an avatar kept the erase request's id). Every
patch was applied.
