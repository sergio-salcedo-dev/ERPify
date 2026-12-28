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
two organizations and runs them. A route owed to a story must still fail, so the judge is shown working on every run and
a route that becomes isolated has to say so. Tests and one registry only: no table, query or production behaviour changes.

## Decisions

- **Both directions run** (`anIsolatedRouteGivesNothingAway`, `anOwedRouteStillGivesSomethingAway`). *Discarded:* skipping
  the owed lines, which leaves the probes unproven until the story that needs them; and demanding that every probe of
  an owed line fails, since mt-3 will settle probes of lines mt-5 owes (an account naming another organization's bank).
- **The probes keep their place while owed.** The suffix closes the line instead of replacing it, so a story deletes the
  suffix and nothing else. *Discarded:* the plan's bare `unscoped until mt-N`, which leaves the probes to be written by the
  story they judge.
- **A control before every conclusion.** The owner's identical request succeeds and shows something of its own; the
  absent id answers exactly the declared status. Both are assertions, never counted as an owed line's failure, so a
  probe broken by a wrong payload is red in both directions.
- **An absent row is compared, not assumed to be 404.** Two routes answer something else about an id that does not exist:
  409 for the predecessor of a version, 410 for an upload. The line declares it.
- **The harness seeds and empties the shared `<dbname>_test`.** *Discarded:* a transaction rolled back, which the
  application's own transactions and its raw-DBAL rows defeat; a database of its own, a second migration per run.
- **Rows are compared by content in every `tenant-owned`, `identity` and `shared-log` table of G1**, found by the values the
  organization was seeded with. A table added there is read without anybody remembering it.
- **The sorts of a collection are compared with the source's `SortFieldMap` literals**, so a new sort fails until walked.
- **No second-organization functional test was added:** `BootstrapCommandsTest::testRejectsASecondOrganization` already
  drives the command twice over the database. `SecondOrganizationGateTest` adds that nothing goes round it.

## What the harness found

- 45 of the 48 `tenant-scoped` routes are not isolated, each named with the story that owes it. For 44 of them another
  organization's data is answered with, changed or revealed; `organization_member_search` shows only its own rows, but
  accepts a cursor minted for another organization (mt-3).
- An invitation joins whichever organization the database returns first, not its sender's (`GrantMembership`, mt-8).
- `documents_upload_declare` and `documents_upload_content` are isolated today: both belong to the person who declared.
- The plan's counts were off: 9 bank routes and 11 of accounts, of which the two realtime ones are mt-10's.

## Acceptance criteria and what proves each

| Criterion | Proof |
| --- | --- |
| The registry holds the 72 routes; a planted and a removed one are red | `TenantIsolationPolicyGateTest`, `TenantIsolationPolicyRulesGateTest`; Falsifications |
| Two organizations seeded through domain factories, with sentinel values | `TwoOrganizations`, `SeededOrganization::sentinels` |
| Probes 1 and 2: foreign id in the path, no effect | `ForeignIdProbe`, `RowDifference` |
| Probe 3: collections, sorts, pages, cursor | `CollectionProbe` |
| Probe 4: foreign id in the body, UUID properties derived from `api/openapi.json` | `ForeignIdProbe`; `TenantRoutes` and `TenantRouteRules` for the derivation |
| Probe 5: uniqueness | `HeldValueProbe` |
| Routes with neither an id nor a list | `OwnRowsProbe` |
| Bank probes red when flipped, output recorded, lines restored | Falsifications |
| A second organization exists only in tests | `SecondOrganizationGateTest`, `BootstrapCommandsTest::testRejectsASecondOrganization`, `ProvisionOrganizationTest::testRejectsASecondOrganization` |
| What later stories do to move a line, written once | header of `api/.tenant-isolation-policy` |

## Falsifications

Each was applied to the tree and reverted.

**The lines owed to mt-3, flipped to isolated:** `Tests: 50, Failures: 9`. Shortened to one line per finding:

```text
backoffice_bank_search       by name, shortName, createdAt, updatedAt: shows the other organization's bank, bankName,
                             bankShortName, logo, emptyBank, emptyBankName, emptyBankShortName
                             its cursor is accepted from another organization (each sort)
backoffice_bank_get          `path id=bank`: theirs 200, nobody's 404; answers with bankName, bankShortName, logo
                             wrote audit_log ROUTE_BACKOFFICE_BANK_GET about their bank
backoffice_bank_count        it counts 4 banks for an organization that holds 2
backoffice_bank_create       `accepts name=bankName`, `accepts shortName=bankShortName`: 422 where a free value gets 201
backoffice_bank_update       `path id=bank`: theirs 200, nobody's 404; changed the bank row, wrote audit_log BANK_UPDATED
                             and an event; `accepts name`, `accepts shortName`: 422 where a free value gets 200
backoffice_bank_delete       `path id=emptyBank`: theirs 204, nobody's 404; removed the bank row
backoffice_bank_logo_set     `path id=bank`: theirs 200, nobody's 404; changed the bank row
backoffice_bank_logo_remove  `path id=bank`: theirs 204, nobody's 404; changed the bank row
organization_member_search   by joinedAt its cursor is accepted from another organization
```

**All 45 owed lines flipped at once:** `Tests: 50, Failures: 45`, one failure per route, and every clause of every line among
them. The one error beside them is PHPUnit's, over a data provider left with no owed route.

**Isolated lines, by breaking production:** the member list's predicate widened (another organization's members shown);
the idempotency key hashed without its actor (200 with the other organization's upload where a free key gets 201); an
upload held by anybody (the other's intent streamed). **An isolated line marked as owed** (`organization_get`): red, "remove
`unscoped until` from the line".

**The registry:** a route planted in the manifest ("unclassified"); `documents_custody` removed from the manifest
("classified, but it does not exist"). `TenantIsolationPolicyRulesGateTest` holds one case per rule.

## Verification

| Command | Exit | Result |
| --- | --- | --- |
| `make php.unit` | 0 | 7927 tests, 85761 assertions, 19 skipped, 4 min 45 s |
| `make -k php.quality` | 2 | one red member, `composer.check.missing-deps`: the local container has no `apcu`; CI arbitrates it |
| `make -k php.quality.dry-run` | 2 | the same single member |
| `make pwa.quality` | 0 | |
| `npx vitest run` in `pwa/` | 0 | 4119 tests, 1 skipped |

`make php.behat` and Playwright were not run: neither `api/src`, nor a feature, nor a component changes.

**Time added.** The harness is 50 tests in 31 to 39 s alone on the shared development machine, about a tenth of the whole
local run. Seeding both organizations takes 0.17 s and is most of it. On `main` before this story the CI jobs took
5 min 21 s (PHPUnit) and 7 min 11 s (coverage), each with a limit of 15; the pull request states what they take with it.

## Known limits, and where each is recorded

What a green does not prove (a verdict, a side channel, a foreign id in a filter, the identity-scoped routes with no probe)
is in the header of `api/.tenant-isolation-policy` and in `isolation-gates.md` G3. A second organization written by
hand or by SQL assembled at runtime: the docblock of `SecondOrganizationGateTest`.

## Where the review layers ran

Pending: Blind Hunter, Edge Case Hunter, Acceptance Auditor and the separate adversarial pass.
