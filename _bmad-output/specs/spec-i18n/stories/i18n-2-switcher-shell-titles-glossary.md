---
title: 'i18n-2: language switcher, back-office shell, route titles and glossary'
type: 'feature'
created: '2026-12-25'
status: 'in-review'
baseline_commit: '04ef3795'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/specs/spec-i18n/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/locale-resolution.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/catalogues-and-gates.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/story-plan.md'
---

## Intent

**Problem:** Nobody can choose the language, and past the sign-in form the application is English.

**Approach:** One switcher that writes the allowlisted cookie and refreshes the page in place; the shell, the
planned-module page, the profile settings, the error pages and every route title read catalogues; pages still in
English declare it themselves.

## Boundaries & Constraints

**Always:** the cookie holds `en` or `es` and nothing else; a switch keeps the URL, the client state and the focus and
is announced once; a title is distinct in every locale; an English page inside the shell declares `lang="en"`.

**Never:** a locale in the URL (OQ-2 open); the stored preference (i18n-3); the content of the remaining pages.

## Acceptance → evidence

| # | Acceptance | Evidence |
|---|---|---|
| 1 | Switcher on the auth pages, shell and profile settings; survives reload and a new tab | `tests/e2e/shared/language-switcher.spec.ts`. Sign-in cases run locally against the production build; the back-office and mobile cases need the API, so CI. `LanguageSwitcher.test.tsx` |
| 2 | Only an allowlisted token reaches the cookie | `tests/context/shared/i18n/writeLocaleCookie.test.ts`; reddened by removing the allowlist |
| 3 | Shell, menu, palette, planned page and error pages from catalogues; ceiling drops | `hardcoded-copy.test.ts` 1212 → 1109; `i18n-catalogue-parity.test.ts`; the Spanish cases of the shell tests |
| 4 | Title gate reads catalogue keys, distinct per locale; `generateMetadata` | `backoffice-route-titles.test.ts`, one run per locale |
| 5 | `glossary.md` in `companions:` | `glossary.md`, `SPEC.md` |

## Verification

On the tree merged with `main` at a3fea3e3, Node 24:

- `npm run lint`, `lint:graph`, `typecheck`, `format`, `contract:check` -- exit 0 each.
- `npx vitest run` -- exit 0, 372 files, 3404 passed, 1 skipped.
- `npm run build` -- exit 0.
- Playwright through an ad-hoc config against `node .next/standalone/server.js` (Chromium): both sign-in cases of
  `language-switcher.spec.ts` and 11 cases of `error-pages.spec.ts` passed. Three `/dev-throw` cases failed there: that
  fixture answers 404 in a production build, so they belong to CI's dev stack.
- Not run here: the back-office and mobile cases against the real API, anything behind Caddy, the PHP suites.

Gate falsifications, each red and then restored: a Spanish-only title collision; one across trees; a key missing in
`es`; a literal in `generateMetadata`; a static literal title on a production route; a title on the back-office segment
layout; a title on a Client Component page; an English page without `lang="en"`; one added literal; an unfollowed
`next-intl` import; a computed key; an unused key; the cookie writer without its allowlist.

## Where the review layers ran

Pending: Blind Hunter, Edge Case Hunter and Acceptance Auditor have not run on this story.
