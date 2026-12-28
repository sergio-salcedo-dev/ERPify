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
9. **`bank.organization_id` never has a default**, and `MigrationColumnDefaults` lists each such column one by one.
   *Discarded:* a default for the rollback window: it would be a guess at an owner; exempting every `organization_id`, which
   would also let `audit_log`'s through.
10. **G2 exempts a method, not a file**, and refuses what it cannot read. `isolation-gates.md` is corrected.
11. **A bank event with no organization cannot be logged**: a `CHECK` on `event_store`, one per aggregate type.
    *Discarded:* tolerating such a row on reading, which hides a wrong total.
12. **A bank message with no organization is refused ahead of the append**, so a replay keeps it. *Discarded:* letting the
    append raise, which spends the retries and then destroys the message.
13. **A notice goes on after a refused mailbox and stops at any other failure**; an organization with no active administrator
    is a `warning` and no retry. *Discarded:* a message per recipient, which would queue a person's identifier.
14. **`bank_count` keeps its foreign key to `organization`.** The director chose to drop it, unless the design asks for it:
    `isolation-gates.md` G1 does, for every `tenant-owned` table, and `TenancyTableRules` enforces it. The cost is that
    whatever deletes an organization has to leave its logged events projectable; nothing deletes one today.
15. **`isolation-gates.md` G4 no longer says that a `platform` entry point must be in the bypass list.** Nothing implements it,
    and G2 already judges the method that holds the query, whoever calls it.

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
| A query over an isolated table names the organization | `TenantPredicateGateTest`, `TenantPredicateRulesGateTest`, `TenantPredicateConditionRulesGateTest`, `TenantPredicateBlindSpotGateTest` |
| A repository answers one organization from its own rows | `DoctrineBankRepositoryFunctionalTest` |
| An event of an organization that names none is neither logged nor handled, and a replay keeps the message | `EventStoreOrganizationConstraintFunctionalTest`, `OwnerlessEventDeliveryFunctionalTest` |
| A notice says who was missed, by count, and stops when no mail leaves | `BankNoticeRecipientsTest`, `MailDeliveryFailedStatusTest`, `PlainTextNotificationMailerFailureTest` |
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
| `make php.unit` | 0 | 8095 tests, 89036 assertions, 19 skipped, 5 min 24 s |
| `make php.behat` | 0 | 772 scenarios |
| `make php.stan` | 0 | |
| `make -k php.quality` | 2 | one red member, `composer.check.missing-deps`: the local container has no `apcu`; CI arbitrates it. No package is new |
| `make -k php.quality.dry-run` | 2 | the same single member |
| Coverage of the changed lines of `api/src`, PHPUnit alone with pcov | 0 | 97.9% (237 of 242); 66.3% on SonarCloud before |
| `npx vitest run`, `npm run lint`, `lint:graph`, `typecheck`, Prettier over the changed PWA files | 0 | at `9dccf6e0`; no PWA file has changed since |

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

The command the refusal names, run against a database with a bank and no organization: the entrypoint stops on the refusal,
`docker compose run --rm --entrypoint php php bin/console organization:provision "Acme"` exits 0, and the next start migrates.

CI at `9dccf6e0`: the coverage job took 11 min 0 s. `BankLogoThroughCaddyTest` has no skip and ran there; it also passed against
a development stack of its own.

## Known limits, and where each is recorded

- What G2 cannot see: the header of `api/.tenant-bypass-allowlist`.
- Deploying and rolling back (drain `async`; `down()` before the previous image; cursors restart): `docs/deployment-guide.md` and
  the consequences of `docs/adr/tenancy-model.md`.
- A mailbox that is refused while another administrator is reached misses that notice: ADR tenancy-model D14.
- Realtime topics are still the installation's: mt-10, marked in G3 and G4.

## Where the review layers ran

Blind Hunter, Edge Case Hunter, Acceptance Auditor and a separate adversarial pass, all on PR #1467 at `9dccf6e0`, by agents
that did not write the code. None found a path to another organization's bank. What they found and what was done, each shown
red on the code of `9dccf6e0` where it is a defect of the code:

| Finding | Done |
| --- | --- |
| After the migration the previous image could delete a bank and log an event with no organization; every projection, and so every sign-in, then failed. Reproduced: a sign-in went from 204 to 500 after one such row | decision 11 |
| G2 let through a column compared with itself, a negation, an assignment, `INSERT … SELECT`, a second table or entity, a builder received or made with `new`, names held in constants and variables, and a reserved-word method under the previous one's exemption | the rules read each source on its own; 40 of their 77 cases are red on the previous engine. One live line was refused, `from(self::TABLE)` in the audit timeline, which now names its table; no exemption was added |
| The default-less exemption covered every `organization_id` | decision 9 |
| The migration's refusal named a remedy out of reach, because the entrypoint migrates first | a check before the deployment and a command that bypasses the entrypoint, run in a container against a database with a bank and no organization |
| Replaying a bank message with no organization destroyed it, and the ADR said it was kept | decision 12 |
| Notices: nobody told when there was no administrator, one timeout per administrator, nothing asserted the log lines | decision 13 |
| `bank_count`'s foreign key | decision 14 |
| The recipe did not say in which order to publish for several aggregates | `docs/rules/database.md` |
| Stale sentences in six documents and one registry | corrected |
| New code under the coverage gate: several tests exercised it and declared `CoversNothing` or another class | the declarations corrected, and tests added for the repository, both foreign keys and the event's owner |
