# Spec — security notices that can be missed

Status: in-review

## Intent

Close the ways a security notice of `Iam` is lost, delayed or raised to nobody, which
`PRODUCTION_SECURITY_CHECKLIST.md` §7 recorded after the two-step verification epic, with the smallest change for each.
The owner's rule stands: an owed notice is retried, never dropped.

## Decisions

1. **An alert owed to administrators for a day raises one `error` line on `observability`**, and again each time its age
   doubles. An hourly tick reads the oldest owed row, which remembers when it was reported. *Discarded:* a line per tick
   or per day (endless, like the retries); a check of the hour with no memory (a worker that was down loses the line); a
   cap on attempts (the owner's rule).
2. **The owner's sign-in notice is owed by the lockout counted**, in a column of its own (`lockout_notified_seq`), and is
   worded in the past tense once the lock is over. *Discarded:* existing columns alone (a lift or the next failed attempt
   clears `locked_until`, so nothing tells a told lockout from an untold one); serving the lock nearest to lapsing first
   (nothing is lost by lapsing any more, and a fixed order lets one hanging mailbox starve the rest).
3. **A second-step lock has an ordinal** (`second_step_lock_seq`). The instants stay: they say whether it is in force and
   whether a lift left it untold.
4. **The administrators' alert waits 0, 1, 2, 4, 8, 16 hours, then a day**, starts again after two quiet days, and its mail
   says how many lockouts it stands for and when the latest was. Bound: five alerts in any 24 hours for each locked person
   and recipient, one a day under an attack that never stops; a lockout behind one decoy is held for an hour. *Discarded:*
   one a day; a shorter fixed wait; a number of alerts a day.
5. **The console reset records no name.** The one column an erasure rewrites for whoever acted holds an identity's id as a
   `user`, so a claimed one would read as proof. Written in §7, with nothing built.

## Acceptance criteria and evidence

| AC | Evidence |
|----|----------|
| An alert nobody received is reported at a day, then each time its age doubles; a backlog is one line; a line that could not be written is tried again | `ReportOverdueAdministratorAlertsHandlerTest` |
| The alarm is scheduled and reads the oldest known row, put off or not | `IdentityMaintenanceScheduleTest`, `OwedAdministratorAlertFunctionalTest::testTheOldestAlertOwedIsReadThoughItIsPutOffAndKeepsThatItWasReported` |
| A lockout that lapsed or was lifted untold is told once, in the past tense | `NotifyLockedIdentitiesTest::aLockThatLapsedBeforeAnySendIsStillToldInThePastTense`, `UserLockoutNoticeTest`, `DbalUntoldLockoutDirectoryTest` |
| Two second-step locks in one second are two | `NotifySecondStepLiftedLockNoticesTest::aLockTrippedInTheSameSecondAsTheOneBeingToldIsToldToo`, `DbalSecondStepNoticeDirectoryTest::testALockTrippedInTheStoredSecondOfTheOneToldIsStillOwed` |
| A lockout behind a decoy is alerted after an hour with its count and instant | `PrivilegedLockoutAlertFunctionalTest::testALockoutBehindADecoyIsAlertedAfterAnHourWithItsCountAndItsInstant` |
| At most five alerts in any 24 hours, one a day under a lasting attack | `LockoutAlertPaceTest` |
| Every sentence exists in English and Spanish | `IdentityMailsInEachLanguageTest` |

## Verification

| Check | Result |
|---|---|
| `make php.unit`, whole (9057 tests, 19 skipped), `main` merged | 0 |
| `make php.behat`, whole (787 scenarios), `main` merged | 0 |
| `make php.stan`, `php.md`, `php.cs-fixer.dry-run`, `php.cs.dry-run`, `php.rector.dry-run`, final tree | 0 |
| `make -k php.quality`, before `main` was merged | 2: a line-length warning, since fixed, and `composer.check.missing-deps` |
| `make -k php.quality.dry-run`, `main` merged | 2: a class over 400 lines, since fixed and `php.md` run again, and `composer.check.missing-deps` |
| The migration up, down and up, its backfill read back over five seeded rows; `make db.diff` with `main` merged | 0; no changes |

`composer.check.missing-deps` cannot run in this container (no `apcu`). The change imports no package that `api/src` did
not import before; CI decides. After those runs only one test file and one line of `docs/deployment-guide.md` changed;
that test was run again and passes.

The PWA suites were not run: `pwa/` does not change.

Mutations run and seen red, each then restored: the alarm unscheduled, silent, and never marked; the owner's notice sent
only while the lock holds; the lock's ordinal not counted; the count and the instant left out of the owed alert; a day
and an hour in place of the growing wait.

## Where the review layers ran

Pending: Blind Hunter, Edge Case Hunter and Acceptance Auditor have not read this change yet.
