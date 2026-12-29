---
title: 'mt-18: The event log per organization'
type: 'feature'
created: '2026-12-29'
status: 'done'
baseline_commit: '80a07cc7'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/cross-cutting.md'
  - '{project-root}/docs/adr/event-store-and-projections.md'
  - '{project-root}/docs/adr/tenancy-model.md'
---

## Intent

**Problem:** `event_store.tenant_id` has no foreign key and no policy. The application's connection reads every organization's
events and may write one for any of them.

**Approach:** keep the column; add the foreign key, one closed `CHECK` that says which events may have no organization, and one
policy per command. No event is rewritten and the persistence strategy does not change.

**Approved by the director under the owner's delegation**, all eight points as proposed, with the additions under *What the approval added*.

## Who reads and writes the log

| Work | Runs as, with whom in context | What the policy does to it |
| --- | --- | --- |
| append from a request (`PersistDomainEventMiddleware`) | application; the session's organization, or nobody (sign-in, reset, invitation link) | needs the arms of points 3 and 5 |
| the same append repeated when a worker consumes the event | application; the organization of the stamp | the insert is checked even when it conflicts, so the stamp has to be the event's own; it is, since both were written under one context |
| catch-up (`RunProjectionsOnDomainEvent`), in a worker, and in the request for each event no transport routes (all of `Iam.*`) | application; whoever triggered it | point 4 |
| `event:projection:rebuild` | application; nobody | point 4 |
| the erasure's pass and its re-sweep (`DbalEventStoreSubjectAnonymiser`) | application; the administrator's organization, or nobody | point 3 |
| `DbalBankAccountHistory`, behind `bank-account:gdpr:erase-subject` only | application; `--organization` | another organization's account would read as unknown and its live key be reported: move to the sweep connection |
| `DbalCorrelatedErasureEntries` | sweep | nothing |
| fixtures, migrations, dumps, `make db.*` | owner | nothing |
| realtime, dev routes, the person-reference reconciler | do not read it | nothing |
| Behat's `EventStoreContext` | application, for its counts | read as the owner |

## The eight points

### 1. Which events may have no organization

Today three constraints, one per type (`Backoffice.Bank`, `Backoffice.BankAccount`, `Iam.Invitation`), and
`EventStoreOrganizationConstraintFunctionalTest`, which asks one of each type that has an `OrganizationDomainEvent`. Blind spots: a type
nobody constrained is accepted with none; an identity event that names an organization is accepted, and would be shown to it.

Proposed: one constraint in place of the three, `CHECK ((aggregate_type IN ('Iam.Identity', 'Iam.Session', 'Shared.Image')) =
(tenant_id IS NULL))`. It is closed: a new type of an organization needs no line and cannot be forgotten, and a new type of nobody is
refused until a migration names it. The gate compares the list in the database with the event classes, both ways, and refuses a type whose
classes disagree. If mt-7 gives images an organization, `Shared.Image` leaves the list in whichever of the two lands second.
*Discarded:* a fourth constraint per type, which goes on accepting by default.

### 2. The name

Keep `tenant_id`. A rename is instant in the catalogue and breaks every statement of the previous image, its sign-in among them; it
touches 26 files and pages and buys only uniformity. G1 learns that this log's column has another name.

### 3. The policy, and how an erasure reaches a person's rows

One policy per command. There is none for `DELETE`, which is not granted either.

| Command | Expression, in words |
| --- | --- |
| `SELECT` | the organization's rows; or the names in `app.projected_events` (point 4); or a row of nobody in the stream of `app.proven_key` (point 5); or a row that names somebody in `app.erased_people` |
| `INSERT` | a row of the organization in context, or of nobody, whoever is in context: a signed-in person's own password change is an event of nobody. The `CHECK` of point 1 decides which types those are |
| `UPDATE` | a row that names somebody in `app.erased_people`, by `aggregate_id` or by `event_store_uuids()` of either JSON column. With nobody being erased it raises 42501 |

`anonymise()` runs inside `reachingRowsNaming([$subject, $pseudonym])`, as the audit passes do; the re-sweep uses the same adapter.

**Why not one policy for every command, as `audit_log` has.** `@>` is not leakproof, so the statement's own condition cannot use the GIN
indexes behind a policy: only the policy's expression can. With one policy that expression includes the organization's rows, and the erasure
reads all of them. Measured (1,000,000 events, 500,000 of two organizations and 500,000 of nobody, 100 rows of the person):

| Erasure of one person | Time | Rows discarded |
| --- | --- | --- |
| no policy | 20 ms | 0 |
| one policy, nobody in context | 25 ms | 0 |
| one policy, an administrator in context | **15,047 ms** | 300,000 |
| one policy per command, either context | 25 ms | 0 |

The erasure from HTTP always has an organization in context, so the third line is the real case. With 2,000 organizations: 31 ms.

The raise is for the previous image: its erasure and its re-sweep name nobody, would rewrite zero rows and answer that the person is gone,
and the re-sweep would then forget them. Raising rolls the erasure back and keeps the re-sweep's row for the new worker.

*Discarded:* the sweep connection, which a request does not have. *Discarded:* a `SECURITY DEFINER` function, which the gate refuses.

### 4. The projector

**The defect is real.** Reproduced: creations pending of B, A, B, A, read by today's statement with A in context, return two rows, and the
checkpoint moves past all four. B's are lost until somebody rebuilds. It would happen in the request of any person of A who changes a
password while a bank event of B waits for the worker.

Proposed: it stays on the application's connection. `DbalEventStore::stream()`, and nothing else, sets `app.projected_events` to the names
the projector subscribes to, for its one statement; the `SELECT` policy shows those names whoever they belong to. The setting is opened inside
the method, so no caller can read the log without it. The reach is those names and not the log: with it open, a count of the whole
table returns only `bank.created` and `bank.deleted`, no event about a person. A gate pins the method. The page used an index when measured, and no test holds that.

*Discarded:* the sweep connection, which a request does not have, and which would not see the transaction it runs in.
*Discarded:* not projecting inside a request, which drops the reconciliation of D11 for every projector of an unrouted event.
*Discarded:* a checkpoint per organization, which changes the key of `projection_checkpoint` and the one global order of D6, and leaves an
organization nobody works in behind.

**Under the previous image.** It does not set the name, so it sees the organization in context or nothing. It loses nothing, because
no installation holds a second organization: that image refuses to provision one and so does this one, until mt-11. With one, every event a
projector subscribes to is that organization's (the `CHECK` admits no other), so it sees all of them or none, and with none the checkpoint
does not move (`ProjectionRunner`: `if ($cursor > $from)`). After mt-11 an image older than this story may not run
over two organizations: the guide says so, and mt-11 owes the check. Test: the previous statement, run as the application, over one
organization and with nobody in context.
*Discarded:* a policy on `projection_checkpoint` that refuses to advance unless the names are open. It would answer 500 in the harmless
case to guard one that cannot happen.

**A second way to lose an event, older than this story.** Reproduced with no policy: `sequence` is taken at the insert and seen at the
commit, so a creation that commits after a later one is already below the checkpoint. The window is the time from the append to the commit, and
every organization that writes widens it. It needs a decision, because each repair has a cost: stop the page at the oldest transaction still
running and add a schedule that catches up, or make every append of a projected event wait for the one before it. Recommended: the first.

### 5. The version of a stream

Of an organization: a hidden row cannot repeat a version, because the insert is accepted only when the event's organization is the one in
context, and then the whole stream is visible. Measured: B's second event under B is version 2; under A, and under nobody, 42501.
`append()` does not use `actingFor()`, which would make that check always true.

Of nobody: with the rows hidden, the version is always 1 (measured, over a stream of 50), and `ON CONFLICT (event_id)` is refused with
42501. So the append of an event of nobody runs inside `provenBy($event->aggregateId())`: it sees that one stream, numbers it 51, and a repeat
of the same `event_id` still writes nothing. That method's description says it is for a read and the pinned list says where each
key comes from, so both change: here the key is the aggregate of the event being written.

`event_store_stream_version_uniq` goes on not holding streams of nobody. Their version stays informative, as D4 says; making it unique would
need every identity publisher to take turns and nothing reads it.

The predicate becomes `tenant_id = …` or `tenant_id IS NULL` in place of `IS NOT DISTINCT FROM`, which no index serves. With 2,000
organizations the first reads 4 pages instead of 28.

*Discarded:* `ON CONFLICT DO NOTHING` with no target, which avoids the refusal and leaves every version at 1. *Discarded:* showing the
rows of nobody to everybody, which would keep the previous image working and let any organization read whose sign-ins, lockouts and resets
the log holds.

### 6. The foreign key

`tenant_id` to `organization (id)`, no action on delete. Over 1,000,000 rows: 77 ms added whole; 2 ms as `NOT VALID` and 59 ms to
validate. One statement, then: inside one transaction the lock is held to the end either way. The `CHECK` takes 181 ms.

Events are never deleted, so an organization with history cannot be. That is already true through `audit_log` and is what a rebuild needs,
because `bank_count` references the organization too. Offboarding one is a state and not a `DELETE`.

### 7. Append-only

No backfill: the three earlier migrations gave every event of an organization its own, under a constraint. The set in
`SanctionedLogMutationGateTest` does not change. `up()` refuses if an event names an organization that does not exist or a type nobody
classified. `down()` drops the policies, the key and the constraint, restores the three, and loses nothing, so it has nothing to refuse.

### 8. Cost, and going back

Medians of the append's transaction, three alternate rounds of 8 s each, one client, same database: before 0.94 to 0.98 ms, after 1.51 to
1.74 ms, for an event of an organization and for one of nobody alike. It includes sending the setting. To be measured again through the application.

- **The whole release, to one that connects as the owner:** no step.
- **The image alone, or a release that connects as `erpify_app`:** `down()` first, with the workers stopped. Without it every sign-in answers
  500, because the event of a session is an event of nobody.
- **A deploy:** `docker.up` stops the workers before migrating. If one runs: its erasures raise, and its repeat of an image release is refused
  and retried until the new worker takes it.

## What the approval added

- **`app.projected_events`** is opened by `DbalEventStore::stream()` alone, with the names of the registered projectors, and closed
  after its statement. A gate refuses a projector subscribed to an event about a person. What it makes readable is in the ADR (D6).
- **The proven key of an append** gives an outer key back and is open for that insert alone, because the same key opens the membership and session
  rows of a person. Tests for both.
- **Nobody signed in reads a stream of nobody** through a search or a route: no controller reads `event_store`. The list is in the ADR (D4).
- **The late commit** is a story of its own, mt-19, after this one. This one only records it.
- **A type with no organization that the list does not name is refused**, and so is the transaction of whoever publishes it. The next
  release cannot write before its own migration, because the container migrates first. *Discarded:* filing it under nobody, where no organization would see it.
- **`Shared.Image` stays on the list.** `ImageDeletionRequested` extends the plain event and its row never names an organization, with mt-7 in `main` too;
  the constraint test goes red if that changes.
- **Rolling back** the image alone and the whole release both need `down()` first: the release before this one already connects as `erpify_app`.
  This corrects the first bullet of point 8.

## Work, in order, tests first

1. The gate of point 1; the migration, up, down and up on data; `db.diff` empty.
2. `RowSecurityOrganization::projecting()`, its setting and its reset probe (`RowSecurityResetGateTest`); `stream()`.
3. `append()` and the versions.
4. `anonymise()`, with the plan test over two organizations, as the application and with an administrator in context.
5. `DbalBankAccountHistory` on the sweep connection, with its line in the allowlist.
6. G1: `event_store => shared-log :: tenant_id nullable :: held by policy`, and the text of the three policies.
7. ADRs (`event-store-and-projections` D4, D6 and D12; `tenancy-model` D15), `database.md`, the guide, `isolation-gates.md`.

## Acceptance criteria and their tests

| Criterion | Test (new unless it exists) |
| --- | --- |
| each organization reads its events and nobody those of nobody | G5 `RowSecurityEfficacyGateTest`, extended |
| an event of another organization, or an unclassified type, is refused | `EventStoreOrganizationConstraintFunctionalTest`, extended |
| no projection skips another organization's event, from a request, a worker or a rebuild | `EventStoreRowSecurityFunctionalTest`, `BankCountRebuildFunctionalTest`, with an organization and with nobody in context |
| the previous image loses none while there is one organization | `EventStoreUnderThePreviousReleaseFunctionalTest`, with its statement; its own classes were also run once by hand: see *Verification* |
| an erasure and a re-sweep rewrite the rows of two organizations and of nobody | `EventStoreRowSecurityFunctionalTest`, `EventStoreSubjectAnonymiserFunctionalTest`, `ResweepReachesEveryOrganizationFunctionalTest` |
| the erasure uses the indexes with an administrator in context | `EventStoreSubjectAnonymiserPlanFunctionalTest`, extended |
| the rewrite outside an erasure raises | the same |
| versions do not repeat under the policy | `EventStoreOrganizationStreamFunctionalTest`, `EventStoreRowSecurityFunctionalTest`, `DbalEventStoreAppendTest` |
| a dump older than the live schema restores and is migrated | `RestoreOverNewerSchemaGateTest`, `RestoreProdRecoveryModeGateTest` |
| up, down and up lose nothing | `EventStoreOrganizationMigrationFunctionalTest` |
| another organization's bank account is still answered as one that never existed | the existing test of the command, as the runtime role |

## Verification

The figures of the points above come from a throwaway `postgres:19-alpine` (19.0), removed afterwards, with statements typed from the
classes. After the code:

- **The previous image's own classes** (`DbalEventStore` and its anonymiser at `80a07cc7`) as `erpify_app`. Under the policies: an event of an
  organization is logged, one of a session is refused (42501), a projection page shows one of two pending events, an erasure raises. After
  `down()` the four work; after `up()` again, as before.
- **Append through the application**, 2,000 of each, policies on: medians of 1.33 ms (organization) and 1.37 ms (nobody).
- **The plan test goes red with a single policy.** It did not at first: it only refused a sequential scan, and the organization's rows are read
  through an index. It now bounds the rows the plan visits.
- **Three repository tests emptied `organization` with `RESTART IDENTITY CASCADE`**, which now reaches `event_store` and rewound its sequence below the
  checkpoints. They no longer restart it.

## Where the review layers ran

The three layers and the adversarial pass ran on PR #1478 at `f31aae6a`: no grave finding, one major. All twelve items were applied there.

1. **Major: a dump older than the live schema could not be restored.** `pg_restore --clean` drops only what the dump lists, so any key or
   function added later stood in its way; true of `main` since mt-3. `restore.prod` empties the database and loads the dump in one transaction,
   with the `COMMIT` written only after `pg_restore` exits 0. Run on PostgreSQL 19 over throwaway databases: dumps from before
   `Version20261228190000` and from before this story's migration restored over the current schema, migrated and passed
   `database:roles:assert`; a cut dump, a terminated connection and a killed `psql` left the live schema as it was. The whole script
   against a production stack was not run.
2. The refusals of `up()` count the events, name their aggregates or organizations and give the query and the next step.
3. The erasure's corpus runs as the application. A row naming the person only in `metadata.correlation_id` made the
   policy refuse the whole erasure: the statement now leaves the pseudonym there. No path produces such a row today, since the
   server mints the id and ignores the header; an imported or hand-written one can. *Discarded:* a looser check in the policy. The new row
   has to pass the `SELECT` policy too, so that one would have to show every event to any statement of an erasure.
4. The previous image: a kept test with its statement, and the guide forbids it over two organizations. mt-11 owes the check.
5. The catch-up and the rebuild also run with nobody in context, over exact events.
6. The re-sweep: late events of two organizations and of none, counted as the owner.
7. `ProjectedPersonEventGateTest` recognises the adapter as well as the port.
8. The reason `DbalBankAccountHistory` reads on the sweep connection. 9. The guide's list of who uses that role. 10. Section 7 of the checklist.
11. The name of a projected event needs a dot: `null` alone is no value in the text of an array.
12. The counts of `SPEC.md`, the claim about the page of `stream()`, withdrawn, and the wording of two acceptance lines.
