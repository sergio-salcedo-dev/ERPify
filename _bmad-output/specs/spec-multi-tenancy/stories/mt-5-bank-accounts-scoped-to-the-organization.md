---
title: 'mt-5: Bank accounts and evidence scoped to the organization'
type: 'feature'
created: '2026-12-29'
status: 'in-review'
baseline_commit: 'd845c0b7'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/cross-cutting.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/isolation-gates.md'
  - '{project-root}/docs/adr/tenancy-model.md'
---

## Intent

**Problem:** an account borrows its organization from the bank it joins, its IBAN is unique in the whole installation, its
evidence names no organization, and the holder's erasure destroys a key by id alone.

**Approach:** the recipe of `docs/rules/database.md`, applied to `bank_account` and `bank_account_evidence`: their own column,
predicate, policy, event envelope and uniques, and what the recipe did not say yet, which goes back into it.

## Decisions

All are (decision by director under the owner's delegation), in the memlog with their discarded alternatives. The lasting record of 1, 3 and 4
is ADR `tenancy-model` D14; that of 2, with its measurements and what to do instead, is `docs/rules/database.md`, *A trigram index serves
nobody behind a policy*.
No aggregate boundary, persistence strategy or question of who may see whose data came up.

1. The keys from an account to its bank and from evidence to its account cover the organization.
2. The trigram index on the holder's name is dropped: behind a policy no reader uses it.
3. The erasure asks the event log whose an account was, and answers another organization's as one that never existed: exit 2, where
   an account the organization held and already erased exits 0. A live key no event accounts for is left and exits 1; one already destroyed exits 0,
   in words that do not say who held it.
4. A document stays evidence of one account in the whole installation.
5. `down()` refuses on the condition `up()` refuses on, organizations counted and not owners.
6. What a person states about an account, on creating and on editing it, is one value, `BankAccountDetails`, which also holds the IBAN and the BIC in
   their stored form. With the organization, `BankAccount::create()` had passed the parameter limit.

## Who writes or reads the two tables

| Who | Connection | Organization |
| --- | --- | --- |
| requests: accounts, evidence, a bank's account count, the check before a bank is deleted | application | the one in context |
| `RefreshRealtimeOnBankChanged`, which counts a bank's accounts | application | the message's stamp, and the event's own |
| `bank-account:gdpr:erase-subject` | application | `--organization`, or the only one there is |
| `hautelook:fixtures:load`, migrations, dumps, `make db.shell` | owner | none; no policy holds it |

No schedule, sweep or projector touches them, so nothing needs `erpify_sweep` or `actingFor()`. The Documents sweeps do not read
`bank_account_evidence`. Neither table holds the id of a person of the system, so there is no `PersonReferenceSource` to scope; the
holder's name and IBAN are sealed in the audit diff under `BankAccount:<id>`, which is unchanged.

## Measured

**Predicates.** Each removed by hand, one at a time:

| Removed | `BankAccountIsolationFunctionalTest`, as the owner |
| --- | --- |
| finding an account; counting by bank (repository and counter); the accounts of a bank; both evidence reads | red, each |
| list and IBAN lookup: the account's or the bank's alone | green: the composite key makes either enough. `TenantPredicateGateTest` still asks for both |
| list and IBAN lookup: both | red |

All of them removed at once, through HTTP in the two-organization harness: green with the policies on; with the policies of the two
tables off, 6 clauses red (read, update, status, delete, evidence list and attach). The lists and the lookup stay green there, because
the policy of `bank` still holds the join and the bank in the path is looked up first.

The erasure without its question to the log: 2 red, and another organization's key is destroyed.

**The migration**, on a database of its own: up, down, up; the schema after up and down is the one before. Events numbered
1, 2, 2, 3 with no organization become 1 to 4 with it. It refuses with accounts, or only their events, and two organizations, and its `down()`
refuses the same, even when one organization has them all. A database with no account migrates whatever organizations it has. An account event
with no organization is refused by the log.

**The previous image** (its code, as `erpify_app`, on a copy of that database):

| | list | create | delete |
| --- | --- | --- | --- |
| as migrated | right | refused, the row names no organization | refused, `event_store_bank_account_has_organization` |
| this migration undone | right | works | works |

**Plans**, as `erpify_app` over two organizations of 10,000 accounts (`BankAccountListPlanFunctionalTest`), by the name of the index:

| Read | Index |
| --- | --- |
| a page by holder, creation or change, of the organization or of one bank | the keyset index of that order; a bank's page passes over the other banks' rows |
| a page of one bank with no order asked for | `uniq_bank_account_organization_id` |
| the accounts of a bank, counted | `idx_bank_account_organization_bank` |
| the IBAN lookup | `uniq_bank_account_organization_iban` |
| the evidence of an account | `idx_bank_account_evidence_organization_account` |
| a search by part of the holder's name, with a trigram index built for the test | the owner's plan reads it, the application's does not |

Every index of the two tables serves one of them. The first version of the test asserted less because `ANALYZE` was silently skipping the two
tables: `OwnerConnection::letAnalyze()` now takes a lock, to hear of the grant, and refuses to go on without the privilege.

## Acceptance criteria and their tests

| Criterion | Test |
| --- | --- |
| Each query names the organization, joins included | `BankAccountIsolationFunctionalTest` as the owner; `TenantPredicateGateTest` |
| An account cannot name a bank, nor evidence an account, of another organization | `BankAccountIsolationFunctionalTest`, `BankAccountForeignKeySchemaListenerTest`, `BankAccountOwnerForeignKeysTest` |
| The same IBAN in two organizations; twice in one is refused | `BankAccountIsolationFunctionalTest`, `RepositoryUniqueViolationTest`, `TenantIsolationHarnessTest` |
| Policies on both tables, and what they hold | `TenancyTableRulesGateTest`, `RowSecurityEfficacyGateTest` |
| No account event without its organization | `EventStoreOrganizationConstraintFunctionalTest` |
| The erasure stops at the organization, live and gone, and its key stays; a key with no known owner is left | `EraseAnotherOrganizationsSubjectFunctionalTest`, `EraseBankAccountSubjectCommandTest` |
| Both directions of the migration accept the same installations | `BankAccountOrganizationMigrationFunctionalTest` |
| The realtime row counts for the event's organization | `RefreshRealtimeCountsItsOrganizationFunctionalTest`, `BankAccountCountEnricherTest`, `BankDeleterTest` |
| Keyset plans as the runtime role | `BankAccountListPlanFunctionalTest` |

G3 owes mt-6 the evidence's document and mt-10 the realtime authorization: their marks stay.

## Verification

| Command | Exit | Result |
| --- | --- | --- |
| `make php.unit` | 0 | 8267 tests, 90436 assertions, 19 skipped |
| `make php.behat` | 0 | 772 scenarios |
| `make php.stan` | 0 | |
| `make -k php.quality.dry-run` | 2 | one red member, `composer.check.missing-deps`: the local container has no `apcu`; CI arbitrates it |
| `make db.diff` | 2 | "No changes detected", which that command reports as an error |
| `make db.load.fixtures` | 0 | 31 banks, 5 accounts, no event of either without its organization |

Not run: the opt-in scanner and renderer tests, the browser suite and the PWA's own suite (one comment changes there; its file passes
Prettier and ESLint), and a deployment on a real server.

Four reviews read the first commit of #1469. They found nothing grave and no leak between organizations; all their findings are fixed in
that pull request, listed in its description.
