---
title: Close the small open entries of the deferred-work ledger
status: in-review
branch: fix/deferred-small-batch-am3q
---

# Quick spec — small deferred entries, and an E2E shard that ran nothing

## Intent

Close every open ledger entry that is small and decidable, leave the rest with its reason, and fix the PWA E2E shard
that reported success over zero tests (reported by the i18n-2 implementer, added to this batch by the orchestrator).

## Triage

| Entry | Verdict |
|-------|---------|
| DW-79 | Fixed here |
| E2E shard 2/2 runs zero tests | Fixed here; it had no ledger entry |
| Three E2E cases that passed only on retry | Fixed here: one was the test, two are product races |
| DW-7 | Stays open: `BankAccount.alias` is still the only nullable `#[PersonalData]` field of an audited entity |
| DW-14 | Stays open: `event_store` has no erasure flag and no person aggregate is event-sourced |
| DW-49 | Stays open: no deployment, so no real row count to measure against |
| DW-78 | Was closed as "does not recur", and it had recurred. Cause established, fixed on `main` by #1390; the entry is corrected here |
| DW-20, 37, 41, 43, 50, 70, 71, 75, 77 | Already closed. The code behind 41, 43, 70, 75 and 77 was found in the tree; the rest rest on their recorded resolutions |

## Decisions

- **Move `Caller`, do not write a second collaborator.** `Iam/Preferences` already held the exact class. Discarded: a
  method on `ActorContext`, because the refusal is a Symfony security exception and `Domain/` may not import it.
- **`Shared/Access/Infrastructure`.** It answers who acts, not what is audited. Discarded: `Shared/Audit`, which only
  owns the seam it reads.
- **No gate against a tenth copy.** The class is now in the shared kernel where the next controller looks; a textual gate
  over one `if` would refuse a spelling and not the behaviour.
- **Keep two shards and make them split.** Measured on four green runs of `main`: shard 1 took 361 to 463 s, of which
  216 to 320 s were tests; shard 2 took 129 to 157 s and ran nothing. The second stack is already paid for, so dividing the
  tests saves wall clock at almost no extra cost. Discarded: a single shard, which saves about 140 s of runner time and leaves
  the longest job as it is.
- **Separate Playwright runs, in a script.** Playwright shards only projects nothing depends on. Discarded: dropping the
  dependency (the wall would run beside other specs) and a `teardown` project (it runs whole in every shard).
- **The unsharded run keeps the dependency**, so local `make pwa.test.e2e` and the burn-in are unchanged.
- **The empty-run guard is a reporter**, because Playwright counts tests before dividing them. It acts only on
  an empty shard that would otherwise pass, so a failed setup keeps its own error and `--only-changed` still works.
- **Filters run unsharded.** A path, `--grep` or `--last-failed` leaves one of the shard's runs empty, so the script
  documents them as unsupported.
- **DW-78 gets no retry and no other port.** The CI overlay already publishes on 127.0.0.1, which the runner's listener
  does not hold. The retry now prints the host's listeners, which is what the four logs lacked.

- **The filter bars commit only what the box still shows.** The race is in all four that debounce (banks, bank accounts,
  users, audit), so all four are fixed. Discarded: changing `useDebouncedValue`, which cannot know that a box was cleared.
- **A silent refresh no longer blocks prev and next.** The request token already discards the refresh once a navigation
  starts. The block stays for a load that replaces the rows, where a second click would race the first.

## Acceptance criteria and tests

| # | Criterion | Test |
|---|-----------|------|
| 1 | A signed-in user is named by their id; anonymous, system and API key are refused | `CallerTest` |
| 2 | A caller who is not a user is refused on the erase route | `EraseDocumentControllerTest` |
| 3 | The credential-proof gate still sees spend, verify and order | `make php.lint.credential-proof`, eight mutations, all red |
| 4 | The shards add up to the suite, with no repeat and none empty, for 2 and 3 shards | `e2e-shard.test.ts`, over Playwright's own listing |
| 5 | The wall runs once, alone and last | `e2e-shard.test.ts` |
| 6 | A shard that selects no test fails, and no other verdict changes | `refuse-empty-run.test.ts`, and a real run |
| 7 | A failure in a real-API spec that may not run twice is never reported as a pass | `retries: 0` in both specs; `e2e-shard.test.ts` refuses a spec that reads its retry; measured on a scratch suite, test body and `beforeAll` |
| 8 | Reset is not undone by a typed value whose debounce has just elapsed | The four filter bars' debounce tests, red before |
| 9 | Prev and next answer during a silent refresh, and its late result is discarded | `useResourceListInteractions.test.tsx`, red before |
| 10 | Both runs' exit codes count and both blob reports survive a merge | Measured on a seven-test scratch suite; CI on the real one |

## Verification

See the pull request body for the checks and their exit codes.

## Where the review layers ran

All three on 2026-12-25, at 3c82d24b: Blind Hunter, Edge Case Hunter and Acceptance Auditor. No GRAVE, two MAJOR (DW-78
wrongly closed; two real-API specs that failed, skipped the retry and were reported as passing). Every patch is applied. The
fixes for the three retried E2E cases came after those reviews, so no layer has read them.
