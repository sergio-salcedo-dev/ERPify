---
title: 'doc-11: Preview producer on a secret-free rendering sidecar'
type: 'feature'
created: '2026-12-24'
status: 'in-progress'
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
  `no-new-privileges` and the internal `backend` network alone. `.github/dependabot.yaml` watches `/renderer`.
- **`Shared/Images`** — `image.origin_part` (nullable integer), a partial unique index on
  `(origin_type, origin_id, origin_part)` and a `CHECK` (migration `Version20261224072407`, generated with
  `make db.diff`, up/down/up verified); `MaterialiseDerivative::materialise(..., ?int $part)`;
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
  (`BankAccountEvidenceSection`), opening page 1 in a new tab; `documentPreviewUrl`, `isPreviewable`,
  `API_ENDPOINTS.DOCUMENTS.PREVIEW`. A link, never an embedded image: each view is audited and the first renders.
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
| 16 MiB out, 10 s `pdfinfo`, 20 s `pdftoppm`, 1 GiB address space, 20 s CPU, two renders at once, `mem_limit` 1g | bounds a PDF bomb to one slot for at most 30 s; a third render is `busy` (503) |
| Not a PDF / damaged / encrypted / past a limit → **404 `preview-unavailable`**, one type, the cause only in a `notice` log line | a property of the document, not of the request; the answer must not say which |
| Page past the last → **404 `preview-page-not-found`**; page outside 1..10 or malformed → **400 `invalid-preview-page`** | a client paging can tell "past the end" from "no preview"; a malformed page is a request-target error like a malformed id |
| Renderer down, busy, or the lock wait ran out → **503 `preview-renderer-unavailable`** | says nothing about the document, and reaches Sentry |
| The renderer's answer is re-encoded by the images pipeline; an answer that is not an image is `preview-unavailable` | nothing the sandbox says is served as it came |
| Session-level advisory lock per document, polled for 60 s (`hashtextextended`) | the derivative's insert commits its own transaction, so a transaction lock would end before the page is read back; polling keeps PHP's time limit in charge |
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
| Failed audit write → no byte | `…::aFailedAuditWriteRefusesTheView…` |
| The fungible image route still refuses the derivative | `PreviewDocumentRouteFunctionalTest::theFungibleImageRouteStillRefusesTheKeptPage`, `CanonicalImageFinderTest` |
| Wire protocol, every answer of a broken or hostile renderer | `SidecarPageRendererTest` (17 cases, loopback) |
| Real poppler: pages, page past the end, garbage, absurd geometry, 30 MiB, abandon, busy, pipeline takes the PNG | `SidecarPageRendererIntegrationTest` (`make php.renderer.integration`) |
| Sidecar hardening and bounds equal to `PreviewPolicy` | `DocumentRendererGateTest` |
| Schema: column, partial unique index, `CHECK` | `ImagePersistenceTest`, `ImageTest` |
| PWA link: ready PDF only, permission, new tab, never embedded | `bankAccountEvidenceSection.test.tsx`, `documentPreviewUrl.test.ts` |

## To apply locally with memlog.py

`_bmad/scripts/memlog.py` is not installed in the cloud session that implemented this story, and the memlog is
written only through it, so `.memlog.md` was not edited here. Append:

```
- (decision by director under the owner's delegation) doc-11 implementation choices (2026-12-24): the renderer's server is Python 3 standard library (render_server.py); wire = 16-byte header (magic ERPR, version, command, page, length), the original, one commit byte sent only after size and digest matched the row, answer = magic ERPA, status, length-prefixed PNG; %PDF- must be the first five bytes; PNG scaled to 1600 px on the long side, 16 MiB out, 10 s pdfinfo + 20 s pdftoppm under 1 GiB address space, two renders at once, mem_limit 1g. Answers: 400 invalid-preview-page, 404 preview-unavailable (not a PDF, unrenderable, limit, non-image answer; cause only in a notice log line), 404 preview-page-not-found, 503 preview-renderer-unavailable. The renderer's answer is re-encoded by the images pipeline before it is kept. Session-level advisory lock per document polled 60 s; the partial unique index on image (origin_type, origin_id, origin_part) is what forbids two derivatives of a page. Audit row carries the page (AuditMetadataKey::Page). Cache-Control no-store, HEAD refused. ReadDocument untouched. ADR images-vs-documents-conservation-contract.md D9; D4 re-checked and kept.
```

```
- (decision by director under the owner's delegation) doc-11 PWA (2026-12-24): the bank-account evidence section offers an ADMIN-only Preview link (page 1, new tab) on a ready row whose opened name ends .pdf; a link and never an embedded image, since every view is audited and the first renders.
```

## Where the review layers ran

To be recorded here when they run (the orchestrator runs the three layers; the adversarial pass this story owes
is the Blind Hunter of that run). None ran in the implementing session.

## Verification

Fresh runs in the implementing session (cloud container, the worktree's own compose stack, PHP 8.5.14), exit
codes read from files:

- `make -k php.quality` then `make -k php.quality.dry-run`: one red each, `composer.check.missing-deps`
  (`Extension "apcu" does not exist`, the session image is built without `apcu`); every other member green,
  PHPMD, deptrac, the route manifest, the config reference and every `php.lint.*` included.
- `make php.unit` (whole suite): 6839 tests, 18 skipped, exit 0.
- `make php.behat` (whole suite): 696 scenarios, 7057 steps, exit 0.
- `make php.renderer.integration` against the real sidecar as the compose file hardens it: 8 tests, exit 0.
- The migration up, down and up on the dev database, `doctrine:schema:validate` in sync.
- PWA on the host: `npx vitest run` 341 files / 2897 tests exit 0; `npm run lint`, `lint:graph`, `typecheck`,
  `format` exit 0.
- Not run: Playwright e2e, `make shell.lint` (no shell script was added), `make semgrep.scan`, a production
  image build (`compose.prod.yaml`), and CI itself.
