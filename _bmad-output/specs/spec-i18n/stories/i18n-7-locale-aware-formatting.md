---
title: 'i18n-7: dates, numbers and money in the language of the surface'
type: 'feature'
created: '2026-12-25'
status: 'in-review'
baseline_commit: 'f500fcaf'
route: 'dispatch'
review_loop_iteration: 1
context:
  - '{project-root}/_bmad-output/specs/spec-i18n/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/catalogues-and-gates.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/story-plan.md'
---

## Intent

**Problem:** Every date is written in English and numbers are concatenated by hand, whatever language the page speaks.

**Approach:** One date-time provider and one number formatter per language, reached through two hooks that answer in
the language of the surface around the caller: the one it declares, else the reader's.

## Boundaries & Constraints

**Always:** English dates stay byte-identical; an unmigrated page formats in English for every reader; the currency is
the datum's; the time zone is the viewer's.

**Never:** a new dependency; formatting a machine value (inputs, URLs, payloads); a framework import in `domain/`.

## Inventory (at the baseline)

| Kind | Sites |
|---|---|
| `Intl.*` | 4 formatters, all in `DateFnsDateTimeProvider`, fixed to `en-GB` |
| `toLocale*`, `localeCompare`, `Intl.NumberFormat`, currency formatting in `src/` | 0 |
| `date-fns` | the provider only; its relative distance used the English default |
| Dates rendered through the instance | 19 component files, plus the banks filter chips |
| Numbers by hand | banks total; evidence file size (`toFixed`); percentages: evidence upload, roadmap (2) |
| `timeZone` | `UTC` for next-intl's own provider in the root error boundary; it formats no date |
| Left plain on purpose | counters bounded below 1,000 (the selection announcement, active filters, name length), MB caps, HTTP statuses, raw audit values |
| Machine values, untouched | `formatToISO` and the filter bounds, `<input type="date">` values |

No amount is rendered anywhere yet: `formatMoney` has tests and no consumer.

## Acceptance → evidence

| # | Acceptance | Evidence |
|---|---|---|
| 1 | Provider formats by language; `en` byte-identical | `spanishDates.test.ts`; `DateFnsDateTimeProvider.test.ts`, `dateFnsRelative.test.ts`, `singletonRelative.test.ts`, `auditFormatters.test.ts` pass with no line changed |
| 2 | `NumberFormatter`: number, money, percentage | `IntlNumberFormatter.test.ts` (`€1,234.56`, `1.234,56 €`, `45 %`, 0.175 points, a negative that rounds to zero, an amount beyond a double) |
| 3 | `DateField` follows; `DatePickerField` | `surfaceLanguage.test.tsx`. The native picker does **not** follow, and the criterion was amended: in Chromium an `en-US` browser draws `04/15/2026` under `lang="es"`, an `es-ES` one `15/04/2026` under `lang="en"` |
| 4 | Gate, falsified | `locale-formatting-boundary.test.ts`: 31 refused cases, 8 admitted, and five plants on the tree, each red and restored; the layout plant repeated after the review inverted the rule on a bare `lang` |
| 5 | An unmigrated surface formats in English for a Spanish reader | `surfaceLanguage.test.tsx` (hook, real banks layout, portal, server render); production build in a Spanish browser |

Plants on the tree: `toLocaleString("en-GB")` in the banks list; `<div lang="en">` back on the banks layout; the
instance in place of the hook in the bank cards; `Intl.DateTimeFormat` in the user cards; a bare `lang` on the
organization card.

## Verification

Node 24, on the branch:

- `npm run lint`, `lint:graph`, `typecheck`, `format`, `contract:check` -- exit 0 each.
- `npx vitest run` -- exit 0, 381 files, 3590 passed | 1 skipped (3591), after the review and the merge of main at be2aaa47
- `npm run build` -- exit 0.
- `node .next/standalone/server.js` in Chromium with a mocked API and a New York time zone: under `es` the document
  is `lang="es"` and the banks list reads `12 months ago`, `01/01/2026, 05:00:00`, `1,234 banks total` inside
  `lang="en"`; the roadmap, whose percentages the server renders, reads `61%`; no hydration error under `es` or `en`.
- Not run here: the end-to-end suite against the real API (CI); the PHP suites (no PHP file changed); the first day of
  the week of the native picker; Firefox and Safari.

The components now need the provider the root layout mounts, so 53 existing test files render through
`renderWithIntl` (one of them a shared helper). `banksListCount.test.tsx` also gained a case; no existing assertion
changed.

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor, 2026-12-25, at 3301ea25: no GRAVE, one MAJOR (the branch was
behind `main`, where two new tests rendered without the provider and broke with no conflict). Every patch is applied
in the same pull request: a closed set of currencies with stated decimals, percentages shifted in decimal, no minus
sign on a rounded zero, a file size whose unit follows its rounded value, account and selection counts through the
formatter, and a gate that admits only words and primitives under a bare `lang`. One finding was dismissed.
