---
title: A manager may file new versions of the documents it uploaded
status: done
branch: feat/documents-version-permission-7f3r
---

# Quick spec — `document.version` and its reach

## Intent

`POST /api/v1/documents/{id}/versions` asked `document.write` and `document.download`. `document.download` is
ADMIN-only, so only an administrator could file a new version of a document. A manager must be able to file one too,
without being able to read, replace or learn anything about a document that is not its own.

## Decisions and their source

- **Who may file** (the owner, recorded 2026-12-01 in the handoff this branch deletes, item 2): MANAGER and ADMIN;
  EDITOR and VIEWER may not.
- **Mechanism** (director under the owner's delegation, option 2 of that handoff): a dedicated permission
  `document.version`, an `EXPLICIT_GRANTS` row for MANAGER, ADMIN through the wildcard. The route asks
  `document.write` and `document.version`; `document.download` stays ADMIN-only and is no longer a gate of the route.
- **Scope** (director under the owner's delegation, 2026-12-24, after the review of `fec69f2`): object-level. An actor
  files a version of a document it did not upload only if it may read documents (`document.download`); otherwise only
  of a document it uploaded. ADMIN reaches any document, MANAGER its own uploads. A predecessor outside the caller's
  reach answers exactly as an absent one.
- **Discarded**: `document.download` for MANAGER (opens every original); `document.write` alone (admits EDITOR);
  MANAGER on any document, accepted and recorded (the first cut of this branch: the audit trail names the documents
  an administrator opened to any `AUDIT_READER`, so a MANAGER holding that role too could take the slot of, or probe,
  documents it cannot read); forbidding the role combination (the policy has no deny); a second verb
  `document.versionAny` (what `download` already means).

## Design

- `Document::wasUploadedBy()` answers from `document.uploader_id`. That column is the authoritative uploader: the
  commit writes it from the locked intent's actor, and only that person's erasure rewrites it (to the erased-person
  marker, which is no actor's id), after which nobody but a reader matches.
- `VersionReach` (Domain, `AnyDocument` / `OwnUploads`) holds the rule: `covers($predecessor, $actorId)`.
- `DeclareVersionController` translates the security decision into the value
  (`VersionReach::of(isGranted('document.download'))`) and hands it to `DeclareUpload::declareVersion()`, whose
  early check refuses an absent or out-of-reach predecessor with the same exception after the same single read,
  before the series or the slot is looked at.
- **The declare alone decides the reach.** The commit (`TakeVersionSlot::forNewVersion`) is reached only through an
  intent, and the intent pins the actor and the predecessor; a document's uploader changes only by that person's
  erasure; a keyed replay answers what the same actor's earlier declare produced (the key hash is actor-scoped) and a
  differing predecessor under a used key is `idempotency-key-conflict` whatever the predecessor is. What can change
  between declare and commit is the actor's permissions, which is residual (ii) of §7, pinned by a test.
- No route, path or method changes: `api/.route-manifest.json` is untouched and `documents_version_declare` stays
  `ordinary` in `api/.credential-proof-policy`.
- No PWA change: the PWA has no "new version" action and nothing in `pwa/src` calls the route.

## Acceptance criteria

- AC1. MANAGER and ADMIN hold `document.version`; EDITOR, VIEWER, AUDIT_READER, `EDITOR`+`AUDIT_READER`,
  `VIEWER`+`EDITOR` and no role do not. The MANAGER grant is a declared row, not a tier.
- AC2. The route asks exactly `document.write` and `document.version`.
- AC3. A MANAGER gets 201 for a `Ready` document it uploaded and commits it with the PUT; an ADMIN gets 201 for
  anyone's. EDITOR, VIEWER, AUDIT_READER and `EDITOR`+`AUDIT_READER` get 403; no session gets 401; none creates an
  intent.
- AC4. A MANAGER, and a MANAGER who is also AUDIT_READER, on a document somebody else uploaded — `Ready` with a free
  slot, `Ready` with its slot taken, in a closed series, or `Received` — gets 409 `document-predecessor-not-ready`
  with the body of the absent-id answer (the two per-request members apart) and creates no intent.
- AC5. A MANAGER on its own document gets the true answers: not-ready, slot-taken, series-closed, 400 `invalid-uuid`,
  422, and 200 on a keyed replay.
- AC6. A declare at the cap of live intents answers 429 before the predecessor is read.
- AC7. An intent declared as MANAGER is committed by the PUT after a demotion to EDITOR and refused (403) after a
  demotion to VIEWER.
- AC8. A MANAGER stays refused (403) on the original, the preview, the custody trail, the series page, the listing,
  the re-scan, the erasure and the series erasure, for a document it uploaded.
- AC9. `document.version` is published in the catalog and a MANAGER session lists it in `data.permissions`.
- AC10. ADR D12, the error contract, §7, `api/CLAUDE.md`, `docs/architecture-api.md` and the doc-9 story state the
  rule; §7 holds the residuals that remain, each with whose acceptance it is.

## AC → test matrix

| AC | Test |
|---|---|
| AC1 | `StaticAuthorizationPolicyDocumentVersionTest` |
| AC2 | `DeclareVersionAuthorizationFunctionalTest::theDeclareAsksToWriteAndToFileVersionsAndNeverToDownload` |
| AC3 | `DeclareVersionAuthorizationFunctionalTest` (manager own, administrator foreign, the refused role sets, no session); `api/features/documents/versions.feature` (manager declares and commits its own; editor, viewer, no session) |
| AC4 | `DeclareVersionReachFunctionalTest::aDocumentSomebodyElseUploadedAnswersAsAnAbsentOne` (eight rows); `versions.feature`, "A manager is answered for a document somebody else uploaded as for one that does not exist"; `VersionReachTest` |
| AC5 | `DeclareVersionReachFunctionalTest::aManagerIsToldTheTruthAboutADocumentItUploaded` |
| AC6 | `DeclareVersionReachFunctionalTest::aCallerAtItsCapOfLiveIntentsIsRateLimitedBeforeThePredecessorIsRead` |
| AC7 | `DeclareVersionReachFunctionalTest::anIntentDeclaredByAManagerIsStillCommittedOnceDemotedToEditorAndRefusedOnceAViewer` |
| AC8 | `DeclareVersionAuthorizationFunctionalTest::aManagerReadsNothingOfADocumentItMayFileAVersionOf`, `::aManagerMayNeitherRescanNorEraseAVersionItOwns`; `versions.feature` (content, preview, series) |
| AC9 | `PermissionCatalogTest`, `PermissionResolverTest`, `api/features/backoffice/identity/session.feature` |
| AC10 | read against the tree; no gate reads this prose |

## Records kept elsewhere

This file is deleted once the PR is merged. The memlog entries still to apply (`_bmad/` is not installed in the cloud
session) and the maintainer's local `tmp/` leftovers carried from the deleted handoff are in
`_bmad-output/specs/spec-documents-context/stories/doc-9-document-versioning.md`.

## Verification

Per-worktree stack, 2026-12-24, on the final tree, each exit code read from a file the command wrote.

| Check | Exit | Result |
|---|---|---|
| New tests before the production change (both rounds) | 2 | red, as intended |
| `make php.stan` | 0 | no errors |
| `make -k php.quality` | 2 | single red `composer.check.missing-deps` (`apcu` is absent from the local image); everything else green |
| `make -k php.quality.dry-run` | 2 | the same single red |
| `make php.unit` (whole) | 0 | 6919 tests, 70158 assertions, 19 skipped |
| `make php.behat` (whole) | 0 | 700 scenarios, 7123 steps |

Not run: the PWA suites (no file under `pwa/` changed); `make php.scanner.integration` and
`make php.renderer.integration` (opt-in, untouched code).

## Where the review layers ran

Three layers on `fec69f2`, 2026-12-24, as parallel read-only subagents of the coordinating session: Blind Hunter (the
recorded hostile pass), Edge Case Hunter, Acceptance Auditor. The pull request had no review thread. No GRAVE; one
MAJOR that changed the design. The patches below were applied by the implementing session and have not been read by
a second review.

| Finding | Outcome |
|---|---|
| MAJOR: "no route lists document ids to a MANAGER" is false — `MANAGER`+`AUDIT_READER` reads them from the audit trail, then files the head version of, squats, or probes a document it cannot read; the "ten live intents" bound bounds no probing | Applied as a design change: object-level reach (`VersionReach`), a foreign predecessor answers as an absent one |
| MINOR-4: timing gap between the absent and the refused path | Applied for the out-of-reach branch: same single read, same exception, before the series and slot reads |
| T1: declare at the live-intent cap against an absent predecessor | Applied: test, 429 |
| T2: demoted actor at the PUT | Applied: test; EDITOR 201, VIEWER 403. The commit does not re-check, so the EDITOR answer is unchanged and §7 (ii) records it |
| T3: MANAGER on re-scan, erasure, series erasure of its own version | Applied: test, 403 |
| T4: the real answers for a MANAGER on its own document | Applied: one test running not-ready, slot-taken, series-closed, 400, 422 and the keyed replay |
| T5: denied role combinations for `document.version` | Applied: policy test |
| C1: `DeclareVersionController` docblock | Applied: rewritten to the rule |
| C2: `TakeVersionSlot` docblock "(ADMIN)" | Applied |
| C3: `versions.feature` title against what it requests | Applied: retitled |
| D1: ADR D12 as a decision, net-shrunk | Applied: 2,152 characters to 1,949; the existence table is gone |
| D2: §7 item Three as the residuals that remain | Applied: four, each attributed |
| D3: error contract — source of the 401, the ingest 404, the foreign predecessor | Applied: three rows |
| D4: "no answer carries a name, a digest, an uploader or a state" | Applied by removal: the sentence is gone with the table it belonged to |
| D5: over-long line in the RBAC item; `api/CLAUDE.md`, `docs/architecture-api.md` | Applied |
| R1: records that outlive this file | Applied: doc-9 story, Spec Change Log and a second "To apply locally" section |
| R2: this file | Applied |
