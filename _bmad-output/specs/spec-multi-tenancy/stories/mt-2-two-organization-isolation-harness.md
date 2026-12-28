---
title: 'mt-2: Two-organization isolation harness over the route manifest'
type: 'feature'
created: '2026-12-28'
status: 'in-review'
baseline_commit: '01202125'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/isolation-gates.md'
  - '{project-root}/docs/adr/tenancy-model.md'
---

## Intent

**Problem:** the stories that isolate each context need one judge, written before them and able to say no. Nothing in the
tree sends one organization's session after another's data.

**Approach:** a registry classifies every route production serves and names the probes each owes. A functional test seeds
two organizations and runs them. A probe owed to a story must still fail, so an owed probe is shown working on every run
and one a story settles has to say so. Tests and one registry only: no table, query or production behaviour changes.

## Decisions

- **The debt sits on the clause** (`until mt-<n>`): a settled clause must pass and an owed one must fail, and the rows, the
  count and the cursor of a list are judged apart. *Discarded:* the first version, where a whole line was owed and one
  failing probe was enough, which hid the probes that passed or were blind; and skipping what is owed, which leaves it
  unproven until the story that needs it.
- **A control before every conclusion.** The owner's identical request succeeds; a read shows something of its own and a
  write changes its own rows; the row the other organization then names is there to compare; the absent id answers the
  declared status. All are assertions and never count as an owed clause's failure. A `5xx` or a `429` is a failed probe.
- **Both organizations ask**, with a different number of banks each, so a use case that picks "the first organization"
  passes for neither of them.
- **An absent row is compared, not assumed to be 404.** A version's or an evidence's document answers 409 or 422, an
  upload 410, and a list after a foreign id 200. The clause declares it.
- **A row in a state the route refuses is asked about beside the control** (`path id=emptyBank,bank`): a 409 about a bank
  with accounts tells that the bank exists.
- **Rows are compared by content in every `tenant-owned`, `identity` and `shared-log` table of G1**, encryption keys
  included, with the erasure ledger's entries and the stored documents. A table added there is read without anybody
  remembering it. *Left out:* the bytes behind an image, whose row is compared.
- **A row a successful write leaves under an `organization_id` names its caller.** It holds for `membership`,
  `iam_invitation` and `iam_session` today and for every table that gains the column.
- **The harness seeds and empties the shared `<dbname>_test`.** *Discarded:* a transaction rolled back, which the
  application's own transactions and its raw-DBAL rows defeat; a database of its own, a second migration per run.
- **Sorts and id filters are compared with the source's `SortFieldMap` and `SearchFieldMap` literals**, so a new one fails
  until it is probed.
- **For mt-8 and mt-12:** inviting an address another organization knows answers as a fresh one, may write rows of the
  inviting organization that name that person, and changes nothing of the other organization's.
- **No second-organization functional test was added:** `BootstrapCommandsTest::testRejectsASecondOrganization` already
  drives the command twice over the database. `SecondOrganizationGateTest` adds that nothing goes round it.

## What the harness found

- 45 of the 48 `tenant-scoped` routes owe 67 clauses: mt-3 21, mt-5 12, mt-6 11, mt-7 1, mt-8 13, mt-9 7, mt-10 2.
- Nine probes pass today, over seven routes, and each was turned red by breaking production, so none is blind.
  - `organization_get`; the rows and the count of the member list.
  - The rows and the count of a bank's accounts, held to the bank in the path. The bank itself is not held to the
    organization, which is the `path` clause mt-3 owes.
  - The place `afterId` takes in a document's series, held to that series. This one was blind at first: whoever has no row
    after a foreign place is shown nothing either way, so both organizations now ask it.
  - Declaring an upload, sending its content, and the idempotency key of a declared version: all belong to the person who
    declared.
- An invitation joins whichever organization the database returns first, not its sender's (`GrantMembership`, mt-8).
- The plan's counts were off: 9 bank routes and 11 of accounts, of which the two realtime ones are mt-10's.

## Acceptance criteria and what proves each

| Criterion | Proof |
| --- | --- |
| The registry holds the 72 routes; a planted and a removed one are red | `TenantIsolationPolicyGateTest`, `TenantIsolationPolicyRulesGateTest`; Falsifications |
| Two organizations seeded through domain factories, with sentinel values | `TwoOrganizations`, `SeededDocuments`, `SeededOrganization` |
| Probes 1 and 2: foreign id in the path, the query or a filter, no effect | `ForeignIdProbe`, `RowDifference`, `TenantRows` |
| Probe 3: collections, sorts, pages, count, cursor | `CollectionProbe` |
| Probe 4: foreign id in the body, UUID properties derived from `api/openapi.json` | `ForeignIdProbe`; `TenantRoutes`, `TenantRouteRules` and `TenantIsolationUniverseGateTest` for the derivation |
| Probe 5: uniqueness | `HeldValueProbe` |
| Routes with neither an id nor a list | `OwnRowsProbe` |
| Bank probes red when flipped, output recorded, marks restored | Falsifications |
| A second organization exists only in tests | `SecondOrganizationGateTest`, `BootstrapCommandsTest::testRejectsASecondOrganization`, `ProvisionOrganizationTest::testRejectsASecondOrganization` |
| What later stories do to settle a clause, written once | header of `api/.tenant-isolation-policy` |

## Falsifications

Each was applied to the tree, run and reverted.

**The clauses of the bank routes and of the member list, with their mark removed.** One line per finding:

```text
backoffice_bank_search       by each sort, both organizations: shows the other's bank, bankName, bankShortName, logo,
                             emptyBank, emptyBankName, emptyBankShortName
                             counts 5 rows for an organization that has 2; its cursor, sent by the other, answers 200
backoffice_bank_get          `path id=bank`: theirs 200, nobody's 404; answers with bankName, bankShortName, logo
                             wrote audit_log ROUTE_BACKOFFICE_BANK_GET about their bank
backoffice_bank_count        it counts 5 banks for an organization that holds 2, and for the one that holds 3
backoffice_bank_create       `accepts name=bankName`, `accepts shortName=bankShortName`: 422 where a free value gets 201
backoffice_bank_update       `path id=bank`: theirs 200, nobody's 404; changed the bank row, wrote audit_log BANK_UPDATED
                             and an event; `accepts name`, `accepts shortName`: 422 where a free value gets 200
backoffice_bank_delete       `path id=emptyBank,bank`: emptyBank 204 and bank 409, nobody's 404; removed the bank row
backoffice_bank_logo_set     `path id=bank`: theirs 200, nobody's 404; changed the bank row
backoffice_bank_logo_remove  `path id=bank,emptyBank`: theirs 204, nobody's 404; changed the bank row
backoffice_bank_realtime_authorize  both organizations may subscribe to the same two topics
organization_member_search   its cursor, sent by the other organization, answers 200 and not that it is invalid
```

**Every mark removed at once:** 45 routes red, and each owed clause among the findings.

**What the reviews showed green over a leak.** The first version was run over each mutation as well as this one:

| Mutation | First version | Now |
| --- | --- | --- |
| The bank count reads the other organization's banks | green | "it counts 3 banks for an organization that holds 2" |
| `OrganizationProfileFinder` answers `findTheOne()` | green | "does not show its caller their own organizationName" |
| `EraseDocument`, scoped, records the foreign scope before its 404 | green | "it wrote about them: erasure_ledger" |
| The same, destroying the foreign key before its 404 | green | "it changed or removed: dek_keystore" |
| The snapshot of the rows returns nothing | all green | "no row of bank was there to be compared", "changes nothing for its owner, so a foreign row left as it was proves nothing" |
| The unique index on the IBAN and its validator dropped, in a throwaway database | no complaint about the IBAN | "does not refuse its owner a repeated iban, so nothing shows it is unique: 201" |

**Rows filed elsewhere:** `EraseDocument`, scoped, moving the session's row to the other organization is red with "it
filed a row under ... not its caller: iam_session". `GrantMembership` as it is files both of its rows under the first
organization, which is what mt-8 owes.

**A clause settled while still marked** is red with "passes, so nothing is owed: remove its `until`". Seen with a scoped bank
count, with `TENANT_SLOT` answering the organization in context (the six lists on the shared engine), and with
`GrantMembership` reading the organization in context.

**Settled clauses, by breaking production:** the predicates of the member list and of a bank's accounts widened (the
other organization's rows shown, 8 counted for 4 and 4 for 2); `afterId` taken from any series (tells the other
organization's document from no row); the idempotency key hashed without its actor (200 with the other organization's upload, or 409, where a free key
gets 201); an upload held by anybody (the other's document received, and its keys, rows and stored file reported).

**The registry:** a route planted in the manifest ("unclassified"); `documents_custody` removed from the manifest
("classified, but it does not exist"). `TenantIsolationPolicyRulesGateTest` and `TenantIsolationUniverseGateTest` hold one
case per rule.

## Verification

Over the branch with `main` merged in (#1456, #1460, #1465):

| Command | Exit | Result |
| --- | --- | --- |
| `make php.unit` | 0 | 7945 tests, 87568 assertions, 19 skipped, 5 min 5 s |
| `make php.stan` | 0 | |
| `make -k php.quality` | 2 | one red member, `composer.check.missing-deps`: the local container has no `apcu`; CI arbitrates it |
| `make -k php.quality.dry-run` | 2 | the same single member |
| `make php.lint.tenancy php.lint.gate-placement php.lint.accepted-risk` | 0 | |

`make pwa.quality` and `npx vitest run` passed over the first version; the page's one sentence has not changed since.

`make php.behat` and Playwright were not run: neither `api/src`, nor a feature, nor a component changes.

**Time added.** The harness is 50 tests in 40 to 57 s alone on the shared development machine. On `main` before this story
the CI jobs took 5 min 21 s (PHPUnit) and 7 min 11 s (coverage), each with a limit of 15; with the first version,
7 min 22 s and 10 min 27 s. The pull request states what they take now.

**Memory.** The suite keeps every query it runs with its trace, in the static state of `TestDebugDataHolder`. The harness
empties it after each test, or its walks would have taken half of what the 512 MB of `make php.unit` had left.

## Known limits, and where each is recorded

What a green does not prove is in the header of `api/.tenant-isolation-policy`. A second organization written by hand or
by SQL assembled at runtime: the docblock of `SecondOrganizationGateTest`.

## Where the review layers ran

All four read the pull request at `d530b9ba`, each in a context of its own: Blind Hunter, Edge Case Hunter, Acceptance
Auditor and the separate adversarial pass. Together they returned 21 items, several of them grave: probes that passed over
a leak. The table above holds those that were run as mutations. The others: two clauses over one id overwrote each
other; a document was scoped by who uploaded it as well as by its organization; an audit entry of no organization, id
filters and the query string were not asked about; a crash counted as a refusal; the gate over a second organization
missed an import alias, DBAL's `insert()` and a schema-qualified table. All were applied in the same pull request.
