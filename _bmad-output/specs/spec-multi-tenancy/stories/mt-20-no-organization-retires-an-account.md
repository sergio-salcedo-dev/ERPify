---
title: 'mt-20: No organization retires an account'
type: 'bugfix'
created: '2026-12-30'
status: 'in-review'
baseline_commit: 'c03f5b58'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/docs/adr/identity-invitation-lifecycle.md'
  - '{project-root}/docs/adr/two-step-verification.md'
---

## Intent

**Problem:** the pass over the whole epic about people found that an administrator could retire the account of somebody who worked only
for them, and so keep them out of every organization that invited them later (P1). Beside it: three acts on a whole account never asked
again whether whoever acts still administers (P3); the alert of a lock sent its reader to a row that is not there (P4); one organization
could put off the alerts of another (P5); and what the absence of a lock tells was not written down (P2).

**Approach:** an organization suspends its own membership or removes the person from itself, and nothing else. The state leaves the code whole.
The reasons and what was discarded are in the ADRs (D3a; D12); what stays open is in `PRODUCTION_SECURITY_CHECKLIST.md` §7.

**What the act was used for, and what does it now:** shutting somebody out at once, with their sessions ended: the suspension. Somebody who
leaves for good: the removal. A compromised account: the suspension here, the password change or the operator for the rest. Keeping
the name in the trail: both keep it as far as each says.

## Acceptance criteria and their tests

| Criterion | Test |
| --- | --- |
| A cannot retire Q and suspends them; B invites Q, who accepts with their password, works in B and is still suspended in A | `AcceptWithAnExistingAccountFunctionalTest::whomOneOrganizationStoppedWorksInTheOneThatInvitesThem` |
| `DEACTIVATED` is 422 like any unknown value | `users/status.feature`, `UserPatchStatusFunctionalTest` |
| the console offers the one act the status admits, and the dialog says it is this organization's alone | `userStatusControl.test.tsx` |
| whoever was retired is suspended where they worked, with their account in service; up, down and up again; a later write of the value is refused | `RetiredAccountsMigrationFunctionalTest` |
| an old event of it is still read | `UserDeactivatedTest` and the event catalogue gate |
| an administrator demoted between the route and the act erases, unlocks and resets nobody, and is told only that | `AdministratorsOfTwoOrganizationsRaceFunctionalTest`, one case for each; `FulfilIdentityErasureTest`, `UnlockUserAccountTest`, `ResetSecondFactorTest` |
| the locks: address, organization, invitation, identity | `ErasureLockOrderTest` |
| the operator's console is asked nothing | `AccountActPolicyTest` |
| the mail of a lock of somebody who administers two organizations points to a row each of them has | `OwedAdministratorAlertFunctionalTest::testALockOfAPersonOfTwoOrganizationsIsToldInEach`, the mail tests in both languages |
| an organization that owes more than a tick reads does not put off the one alert of another, due later | `OwedAdministratorAlertFunctionalTest::testAnOrganizationThatOwesManyDoesNotHoldBackAnothersOne` |
| one whose mail takes 8 seconds each leaves another its turn, whichever goes first | `DeliverOwedAdministratorAlertsTest`, four orders |

## Which acts do not ask again who administers

Inviting without `ADMIN`, sending again and withdrawing an invitation: they hand out no authority over anybody, the register shows them, and any
administrator undoes them; done a moment later than the demotion they are worth what they were a moment earlier. Inviting with `ADMIN`, the
roles, the status and the removal already asked. The avatar is one's own. Giving an account to an organization is the operator's. The erasure of a
document is another context's and is not of this story.

## Verification

| Check | Exit | Result |
| --- | --- | --- |
| `make php.unit`, whole | 0 | 9525 tests, 21 skipped |
| `make php.behat`, whole | 0 | 799 scenarios; the erasure costs 3 queries more, written in its budget |
| `make -k php.quality`, `make -k php.quality.dry-run` | 2 | only `composer.check.missing-deps`, which this machine fails for its missing `apcu`; no new package under `api/src`; CI is the arbiter. A comment one line too long was corrected afterwards, and `php.cs.dry-run` and `php.cs-fixer.dry-run` run again: 0 |
| `make sf.openapi`, `make pwa.contract`, `make php.lint.openapi`, `make pwa.contract.dry-run` | 0 | both artifacts committed |
| PWA `vitest run`, `lint`, `lint:graph`, `typecheck`, `format` | 0 | |
| The migration up, down and up over a retired person | 0 | suspended, account in service; the refused value errors |
| `make db.diff` | 2 | "No changes detected", which that target answers as an error; `doctrine:schema:validate` in sync |

Seen red first: the acceptance test of P1 (the retirement answered 200) and the test of the alerts that wait for another organization's. With the lock
taken out, the three races are red; with the time of a turn taken out, the four orders of the slow organization are.

## Where the review layers ran

Pending.
