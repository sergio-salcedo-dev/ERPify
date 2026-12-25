---
title: 'i18n-3: the language stored in UserPreferences, across devices'
type: 'feature'
created: '2026-12-25'
status: 'in-review'
baseline_commit: 'f500fcaf'
route: 'dispatch'
review_loop_iteration: 1
context:
  - '{project-root}/_bmad-output/specs/spec-i18n/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/locale-resolution.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/story-plan.md'
---

## Intent

**Problem:** The language lives in a cookie: it stays on one browser, Safari drops it after a week, and whoever signs in
next inherits it.

**Approach:** A nullable `language` beside the theme on `UserPreferences`; a write that names only what was chosen; and a
reconciliation at sign-in that puts the browser in the person's language with one refresh.

## Boundaries & Constraints

**Always:** `null` is "never chosen" and no default is written into the row; one statement per write; the cookie decides
the first paint; the reader's page is never turned back.

**Never:** a locale in the URL (OQ-2 open); a domain event; a person's id in browser storage; formatting helpers (i18n-7).

## Acceptance → evidence

| # | Acceptance | Evidence |
|---|---|---|
| 1 | Nullable enum, `chooseLanguage`, reversible migration, `CHECK`, `db.diff` empty | `LanguageTest`, `UserPreferencesTest`; `Version20261225121535` run up, down and up over a row holding only a language and one holding both; `migrations:diff` "No changes detected"; `DoctrineUserPreferencesRepositoryFunctionalTest` reaches both checks |
| 2 | `GET`/`PUT` carry it; `null` is an answer only; unknown is 422; one idempotent statement | `MyPreferencesFunctionalTest`, `MyPreferencesContractFunctionalTest`, `preferences.feature` (12 scenarios) |
| 3 | A theme write never erases the language, nor the reverse | `testEachPreferenceIsWrittenWithoutTouchingTheOther` and the repository test, both orders; two overlapping transactions run by hand in psql, the second waiting on the first, kept both |
| 4 | Route manifest unchanged; contract regenerated; endpoint gate green | no diff in `api/.route-manifest.json`; `contract:check`; `api-endpoint-contract.test.ts` |
| 5 | The language is erased with its row | `UserPreferencesErasureFunctionalTest` (a row holding only a language), the erasure scenario of `preferences.feature` |
| 6 | Reconciliation, one test per row of the table | `LanguagePreferenceSync.test.ts` |
| 7 | Another device, both directions, and a sign-out that keeps the cookie | `tests/e2e/shared/language-real-api.spec.ts` against the real API through Caddy |
| 8 | Two people on one browser each get their own language and theme, also when the first one's write failed or was still running | `LanguagePreferenceSync.test.ts`, `ThemePreferenceSync.test.ts` |
| 9 | One read per sign-in; the reconciliation asks for one refresh, and `LocaleTabSync` asks again only if a navigation dropped it; nothing typed is lost; no refresh with cookies refused or offline | `UserPreferencesProvider.test.tsx` |
| 10 | A browser that lost its cookie gets it back without a refresh | `UserPreferencesProvider.test.tsx` |
| 11 | A failed write is told and does not turn the page back | `LanguagePreferenceSync.test.ts`; `UserPreferencesProvider.test.tsx`, one run per locale |
| 12 | A page, or only a new query, reached while a refresh was dropped does not keep the old shell | `LocaleTabSync.test.tsx`; the two-tab case of `language-switcher.spec.ts` |

## Verification

On the final tree over `main` at f500fcaf:

- `make -k php.quality.dry-run`, `make -k php.quality` -- exit 0 each.
- `make php.unit` -- exit 0, 7342 tests, 19 skipped. `make php.behat` -- exit 0, 736 scenarios.
- `npm run lint`, `lint:graph`, `typecheck`, `format`, `contract:check` -- exit 0 each.
- `npx vitest run` -- exit 0, 377 files, 3519 passed, 1 skipped.
- `npm run build` -- exit 0. Playwright (Chromium, two workers) against that build behind the stack's Caddy and the real
  API: `language-real-api`, `language-switcher`, `theme`, `login-locale`, `login` and `logout`, 25 passed, three times.

Again with `main` at be2aaa47 merged in: `make -k php.quality.dry-run`, `make php.unit` (7386 tests, 19 skipped), the five
PWA checks and `npx vitest run` -- exit 0 each.

After the review patches, with `main` at 3b9cc531 merged in: `make -k php.quality.dry-run`, `make php.unit` (7390 tests,
19 skipped), `make php.behat` over `preferences.feature` (12 scenarios), the five PWA checks, `npx vitest run` (3640
passed, 1 skipped) and `npm run build` -- exit 0 each; the same 25 Playwright cases passed on the real API. The build's
route table is the one of 96ab79a7, and the hardcoded-copy ceiling stays at 1109.

Mutations, each red and then restored. API: either `COALESCE` replaced by the incoming value; the refresh hint; the
language left out of the stamp's comparison; the "at least one" rule. PWA: the unclaimed marker ignored; an answer kept
after another tab chose; an answer kept after the person changed; a claim not recorded; an outdated failure told; a
refresh on a page already in the language; a refresh offline; the switcher not handing its choice over; the page change
not checked.

Not run: Safari, where the seven-day cap is known behaviour and was not measured; the rest of the end-to-end suite (CI).

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor ran on 2026-12-25 over the pull request at 96ab79a7. None found a
GRAVE; together they found two distinct MAJOR: a choice stored in the account of the next person to sign in, when the
first one's write failed or was still running; and a pick made on the sign-in page stored over a newer one from another
tab. Every finding is patched in the same pull request, except these residuals, recorded in the Consequences of
`docs/adr/user-preferences.md`: a reload during a write, a second quick choice before leaving, and a choice made on an
expired session.
