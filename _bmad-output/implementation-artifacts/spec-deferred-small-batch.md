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
| DW-7 | Stays open: `BankAccount.alias` is still the only nullable `#[PersonalData]` field of an audited entity |
| DW-14 | Stays open: `event_store` has no erasure flag and no person aggregate is event-sourced |
| DW-49 | Stays open: no deployment, so no real row count to measure against |
| DW-20, 37, 41, 43, 50, 70, 71, 75, 77, 78 | Already closed. The code behind 41, 43, 70, 75 and 77 was found in the tree; the rest rest on their recorded resolutions |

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
- **The empty-run guard is a reporter**, because Playwright counts tests before dividing them. It covers any future cause.

## Acceptance criteria and tests

| # | Criterion | Test |
|---|-----------|------|
| 1 | A signed-in user is named by their id; anonymous, system and API key are refused | `CallerTest` |
| 2 | A caller who is not a user is refused on the erase route | `EraseDocumentControllerTest` |
| 3 | The credential-proof gate still sees spend, verify and order | `make php.lint.credential-proof`, seven mutations, all red |
| 4 | The shards add up to the suite, with no repeat and none empty, for 2 and 3 shards | `e2e-shard.test.ts`, over Playwright's own listing |
| 5 | The wall runs once, alone and last | `e2e-shard.test.ts` |
| 6 | A run that selects no test fails | `refuse-empty-run.test.ts`, and a real run |
| 7 | Both runs' exit codes count and both blob reports survive a merge | Measured on a seven-test scratch suite; CI on the real one |

## Verification

See the pull request body for the checks and their exit codes.

## Where the review layers ran

Pending.
