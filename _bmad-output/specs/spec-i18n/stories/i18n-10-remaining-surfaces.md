---
title: 'i18n-10: the remaining production surfaces in English and Spanish'
type: 'feature'
created: '2026-12-25'
status: 'in-review'
baseline_commit: '87a2e828'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/specs/spec-i18n/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/catalogues-and-gates.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/glossary.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/story-plan.md'
---

## Intent

**Problem:** A Spanish reader still meets English on the landing and status pages, the organization, the health page, the
document preview and the needs a planned module lists.

**Approach:** Each reads its catalogue. What stays English is the long-form content (i18n-11) and the dev-only surfaces,
and the hardcoded-copy gate names both.

## Every surface that still declared English, and what became of it

| Surface | Settled |
|---|---|
| Landing (`app/page.tsx`, `Navbar`, `Footer`, `SessionUnavailableNotice`) | catalogue `landing`; declaration gone |
| Public status page, `StatusBannerView`, `ComponentStatusRow` | catalogue `systemStatus`; declaration gone |
| Back-office health page | catalogue `systemStatus`; its layout's declaration gone |
| Organization (`/backoffice/companies`) | catalogue `organization`; declaration gone |
| Document preview (`/backoffice/documents/[id]/preview`) | catalogue `documents`; its layout only declared English and is deleted |
| Planned-module pages, the name and needs of a module | catalogue `roadmap`, 15 modules; declaration gone |
| Roadmap, documentation, about | long-form: stay declared, i18n-11 |
| Dev tools and `DevSessionSwitcher` | dev-only: stay English and declared, now asserted by the gate |
| Violations in `ProblemDisplay` | the API's text, i18n-5 |

Declarations that name the language of an API answer or of an audit token are not surfaces; they stay (ADR D9, D15).

## Boundaries & Constraints

**Always:** the English a person reads stays as it was, bar the changes named below; the Spanish landing claims what the
English one claims and nothing more; a planned module is called what the menu calls it.

**Never:** the API's validators and the violations (i18n-5); the mails (i18n-6); the prose only the roadmap page shows
(i18n-11).

## Acceptance → evidence

| # | Acceptance | Evidence |
|---|---|---|
| 1 | The named surfaces render from catalogues | `surfaceLanguage.test.tsx`; the Spanish cases of `organizationPage`, `documentPreviewView`, `HealthPage`, `statusPage`, `navbar` and `plannedModules`; `roadmapWords.test.ts`; `useSystemStatusWords.test.tsx`; `public-and-organization-in-spanish.spec.ts` |
| 2 | Dev-only surfaces declare `lang="en"`, and the gate asserts it | `hardcoded-copy.test.ts` finds them by the `isDevToolsAvailable()` check that hides them; with the declaration of the dev-tools layout removed, one test fails |
| 3 | The ceiling equals what the long-form pages hold | `CEILING` = 58; a literal planted in `Footer.tsx` fails twice, on the number and by file; one planted in the about page fails on the number |
| brief | Copy that names a control is reachable in both languages | the organization's link to the users register is followed in Spanish; the landing's sign-in is followed by its Spanish name, its status link is followed and its retry is found by name; `plannedModules` reads the roadmap link's `href` |
| brief | No sideways scroll | asserted at 390, 768 and 1280 px on every page above |

## Decisions

- **One text per roadmap module.** `roadmapWords(locale)` reads the catalogue for the modules it holds and `roadmap.ts`
  for the rest; the roadmap page asks for English by name. For i18n-11: `story-plan.md`. _Discarded:_ Spanish beside the
  English in `roadmap.ts`; `useSurfaceTranslations`, which ships both languages.
- **The words of a system's status leave the domain** for a hook, one whole sentence per component and status. The
  domain glued a name to a label and cut an ellipsis off it, which only works in English.
- **The language switcher is on the public navbar.** CAP-3 covers any page, signed in or not, and these are the only
  public pages that lacked it. _Discarded:_ sign-in as the only public place to change the language.
- **Data is exempted literal by literal** (`exception`, `file`, `[REDACTED]`…) in the gate. _Discarded:_ moving them to
  constants, which the gate cannot see.

## Changed beyond the words

- A health check that fails is worded by the shared `problemOf()`: the page had a minter of its own, which showed the
  raw error message. Its title is now "Unexpected error".
- Accessible names equal the visible text: "Try again" on the navbar and "Refresh" on the status page while checking.
- Layout, in both languages: the footer links wrap (in Spanish they ran 78 px past a 390 px phone); the navbar keeps a
  gap at tablet width, where the outage notice pushed the menu against the logo; a file name on the roadmap page wraps
  (11 px past a 768 px tablet).
- `renderServerWithIntl` renders an async Server Component in a test.
- The parity gate's flat catalogue is computed once: with these namespaces it ran past its 5 s limit.

## Verification

Node 24, on the branch from main at 87a2e828:

- `npm run lint`, `lint:graph`, `typecheck`, `format`, `contract:check`, `build` -- exit 0 each.
- `npx vitest run` -- exit 0, 401 files, 3960 passed | 1 skipped (3961).
- `phpunit tests/Unit/Gate`, in a throwaway container -- exit 0, 1217 tests, 1 skipped. No PHP file changed.
- `public-and-organization-in-spanish`, `language-switcher`, `session-unavailable`, `dashboard`, `sidebar` and all of
  `frontoffice/`, against the production build with a mocked API -- 48 passed. Before the footer fix, two failed.
- Spanish screenshots looked at: landing, status, organization, health, invoices and preview at 390 and 1280 px, the
  landing with and without the outage at 768 px too.
- Not run here: the end-to-end suite against the real API, `identity-in-spanish` included, whose helpers moved to a
  shared file (CI); a preview with a real image; a screen reader; Firefox and Safari.

## Where the review layers ran

Pending: none of the three has run yet.
