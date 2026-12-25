---
title: 'i18n-12: no literal in rendered position, one walk per language, and the records of the finished epic'
type: 'feature'
created: '2026-12-25'
status: 'done'
baseline_commit: '68860f5c'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/specs/spec-i18n/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/catalogues-and-gates.md'
  - '{project-root}/docs/rules/spanish-glossary.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/story-plan.md'
---

## Intent

**Problem:** The migration is over, and what guarded it still counted. A count at zero names nothing when it fails, no test
followed a person through the application in each language, and several documents described a tree half moved.

**Approach:** The gate names the literal it refuses. One walk per language goes from the sign-in page to an error page
against the real API. The documents say what is built, and what the owner has not answered stays listed as open.

## Boundaries & Constraints

**Always:** an exemption is one text of one file; the walk removes the bank and the account it created and closes its session; the four open questions keep
their recommendation and their cost.

**Never:** deleting the spec folder; a change of rule in the root `CLAUDE.md`; a scenario the surface specs already hold.

## Acceptance → evidence

| # | Acceptance | Evidence |
|---|---|---|
| 1 | `hardcoded-copy.test.ts` is an absolute rule | the first case expects an empty list of `file: text`; planted literals in every position, an exemption used in another file and a stale one are refused |
| 2 | One walk under `es` and one under `en` | `tests/e2e/shared/two-languages-real-api.spec.ts`: `lang`, title, heading and no catalogue key at each stop, a field refused by the form and then by the API, the language changed and kept after a reload |
| 2 | The key detector can fail | `tests/scripts/raw-keys.test.ts`; the label of a menu section, which a style writes in capitals, deleted from the Spanish catalogue reds both walks (the English one when it changes to Spanish) and prints `shell.menu.finance` |
| 2 | No Spanish message is the English one left in place | `i18n-catalogue-parity.test.ts`, over every namespace, with the exact list of the 41 that read the same |
| 3 | The records are at the end state | module 0.6 done in `roadmap.ts`, its notes, `docs/product-roadmap.md`, `docs/adr/i18n.md`, `docs/architecture-pwa.md`, `docs/index.md`, both `CLAUDE.md` files; `docs/architecture-api.md` and `docs/deployment-guide.md` were read and were right |
| brief | One entry of the menu is current | `menuState.test.ts`, `backOfficeLayoutWayfinding.test.tsx` |

## Decisions

All by director under the owner's delegation.

- **The gate names each literal.** _Discarded:_ keeping the count at zero, which says that something is wrong and not what.
- **The glossary moves to `docs/rules/spanish-glossary.md`.** The catalogues, `pwa/CLAUDE.md` and the ADR cite it, and this
  folder goes when the epic is retired. Approving it is still the owner's (OQ-5). _Discarded:_ leaving it here, where
  retiring the folder would lose it; putting it in the ADR, which records decisions and not a word list.
- **The walk takes its language from the browser, and answers the preference routes itself.** Every worker signs in as the
  same person, so a stored language would change the page of another test. _Discarded:_ one more account to provision.
- **The API's refusal is provoked, not mocked:** a name of 200 `Æ` passes the form and is too long once the API folds it.

## Found on the way, and fixed here

- An address that leads nowhere had the site's title. It is "Page not found · Erpify" in each language
  (`notFoundTitle.test.ts`).
- `/docs/flow` lit two entries of the menu: each compared its own path alone. The longest match of all wins now.
- In the mobile drawer a section whose pages are all planned was not marked current, because its pages are not listed there.
- On a screen shorter than the menu the sidebar's hidden labels lengthened every back-office page with blank space, and the
  logo bar was squeezed to 37 of its 64 px (`sidebar.spec.ts`).

## What the folder holds that `docs/` did not

The glossary, moved. What was never in scope, now one line of the ADR's Consequences. The rest is already in `docs/`:
resolution and mail order (`adr/i18n.md` D3 to D5, D11), what happens at sign-in (`adr/user-preferences.md` D14, D15), the
wire (`api-error-contract.md`, "Localisation"), the gates (`pwa/CLAUDE.md`, ADR D8). `brownfield.md` is a measurement of
the tree before the epic and stays history.

## Looked at in Spanish

Sign-in, the dashboard, the banks list with three banks, a bank, the bank form, the profile and its settings, the roadmap,
the about page and `docs/flow`, at 390 and 1280 px, in Chromium. Nothing scrolls sideways, no text box cuts its text, and
no English is mixed in beyond the names the glossary keeps. Left as they are, none a matter of language:

- "hace menos de un minuto" takes two lines in the date columns of the banks table at 1280 px, and touches the row's edges
  in the compact density.
- The strip of nine steps on `docs/flow` scrolls inside its box at 1280 px, so the last step is cut at the edge.

The fonts of the application were not available where this was looked at, so exact line breaks can differ.

## Verification

Node 24, on the branch over `main` at 68860f5c, after the review:

- `npm run lint`, `lint:graph`, `typecheck`, `format`, `contract:check` -- exit 0 each. `build` -- exit 0 before the
  review, not run again.
- `npx vitest run` -- exit 0, 406 files, 4043 passed, 1 skipped.
- `phpunit tests/Unit/Gate` -- exit 0, 1302 tests, 1 skipped. `make php.lint.translation-coverage` -- exit 0, 70 tests.
- Playwright, Chromium, the whole suite against the running stack and the real API, with every user seeded -- exit 0,
  251 passed. The walk and the evidence spec twice more -- 6 passed, and no bank or account of theirs left.
- Planted and refused: a literal in the footer, named with its file, and the label of a menu section deleted from the
  Spanish catalogue, which a style writes in capitals.
- `make bmad.status.audit` -- exit 0, no stale marker in 3 boards and 3 spec folders.
- Not run here: `make php.quality.dry-run`, `php.unit` and Behat (in `api/` three catalogues change, one sentence and
  comments); Firefox and WebKit; a screen reader.

## Where the review layers ran

All three on #1439 at 35954484: no GRAVE and two MAJOR, both in the tests. The scan for raw keys read the text after its
style, so a key under capitals was invisible, and the gate over literals missed one under a type assertion, inside a
template, in a list or in a constant that chose. Every finding is applied on the same branch. The layers also covered
ab0b8a3d, 5f613071 and the merges 5cb41bce, 2fb07c74, 5d6c3eca and fe5644f4.
