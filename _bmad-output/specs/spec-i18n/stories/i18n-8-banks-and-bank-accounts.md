---
title: 'i18n-8: banks and bank accounts in English and Spanish'
type: 'feature'
created: '2026-12-25'
status: 'in-review'
baseline_commit: '3b9cc531'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/specs/spec-i18n/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/catalogues-and-gates.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/story-plan.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/glossary.md'
---

## Intent

**Problem:** The ten routes under `banks` and `bank-accounts` are English literals inside a Spanish shell.

**Approach:** Two catalogues, `banks` (117 keys) and `bankAccounts` (226). Every sentence is a literal key read where
it is shown; what the domain or a list knows is a fact (a reason, a count), and the page words it.

## Boundaries & Constraints

**Always:** English wording stays as shipped; what the server sends stays as sent and is declared English; a word on
screen is declared in the language it is written in.

**Never:** a translator in Domain or Application; a key computed at runtime; translating a shared component here
(i18n-9, split written in `story-plan.md`).

## Acceptance → evidence

| # | Acceptance | Evidence |
|---|---|---|
| 1 | Every route from catalogues in both locales; ceiling lowered | `banksInSpanish.test.tsx`, `bankAccountsInSpanish.test.tsx`: lists, cards, filters, selection, empty, failure, not found, detail, evidence in every state, erase dialog, forms, new pages, toasts. `misdeclaredWords()` reads every text and accessible name on screen and names each word whose declared language is not its own. `evidenceCopy.test.tsx` and the two chip tests check both languages; each form rule is compared with its schema's message. `CEILING` 1109 → 739 |
| 2 | Headings from the route titles; the English declaration dropped | Both layouts return their children bare. The headings of the lists, the new pages and the edit-bank page read the `routes` or `shell` keys. "Associated accounts" and "Edit account" keep their shipped words, which are shorter than the route titles |
| 3 | An e2e walks list → detail → edit under `es` | `tests/e2e/backoffice/banks-spanish.spec.ts`: banks and accounts, at 1280 and 390 px, with no sideways scroll |

Plants, each red and restored: `lang` removed from the shared delete button; `lang="en"` put on a translated button;
an English sentence in the Spanish catalogue for a form rule.

Existing English assertions are unchanged, with these exceptions. The sentences the domain used to return are asserted
in `evidenceCopy.test.tsx`, and the domain tests now assert reasons. Chip labels are asserted through their hook. Two
tests that used banks as their example of an English page now use the roadmap.

## Verification

Node 24, on the branch:

- `npm run lint`, `lint:graph`, `typecheck`, `format`, `contract:check` -- exit 0 each.
- `npx vitest run` -- exit 0, 388 files, 3754 passed | 1 skipped (3755), after the merge of main at cf30bf92
- `npm run build` -- exit 0.
- Playwright through an ad-hoc config against `node .next/standalone/server.js` (Chromium), session calls answered by a
  local stub: the new spec 4 of 4; the banks and bank-accounts specs in English 90 passed, 3 failed. The three seed
  banks through the real API, which the stub does not have, so they belong to CI.
- Every surface looked at in Spanish at 1280 and 390 px.
- Not run here: anything against the real API or behind Caddy (CI); the PHP suites (no PHP file changed).

## Known and left

- The table of a bank's accounts is 437 px wide on a 390 px phone, in English as in Spanish, so that page scrolls
  sideways. It predates this story and is a layout change, not copy.
- Until i18n-9, a Spanish reader sees the shared controls in English (Delete, Columns, History, the password field of
  the erase dialog), declared as such. Two are not declared: the failure toast of the shared delete button, and the
  "(always shown)" suffix the column picker adds to a translated column name.
- Switching language while a failure is on screen moves the focus to it again.
- The glossary's new proposals wait for the owner with the rest (OQ-5).

## Where the review layers ran

Pending: Blind Hunter, Edge Case Hunter and Acceptance Auditor have not run on this story.
