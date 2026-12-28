# Spec — closeout batch: closed artifacts, two layout defects at 1280 px, one stale clause

Status: in-review

## Intent

Retire the working artifacts whose PRs are merged without losing a decision, repair the two layout defects seen at
1280 px in both languages, and correct one clause of the root `CLAUDE.md` that the generated contract types made false.

## Decisions

1. **An artifact is deleted on git's evidence, not on its marker.** Each one's PR was read as merged through the API.
   What was recorded nowhere else moved first: the production-build e2e proposal, with the known local e2e red, to
   `deferred-work.md` (DW-80); the undecided `SessionStart` hook to `docs/runbooks/cloud-agent-session.md`; "the
   organization surface only reads" to `docs/adr/authorization-model-boundaries.md` D5; the discarded
   `turbopackMemoryEviction` to `pwa/next.config.ts`. A fifth was a defect and is fixed instead: the mocked bank fixtures
   answered shapes the API does not. *Discarded:* deleting on `in-review`/`done`, and leaving these in PR bodies, which
   nobody reads when deciding.
2. **Both documents handoffs stay.** `doc-9-closeout` has a merged PR, but that PR carried the handoff and not the work:
   the series-erasure time budget and the "three foreign keys" count are still open. `documents-unified` holds open owner
   items and its epic is parked.
3. **The date gets shorter; the column does not get wider.** `<RelativeDate>` writes whole elapsed units ("hace 11
   horas"), and "ahora"/"now" under a minute, on one line. *Discarded:* widening the two date columns to hold "hace
   alrededor de 12 horas" (about 190 px each), which takes the bank name from 270 px to about 146 px at 1280;
   truncating, which hides the unit, the only part that matters; `whitespace-nowrap` alone, which the members table
   already had and which spilled 45 px out of it.
4. **One component for the three tables.** Three identical copies of the cell existed. Cards and detail pages keep the
   long phrase: they have the room.
5. **The strip wraps, and its nine steps fit one line at 1280.** *Discarded:* keeping the horizontal scroll, whose last
   step sits behind an edge nothing marks; wrapping without narrowing the step, which left step 9 alone on a line.
6. **One clause in the root `CLAUDE.md`.** Measured by renaming members in the generated contract and running `tsc`:
   `alias`, written by name, is two errors in the adapter; `code`, renamed in an operation that receives it
   through the spread, is none in `src/` and is caught only by its own pin, `passwordProofContract.test.ts`.

## Acceptance criteria and evidence

| AC | Evidence |
|----|----------|
| No deleted artifact holds the only record of a decision, or an accepted-risk tag | Table in the PR body; `git grep` of the names and of the tag |
| No kept file points at a deleted one | `git grep` of each name; the board's comment names #1083 |
| The relative date is one line in every table that shows it, in both languages | `RelativeDate.test.tsx`; `shortRelative.test.ts` sweeps ten years of ages, past and future, in June and on both clock changes, for the longest phrase and for a zero count; browser measurement below |
| The last step of the strip is visible | `docs/flow/page.test.tsx`; browser measurement below |
| No horizontal page scroll | Browser measurement below |
| The clause states what the compiler does | The two `tsc` runs of decision 6 |

## Browser measurement

`next dev` with a mocked API: banks, users, organization members and the flow page, at 1280, 768 and 375 px in light and
dark, plus 1024 px in light, in Spanish and English: 56 pages.

| | Before | After |
|---|---|---|
| Wrapped dates, banks at 1280 | 8 of 16 | 0 |
| Wrapped dates, users at 1280 | 4 of 8 | 0 |
| Members table overflow at 1280 | 45 px | 0 |
| Strip overflow at 1280 / 768 / 375 | 38 / 550 / 655 px | 0 / 0 / 0 |
| Pages that scroll sideways | 0 | 0 |

The "before" column was read in Spanish. The longest phrase measures 99 px of the 104 px a `w-32` cell offers.

## Verification

On the tree merged with `main` at #1454. No file under `api/` changes, so Behat was not run.

| Command | Exit |
|---|---|
| new tests before the change (`vitest run`, three files) | 1 (14 failed) |
| `npx vitest run` | 0 (4136 passed, 1 skipped, final tree) |
| `npm run lint`, `lint:graph`, `typecheck`, `format` | 0 each |
| `make php.stan` | 0 |
| `make -k php.quality`, `make -k php.quality.dry-run` | 2 each: only `composer.check.missing-deps`, whose local image lacks `apcu`; CI decides it |
| `make php.unit` | 0 (Tests: 7713, Assertions: 84309, Skipped: 19.) |
| `make bmad.status.audit` | 0 |
| after the review: the clock-change tests before the fix | 1 (2 failed) |
| after the review: bank e2e specs, mocked and real API, own stack | 0 (108 passed) |

## Where the review layers ran

All three ran on 2026-12-28 over a16ac7b3. No GRAVE, one MAJOR: on the day the clocks go back, a row aged 24 to 25 hours
read "hace 0 días". Every patch is applied: that one, with the sweep now run over both clock changes and refusing a zero
count; the accepted table/card difference, written in `pwa/DESIGN.md`; the 30-day month in the port's docblock; the mocked
bank fixtures typed from the generated contract; the known local e2e red named in DW-80; the discarded eviction setting
beside the one it does not replace; and the PR body's list, row and evidence. Dismissed: a wrapped strip line that ends in an
arrow, which is `aria-hidden` over numbered steps. No layer has read the fixes.
