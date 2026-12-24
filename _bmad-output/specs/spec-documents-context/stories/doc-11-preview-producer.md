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

## Where the review layers ran

To be recorded here when they run.
