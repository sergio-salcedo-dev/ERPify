# Handoff — doc-11 (Documents page previews), director session

```
/bmad-agent-dev build story doc-11 of spec-documents-context (page previews on a secret-free rendering sidecar). Design and owner decisions are settled; no code exists yet.

BRANCH: ccr-56684de5-aep33u. It is identical to origin/main at cf5d8084 and no PR is open.
  doc-11 is UNCLAIMED. Before building, run `scripts/story-claim-check.sh doc-11`. Push and open a
  DRAFT PR whose title names doc-11; the draft is the claim.

DONE (this session, all merged to main):
- #1344: retro of the optional-two-step-verification epic, plus actions A4, A6 and A7.
  A7 is `make bmad.status.audit` check C, which reports a spec folder that looks closed while an id
  in stories.yaml has no story file.
- #1345 mfa-7, #1346 retirement of the two-step epic folder (DW-42 closed, ADR trimmed).
- doc-1 got a retroactive story file at done (inside #1344).
- #1347 merged ONLY the doc-11 memlog decisions. CAUTION: main commit cf5d8084 is titled
  "feat(documents): page previews on a secret-free rendering sidecar (doc-11) (#1347)" but carries
  no code. The real doc-11 code must ship in a NEW PR whose commit names (doc-11).
- Environment `erpify`: its setup script installs PHP 8.5, shellcheck and api/vendor. composer uses
  --prefer-source because the proxy refuses GitHub zipballs; the phpstan/phpstan zip is seeded from
  git. A fresh session should therefore have working PHP linters. This is unproven until a fresh
  container builds; if vendor is missing, re-run the steps in that script by hand.

IN PROGRESS: nothing. The owner said "Para" (stop). A build agent was started and stopped before it
  wrote any code. Its worktree was removed and nothing was lost.

NEXT:
1. Claim doc-11 (see BRANCH).
2. Build it TDD-first, in a worktree, following the settled design below.
3. Run the three review layers in parallel and apply every patch finding. The contract also owes a
   recorded adversarial pass.
4. Get CI green, set the story file to done, mark the PR ready, and tell the owner. Do not merge;
   the owner merges.
5. Once doc-11 merges, spec-documents-context has every id done: retire that folder and this
   handoff folder (`_bmad-output/handoffs/documents/`) in a small PR.

ARTIFACTS (re-read first):
- `_bmad-output/specs/spec-documents-context/stories.yaml` (entry doc-11), `SPEC.md`
- `_bmad-output/specs/spec-documents-context/.memlog.md`, last two entries: binding decisions.
- `docs/adr/documents-custody-log.md`
- `docs/adr/images-vs-documents-conservation-contract.md`: D4 (re-checked: keep the name `Images`,
  add a "re-checked at doc-11" line) and D8 (derivatives).
- Root `CLAUDE.md`, sections "Touching Documents ingest/scan", "Reading sealed data",
  "Adding/moving an API route", the log-retention rule, and "Code review".

KEY PATHS:
- `api/src/Documents/Document/Application/Derivative/MaterialiseDocumentDerivative.php`
  (to be extended with a page number)
- `api/src/Documents/Document/Application/Read/ReadDocument.php` and its controller: the error
  translation to copy.
- `api/src/Documents/Document/Infrastructure/Scanning/ClamdScanner.php` and `ClamdSocket.php`:
  the socket pattern to mirror.
- `api/src/Shared/Images/Application/CanonicalImageFinder.php`: size and digest checks to share.
- Gates `api/tests/Unit/Gate/DocumentScannerLimitsGateTest.php`, `CryptoReadBoundaryGateTest.php`,
  `BoundedContainerLogRetentionGateTest.php`; `compose.yaml`, `compose.dev.yaml`,
  `compose.prod.yaml` (scanner service = pattern).

DECISIONS/CONSTRAINTS:
- Owner (2026-12-02):
  - Previews are Image derivatives stored in PLAINTEXT. This is accepted as a
    PRODUCTION_SECURITY_CHECKLIST.md section 7 residual; write that entry.
  - Rendered on FIRST VIEW and reused. No sweep, no new document columns.
  - MULTI-PAGE, at most the first 10 pages. The page number is a new nullable `origin_part` int
    column on the shared `image` table, unique with (origin_type, origin_id, origin_part).
    Canonical images keep NULL.
- Director (owner's delegation, 2026-12-02):
  - Renderer: poppler pdftoppm in a repo-built sidecar `renderer/Dockerfile`, FROM the digest-pinned
    debian base. Pinned poppler-utils and socat, non-root, CMD in the Dockerfile (not compose).
    read_only, tmpfs work dir, swap and core dumps off, backend network only, no env, no secrets,
    never the KEK. Dev profile "renderer".
  - Protocol: clamd-style raw TCP (socat). PDF only, detected by %PDF- on the first plaintext chunk.
    Other types answer 404 document-preview-unavailable.
  - Rendering takes a per-document Postgres advisory lock; contention answers 503
    document-preview-pending.
  - Route: GET /api/v1/documents/{id}/preview/{page}, page 1..10.
    - document.download (ADMIN), behind documents.read_enabled, Ready gate.
    - HEAD refused.
    - One ordinary audit row DOCUMENT_PREVIEW_READ per page served.
    - No custody row.
  - Integrity: the new crypto reader `RenderDocumentPreview` registers in
    CryptoReadBoundaryGateTest::READERS. It unseals straight into the renderer and checks digest and
    size against the row.
  - New gate DocumentRendererConfinementGateTest, plus `make php.renderer.integration`.
- Working rules:
  - The owner is the director and does not review code. Technical decisions are delegated; record
    each in the memlog as "(decision by director under the owner's delegation)". Persistence,
    aggregate boundaries, irreversible acts and merges stay with the owner.
  - Reply to the owner in Spanish only.
  - Use `gh api` REST only; GitHub MCP and gh porcelain are unavailable.
  - Only push to the session's assigned branch.
  - Never merge.
  - Before re-running a cancelled CI run, check its sha is still the PR head (a stale rerun once
    cancelled the newer run).
```
