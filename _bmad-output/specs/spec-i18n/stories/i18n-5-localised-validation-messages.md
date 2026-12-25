---
title: 'i18n-5: localised validation messages'
type: 'feature'
created: '2026-12-25'
status: 'done'
baseline_commit: 'bf8f3dae'
route: 'dispatch'
review_loop_iteration: 1
context:
  - '{project-root}/_bmad-output/specs/spec-i18n/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/locale-resolution.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/catalogues-and-gates.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/story-plan.md'
---

## Intent

**Problem:** A refused form names each rule in English on a Spanish page.

**Approach:** A violation travels inside the API with the sentence it was written from, and the step that words a
problem's title words its violations too, after the log line. The PWA declares each violation in the language the
answer stated.

## Boundaries & Constraints

**Always:** one language per answer; `field`, `code`, log line and tracker event identical in both; Spanish filled only
from the parameters the English names.

**Never:** an ambient locale; the refused value in a message; a lookup by the rendered English; a mail (i18n-6).

## Acceptance → evidence

| # | Acceptance | Evidence |
|---|---|---|
| 1 | Built-in violations Spanish, every custom message with an entry | `api/translations/validators.es.yaml` over the validator's own Spanish; `ValidationMessageCoverageGateTest` (`make php.lint.translation-coverage`). On the real tree a removed entry and an orphan each red it |
| 2 | Translations never interpolate the value | `ConstraintMessageValueGateTest`; `{{ value }}` planted in the catalogue reds it |
| 3 | The `hint` path | The enumerated one and our own are worded, one the catalogue does not hold answers in English, reason in `docs/api-error-contract.md`, "`message` selection"; `localised_violations.feature` in Spanish, `validation_violations.feature` untouched |
| 4 | `field` and `code` identical | `localised_violations.feature`, the same request in both languages, on a fixture and on a real route; `LocalisedProblemMachineContractFunctionalTest` compares the bodies, the log line and the tracker event |
| - | `Content-Language` true of the whole body | `ProblemLocaliserTest`; the untranslated scenario of `localised_violations.feature` |
| - | The PWA follows it | `ProblemDisplay.test.tsx`, `serverFieldError.test.tsx`, `banksInSpanish.test.tsx`; a refused bank form in `bankFormMutationError.test.tsx` and, at 1280 and 390 px, `banks-spanish.spec.ts` |

## Verification

On the tree merged with `main` at 56b4e71b (i18n-6):

- `make -k php.quality.dry-run` -- exit 0, OpenAPI, the config reference and the prod-container gate included.
- `make php.unit` -- exit 0, 7625 tests, 19 skipped. `make php.behat` -- exit 0, 765 scenarios.
- `npm run typecheck`, `lint`, `lint:graph`, `format`, `contract:check`, `build` -- exit 0 each; `npx vitest run` -- exit 0, 402 files, 3986 passed, 1 skipped.
- Playwright, before the merges of i18n-10 and i18n-6: `banks-spanish.spec.ts` 8 passed; `banks`, `banks-form-errors`, `banks-real-api` and
  `banks-real-api-flows` 72 passed, against a Next dev server and this branch's API. The refused form was looked at in Chromium at 390 px.
- Not run here: the rest of Playwright (CI runs it) and the production image build.

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor ran in parallel on PR #1437 at 01b6a1d3: no GRAVE, no MAJOR.
Every finding was applied on the same PR: the message reader refuses or reads the spellings it skipped, the bank form
puts a 422 on its field, our own `hint` is worded, one Spanish sentence per rule on both sides, a violation with no field
prints none, and the records above.
