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
- The document is attached and listed, readable once the dev stack's scanner passes it, and detached without being erased.

**Cannot prove, and why:**
- **The `Content-Length` header itself.** Chromium does not expose it to Playwright, so the length is proven through the stored size and digest instead. Reading the header off the recorded request was not possible.
- **The production 100 MiB bound.** It is not exercised; the spec uses a few MiB.

## Verification

Run by CI's PWA E2E job against the full stack. It went green on #1311 at `ed087d28` (job "PWA (E2E) [shard 1/2]"). The first run, at `c99fb25b`, went red: it asserted a `content-length` request header that Chromium does not expose, and the fix proves the length through the receipt instead.
