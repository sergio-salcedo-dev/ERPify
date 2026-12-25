---
title: 'i18n-11: the roadmap, the documentation and the about page in English and Spanish'
type: 'feature'
created: '2026-12-25'
status: 'done'
baseline_commit: 'b820c3e5'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/specs/spec-i18n/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/catalogues-and-gates.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/glossary.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/story-plan.md'
---

## Intent

**Problem:** Three pages of prose stayed English inside a Spanish shell, and their sentences lived in data files no gate
reads.

**Approach:** OQ-6 is still the owner's; this builds its recommendation, to translate. The prose becomes keys, the data
keeps identifiers, and the long texts stay out of what every page sends to the browser.

## Boundaries & Constraints

**Always:** the English stays as it was, bar the changes named below; an identifier of the model or of the code is
written as it is in both languages; a module or a screen is called what the menu calls it.

**Never:** the violations (i18n-5) and the mails (i18n-6); the absolute rule and the two-locale walk (i18n-12); the root
`CLAUDE.md` (i18n-12).

## Acceptance → evidence

| # | Acceptance | Evidence |
|---|---|---|
| 1 | The prose renders from catalogues in both locales | namespaces `roadmap`, `flow`, `about`; `longFormPages.test.tsx` refuses any text under Spanish that is neither a Spanish catalogue sentence nor a declared identifier; `long-form-in-spanish.spec.ts` |
| 2 | `roadmap.ts` keeps identifiers, prose moves to keys | `roadmapWords.test.ts`: the ids of the data and the ids with words are the same set in both directions, and an unknown one throws; `plannedModules.test.tsx` unchanged and green |
| 2 | The page passes `getLocale()`; the arm beside the data is gone | `roadmap/page.tsx`; `RoadmapModule` holds no text |
| 2 | Whether the namespace reaches the browser | It does not: `browserMessages()`, `rootLayoutLang.test.tsx`, `server-only-namespaces.test.ts`; bytes below |
| brief | The ceiling is 0 | `hardcoded-copy.test.ts`; two file names shown as code are data, listed by file |
| brief | Headings, anchors and names work in both languages | same outline and no broken fragment in either; a planned page is followed to its card and the about page to the two it names, in Spanish |
| brief | No sideways scroll | asserted at 390, 768 and 1280 px; the words of the diagram are measured against their boxes |

## Bytes per document

Production build, HTML of one request with no cookie, raw / gzip in KB. "Before" already carried the part of `roadmap`
the planned pages show.

| Page, Spanish | Before | All sent to the browser | As built |
|---|---|---|---|
| Sign-in | 110.2 / 28.4 | 164.1 / 46.4 | 105.2 / 26.7 |
| Banks | 99.2 / 26.2 | 153.1 / 44.1 | 94.2 / 24.4 |
| Roadmap | 460.5 / 55.5 | 521.1 / 73.3 | 462.2 / 53.4 |
| About | 196.2 / 35.5 | 250.4 / 52.8 | 191.5 / 33.9 |

## Decisions

All by director under the owner's delegation.

- **Translate**, OQ-6's recommendation. The owner has not answered it. _Discarded:_ `lang="en"` on the container.
- **Withhold the three namespaces from the browser**, with a gate over the hooks. _Discarded:_ sending every message
  (about 20 KB of gzip per document); a list of namespaces per route segment (saves more, needs a provider per segment).
- **One words file per phase, with literal keys.** _Discarded:_ a key computed from the id, which the parity and usage
  gates cannot follow.
- **The names of the domain model are identifiers.** Contexts, terms, aggregates, events and payloads stay as
  `docs/bounded-contexts.md` writes them in Spanish. _Discarded:_ translating the terms, which would name things the
  code does not.

## Changed beyond the words

- The about page showed four labels in Spanish to an English reader: "Lenguaje ubicuo", "Emite", "Consume",
  "Referencias". They are "Ubiquitous language", "Emits", "Consumes", "References", and the language detector knows them.
- The about page named the tenant `Company` and an event `organization.company.registered`. The model and the code say
  `Organization`; `organization.provisioned`, with `organizationId` in its payload, is the design of
  `docs/bounded-contexts.md` and nothing emits it yet. Corrected in both languages.
- The roadmap's phase 0 summary and its note on the PWA catalogues said these pages were English; that submodule is done.
- The two gates that read rendered literals share one list of data (`_shownData.ts`).

## Verification

Node 24, on the branch with the review applied and `main` at 4b017979 merged:

- `npm run lint`, `lint:graph`, `typecheck`, `format`, `contract:check`, `build` -- exit 0 each.
- `npx vitest run` -- exit 0, 404 files, 4022 passed | 1 skipped (4023). A run beside a PHP container failed one test of
  `secondFactorPanel.test.tsx`, which this story does not touch; it passes alone three times and in the run above.
- `phpunit tests/Unit/Gate`, in a throwaway container -- exit 0, 1302 tests, 1 skipped. No PHP file changed by this story.
- `long-form-in-spanish`, `public-and-organization-in-spanish`, `language-switcher`, `session-unavailable`, `dashboard`,
  `sidebar` and all of `frontoffice/`, against the production build with a mocked API -- 54 passed over two runs: in the
  first, six failed because the mock signed every visitor in and answered the members in a shape the API does not.
- `long-form-in-spanish`, `public-and-organization-in-spanish` and `language-switcher` again after the review -- 25 passed.
- Planted and refused after the review: `buses` and `dispatcher` swapped, a term of the about page bound to another, a
  model name undeclared, a catalogue fallback declared English, an English sentence in Spanish, a stale exemption.
- Planted and refused: a literal in the about page (two gates), the provider without its messages, a hook asking for
  `about`.
- Rendered text, names, titles and fragments of the three pages and a planned page compared in a browser against the
  build of `b820c3e5`, in English, before `main` was merged: identical but for the changes above.
- Spanish screenshots looked at: the three pages at 390 and 1280 px.
- Not run here: the end-to-end suite against the real API (CI); a screen reader; Firefox and Safari.

## Where the review layers ran

All three on #1438 at f33af2ad: no GRAVE and no MAJOR. Every patch is applied in 5f613071, on
the same branch: the English names of the model declare their language, the gate over withheld
namespaces reads the hook's other spellings, a text bound to the wrong id and an English left in the Spanish
catalogue red a test, two payloads match the model, and seven Spanish strings changed.
