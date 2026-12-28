---
title: 'mt-3: Bank scoped end to end'
type: 'feature'
created: '2026-12-28'
status: 'in-review'
baseline_commit: 'c1008eaa'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/cross-cutting.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/isolation-gates.md'
  - '{project-root}/docs/adr/tenancy-model.md'
---

## Intent

**Problem:** every bank row, total, event, cursor and notice belongs to the installation. A second organization would read,
change and delete the first one's banks.

**Approach:** Bank is the first context carried from the row to the mail, and the shape mt-5 to mt-9 copy. The row carries its
organization, the use case reads it from `TenantContext` and hands it to the repository, the query names it, a gate reads that
it does, and the two-organization harness is the judge.

## Measured before the code

Two connections, one stream, the statement `DbalEventStore` runs today, on the test database (PostgreSQL 19):

| `tenant_id` | Second writer while the first is uncommitted |
| --- | --- |
| `NULL` (today) | does not wait; both record version 1 |
| an organization | waits, then dies with 23505 on `event_store_stream_version_uniq`, which aborts the use case with a 500 |

Seeds append one event per new stream and a rebuild only reads, so neither meets the uniqueness. An existing log can: it may
hold duplicate versions, so it is renumbered before its rows are given an organization.

## Decisions

All are (decision by director under the owner's delegation) and are in the memlog. No aggregate boundary, persistence
strategy or question of who may see whose data came up beyond D1 to D8.

1. **The organization is a parameter** of every repository and read model. *Discarded:* repositories that read the context,
   which would tie a handler and a rebuild to a request they do not have.
2. **An event carries it in the envelope** (`OrganizationDomainEvent::ofOrganization()`, stored as `tenant_id`).
   *Discarded:* the payload (domain content under a versioned shape); a fifth argument to every `fromPrimitives()`; the store
   reading the context (it would stamp a console run with whoever is in context).
3. **The store serialises the appends of an organization's stream** with `pg_advisory_xact_lock`, one statement more per write
   inside a transaction. *Discarded:* `ON CONFLICT DO NOTHING` with no target and a retry, which confuses a repeated version
   with a repeated event; dropping the index, the only thing that would show a writer that skips the lock.
4. **Old events are given the sole organization and renumbered by the migration.** No statement under `api/src` changes the
   log. A bank event that names none is afterwards a corrupt row. *Discarded:* skipping them in the projector: a wrong total
   nobody would notice.
5. **`down()` refuses** when banks or bank events belong to two organizations, a shared short code included. *Discarded:*
   refusing only on a collision: the version it returns to shows every bank to everybody.
6. **The cursor is sealed with the organization in the engine**, and its format goes to 3.
7. **Accounts are scoped through the bank they join** (list and IBAN lookup). That settles four clauses of mt-5.
   *Discarded:* leaving them open: the join was already there and the other organization's bank name was in the answer.
8. **Notices go to every active administrator** of the organization, one claim per event. *Discarded:* the configured mailbox,
   which belongs to the installation; a claim per person, which stores a person in a table no erasure reaches.
9. **`organization_id` never has a default**, so `MigrationColumnDefaults` exempts that column by name. *Discarded:* a default
   for the rollback window: it would be a guess at an owner.
10. **G2 exempts a method, not a file.** `isolation-gates.md` is corrected.

`bank_count` needs no lock order of its own: the projection's checkpoint row is locked before any total is touched, live and
in a rebuild, so its writers already take turns.

**The plan, corrected.** Owed clauses go from 67 to **42**, not 46 (decision 7). They are mt-5 8, mt-6 11, mt-7 1, mt-8 13,
mt-9 7, mt-10 2.

## Acceptance criteria and their tests

| Criterion | Test |
| --- | --- |
| Another organization's bank is absent: read, update, delete, logo, and an account created on it or listed under it | `TenantIsolationHarnessTest` (`backoffice_bank_*`, `backoffice_bank_account_*`), `DoctrineBankExistenceCheckerTest`, `DoctrineBankLogoReaderFunctionalTest` |
| Two organizations may hold the same name and short code; a repeated one within an organization is refused, classified by constraint name | harness `accepts`, `RepositoryUniqueViolationTest`, `features/backoffice/bank/create.feature` |
| No tenant in context throws | `TenantStampPropagationFunctionalTest`, the mt-1 port tests |
| The total is per organization, zero with no bank, and a rebuild reproduces it | `BankCountReadModelFunctionalTest`, `BankCountRebuildFunctionalTest`, harness `count` |
| Two concurrent writers of one stream both land, numbered 1 and 2 | `EventStoreOrganizationStreamFunctionalTest` (two connections; it asserts the wait) |
| A seed and its rebuild agree | `make db.load.fixtures`: 31 banks, a total of 31, 31 events with an organization |
| A cursor of one organization is refused in the other; one of format 2 is an invalid cursor | harness `cursor`, `CursorCodecTest`, `CursorCodecRejectionTest`, `FingerprintCanonicalizerTest` |
| Notices reach the administrators of the event's organization only | `SendEmailOnBankChangedTest`, `MembershipAdministratorMailboxesFunctionalTest`, `create.feature` |
| A query over an isolated table names the organization | `TenantPredicateGateTest`, `TenantPredicateRulesGateTest` |
| The indexes led by the organization are the ones read | `BankListPlanFunctionalTest` (10,000 banks in each of two organizations, `ANALYZE`d; it explains the statement the repository sent) |
| The migration runs both ways on data and refuses what it cannot decide | run by hand, below |

## Falsified

Each production line below was changed alone, the tests run, and the line restored.

| Change | Red |
| --- | --- |
| predicate out of the bank list | `backoffice_bank_search` |
| out of the load by id | `backoffice_bank_get`, `_update`, `_delete`, `_logo_set`, `_logo_remove` |
| out of the existence check | `backoffice_bank_account_search`, `_create` |
| out of the account list | `backoffice_bank_account_collection_search` |
| out of the IBAN lookup | `backoffice_bank_account_iban_lookup` |
| out of the total | `backoffice_bank_count`, `BankCountReadModel`, `BankCountRebuild` |
| out of the logo reader | **nothing**: only a message handler asks it, so no route reaches it. The case was added to `DoctrineBankLogoReaderFunctionalTest`, which now goes red |
| the organization out of the cursor | the `cursor` of banks, both account lists, members, documents and users |
| names and short codes unique in the installation | `backoffice_bank_create`, `_update` |
| the stream's lock | `EventStoreOrganizationStream` |
| an index not led by the organization | `BankListPlan` |
| G2: a planted query; the predicate left in a comment; `find()`; an entity under a grouped import alias; a stale exemption | `TenantPredicateGateTest`, each |

## Verification

| Command | Exit | Result |
| --- | --- | --- |
| `make php.unit` | 0 | 8007 tests, 88791 assertions, 19 skipped, 5 min 45 s |
| `make php.behat` | 0 | 772 scenarios |
| `make php.stan` | 0 | |
| `make -k php.quality` | 2 | one red member, `composer.check.missing-deps`: the local container has no `apcu`; CI arbitrates it. No package is new |
| `make -k php.quality.dry-run` | 2 | the same single member |
| `npx vitest run`, `npm run lint`, `lint:graph`, `typecheck`, Prettier over the changed PWA files | 0 | |

**The migration**, on a database of its own:

| Situation | Result |
| --- | --- |
| empty: every migration, then down, up, down | runs |
| two banks and their events, no organization or two: up | refused, nothing changed |
| one organization: up | banks, total and events take it; versions 1, 1, 2 of one stream become 1, 2, 3; other events are untouched |
| down, and up again | the previous schema and total, then the same state; the renumbering stays |
| two organizations with banks sharing a short code: down | refused |
| the second one keeps only events: down | refused |

`make db.diff` afterwards: no changes detected.

## Known limits, and where each is recorded

- What G2 cannot see: the header of `api/.tenant-bypass-allowlist`.
- Deploying and rolling back (drain `async`; `down()` before the previous image; cursors restart): `docs/deployment-guide.md` and
  the consequences of `docs/adr/tenancy-model.md`.
- A mailbox that fails while another administrator is reached misses that notice: ADR tenancy-model D14.
- Realtime topics are still the installation's: mt-10, marked in G3 and G4.

## Where the review layers ran

Pending: Blind Hunter, Edge Case Hunter, Acceptance Auditor and the separate adversarial pass.
