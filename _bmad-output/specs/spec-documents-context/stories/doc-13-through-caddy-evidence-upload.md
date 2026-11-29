---
title: 'doc-13: Through-Caddy proof of the browser evidence upload'
type: 'test'
created: '2026-11-29'
status: 'done'
baseline_commit: 'fbcaf7f1'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/specs/spec-documents-context/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-documents-context/stories/doc-12-bank-account-evidence.md'
---

## Intent

doc-12 argued, without testing, how the browser upload behaves against the running stack. This story proves it with a Playwright spec through Caddy: `pwa/tests/e2e/backoffice/bank-account-evidence-real-api.spec.ts`. The spec was ported from the parallel #1308 branch and adapted to main's evidence section.

## What the spec proves, and what it cannot

**Proves:**
- A multi-MiB original travels through the declare and the raw PUT.
- The bytes stored are the file's own: the receipt's `sizeBytes` and `sha256` match the file. That is what an exact `Content-Length` on a streamed `File` body produces.
- The document is attached and listed, and readable once the dev stack's scanner passes it.

**Cannot prove, and why:**
- **The `Content-Length` header itself.** Chromium does not expose it to Playwright, so the length is proven through the stored size and digest instead. Reading the header off the recorded request was not possible.
- **The production 100 MiB bound.** It is not exercised; the spec uses a few MiB.

## Requirement → proof

Each line of `stories.yaml` doc-13 and what holds it. The spec owns the browser half; two existing gates already held the edge half, so they were not duplicated in the browser.

| Requirement | Proof |
|---|---|
| The PUT streams the `File` | e2e: a 5 MiB original goes through the declare and the raw PUT. |
| The wire `Content-Length` equals the declared size | e2e, indirectly: the receipt's `sizeBytes` and `sha256` equal the file's. The header is not readable from Playwright, see above. |
| Progress events arrive on a real multi-MiB body | e2e: the progress and finishing test ids are recorded while the body is sent. |
| The 100 MiB bound is lifted only for a session-cookie request | `UploadRoutePathAgreementGateTest::aBoundIsLiftedOnlyForARequestCarryingTheSessionCookie`. It reads the Caddyfile and does not send a cookie-less request through the running edge. |
| A body over the bound is refused | `UploadFilenameAccessLogContainmentGateTest`, case `past the bound`: a real PUT through Caddy, which reads no more than the bound plus one byte. |
| The access log carries no filename | `UploadFilenameAccessLogContainmentGateTest`, every case: neither the access log nor the container log holds the name. |
| The attach then lists the document | e2e: attached, listed, and read back once the dev scanner passes it. |

**Residual:** the cookie-less refusal is proven only by reading the file, never live through the edge.

## Review

The three layers (Blind Hunter, Edge Case Hunter and Acceptance Auditor) ran in parallel on #1311 on 2026-11-29, over the doc-12 follow-ups and this story together. Their patches landed on #1311:
- the sealed audit rows of a link;
- a unit pin of `SealedUnderOwnerScope`, and one that keeps a link permanent (readonly fields, read-only mapping);
- the e2e cleanup reporting a refused step;
- this requirement map.

The `decision-needed` findings were settled by the owner.
- **First round:** a detach left a certificate filed and linked to no account, so it became a move between accounts.
- **Second round:** a move let a certificate be taken out of the way of its holder's erasure, so it was withdrawn too. A link is now permanent, and a misfiled document is erased with reason `uploaded_in_error` from the evidence section.
- **Third round:** that reason is self-declared. The account's delete refusal no longer points at the evidence section's Erase, and the residual is recorded.

The spec no longer exercises any change to a link. The open residuals went to `PRODUCTION_SECURITY_CHECKLIST.md` §7.

## Verification

Run by CI's PWA E2E job against the full stack.
- **Green on #1311 at `ed087d28`** (job "PWA (E2E) [shard 1/2]").
- **The first run, at `c99fb25b`, went red.** It asserted a `content-length` request header that Chromium does not expose, and the fix proves the length through the receipt instead.
- **The spec stopped exercising any change to a link in the first review round.** It must be green again at the head #1311 merges from.
