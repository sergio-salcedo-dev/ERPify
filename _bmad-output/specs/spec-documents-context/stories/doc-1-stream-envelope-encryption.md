---
title: 'doc-1: Stream-oriented envelope encryption in Shared/Crypto'
type: 'feature'
created: '2026-12-02'
status: 'done'
route: 'retroactive'
context:
  - '{project-root}/_bmad-output/specs/spec-documents-context/SPEC.md'
---

## Why this file is retroactive

doc-1 shipped before its folder used per-story files as dispatch state, so no `stories/doc-1-*.md` was written.
That left the folder impossible to close under the spec-folder rule ("every id has a `done` story file"), and
check C of `make bmad.status.audit` reported it on 2026-12-02. This file records the delivery; it reconstructs
no intent, plan or review log. The contract is the `doc-1` entry of `stories.yaml`.

## Delivery

- #1201, `feat(shared): seal originals as a stream under the document scope (doc-1) (#268)`, merged
  2026-11-05 as `80c62fe2`.
- #1203, `fix(shared): harden the stream seal and the keystore after the doc-1 review (#268)`, merged
  2026-11-05 as `7c4ef117`.
- #1214 retired the round-8 handoff once doc-1 and doc-2 had shipped.

What it left in the tree: `api/src/Shared/Crypto/Application/StreamEnvelopeEncryptor.php` and its adapter, the
`CannotSealEmptyStream` and `StreamTransferFailed` exceptions, and the keystore's destroy-before-mint
guard. Decisions are in the folder's `.memlog.md` (the doc-1 entries) and in `PRODUCTION_SECURITY_CHECKLIST.md` §7.

## Review

The review record lives in #1201 and #1203 (the second PR applies that review's findings). It was not copied
here.
