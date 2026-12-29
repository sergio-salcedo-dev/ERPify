# Spec — security notices that can be missed

Status: in-review

## Intent

Close the ways a security notice of `Iam` is lost, delayed or raised to nobody, which
`PRODUCTION_SECURITY_CHECKLIST.md` §7 recorded after the two-step verification epic, with the smallest change for each.
The owner's rule stands: an owed notice is retried, never dropped.

## Decisions

Decided by the director under the owner's delegation, 2026-12-29. The record, with what was discarded, is
`docs/adr/two-step-verification.md` D11.

1. **One alarm for every notice that has reached nobody for a day**: the administrators' alerts, the owners' sign-in
   notices and the owners' second-step notices. An hourly tick writes one `error` line for all those due to be reported
   and marks them all; each is reported again when its age doubles.
2. **The owner's sign-in notice is owed by the lockout counted** (`lockout_notified_seq`), and is worded in the past tense,
   with when the latest lockout was, once the lock is over.
3. **A second-step lock has an ordinal** (`second_step_lock_seq`).
4. **The administrators' alert waits 0, 1, 2, 4, 8, 16 hours, then a day**, and starts again after two quiet days. Bound:
   five alerts in any 24 hours for each locked person and organization, so 5·N·(N−1) mails when all N administrators are
   locked. Six alerts, about 31 hours, bring a run to its slowest, and one lockout every 47 hours keeps it there.
5. **A lockout joins the alert that person and organization are still owed**, and a delivery discharges only the number it
   told.
6. **A notice to an owner that fails is put off** as the administrators' alerts are, for both sweeps.
7. **An instant that is not known is not printed**, in either mail.
8. **The console reset records no name.** Written in §7, with nothing built.

## Acceptance criteria and evidence

| AC | Evidence |
|----|----------|
| An overdue notice is reported at a day, then each time its age doubles; an old one already reported does not hide a new one; a backlog is one line; a report dated in the future counts as none | `ReportOverdueNoticesHandlerTest` |
| The alarm is scheduled and reads the three rows a notice is owed from | `IdentityMaintenanceScheduleTest`, `DbalOverdueNoticeDirectoryTest` |
| A failing notice to an owner waits longer each time and is never dropped | `UserLockoutNoticeTest::aNoticeThatFailsIsPutOffForLongerEachTimeAndNeverDropped`, `NotifySecondStepNoticesTest::aFailedSendPutsTheOwnersNoticesOffForLongerEachTime` |
| An outage of days under an attack is one mail; a lockout added while the mail is in flight is not discharged unsaid | `AlertAdministratorsOfLockoutsTest::whileAnAlertReachesNobodyTheNextLockoutsAreAddedToIt`, `DeliverOwedAdministratorAlertsTest::lockoutsFoldedInWhileTheMailIsInFlightAreNotDischargedUnsaid`, `OwedAdministratorAlertFunctionalTest::testARowIsReadAgainAsItStandsBeforeItIsChanged` |
| A lasting attack is alerted at hours 0, 1, 3, 7, 15, 31 and 55, across processes | `UserLockoutAlertTest::aLastingAttackIsAlertedAtAWaitThatDoubles`, `PrivilegedLockoutAlertFunctionalTest::testTheWaitOfALastingAttackOutlivesTheTick`, `LockoutAlertPaceTest` |
| A lockout that lapsed or was lifted untold is told once, in the past tense, also after a refused send | `NotifyLockedIdentitiesTest`, `UserLockoutNoticeTest`, `DbalUntoldLockoutDirectoryTest` |
| Only an active identity is owed a notice, and what a send came to is written on the row as it stands | `UserLockoutNoticeTest::onlyAnActiveIdentityIsOwedANotice`, `NotifyLockedIdentitiesTest::theOutcomeIsWrittenOnTheRowReadAgainUnderItsLock` |
| Two second-step locks in one second are two | `NotifySecondStepLiftedLockNoticesTest`, `DbalSecondStepNoticeDirectoryTest` |
| The backfill leaves owed only the owner of a lock in force that nobody told them of | `ToldNoticesMigrationFunctionalTest` |
| Every sentence exists in English and Spanish, and every step a mail names can be reached | `IdentityMailsInEachLanguageTest`, `MailNamedStepsGateTest` |

## Verification

| Check | Exit |
|---|---|
| `make php.unit`, whole (9146 tests, 21 skipped), `main` at `2bb311de` merged | 0 |
| `make php.behat`, whole (787 scenarios), same tree | 0 |
| `make -k php.quality.dry-run`, same tree | 2, `composer.check.missing-deps` alone |
| The migration down and up again; `make db.diff` finds no changes; the schema is valid (before that merge, which brings no migration) | 0 |

`composer.check.missing-deps` cannot run in this container (no `apcu`); CI decides. Each new test was seen red by
breaking the production line it guards. The PWA suites were not run: nothing under `pwa/` changes.

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor read `8085fd55`: nothing grave, several major findings. Sixteen
points were applied in one push: the alarm that a stuck row silenced, the owners' notices retried every tick for ever, the
lockouts that piled up as one mail per wait, the bound stated too low, tests that could not fail, an acceptance whose
signal had become normal, and a backfill that no test ran.
