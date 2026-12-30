---
title: 'mt-14: Removing a person from one organization'
type: 'feature'
created: '2026-12-29'
status: 'in-review'
baseline_commit: '0f5137bd'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/story-plan.md'
  - '{project-root}/docs/adr/tenancy-model.md'
  - '{project-root}/docs/adr/audit-activity-log.md'
---

## Intent

An administrator takes somebody out of their organization. The organization erases only its own data. The account goes
when no organization has the person any more (the owner's answer to OQ-6).

## Decisions

Of the director under the owner's delegation, 2026-12-29, except where it says the owner's. The record is ADR
`tenancy-model.md` D22.

1. `POST /backoffice/users/{id}/remove`, under `users.erase`, with the caller's password and code. One use case,
   `RemoveFromOrganization`, and one transaction.
2. With another organization: this one's rows alone (`LeaveOrganization`). Without: `FulfilIdentityErasure`, inside the same
   transaction. A failure half way undoes both, so nothing has to be resumed. Discarded: a second transaction or a queue.
3. Whoever administers this organization is refused until somebody takes the role from them. Discarded: a second guard of the
   last administrator. That they administer another one is no obstacle and is not said.
4. Nobody removes themselves (409). **Pending the owner.**
5. Every pass takes the organization it reaches. An organization's evidence counts its own rows; an operator's counts all.
6. The re-sweep may be of one organization (`identity_erasure_resweep.organization_id`).
7. A second control finds living people an organization names and does not have; `identity:membership:remove` repairs them, and
   does the removals that are too large for a request. It reads both axes of the trail and the overdue re-sweeps, and not the event
   log.
8. Realtime ends with the sessions; a stream already open lasts 15 minutes at most, as after a suspension.
9. `api/.audit-resource-types` is untouched: a removal files its entry with no resource, and no other entry of it uses a kind of
   resource that was not classified already. The rows it renames are those of the person kinds, which that registry gives it.
10. A re-sweep holds the person only when it found something to rewrite, 5 s at most for the lock.
11. Export places are already one count for each organization (`DbalAuditTimelineSnapshots`, mt-9), so nothing was needed.

**The dialog says the rule and not the case**: "If they work in no other organization, their account is erased and cannot be
recovered." The answer is 204 with no body in both.

**The organization's trail tells it afterwards**, by the entry of an erased subject. It is in the checklist, section 7,
accepted by nobody yet.

### Another organization's pending invitation

It is to an address and names nobody (mt-12), so it neither keeps the account nor goes with it: it survives, and whoever has the
address may still accept it and gets a new account with a new id. This organization's own pending invitation to that address goes in
the act, and never in the re-sweep, which would take one sent afterwards. The scope follows the organization the act is for, so the
operator's `identity:membership:remove` spares the others too; only his erasure of the person ends them all.

A pending row of the register is nobody to remove: 404, and the page does not offer it.

## How long it holds the organization's row

Measured on the real use case, among 400,000 audit rows and 300,000 events of others, with four CPUs shared:

| Rows of the person (trail, events) | Stays elsewhere | Account erased |
| --- | --- | --- |
| 1,000 and 1,000 | 0.35 s | 0.39 s |
| 10,000 and 10,000 | 1.8 s | 2.5 s |
| 50,000 and 50,000 | 10.9 s | 12.4 s |
| 200,000 and 100,000 | 21.0 s | 30.2 s |

From a request: 5 s of waiting for a lock, 10 s for a statement and 20 s for the whole act. Then 503 `removal-timed-out`, which says that nothing was
changed, to try again, and to ask the operator if it repeats. The command has no limit.

## Acceptance and what goes red without it

| Clause | Test |
| --- | --- |
| this organization stops naming them; the other's rows, roles, sessions and the sign-in stay byte for byte | `RemoveFromOrganizationFunctionalTest::theirRowsHereStopNamingThemAndTheRestStaysAsItWas` |
| each organization reads its own counts | `theEvidenceOfTheOrganizationCountsItsOwnRowsAlone`, `theCountsOfAnErasedAccountLeaveOutTheRowsOfAnotherOrganization` |
| no organization left: the account's erasure, once, in the act | `whoIsLeftInNoOrganizationLosesTheAccountInTheSameAct` |
| a failure half way leaves nothing done | `aRemovalThatRunsOutOfTimeChangesNothingAndSaysWhatToDo` |
| the answer does not say which it was | `theAnswerIsTheSameWhetherOrNotTheAccountWent` |
| a failure after the writes undoes them, in both ends | `RemoveFromOrganizationFunctionalTest`, four cases |
| the whole act has its time, however many statements it is | `aRemovalWhoseStatementsAddUpToMoreThanItHasChangesNothing`, `DbalTimeBoundTransactionTest` |
| nothing is committed once that time is over | `DbalTimeBoundTransactionTest::nothingIsCommittedOnceTheTimeIsOver` |
| somebody of another organization is not waited for, and an ex-administrator is told only that | `somebodyOfAnotherOrganizationIsAnAbsentOneAtOnce`, `whoeverNoLongerAdministersLearnsNothingOfAnId` |
| a late row somebody holds does not stop the tick | `aLateRowSomebodyHoldsDoesNotStopTheSweepOfTheNext` |
| an alert in flight about somebody who leaves is in nobody's trail | `whoLeavesWhileTheirMailIsInFlightIsWrittenAboutToNobody` |
| rows of another organization are not held | `theirRowsOfAnotherOrganizationAreNotHeld` |
| an organization that holds nothing of the person is told so, and nothing is recorded | `theCommandRefusesAPersonTheOrganizationHoldsNothingOf` |
| a re-sweep that finds nothing waits for nobody; one that finds rows spares who is admitted back | `aSweepThatFindsNothingWaitsForNobody`, `whoIsAdmittedBackWhileTheirRowsAreSweptKeepsThem` |
| the screen does not say that it failed when it does not know | `irreversibleUserActs.test.tsx` |
| somebody of another organization is an absent one | `nobodyOfThisOrganizationIsAnAbsentOne`, `TenantIsolationHarnessTest` over `backoffice_user_remove` |
| an administrator here is refused, one of elsewhere is not | `anAdministratorHereIsRefusedAndOneOfAnotherOrganizationIsNot` |
| another organization's pending invitation survives the account and lets in a new one; this one's goes | `anInvitationThatWaitsElsewhereOutlivesTheAccountAndLetsSomebodyNewIn`, `anInvitationThatWaitsHereGoesWithThem`, `whoIsOnlyInvitedThereAgainIsSweptAndKeepsTheInvitation` |
| a pending row is nobody to remove, and the page does not offer it | `aPendingRowOfTheRegisterIsNobodyToRemove`, `userRemoveControl.test.tsx` |
| an accepted invitation of another organization goes and is not counted here | `EraseSubjectInvitationsTest`, `theCountsOfAnErasedAccountLeaveOutTheRowsOfAnotherOrganization` |
| an identity that never had a credential is not reported | `anIdentityThatNeverHadACredentialIsNoStray` |
| the operator hears a refusal under `--quiet` | `theCommandSaysWhyItRefusedUnderQuiet` |
| concurrency: removals, grant, sign-in, switch, erasure, promotion, acceptance elsewhere, invitation as administrator | `RemovalRacesFunctionalTest`, two processes; two administrators against each other in `AdministratorsOfTwoOrganizationsRaceFunctionalTest` |
| the re-sweep takes a late row here and none elsewhere, and forgets who is back | `WhatARemovalLeavesBehindFunctionalTest` |
| the reconciler reads by organization; both are clean after a removal | `aRowLeftBehindIsReportedUnderItsOrganizationAndTheCommandRepairsIt`, `ReconcilePeopleOfOrganizationsTest` |
| credential proof | `CredentialProofGateTest`, `UserRemoveControllerTest`, `SecondStepCredentialFlowsFunctionalTest` |
| the screen: the rule in both languages, no trigger on oneself, the keyboard | `userRemoveControl.test.tsx`, `users-remove-real-api.spec.ts` |

## Verification

**Mutations shown red**, one at a time, over the functional suites named above:

- the reach of one organization taken out of each pass: actor, resource, events, sessions, invitations, memberships, owed alerts, documents;
- the person not locked, the administration not locked, "elsewhere" asked before the locks, the address not held, or held after the organization;
- an administrator not refused, the membership here not asked, oneself not refused;
- the account kept when this was the last organization; the evidence counting every row; a timeout answered as a failure;
- no re-sweep for whoever left, one that reaches every organization, one that runs in none, one that ignores a return;
- the second control finding nobody, or finding the members;
- the password not asked, its budget not spent.

`theAddressIsHeldBeforeTheOrganizationAndThePerson` is the one that fails when the order changes: inviting an administrator takes the
address and then the organization, so a removal that took them the other way round would deadlock with it.

**The migration** went down and up on the development database of the branch's own stack, and `make db.diff` finds nothing after it. Its `down()`
refuses while a re-sweep of one organization waits.

**The page was driven in a browser**, over the real API of the own stack: `users-remove-real-api.spec.ts` with the keyboard alone, and the
erasure's own specification, whose control now shares its body with this one.

## Where the review layers ran

On pull request #1489, over `ac38dc40`: the Blind Hunter, the Edge Case Hunter, the Acceptance Auditor and the adversarial pass.
None found a GRAVE. What they found is applied on the same pull request.

What changed after `main` was merged had a second hostile read, over `5e65a63f`: nothing grave or major and six minor findings, applied there too.
