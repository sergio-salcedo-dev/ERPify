---
title: 'i18n-4: API translator and localised problems'
type: 'feature'
created: '2026-12-25'
status: 'in-review'
baseline_commit: 'be2aaa47'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/specs/spec-i18n/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/locale-resolution.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/catalogues-and-gates.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/story-plan.md'
---

## Intent

**Problem:** A Spanish page shows the API's refusals in English.

**Approach:** The API words a problem's title in the language `Accept-Language` asks for, at the step that renders the
answer; the PWA's one HTTP adapter asks for the language of the page on screen, and the PWA words only the three
problems it mints itself.

## Boundaries & Constraints

**Always:** English for a request that states no usable preference, whatever the installation default; `type`, status,
extensions, log line and tracker event identical in both languages; one fixed sentence per type, with no argument.

**Never:** an ambient locale taken from the request; a value from a request in a message id or an ICU pattern; a
translated `violations[].message` (i18n-5); a mail (i18n-6). No URL gains a locale segment, on the recommendation of
OQ-2, which is still open and the owner's.

## Acceptance → evidence

| # | Acceptance | Evidence |
|---|---|---|
| 1 | Translator in `require` and on everywhere | `api/composer.json`, `config/packages/translation.yaml`; `php.lint.prod-container` and `composer.check.missing-deps` green |
| 2 | Negotiation against the allowlist, no header → English | `PreferredLocaleTest` (weights, wildcard, refused, unsupported, hostile, oversized) |
| 3 | Localised where rendered | `features/shared/error_contract/localised_problem.feature`, 14 cases; `ProblemLocaliserTest`, `ProblemDetailsResponderTest`. `detail`: no producer mints one, so a problem that had one is answered whole in English instead of in two languages |
| 4 | Log line and tracker event identical | `LocalisedProblemMachineContractFunctionalTest`, three failures in both languages. The tracker's bundle is not registered under `test`, so its own listener is handed the raised event, through the production `before_send` |
| 5 | Coverage gate | `make php.lint.translation-coverage`; on the real tree a removed title, an orphan and an argument each red it |
| 6 | PWA sends its language; its three types from its catalogue | `FetchHttpClient.language.test.ts`, `FetchHttpClient.uploadProgress.test.ts`, `documentLocale.test.ts`, `ProblemDisplay.test.tsx`, `MutationError.test.tsx`; `client-minted-problem-types.test.ts` |
| 7 | Contract page | `docs/api-error-contract.md`, "Localisation"; `make php.lint.error-contract` |

## Verification

On the tree merged with `main` at 3b9cc531:

- `make -k php.quality.dry-run` and `make -k php.quality` -- exit 0 each, PHPStan, deptrac, the prod-container gate, `composer.check.missing-deps`, OpenAPI and the config reference included.
- `make php.unit` -- exit 0, 7407 tests, 19 skipped.
- `make php.behat` -- exit 0, 747 scenarios.
- `npm run typecheck`, `lint`, `lint:graph`, `format`, `contract:check` -- exit 0 each; `npx vitest run` -- exit 0, 384 files, 3603 passed, 1 skipped.
- Earlier whole PHPUnit runs were red. The first found two real defects, fixed here: the new warning was on a channel production discards, and `enabled_locales` puts a `_locale` requirement on every route, which one test read as a pattern on its identifier. The second had two errors in the through-Caddy probes: the running server held a compiled container that the quality run had deleted. Restarting it and rerunning the whole suite gave the result above.
- Not run here: the Playwright suite (CI), the production image build, and a browser check of a Spanish refusal end to end.

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor: pending. None has run.
