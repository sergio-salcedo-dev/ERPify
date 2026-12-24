---
title: 'doc-11: Preview producer on a secret-free rendering sidecar'
type: 'feature'
created: '2026-12-24'
status: 'done'
baseline_commit: '71b3f46'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/specs/spec-documents-context/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-documents-context/stories/doc-8-dependent-derivatives.md'
  - '{project-root}/docs/adr/images-vs-documents-conservation-contract.md'
---

## Intent

Render page previews of `Ready` documents as dependent image derivatives through
`MaterialiseDocumentDerivative`, on a rendering sidecar this story builds, and serve them through a Documents
read route. The owner's and the director's decisions of 2026-12-02 are in the folder's memlog; #1347 merged
those decisions only, and no code.

**Contract:** `stories.yaml` entry `doc-11` and the two memlog lines of 2026-12-02 prevail over any summary here.

## What was built

- **`renderer/`** — `Dockerfile` (FROM the digest-pinned Debian base, `poppler-utils` + `python3`, uid 10001, a
  font cache built at image time) and `render_server.py`: a standard-library TCP server that takes one PDF and a
  page, runs `pdfinfo` then `pdftoppm -f N -l N -singlefile -png -scale-to 1600` with an empty environment, no
  shell and `RLIMIT_AS`/`CPU`/`FSIZE`/`CORE`, and answers a status and a length-prefixed PNG. No environment is
  read; nothing a PDF says is logged.
- **Compose** — the `renderer` service in `compose.yaml` (read-only root, tmpfs `/work`, `mem_limit` =
  `memswap_limit` = 1g, core dumps off, `pids_limit`, bounded logging, no environment/volume/port), behind the
  `renderer` profile in `compose.dev.yaml`, and in `compose.prod.yaml` with every capability dropped,
  `no-new-privileges` and its own internal network, `renderer`, which only `php` joins (all of it in
  `compose.yaml`, so dev and the integration target run the hardened container too). `.github/dependabot.yaml` watches `/renderer`.
- **`Shared/Images`** — `image.origin_part` (nullable integer), a partial unique index on
  `(origin_type, origin_id, origin_part)` and a `CHECK` (migration `Version20261224072407`: the column and the
  index generated with `make db.diff`, the `CHECK` written by hand beside them; up/down/up verified); `MaterialiseDerivative::materialise(..., ?int $part)`;
  `ImageRepository::findByOriginPart()`; `CanonicalImageFinder::findDerivative(origin, part)`, the one door to a
  dependent image's bytes.
- **`Documents`** — `Domain/Preview` (`PageRenderer`, `PageRendering`, `PreviewRenderLock`, `PreviewPolicy`),
  `Application/Preview` (`PreviewDocument`, `PreviewSession`, `DocumentPreview`), `Infrastructure/Preview`
  (`SidecarPageRenderer`, `SidecarPageRendering`, `RendererSocket`), `DbalPreviewRenderLock`,
  `PreviewDocumentController` (`GET /api/v1/documents/{id}/preview/{page}`, route `documents_preview`), four
  exceptions (`InvalidPreviewPage` 400, `PreviewUnavailable` 404, `PreviewPageNotFound` 404,
  `PreviewRendererUnavailable` 503), the audit action `DOCUMENT_PREVIEW_READ` and the metadata key `page`.
- **Test doubles** — `FakePageRenderer` (bound in dev and test), `SamplePdf` (a real multi-page PDF in memory).
- **Gate** — `DocumentRendererGateTest`, a member of `make php.lint.documents-ingest`.
- **PWA** — an ADMIN-only "Preview" link on a `ready` evidence row whose opened name ends `.pdf`
  (`BankAccountEvidenceSection`) to a back-office page, `/backoffice/documents/{id}/preview` (`?page=`), that
  shows the page through `ImageDisplay`, explains a page that cannot be shown and offers previous/next;
  `documentPreviewUrl`, `documentPreviewPagePath`, `isPreviewable`, `API_ENDPOINTS.DOCUMENTS.PREVIEW`.
- **Docs** — ADR `images-vs-documents-conservation-contract.md` D9 (and D4's re-check), `docs/api-error-contract.md`,
  `docs/deployment-guide.md` (*Document page renderer*), `docs/vps-deployment.md`,
  `docs/erpify-local-test-deployment.md`, `docs/architecture-api.md`, `docs/source-tree-analysis.md`,
  `docs/claude-code-quickref.md`, `docs/development-guide-api.md`, root `CLAUDE.md`, `api/CLAUDE.md`,
  `PRODUCTION_SECURITY_CHECKLIST.md` §7 (a new item, and item Five of the doc-8 one).

## Decisions taken here (director's delegation; each a constant or a line of ADR D9)

| Decision | Why |
|---|---|
| Python 3 standard library for the server, not C or Go | memory-safe framing code a reviewer reads in one sitting; no second toolchain image to pin |
| Wire: 16-byte header (magic, version, command, page, length), the original, ONE commit byte, then status + length-prefixed body | the length up front lets the server refuse before reading; the commit byte lets `php` withhold the render until size and digest matched the row |
| `%PDF-` must be the first five bytes | conservative reading of "detected on the first plaintext chunk"; a PDF with leading junk has no preview in v1 |
| PNG out, long side scaled to 1600 px | legible A4 text, about 2 megapixels, and a bound no page geometry escapes (a 200-inch page renders 1600×1600) |
| 16 MiB out, 10 s `pdfinfo`, 20 s `pdftoppm`, 1 GiB address space, 20 s CPU, no second process, two renders and three bodies at once, `mem_limit` 1g | bounds a PDF bomb to one place for at most 30 s; over the bound is `busy` (503) |
| Not a PDF / damaged / encrypted / past a limit → **404 `preview-unavailable`**, one type, the cause only in a `notice` log line | a property of the document, not of the request; the answer must not say which |
| Page past the last → **404 `preview-page-not-found`**; page outside 1..10 or malformed → **400 `invalid-preview-page`** | a client paging can tell "past the end" from "no preview"; a malformed page is a request-target error like a malformed id |
| Renderer down, busy, or the lock wait ran out → **503 `preview-renderer-unavailable`** | says nothing about the document, and reaches Sentry |
| The renderer's answer is re-encoded by the images pipeline; an answer that is not an image is `preview-unavailable` | nothing the sandbox says is served as it came |
| Session-level advisory locks (`hashtextextended`): one per document, polled for 2 s, and two global render places never waited for | the derivative's insert commits its own transaction, so a transaction lock would end before the page is read back; a waiter holds a server thread (see the change log) |
| The unique index, not the lock, is what forbids two derivatives of a page; the loser serves the winner's | the lock can time out; the index cannot |
| `document.download` gates the preview; `Cache-Control: no-store`; `HEAD` refused | a page is the document's content; a cached view is an unaudited one and survives the erasure |
| `Erased` answers 410 from the document row, before the derivative is looked for | a kept page awaiting the release sweep is never served |
| The audit row carries the page (`AuditMetadataKey::Page`, shape `Count`) | which page was seen is the content of the record |
| `ReadDocument` left untouched; the translation is repeated in `PreviewDocument` | two callers; extracting it would have changed the audited read's constructor for no behaviour |
| `renderer` behind a dev profile with a fake bound, like the scanner | `make app.dev` and CI's API jobs build no extra image |
| No `depends_on` from `php` to `renderer` | a renderer that is down costs previews only |

**ADR D4 re-checked: the name stays `Images`** (the first real derivative is a canonical raster image).

## AC → test matrix

| Acceptance | Test |
|---|---|
| ADMIN views a page; inert headers; `no-store`; one audit row with the page; derivative with `origin_part` | `PreviewDocumentRouteFunctionalTest::anAdministratorViewsAPage…`, `preview.feature` scenario 1 |
| Second view reuses the kept page, never touches the original, audited again | `…::aSecondViewReusesTheKeptPage…`, `preview.feature` scenario 2 |
| 401 / 403 by role | `…::aCallerWithNoSession…`, `…::aManagerWhoMayFileEvidence…`, `preview.feature` (viewer, editor, manager) |
| Switch off → 404; ledger override → 410 | `…::whileReadsAreSwitchedOff…`, `…::whileTheErasureLedgerOverrideIsSet…`, `preview.feature` |
| Not `Ready` → 409; `Erased` → 410, even with a kept page | `…::aDocumentThatIsNotReady…`, `…::anErasedDocumentIsGoneEvenWhileItsKeptPageStillExists` |
| Non-PDF never leaves the process → 404 `preview-unavailable` | `…::anOriginalThatIsNotAPdf…`, `PreviewDocumentFunctionalTest::aDocumentWithNoPreviewIsLogged…` |
| Page bounds (400), page past the end (404) | `…::aPageThatIsNotAWholeNumberInRange…` (8 cases), `…::aPagePastTheLastOne…` |
| Renderer down / stops taking bytes → 503 | `…::anUnreachableRendererIsAServiceUnavailable` |
| Unrenderable, limit, non-image answer → 404, nothing kept | `…::aPdfTheRendererCannotTurnIntoAPageHasNoPreview` (3 cases) |
| `dek-destroyed` → 410 + alarm; erasure mid-view → 410, no alarm; `decryption-failed`, missing object, size, digest → 500, never rendered | `PreviewDocumentFunctionalTest` (six tests) |
| Two first views keep one derivative; the loser's bytes are discarded | `PreviewDocumentFunctionalTest::twoFirstViewsOfOnePageKeepOneDerivative…` |
| A view that waited finds the page kept and renders nothing | `…::aViewThatWaitedForAnotherRender…` |
| Erasure, or leaving `Ready`, during the render → 410 / 409, nothing kept | `…::anErasureThatCommitsWhileThePageIsRendered…`, `…::aDocumentThatLeftReady…` |
| Lock: excludes a second session per document, released on failure, refused inside a transaction | `PreviewDocumentFunctionalTest::theRenderLock…` (three tests) |
| A document erased or quarantined while a view waited is never served its kept page | `PreviewDocumentResilienceFunctionalTest::aViewThatWaited…` (2 cases) |
| Global render bound: refused at once, the document's lock let go; 503 carries `Retry-After` | `…::aViewOverTheGlobalRenderBound…`, `PreviewDocumentRouteFunctionalTest::anUnreachableRenderer…` |
| A transfer failing before the first chunk, or part-way, is a fault and not "no preview" | `…::aTransferThatFails…` (two tests) |
| A pipeline failure that is not the document's is 503 with an `error` line | `…::aPipelineThatCannotProcess…` (2 cases) |
| A kept page with no bytes is released and rendered again; a digest mismatch is not | `…::aKeptPageWhoseBytesAreGone…`, `…::aKeptPageWhoseBytesFailTheirDigest…` |
| Slow senders hold no renderer; a title neither hides nor forges the page count | `SidecarPageRendererIntegrationTest` (two tests) |
| The server's confinement is in its code, not its comments; the renderer's network holds it and `php` alone | `DocumentRendererGateTest` (ten planted removals; dev, prod and rehearsal stacks) |
| The preview switch binding | `DocumentsReadProofGateTest` (both controllers) |
| PWA preview page: image from the audited route, fallback message, retry, navigation, title | `documentPreviewView.test.tsx`, `backoffice-route-titles.test.ts` |
| Failed audit write → no byte | `…::aFailedAuditWriteRefusesTheView…` |
| The fungible image route still refuses the derivative | `PreviewDocumentRouteFunctionalTest::theFungibleImageRouteStillRefusesTheKeptPage`, `CanonicalImageFinderTest` |
| Wire protocol, every answer of a broken or hostile renderer | `SidecarPageRendererTest` (17 cases, loopback) |
| Real poppler: pages, page past the end, garbage, absurd geometry, 30 MiB, abandon, body bound, pipeline takes the PNG | `SidecarPageRendererIntegrationTest` (`make php.renderer.integration`, run by CI) |
| Sidecar hardening and bounds equal to `PreviewPolicy` | `DocumentRendererGateTest` |
| Schema: column, partial unique index, `CHECK` | `ImagePersistenceTest`, `ImageTest` |
| PWA link: ready PDF only, permission, new tab, never embedded | `bankAccountEvidenceSection.test.tsx`, `documentPreviewUrl.test.ts` |

## To apply locally with memlog.py

**Applied on 2026-12-24** (the three entries through `memlog.py`; the doc-11 entry of `stories.yaml` and the preview
bullet of `SPEC.md` re-derived). Kept below as the record of what was applied.

```
- (decision by director under the owner's delegation) doc-11 implementation choices (2026-12-24): the renderer's server is Python 3 standard library (render_server.py); wire = 16-byte header (magic ERPR, version, command, page, length), the original, one commit byte sent only after size and digest matched the row, answer = magic ERPA, status, length-prefixed PNG; %PDF- must be the first five bytes; PNG scaled to 1600 px on the long side, 16 MiB out, 10 s pdfinfo + 20 s pdftoppm under 1 GiB address space, two renders at once, mem_limit 1g. Answers: 400 invalid-preview-page, 404 preview-unavailable (not a PDF, unrenderable, limit, non-image answer; cause only in a notice log line), 404 preview-page-not-found, 503 preview-renderer-unavailable. The renderer's answer is re-encoded by the images pipeline before it is kept. Session-level advisory lock per document polled 2 s and two global render places (503 with Retry-After past either); the partial unique index on image (origin_type, origin_id, origin_part) is what forbids two derivatives of a page. Audit row carries the page (AuditMetadataKey::Page). Cache-Control no-store, HEAD refused. ReadDocument untouched. ADR images-vs-documents-conservation-contract.md D9; D4 re-checked and kept.
```

```
- (decision by director under the owner's delegation) doc-11 PWA (2026-12-24): the bank-account evidence section offers an ADMIN-only Preview link on a ready row whose opened name ends .pdf, to a back-office page /backoffice/documents/{id}/preview that shows the page and explains one that cannot be shown; never an embedded image in a list, since every view is audited and the first renders.
```

```
- (decision by director under the owner's delegation) doc-11 review outcomes (2026-12-24, three layers on 5a88565): the renderer sits on its own internal network joined by php alone, not backend; the server is undumpable and its tools may start no process; a renderer is taken only after the commit byte; the document row is read again once a page is in hand; a kept page with no bytes is released through ReleaseDerivatives and rendered again on a later view; the real sidecar runs in CI and CodeQL reads renderer/ as Python.
```

## Spec Change Log

- 2026-12-24 (review, decided by the orchestrator, conservative option): a view that finds its document being
  rendered waits two seconds, not sixty, and at most two documents render at once across the API; past either the
  answer is 503 `preview-renderer-unavailable` with `Retry-After: 5` (M4). Supersedes the 60 s wait above.
- 2026-12-24 (review, decided): the renderer leaves `backend` for a network of its own, `renderer`, internal and
  joined by `php` alone (M3). Supersedes "backend network only" of the director's line of 2026-12-02 in the
  stricter direction.
- 2026-12-24 (review, decided): the real sidecar runs in CI (a step of the API Tests job) and CodeQL analyses
  `renderer/` as Python (M5).
- 2026-12-24 (review, decided): a render killed by its own limits and one killed at the container's memory ceiling
  both stay `limit-exceeded` (404); an `OSError` in the server is `busy` (503) (m2). Recorded in §7.
- 2026-12-24 (review, decided): a kept page whose bytes are confirmed absent is released by its owner and rendered
  again (m5). Landed through `ReleaseDerivatives`, the existing asynchronous path: the view that finds it answers
  503 and the next one after the release has run renders. A synchronous delete was not taken — `DeleteImage` is
  the images module's handler-only removal, after the requester's commit. A digest mismatch stays a 500.
- 2026-12-24 (review, decided): the PWA shows a preview on a back-office page of its own, never the raw API URL (m6).
- 2026-12-24 (review, decided): a PDF with bytes before `%PDF-` has no preview; one line in the error contract.

## Where the review layers ran

All three ran as parallel read-only subagents on head `5a88565`, on 2026-12-24, launched by the orchestrating
session: Blind Hunter (which doubled as the recorded adversarial pass this story owes: it built the sidecar image
and attacked it on 127.0.0.1), Edge Case Hunter and Acceptance Auditor. No GRAVE.

| Id | Finding | Outcome |
|---|---|---|
| M1 | A view that waited could serve the kept page of a document erased meanwhile | patched: the row is read again once the page is in hand, on every path |
| M2 | A tool process could `ptrace` PID 1 and open `/proc/1/mem` | patched: undumpable server, `RLIMIT_NPROC` 0 on tools, `killpg` in `finally`; measured in the built image (below) |
| M3 | `backend` too wide; slow senders held both render slots; idle sockets starved the probe | patched: own internal network joined by `php` alone; renderer taken only after the commit byte; 60 s receive bound, 5 s header bound, three bodies, 32 connections |
| M4 | No cap on in-flight first views | decided and patched: two-second wait, two renders in all, 503 + `Retry-After` |
| M5 | The real sidecar never ran in CI; nothing analysed the Python | decided and patched: CI step, CodeQL `python` |
| m1 | Forged or hidden page count; unbounded `int()` | patched: only the tail of `pdfinfo` is read, last match, nine digits, catch-all answer |
| m2 | Environment failures answered as permanent | patched (`OSError` → busy); kills stay `limit-exceeded`, decided |
| m3 | A transfer failing before the first chunk read as "not a PDF"; Sonar S1142 | patched: `notAPdf()` is the flag only; the method is one `match` |
| m4 | Every pipeline failure read as "not an image" | patched: only decode/format failures are 404; the rest 503 with an `error` line |
| m5 | A kept page with no bytes never healed | decided and patched through the existing release path (see the change log) |
| m6 | Raw Problem Details in a new tab | decided and patched: a back-office preview page |
| m7 | The read-switch binding pinned on one controller | patched: both |
| m8 | `cap_drop` and `no-new-privileges` only in prod | patched: in `compose.yaml`, asserted on both stacks |
| m9 | The gate matched substrings | patched: reads function bodies with comments stripped; ten planted removals each red |
| m10 | Docs drift (vps arithmetic, project-context, dependabot comment, "three read routes") | patched |
| n1 | Residual prose in a docblock | patched |
| n2 | "generated with `make db.diff`" | patched: plus a hand-written `CHECK` |
| n3 | ADR length | D9 rewritten without the constants; the file is 164 lines after the new decisions, over its ~150 target |
| — | Leading bytes before `%PDF-`; the `.pdf` name heuristic; `Count` shape for `page`; floating apt; non-concurrent index build | dismissed, no action |

**M2, measured** in the image as compose runs it (uid 10001, no capability, no Yama on this kernel): from a
process of the same uid, `PTRACE_ATTACH` on PID 1 answers `EPERM` and `/proc/1/mem`, `/proc/1/environ` and
`/proc/1/maps` answer `EACCES` (they are root's once the server is undumpable); the control, an ordinary dumpable
same-uid process, was attached and its `mem` opened. Under `RLIMIT_NPROC` 0 after an `exec`, `fork` answers
`EAGAIN`. What makes the difference is `PR_SET_DUMPABLE` 0; a second uid for tools was not needed and is not
available, since the container holds no capability to change uid.

## Verification

Fresh runs after the review patches (cloud container, the worktree's own compose stack, PHP 8.5.14), exit codes read
from files:

- `make -k php.quality` then `make -k php.quality.dry-run`: one red each, `composer.check.missing-deps`
  (`Extension "apcu" does not exist`, the session image is built without `apcu`); every other member green.
- `make php.unit` (whole suite): 6864 tests, 19 skipped, exit 0.
- `make php.behat` (whole suite): 696 scenarios, exit 0 (run before a last refactor of one gate test file).
- `make php.renderer.integration` against the real sidecar as `compose.yaml` hardens it, on its own network:
  9 tests, exit 0.
- The M2 measurement recorded above, in that same container.
- The migration up, down and up on the dev database, `doctrine:schema:validate` in sync (first pass; unchanged).
- PWA on the host: `npx vitest run` 342 files / 2925 tests exit 0; `npm run lint`, `lint:graph`, `typecheck`,
  `format` exit 0.
- The workflow and compose YAML touched parse (`yaml.safe_load`).
- Not run: Playwright e2e, `make shell.lint` (no shell script was added or changed), `make semgrep.scan`, a
  production image build or a `compose.prod.yaml` stack, the new CI step and the CodeQL `python` leg themselves.
