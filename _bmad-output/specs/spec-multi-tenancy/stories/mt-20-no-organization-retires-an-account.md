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
leaves for good: the removal. A compromised account: the suspension here, and the person's own password change for
the rest. No act stops an account everywhere, the operator's included: §7, and the owner's to decide. Keeping
the name in the trail: both keep it as far as each says.

## Acceptance criteria and their tests

| Criterion | Test |
| --- | --- |
| A cannot retire Q and suspends them; B invites Q, who accepts with their password, works in B and is still suspended in A | `AcceptWithAnExistingAccountFunctionalTest::whomOneOrganizationStoppedWorksInTheOneThatInvitesThem` |
| `DEACTIVATED` is 422 like any unknown value | `users/status.feature`, `UserPatchStatusFunctionalTest` |
| the console offers the one act the status admits, and the dialog says it is this organization's alone | `userStatusControl.test.tsx` |
| whoever was retired is suspended where they worked, with their account in service; up, down and up again; a later write of the value is refused | `RetiredAccountsMigrationFunctionalTest` |
| an old event of it is still read | `RetiredPersonEventFunctionalTest`, a row read through the event store |
| an administrator demoted between the route and the act erases, unlocks and resets nobody, and is told only that | `AdministratorsOfTwoOrganizationsRaceFunctionalTest`, one case for each; `FulfilIdentityErasureTest`, `UnlockUserAccountTest`, `ResetSecondFactorTest` |
| the locks: address, organization, invitation, identity; the reset takes the organization first | `ErasureLockOrderTest`; `ResetSecondFactorTest::theOrganizationThenTheIdentityThenTheFactorThenTheSessionsAreLocked` |
| somebody of no organization gets the same 401 for the right password and a wrong one | `LoginPreIdentityOpacityFunctionalTest`, `SuspendedMemberLoginRefusalListenerTest` |
| the erasure from the console gives up in time and changes nothing | `UserEraseFunctionalTest`, `UserEraseControllerTest` |
| nobody can be retired while the migration runs | `RetiredAccountsMigrationFunctionalTest::nobodyCanBeRetiredWhileItRuns` |
| a mailbox that spends the turn does not keep the other administrators from hearing | `DeliverOwedAdministratorAlertsTest::aMailboxThatSpendsTheTurnDoesNotKeepTheOthersFromHearing`, three orders |
| an alert that cannot be given its organizations stops none that has one | `DeliverOwedAdministratorAlertsTest::anAlertThatCannotBeGivenItsOrganizationsDoesNotKeepTheNamedOnesFromBeingDelivered` |
| the dialog of the status does what it asked, whatever becomes of the person | `userStatusControl.test.tsx` |
| the operator's console is asked nothing | `AccountActPolicyTest` |
| the mail of a lock of somebody who administers two organizations points to a row each of them has | `OwedAdministratorAlertFunctionalTest::testALockOfAPersonOfTwoOrganizationsIsToldInEach`, the mail tests in both languages |
| an organization that owes more than a tick reads does not put off the one alert of another, due later | `OwedAdministratorAlertFunctionalTest::testAnOrganizationThatOwesManyDoesNotHoldBackAnothersOne` |
| one whose mail takes 8 seconds each leaves another its turn, whichever goes first | `DeliverOwedAdministratorAlertsTest`, four orders |

## Which acts do not ask again who administers

Inviting without `ADMIN`, sending again and withdrawing an invitation: an invitation without `ADMIN` does let
somebody in with the roles it carries, but the caller could give those a moment earlier, whoever joins is in the register, and any administrator
withdraws it or removes them; done a moment later than the demotion they are worth what they were a moment earlier. Inviting with `ADMIN`, the
roles, the status and the removal already asked. The avatar is one's own. Giving an account to an organization is the operator's. The erasure of a
document is another context's and is not of this story.

## Verification

| Check | Exit | Result |
| --- | --- | --- |
| `make php.unit`, whole | 2 | 9540 tests, 21 skipped, one red: `AuditTimelinePlanFunctionalTest`, "a rare action", which asks the planner which index it takes. It is green three times out of three alone and in the whole run before, and nothing here touches it |
| `make php.behat`, whole | 0 | 799 scenarios; the erasure costs 5 queries more, written in its budget |
| `make -k php.quality.dry-run` | 2 | only `composer.check.missing-deps`, which this machine fails for its missing `apcu`; no new package under `api/src`; CI is the arbiter |
| `make sf.openapi`, `make pwa.contract`, `make php.lint.openapi`, `make pwa.contract.dry-run` | 0 | both artifacts committed |
| PWA `vitest run`, `lint`, `lint:graph`, `typecheck`, `format` | 0 | |
| The migration up, down and up over a retired person | 0 | suspended, account in service; the refused value errors |
| `make db.diff` | 2 | "No changes detected", which that target answers as an error; `doctrine:schema:validate` in sync |

Seen red first, in the review's round too: the sign-in of somebody of no organization (500 against 401), the erasure that waits (204), the alert no other
administrator heard of, the split that stops the rest, the retirement during the migration, the reset with its locks swapped, and the dialog that changes
under the person. Before it: the acceptance test of P1 (the retirement answered 200) and the test of the alerts that wait for another organization's. With the lock
taken out, the three races are red; with the time of a turn taken out, the four orders of the slow organization are.

## Where the review layers ran

The three layers read PR #1492 at `7ee5431e`. No GRAVE. Their findings came as one list, which does not say which layer found which. All were
applied there; the second half of the second one was argued against, in ADR two-step D12.

1. **Major: the sign-in of somebody of no organization told a right password (500) from a wrong one (401)**, and the migration makes more of them.
2. **Major: the administrators of an alert were told always in the same order**, so a slow mailbox kept the later ones from hearing.
3. **Major: the erasure from the console held the organization's row with no limit of time.** It has the removal's.
4. The migration locks the accounts first: somebody retired between its statements would have been let in. 5. No act stops an account everywhere, and
the record said one did. 6. The mail of a reset had the same absence signal as those of a lock. 7. One alert that could not be given its
organizations stopped all. 8. The dialog of the status could end up doing the opposite of what it said. 9. The order of the locks of the reset was
not pinned. 10. Records that were not true, two cells of the matrix among them. 11. This section.
12. From Sonar, on the same head: the complexity of the sweep of the alerts.
