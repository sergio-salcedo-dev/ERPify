---
title: A manager may file a new version of a document, through its own permission
status: in-review
branch: feat/documents-version-permission-7f3r
---

# Quick spec — `document.version`

## Intent

`POST /api/v1/documents/{id}/versions` asked `document.write` and `document.download`. `document.download` is
ADMIN-only, so only an administrator could file a new version of a document. The owner wants a manager to be able to
file one too, without opening any original to a manager.

## Decision and source

- **Owner decision** (recorded 2026-12-01 in the handoff
  `_bmad-output/handoffs/docs-claude-md-symfony-82-follow-up-upsy/general/20261201-000222-symfony-82-closeout-and-doc9-authorization.md`,
  item 2; that folder is deleted by this branch, so read it from git history): MANAGER and ADMIN may declare a new version; EDITOR and VIEWER may not.
- **Mechanism** (decision by director under the owner's delegation; option 2 of that handoff): a dedicated permission
  `document.version`. No tier carries the verb. `StaticAuthorizationPolicy::EXPLICIT_GRANTS` grants it to MANAGER and
  the ADMIN wildcard reaches it. The route asks `document.write` and `document.version`. `document.download` stays
  ADMIN-only and the route no longer asks it.
- **Discarded**: granting `document.download` to MANAGER (opens every original); asking `document.write` alone (admits
  EDITOR).

## What the change does not do

- No route, path or method changes: `api/.route-manifest.json` is untouched and `documents_version_declare` stays
  `ordinary` in `api/.credential-proof-policy` (it re-proves no credential).
- No answer of the route changes for an admitted caller. The 403 row of `docs/api-error-contract.md` is reworded for
  the new pair of permissions.
- No PWA change. The PWA has no "new version" action and nothing in `pwa/src` calls the versions route, so there is
  no dead button to gate. `pwa/src/context/shared/access/domain/Permission.ts` declares a permission only when
  something gates on it, so `document.version` is not declared there; `/me` entries the client does not declare are
  discarded on the way in.
- The PUT that commits the upload (`PUT /api/v1/documents/uploads/{id}/content`) is unchanged: it asks
  `document.write` and authorises the intent's own actor, which a manager satisfies.

## The existence question (ADR D12)

A manager cannot read a document: the original and the preview ask `document.download`; the listing, the custody
trail and the series page ask `document.custody`; the bank-account evidence list asks `bankAccount.readEvidence`.
All are ADMIN-only. So no route gives a manager a document id other than the receipt of its own uploads.

For an id it already holds, the declare tells a manager:

| Answer | What it says about the id |
|---|---|
| 409 `document-predecessor-not-ready` | nothing: absent and not-`Ready` answer alike |
| 201 (or 200 on a replay) | a document, `Ready`, slot free |
| 409 `document-version-slot-taken` | a document, `Ready`, a live version below it |
| 409 `document-series-closed` | a document in a series whose erasure has begun, an erased series included |

This is accepted and recorded, not changed. The 201 cannot be withheld from a caller who is allowed to file, so
collapsing the two conflicts into `not-ready` would hide little and would stop a filer telling a slot somebody else
took from a series that is final. What bounds it: ids are UUID v7 and are listed to no manager; an admitted declare
spends the per-actor declare budget; an actor holds at most ten live `Declared` intents, after which the declare
answers 429 before it reads the predecessor. No answer carries a name, a digest, an uploader or a state.

A second residual is recorded with it: the permission is read at the declare only. An actor who lost
`document.version` after declaring (demoted to EDITOR) can still commit that version with the PUT until the intent
expires, 24 h at most. The same held before this change for an administrator demoted to EDITOR.

Both are in `PRODUCTION_SECURITY_CHECKLIST.md` §7, doc-9 item "Three", and in ADR
`docs/adr/documents-custody-log.md` D12.

## Acceptance criteria

- AC1. MANAGER and ADMIN hold `document.version`; EDITOR, VIEWER and AUDIT_READER do not. The MANAGER grant is a
  declared row, not a tier.
- AC2. `POST /api/v1/documents/{id}/versions` asks exactly `document.write` and `document.version`.
- AC3. A MANAGER and an ADMIN get 201 for a `Ready` predecessor; an EDITOR, a VIEWER and an AUDIT_READER get 403 and
  no intent is created; a caller with no session gets 401 and no intent is created.
- AC4. A MANAGER who declared a version commits it with the PUT (201, the document is filed in the series).
- AC5. A MANAGER stays refused (403) on the original, the preview, the custody trail, the series page and the listing.
- AC6. `document.version` is published in the catalog, and a MANAGER session lists it in `data.permissions`.
- AC7. ADR D12, the error contract, the production checklist, `api/CLAUDE.md` and `docs/architecture-api.md` state the
  new gate; D12 and §7 state what a manager can learn and what bounds it.

## AC → test matrix

| AC | Test |
|---|---|
| AC1 | `api/tests/Unit/Iam/Identity/Infrastructure/Security/StaticAuthorizationPolicyDocumentVersionTest.php` (granted roles, the row without any tier, every other role denied, a manager still denied `document.download`) |
| AC2 | `DeclareVersionAuthorizationFunctionalTest::theDeclareAsksToWriteAndToFileVersionsAndNeverToDownload` |
| AC3 | `DeclareVersionAuthorizationFunctionalTest` (granted and refused role providers, the anonymous case); `api/features/documents/versions.feature` (manager, editor, viewer, no session, administrator) |
| AC4 | `api/features/documents/versions.feature`, "A manager files a new version of a ready document and still may not read either version" |
| AC5 | `DeclareVersionAuthorizationFunctionalTest::aManagerWhoMayFileAVersionReadsNeitherTheOriginalNorItsPreviewNorItsSeries`; the same feature scenario (content, preview, series); `api/features/documents/read.feature` (manager 403, unchanged) |
| AC6 | `PermissionCatalogTest`, `PermissionResolverTest`, `api/features/backoffice/identity/session.feature` (ten permissions, `document.version` last) |
| AC7 | read against the tree; no gate reads this prose |

## Owed outside this branch

- **Memlog.** `_bmad-output/specs/spec-documents-context/.memlog.md` is written only through
  `_bmad/scripts/memlog.py`, and `_bmad/` is not installed in the container this was built in. Two entries are owed,
  then `stories.yaml` (the doc-9 entry still says "asks document.write and document.download") is re-derived:
  - `(decision by user)` Owner (recorded 2026-12-01): MANAGER and ADMIN may declare a new version of a document;
    EDITOR and VIEWER may not.
  - `(decision by director under the owner's delegation)` 2026-12-24: the mechanism is a dedicated permission
    `document.version`, an explicit grant to MANAGER with ADMIN through the wildcard; the declare asks
    `document.write` + `document.version`; `document.download` stays ADMIN-only; what the declare tells a manager
    about an id it holds is accepted in ADR D12 and §7.

- **Local leftovers on the maintainer's machine** (item 6 of the deleted handoff, carried here because nothing else
  records it): `tmp/bmad-md/`, `tmp/doc7-refactor.patch`, `tmp/pr1273-src.patch` and
  `tmp/spec-gh-718-evidence-request-metadata-minimisation.md` in the maintainer's local checkout are gitignored
  files no cloud session can see; delete them once their content is confirmed to be in `main`.

## Verification

Run in the per-worktree stack on 2026-12-24, each exit code read from a file the command wrote.

| Check | Exit | Result |
|---|---|---|
| Red first: the four touched test classes before the production change | 2 | the new assertions failed, as intended |
| `make php.stan` | 0 | no errors |
| `make -k php.quality` | 2 | single red `composer.check.missing-deps` (`apcu` absent from the local image); every other member green |
| `make -k php.quality.dry-run` | 2 | the same single red |
| `make php.unit` (whole suite) | 0 | 6900 tests, 69652 assertions, 19 skipped |
| `make php.behat` (whole suite) | 0 | 699 scenarios, 7109 steps, all passed |
| `make php.behat c='features/documents/versions.feature'` | 0 | 8 scenarios passed |

Not run: the PWA suites (no file under `pwa/` changed); `make php.scanner.integration` and
`make php.renderer.integration` (opt-in, untouched code).

## Where the review layers ran

pending
