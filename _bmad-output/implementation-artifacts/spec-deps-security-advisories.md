---
title: 'Security advisories: two fixes, and a check that sees the next one'
type: 'fix'
created: '2026-12-30'
status: 'in-review'
---

# Security advisories: two fixes, and a check that sees the next one

## Intent

Clear the three advisories open on 2026-12-30, find out what of them reached us, and make CI notice the next one: it was
green over two of them for two days. Close the open Sonar findings that are defects.

## What was found

| Advisory | Reached us? |
|---|---|
| GHSA-gqww-hx7q-rvqm, `egulias/email-validator` 4.0.5: CRLF in a quoted local part, a comment or a domain literal | No, twice over. Every address a person types is checked in Symfony's strict mode, which refuses each of those forms because they raise a warning. `Mime\Address` 8.2.2 refuses a control character before it asks the library |
| GHSA-8fc8-4g95-gg3h, same package: quadratic CPU | Partly. `POST /forgot-password` is anonymous, had no length rule and admits a body of 1 MB. The quadratic shape was not reproduced in our image, but a body of that size cost up to 3.0 s of CPU on 4.0.5 and 1.2 s on 4.0.7 |
| GHSA-p9q2-3w37-w9wr, `minimatch` 11.0.13: superlinear compile | No. Lint tools, the `shadcn` CLI and Sentry's build plugin, over patterns this repository writes |

Found on the way, all on `main`:

- The strict mode, on both versions, admits NUL, U+2028 and U+2029, and PostgreSQL's client cuts a value at NUL. So
  `alice@erpify.test\0x` with alice's password signed alice in, and each spelling had a login-throttle bucket of its own.
- **Anybody could lock a known account out without spending its throttle.** Symfony refuses an identifier over 4 096
  characters before the throttle is asked; the failure handler then read the address from the body, and trimming named the
  account. Ten requests with `alice@erpify.test` and 4 100 spaces locked her. Only the limit per IP was spent.
- The API's redaction did not redact a cursor key with a very long run of brackets: the pattern exhausted the engine's
  stack, and "no answer" was read as "not sensitive". The value reached the logs in clear.

## Decisions

1. **`egulias/email-validator` 4.0.7 and `minimatch` 11.0.25, inside the cooldown.** Seven days are for releases nobody has
   asked for; a fix does not wait. `minimatch` goes to the first fixed release, not the newest: fewer hours-old releases.
   It moves `brace-expansion` and `@isaacs/nonrecursive-glob-match`, its own minimums. The four `overrides` take the fixed
   version as their floor.
2. **`Email` refuses a line break or a control character.** It is the one door to the unique column and to every lookup.
   Discarded: refusing quoted local parts there as well; they are distinct mailboxes and the boundary refuses them already.
   **A stored address is read through `Email::stored()`**, which canonicalises and does not judge: a person whose address
   holds a character refused today must still be erasable. The five reads that lock or compare a stored address use it, and
   so does `ReauthenticateDevice`, whose identifier is a stored one. Signing in with such an address stays refused.
3. **At the boundary the rules run in sequence: length, characters, grammar.** The length then bounds what the parser
   reads. Discarded: adding `Length` beside `Email`, since Symfony runs both.
4. **`make deps.audit` asks Packagist and the npm registry.** `symfony security:check` reads
   FriendsOfPHP/security-advisories, which had no entry for the package. OSV was discarded for the same reason: it answered
   "not found" for the injection one. Trivy, which already reads the npm lock, was not tried on these two; it filters
   to fixable HIGH and CRITICAL, so the `minimatch` one is outside what it reports.
5. **Outside `CI Status`: on a change of either lock, and daily with an issue.** In the static job, an overnight advisory
   turned every pull request red, whoever caused it. The cost: a merge that touches no lock is not stopped. Daily rather
   than weekly, because it takes seconds.
6. **What fails.** Composer: everything. npm: everything with a fix in range, and HIGH or CRITICAL always. With `high`
   alone, the `minimatch` one would have passed; with `moderate` alone, the 23 of November, none with a fix in range, would
   have held every lock change red.
   A fix in range is one npm offers for the vulnerable package itself: it sometimes offers to move the package that asks
   for it, backwards included. Composer's malware list fails too: it arrives under `filter`, with no advisory.
7. **No answer is exit 2 and "NO VERDICT"**, after three attempts of 90 seconds at most. npm exits 1 for both, so the JSON
   is read; the exit code only says that a client failed and named nothing, which is no verdict either. A day without an
   answer comments on the open issue and leaves its body, so it cannot hide a finding.
8. **The cursor-key pattern is anchored after the key's name**, in the PWA and in its API mirror. Same language over 400 000
   random keys on each side.
   A key the engine cannot answer for is redacted.
9. **The failed-attempt counter counts the identifier the throttle was charged for**, which the throttle leaves on the
   request, and not one read again from the body. Discarded: a length bound in `Email::from()`. It repeats the framework's
   number in a second place, and leaves open whatever else may fail before the throttle.
10. **`DocumentPreviewView` keeps `role="status"`** against Sonar's S6819: the region holds a paragraph and a button, which
   `<output>` may not contain, and the repository's rule restricts `<output>`, not the role.

## Acceptance criteria and their tests

| Criterion | Test |
|---|---|
| CRLF, folded or not, NUL and the Unicode line ends are refused by our own type | `EmailTest::testRefusesACharacterThatEndsALineOrPrintsNothing` |
| Both payloads refuse them, a quoted local part, a comment and a literal; an oversized value never meets the parser | `EmailPayloadTest`, `SendInvitationTest`, `password_reset.feature` |
| No address with a line break becomes a sender or a recipient, whatever the library admits | `RedactingMailerTest::anAddressHoldingALineBreakIsRefusedBeforeItIsParsed` |
| Text after a NUL does not sign anybody in | `login.feature` |
| A key of 200 000 brackets is read in linear time | `redaction.test.ts` |
| An address stored with a character refused today is still erased | `EraseSubjectInvitationsTest`, `EmailTest` |
| Two spellings of one mailbox cannot have two budgets | `RecoveryBudgetKeyTest` |
| An attempt the throttle never saw counts nothing; an over-long password counts one | `ProblemDetailsAuthenticationFailureHandlerTest`, `login.feature` |
| A cursor under 200 000 or 2 000 000 brackets is redacted | `RequestUriRedactionTest` |
| What the audit concludes from each answer, a hanging client and a hostile title included | `DependencyAuditGateTest` |
| The audit is red on the locks of `main`, green on these, and neither without network | run by hand, below |

## Verification

| Check | Exit |
|---|---|
| `make deps.audit` on this branch | 0 |
| The same script on the lock files of `main` | 1: the two `email-validator` advisories and the `minimatch` one |
| The same script with no route to the registries | 2, "NO VERDICT", both clients |
| `make php.unit` (@@UNIT@@ tests, 21 skipped) | 0 |
| `make php.behat` (@@BEHAT@@ scenarios) | 0 |
| `make -k php.quality.dry-run` | 2: only `composer.check.missing-deps`, which needs `apcu`, absent in this image |
| `npx vitest run` (4 474 passed, 1 skipped) | 0 |
| `npm run lint`, `lint:graph`, `typecheck`, `format`, `contract:check` | 0 each |
| `make shell.lint`, `make secrets.scan.diff` | 0 each |

Red first. In the first round 16 unit cases and two scenarios failed before the change, the login one with a 204. In the
review's fixes, 10 of the 26 cases of `DependencyAuditGateTest` failed on the script as it was, and six unit cases and one
scenario on the application. Reading a key of brackets took the browser's pattern 1.4 s at 50 000 characters and 5.8 s at
100 000; it takes under 2 ms. The issue-writing step was run against a stub of `gh`: it creates, stays silent, edits with a
comment, and only comments on a day without an answer. It has not run on GitHub.

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor ran on the pull request at `8a4fb1e9`. They returned one GRAVE (a
package on Composer's malware list passed the audit), two MAJOR (the lockout above; an exact pin with an npm fix passed) and
minor ones. All were applied in the same pull request.
