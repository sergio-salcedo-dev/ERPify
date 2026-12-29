---
title: 'mt-6: Documents scoped to the organization'
type: 'feature'
created: '2026-12-29'
status: 'in-review'
baseline_commit: 'd845c0b7'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/story-plan.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/isolation-gates.md'
  - '{project-root}/docs/adr/documents-custody-log.md'
  - '{project-root}/docs/adr/tenancy-model.md'
---

## Intent

**Problem:** documents, their series, their custody log and the uploads in flight belong to nobody. Every administrator of every
organization would list, open and erase them. The sweeps that scan, promote and erase them run with nobody in context, so the
day the tables get a policy they find an empty queue and report nothing.

**Approach:** the four tables carry the organization, with a predicate in every statement and the database's policy behind it. A
sweep lists for all organizations on the `sweep` connection and writes for one at a time on the application's.

## Decisions

All are (decision by director under the owner's delegation), in the memlog, with their discarded alternatives in ADR
`documents-custody-log` D14. No question of persistence strategy, aggregate boundary or who may see whose data came up.

1. The organization is set at the insert. A custody row copies it from its document; a new version takes it from the unit of work
   that locked its predecessor.
2. Idempotency keys are unique per organization. `scope_id` and `(document_id, seq)` stay unique in the installation.
3. A sweep lists on `sweep` and writes inside `OrganizationScope::within()`, where the compare-and-set and the custody row are one
   transaction on one connection. The state is judged again there.
4. The `sweep` connection sets `row_security = off`: a role that cannot see is refused, never shown an empty queue.
5. Due scans go by turns between organizations, by age inside each; the other queues go by due time or id. A run sets aside an
   organization after five failures in a row, and gives one whose items end with nothing done a fifth of what it may examine.
6. The person purge and the count of live uploads repeat their statement for each organization (`EachOrganization`), because the
   process that answers requests has no credential for `sweep`. Four uploads stream at once in the installation, three in one
   organization, two of one person in all of theirs.
7. A retry after switching organization is a first upload there. A `PUT` of the other organization's upload answers 410.
8. `bank-account:gdpr:erase-subject` reads the state of an account's evidence in the organization the command names, which mt-5 gave it.
9. The erasure ledger names no organization; the replay finds whose each scope is.
10. On the four tables a connection that names no organization is refused (`required_organization()`, `42501`) and not answered
    with no rows, because two sweeps delete what no row accounts for, and the previous image's workers ask exactly that way.
11. The keys document to series, document to predecessor, custody to document and account evidence to document are on
    `(organization_id, id)`.
12. The deploy stops both workers before anything migrates: `docker.up` with `ENV=prod`, and `deploy.sh`.

## Who touches the four tables with nobody in context

| Process | Reads on | Writes on | Organization from | Proof under the real roles |
| --- | --- | --- | --- | --- |
| `ScanDueDocuments` (tick and wake-up message), `ExpireScanLeases`, `SweepCappedDocuments` | `sweep` | application, `within()` | the listed `document` row | `DocumentSweepsAcrossOrganizationsFunctionalTest` |
| `ReapUploadIntents`, `PruneCommittedIntents` | `sweep` | application, `within()` | the listed `upload_intent` row | same |
| `RollForwardPromotions` | `sweep` | application, `within()` | the listed `document` row | same |
| `SweepStagedOrphans` | `sweep` | the store only | none needed | same, with a live object and an orphan of each organization |
| `CompleteInterruptedErasures`, `documents:erasure:replay-ledger` | `sweep` | application, `within()` | the row that holds the ledger's scope | same, and `DocumentAlarmsAcrossOrganizationsFunctionalTest` |
| `DeleteErasedObjects`, `ReleaseErasedDerivatives` | `sweep` | application, `within()` | the listed `document` row | same |
| `SweepOrphanDerivatives` | `sweep` | images only | none needed | `DocumentDerivativesFunctionalTest` |
| the reports of scans, names, storage and tombstones | `sweep` | nothing | none needed | same; names in `ReportDocumentNamesFunctionalTest` |
| the reconciler's three sources of person ids | `sweep` | nothing | none needed | `DocumentsAcrossOrganizationsFunctionalTest` |
| `PurgeUserDocumentReferences`, from a request, a command or the resweep | application | application | each organization in turn | same |
| `documents:storage:probe`, `…:check-ledger`, `…:set-override` | none of the four tables | | | their own tests |
| fixtures, migrations, dumps, dev-stack probes | owner | owner | the row planted | |

## What gate G2 cannot read

Every statement of the four tables is literal in the method that sends it or in a constant of its class, and G2 reads both. What it
does not judge is covered elsewhere: the DQL the search engine finishes (listing and trail) by the harness's collection probes; the
person ids built by `KeysetDistinctIds` by the test above; and any statement assembled at run time by the policies.

## Measured

**Plans** as `erpify_app`, two organizations with 10000 documents each and fresh statistics (`DocumentPlansUnderThePolicyFunctionalTest`):
the list reads `idx_document_organization_created_at_id` in order with no sort; a series, its own index; a custody trail,
`uniq_document_custody_document_seq`; a retry's key, `uniq_upload_intent_organization_key_hash`. Each asks the policy's setting once.
The queue of due scans reads `idx_document_organization_scan_due` on `sweep`, one range for each organization: 0.5 ms with 100,000
due rows of one organization and one of each of 100 others; one window over the whole queue took 52 ms.

**The count of live uploads**, under the claim lock, as `erpify_app`: 6 ms with 10 organizations, 50 ms with 100, 0.42 s with 1,000.

**The previous image over the migrated schema**, with its own classes and a live document not yet promoted: under the policy that
answers no rows its staging sweep deleted that document's original and its preview sweep released the preview of a `Ready` one.
Under the refusing policy the original and the preview stay, the staging sweep deletes only the true orphan and the preview sweep
fails with `42501`. With a person signed in it reads and lists documents and cannot insert an upload.

**The migration** on a database with rows: up, down, up. `up()` refuses rows with two organizations or none, and `down()`
refuses in the same state, because `up()` could not run again. An empty database migrates. `make db.diff` finds nothing afterwards.

**Erasing a person** costs three more statements, one list of organizations for each class of row.

**What answers across organizations:** a `scope_id` or a primary key that is taken (the server mints both), and `(document_id, seq)`,
which only a document of the other organization could collide with. The global streaming cap is one by design.

## Acceptance criteria and their tests

| Criterion | Test |
| --- | --- |
| The four tables carry the organization, set at the insert, never updated | `TenancyTablePolicyGateTest`, `RowSecurityEfficacyGateTest`, the harness's check after every write |
| Idempotency keys unique per organization; a retry after a switch | `DocumentsAcrossOrganizationsFunctionalTest`, the harness's uniqueness probe |
| No G3 clause owed: nine document routes, a version on another's series, an evidence's document | `TenantIsolationHarnessTest`, `TenantIsolationPolicyGateTest` |
| Declare and `PUT` still pass | same |
| Sweeps work for every organization under the real roles, and only read on `sweep` | `DocumentSweepsAcrossOrganizationsFunctionalTest` |
| The compare-and-set and the custody row commit or roll back together | `DocumentsAcrossOrganizationsFunctionalTest` |
| A sweep that cannot see is not an idle one | `DocumentSweepsAcrossOrganizationsFunctionalTest` |
| One organization does not starve the others | `DocumentSweepFairnessFunctionalTest` (nine sweeps, and a long healthy backlog), `SweepBudgetTest` |
| Nobody in context is an error where a row exists | `DocumentRowsRefuseNobodyFunctionalTest`, `RowSecurityEfficacyGateTest` |
| A series, a predecessor, a custody row and an evidence are of the organization of the document | `DocumentSchemaFunctionalTest`, `BankAccountIsolationFunctionalTest` |
| Upload slots: installation, organization, person | `UploadMatrixFunctionalTest` |
| The ledger replays for every organization | `DocumentAlarmsAcrossOrganizationsFunctionalTest` |
| Each repository's own predicate | `DocumentRepositoriesOwnPredicateFunctionalTest`, connected as the owner |
| No new sanctioned mutation; ingest, replay and crypto gates | `make php.lint.document-custody`, `documents-ingest`, `replay-erasure`, `crypto-read-boundary` |

## Falsified

The predicate removed by hand from one class at a time, policies on:

| Class | Its own test, as the owner | The two-organization harness, through HTTP |
| --- | --- | --- |
| `DoctrineDocumentRepository`, `DoctrineDocumentCustodyRepository`, `DoctrineUploadIntentRepository`, `DbalDocumentScanLeases`, `DbalDocumentVersionSlots`, `DbalDocumentErasures`, `DbalDocumentDerivativeReleases` | red, each one | green: the policies hold |
| `DoctrineDocumentListingRepository`, `DbalDocumentSeriesRepository` | red (their test was written because this run found none) | green |

| Policies of the four tables disabled | The harness |
| --- | --- |
| every predicate in place | green |
| the predicate removed from the nine classes | 10 routes red: list, read, preview, custody, erase, rescan, series, series erase, new version, evidence |

| Broken on purpose | Red |
| --- | --- |
| `row_security` left on for the `sweep` connection | the four cases of the list read by a role the policies hold |
| a run that excludes no organization | the starvation test for seven of the nine sweeps, the unreadable owner, `SweepBudgetTest` (2) |
| due scans by age alone | the long healthy backlog |
| the four policies back to `current_organization()` | the five statements of `DocumentRowsRefuseNobodyFunctionalTest` |
| each of the three streaming caps removed | its own case of `UploadMatrixFunctionalTest` |

## Known limits, and where each is recorded

- An image of a document still has no organization until mt-7. The derivative guard and the preview read the document in the
  organization in context, so nobody reaches another's through a document.
- The previous image over the migrated tables fails on every sweep and cannot upload: `docs/deployment-guide.md`, *Database roles* and
  *Rollback*.
- The cap of declared uploads per person counts within the organization, and counting live uploads costs a statement for each
  organization under the claim lock: ADR D14.
- What the policies do not hold, and that the `sweep` role may write: `PRODUCTION_SECURITY_CHECKLIST.md` §7.

## Verification

| Command | Exit | Result |
| --- | --- | --- |
| `make -k php.quality.dry-run` (with `php.stan` and every gate) | 2 | `composer.check.missing-deps`, which cannot run here (no `apcu`; CI decides), and one PHPMD finding, silenced with its reason; `make php.md` afterwards: 0 |
| `make php.unit` | 0 | 8348 tests, 19 skipped |
| `make php.behat` | 0 | 772 scenarios |
| `make shell.lint` | 0 | no findings |
| the migration down and up with rows; down with two organizations | 0, 0, 1 | refused, as it must be |
| `make db.reset`, twice in a row | 0, 0 | a function left by the first does not stop the second |
| `make db.diff` | - | "No changes detected" |

**Not run:** the scanner and renderer against their real daemons, the restore rehearsal, the browser suite (nothing in `pwa/` changes) and a
production deployment.

## Where the review layers ran

The Blind Hunter, the Edge Case Hunter, the Acceptance Auditor and the adversarial pass read #1471 at `6a2ecc61`. Their merged list had ten
items, one GRAVE (an old worker over the migrated schema deletes originals), and all are applied in the same pull request.
