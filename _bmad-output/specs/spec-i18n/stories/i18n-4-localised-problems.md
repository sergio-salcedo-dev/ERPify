---
title: 'i18n-4: API translator and localised problems'
type: 'feature'
created: '2026-12-25'
status: 'done'
baseline_commit: 'be2aaa47'
route: 'dispatch'
review_loop_iteration: 1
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
| 3 | Localised where rendered | `features/shared/error_contract/localised_problem.feature`, 17 cases, 409, 429 and 503 included; `ProblemLocaliserTest`, `ProblemDetailsResponderTest`. `detail`: no producer mints one, so a problem that had one is answered whole in English instead of in two languages |
| 4 | Log line and tracker event identical | `LocalisedProblemMachineContractFunctionalTest`, three failures in both languages. The tracker's bundle is not registered under `test`, so its own listener is handed the raised event, through the production `before_send` |
| 5 | Coverage gate | `make php.lint.translation-coverage`; on the real tree a removed title, an orphan and an argument each red it |
| 6 | PWA sends its language; its three types from its catalogue | `FetchHttpClient.language.test.ts`, `FetchHttpClient.uploadProgress.test.ts`, `documentLocale.test.ts`, `ProblemDisplay.test.tsx`, `MutationError.test.tsx`, `serverFieldError.test.tsx`, `clientMintedTitles.test.ts`; `client-minted-problem-types.test.ts` |
| 7 | Contract page | `docs/api-error-contract.md`, "Localisation"; `make php.lint.error-contract` |

## Verification

On the tree merged with `main` at 93463f20 (i18n-8), with every review patch applied:

- `make -k php.quality.dry-run` -- exit 0, OpenAPI, the config reference and the prod-container gate included; `make pwa.contract.dry-run` -- exit 0.
- `make php.unit` -- exit 0, 7443 tests, 19 skipped. `make php.behat` -- exit 0, 753 scenarios.
- `npm run typecheck`, `lint`, `lint:graph`, `format`, `contract:check`, `build` -- exit 0 each; `npx vitest run` -- exit 0, 395 files, 3804 passed, 1 skipped.
- Before that merge, in Chromium against the worktree's stack, on a Spanish page: a wrong current password in the change-status dialog sends `Accept-Language: es`, is answered 403 with `Content-Language: es`, and shows "La contraseña actual que has introducido no es correcta." with `lang="es"` inside a dialog whose surface is `lang="en"`. The page came from `next dev` on the host behind a local proxy that rewrites `Host` and `Origin`, not from the PWA container.
- CI and the SonarCloud gate were green at 1c7209fd, before that merge, Playwright included. Not run here: Playwright and the production image build.

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor: 2026-12-25, on PR #1432 at 322fddce. No GRAVE, two distinct
MAJOR, both fixed on the branch: a refusal put on a form field was Spanish inside an English surface, and the PWA
guessed the language of a problem instead of reading `Content-Language`. The fixes had no second review pass.
