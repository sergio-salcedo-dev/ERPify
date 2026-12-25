---
title: 'i18n-2: language switcher, back-office shell, route titles and glossary'
type: 'feature'
created: '2026-12-25'
status: 'done'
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
| 1 | Switcher on the auth pages, shell and profile settings; survives reload and a new tab | `tests/e2e/shared/language-switcher.spec.ts`. Every case ran in CI at 0697cb4d (212 passed). The two-tab and offline cases ran locally against the production build, the back-office ones with a mocked API. `LanguageSwitcher.test.tsx`, `LocaleTabSync.test.tsx` |
| 2 | Only an allowlisted token reaches the cookie | `tests/context/shared/i18n/localeCookie.test.ts`; reddened by removing the allowlist |
| 3 | Shell, menu, palette, planned page and error pages from catalogues; ceiling drops | `hardcoded-copy.test.ts` 1212 → 1109; `i18n-catalogue-parity.test.ts`; `errorScreensInSpanish.test.tsx` (seven screens) and the Spanish cases of the shell tests |
| 4 | Title gate reads catalogue keys, distinct per locale; `generateMetadata` | `backoffice-route-titles.test.ts`, one run per locale; a title it cannot read is refused |
| 5 | `glossary.md` in `companions:` | `glossary.md`, `SPEC.md` |

## Verification

On the tree merged with `main` at 494a508a, Node 24:

- `npm run lint`, `lint:graph`, `typecheck`, `format`, `contract:check` -- exit 0 each.
- `npx vitest run` -- exit 0, 375 files, 3480 passed, 1 skipped.
- `npm run build` -- exit 0.
- Playwright through an ad-hoc config against `node .next/standalone/server.js` (Chromium): every case of
  `language-switcher.spec.ts` passed, the back-office ones with a mocked API, and so did `error-pages.spec.ts` except
  its three `/dev-throw` cases, whose fixture answers 404 in a production build and so belongs to CI's dev stack.
- CI at 0697cb4d, before the review patches: green, 212 end-to-end cases passed, the six of this story among them.
- Not run here: the patched back-office cases against the real API and anything behind Caddy (CI), the PHP suites (no
  PHP file changed).

Gate falsifications, each red and then restored: a Spanish-only title collision; one across trees; a key missing in
`es`; a literal in `generateMetadata`; a static literal title on a production route; a title on the back-office segment
layout; a title on a Client Component page; an English page without `lang="en"`; one added literal; an unfollowed
`next-intl` import; a computed key; an unused key; the cookie writer without its allowlist. After the review: a title
returned from a branch; a computed or template title on a page, on a layout, over a titled layout and at the group root;
`lang="en"` removed from each of the four English parts of the shell; `lang="en"` left only in a comment or on a small
span.

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor ran on 2026-12-25 over the pull request at 0697cb4d. None found a
GRAVE; together they found three distinct MAJOR: a tab that could not recover after another one switched, a title gate
that read "cannot read" as "absent", and English parts of the shell no test held to `lang="en"`. Every finding is
patched in the same pull request, except these residuals, recorded in `docs/adr/i18n.md` (D5, D12): the seven-day cap
Safari puts on the cookie, and the form lost when a refresh fails while the browser believes it is online.
