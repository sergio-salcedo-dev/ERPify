---
title: 'mfa-5: Privileged-lockout alert to administrators'
type: 'feature'
created: '2026-12-01'
status: 'in-review'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-optional-two-step-verification/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-optional-two-step-verification/integration-points.md'
  - '{project-root}/docs/adr/two-step-verification.md'
---

## Intent

Contract: the `mfa-5` entry of `../stories.yaml` (description and `invoke_dev_with`) is the owner's contract
and prevails over any summary here. Read with `SPEC.md` CAP-7 and the constraint "The privileged-lockout alert runs from
the maintenance schedule only, carries nothing exercisable, and never filters `locked_until` in the active-administrator
directory".

**Problem:** an administrator's account is the one whose takeover owns the back-office, and nothing told the other
administrators when one was locked out of signing in. The second-step lock did alert them (mfa-2), but a recovery code
that lifted the lock before the next tick discharged the lock's notice and the alert with it (§7 residual from mfa-3).

**Approach:** the obligation is a stamp on the row that owns it, written when the lock trips and kept through any lift;
a maintenance tick sends the alert and discharges the stamp behind a send that reached someone. Nothing is mailed from
the failing request.

## Decisions taken here (named for review)

- **"Locked" covers both locks.** CAP-7 says "a lockout on a user holding the ADMIN role", and SPEC's D5 constraint
  already owes the administrators an alert for the second-step lock. The sign-in lockout (`User::lockedUntil`) is
  CAP-7's case and is new here; the second-step lock's alert existed and is made durable here. ADR D9.
- **Sign-in lockout — where the obligation lives.** Two nullable columns on `identity_user`: `privileged_lockout_at`,
  stamped by `User::recordFailedAttempt()` on the tripping attempt when the identity holds `ADMIN` (in the row write the
  lock already takes: no extra statement, no mail, no role-dependent work in the request), and
  `privileged_lockout_alerted_at`, the alert's suppression stamp. Owed iff the lockout is later than the last alert; due
  iff the last alert is older than a day. `clearLockout()` touches neither, so an unlock, a password reset, a redeemed
  recovery secret or a password change before the tick still leaves the alert owed. Decided at the trip, not at the tick:
  a lockout tripped while the identity held `ADMIN` is reported even if it is demoted or suspended before the tick.
- **Once per locked identity per day, held rather than dropped.** A lockout inside the window stays owed and the first
  tick after the window reports it, so a sustained attack yields one alert a day per locked administrator and none is
  silently lost. The window is stamped behind a send that reached at least one administrator (a mailer outage never
  buys silence); with no other active administrator the alert is discharged rather than kept for one appointed later.
- **Recipients.** `AdministratorAddressBook::activeAdministratorsOtherThan($locked)`: every `ACTIVE` administrator but the
  locked identity; an administrator whose own sign-in is locked is still a recipient (`locked_until` never filtered;
  `DoctrineActiveAdministratorDirectory` untouched). The mail names no account, no time, no count and carries no link
  (`SymfonyAccountLockedEmailSender::sendAdministratorAlert`); the audit trail's `USER_LOCKED` row names the account for
  an administrator who signs in.
- **A message of its own on `identity_maintenance`.** `AlertAdministratorsOfLockoutsMessage` every five minutes, no new
  schedule or transport (the schedule-consumption gate is unaffected; the schedule's unit test is its wiring pin). Not a
  second call in `NotifyLockedIdentitiesHandler`: both sweeps write `identity_user` through one EntityManager and a
  failed commit closes it, so an owners'-sweep fault would silence the administrators. Empty payload, no person id on a
  transport (`.persistent-transport-policy` unchanged: no domain event added).
- **Second-step lock — durable through the lift.** `identity_totp_factor.lifted_lock_untold_at`: a recovery code that
  lifts a lock not yet told keeps its instant there until a notice reports it (`TotpFactor::untoldLock()`,
  `markLockNoticeSent()` discharges a lifted lock at or before the one reported). The tick then tells the owner in the
  past tense (`sendLiftedLockNotice`: a lifted step cannot be "unlocked", the owner is sent to change the password) and
  alerts the other administrators as before. The alert stays once per lock (owner Db), not windowed: a lock is lifted
  only by a recovery code or a reset, so it cannot be amplified, and sharing the sign-in window would let a cheap sign-in
  lockout silence the alert about a known password for a day. The administrators' alert text moved to the past tense
  ("locked") so it holds for a lifted lock.
- **Disable proven by the lifting code.** The row that owed the alert goes, so `DisableTotpFactor` sends the
  administrators' alert after its commit when the deleted row owed a lock and the identity holds `ADMIN` (read under the
  identity's row lock). The owner already learnt it through the disable notice's owed facts. A reset (D6) of such a factor
  sends its own administrators' alert, not the lock's — recorded in §7.
- **No audit row per alert.** The trip is already audited (`USER_LOCKED`, `SECOND_FACTOR_LOCKED`); a delivery row would
  be an `audit_log` write from the tick with its serialisation and evidence registries for a mail that decides nothing.
  The residual (an operator cannot see from the trail whether the administrators were reached) is in §7.
- **Expand-only migration.** `Version20261201120000` adds three nullable columns without defaults, so the previous image
  still inserts after a rollback; `second_step_lock_notified_at` keeps its meaning (the notice of the lock in force).
  No GUID column, so `.person-reference-policy` is unchanged.

## Code map

Paths under `api/`.

- Migration: `migrations/2026/Version20261201120000.php`.
- Domain: `Entity/User.php` (`privilegedLockoutAt`, `privilegedLockoutAlertedAt`, the stamp in `recordFailedAttempt`,
  `owesAdministratorsLockoutAlert`, `markAdministratorsAlertedOfLockout`); `Entity/TotpFactor.php` (`liftedLockUntoldAt`,
  `untoldLock`, the lift in `acceptRecoveryCode`, `markLockNoticeSent`); `Repository/PrivilegedLockoutDirectory.php`.
- Application: `AlertAdministratorsOfLockouts.php`; `AccountLockedEmailSender.php` and
  `SendAccountLockedEmailBestEffort.php` (`sendAdministratorAlert`); `SecondStepNoticeEmailSender.php` and
  `SendSecondStepNoticeEmailBestEffort.php` (`sendLiftedLockNotice`); `OwedSecondStepNotice.php` (`lockInForce`,
  `owedLockWasLifted`); `NotifySecondStepNotices.php`; `DisableTotpFactor.php` (`AdministratorAddressBook`).
- Infrastructure: `Persistence/Doctrine/DbalPrivilegedLockoutDirectory.php`, `DbalSecondStepNoticeDirectory.php`
  (lifted locks are candidates); `Messenger/Maintenance/AlertAdministratorsOfLockouts{Message,Handler}.php`,
  `IdentityMaintenanceSchedule.php`; `Mail/SymfonyAccountLockedEmailSender.php`,
  `Mail/SymfonySecondStepNoticeEmailSender.php`.
- Gates: `SensitiveRecipientAddressGateTest` (six sites added). Unchanged by design: `BestEffortReportChannelGateTest`
  (no new best-effort class), `SubjectAuditWriteSerialisationGateTest` and `.audit-evidence-actions` (no audit write),
  `AuditMetadataKey`, `.person-reference-policy`, `.person-address-parameter-policy` (every new address parameter is
  `$recipientEmail`), `.persistent-transport-policy`, `php.lint.schedule-consumption` (no new transport), Behat budgets
  (no endpoint touched; the trip's extra column rides the existing `UPDATE`).
- Records: ADR `two-step-verification.md` (status, D5 notices, D9, Consequences), `PRODUCTION_SECURITY_CHECKLIST.md`
  §7 (the lifted-lock item closed, the alert's residuals added), `docs/architecture-api.md`, `docs/deployment-guide.md`,
  the spec memlog.

## Acceptance → test matrix

Paths under `api/tests/`.

| # | Acceptance | Test |
|---|---|---|
| 1 | A sign-in lockout of an `ADMIN` alerts every other active administrator, not the locked one, within one tick | `Unit/…/Application/AlertAdministratorsOfLockoutsTest::everyOtherActiveAdministratorIsAlertedAndTheLockedOneIsNot`; `Functional/Iam/Identity/PrivilegedLockoutAlertFunctionalTest::testEveryOtherActiveAdministratorIsAlertedOnceAndTheLockedOneIsNot` |
| 2 | A locked-but-active administrator is a recipient (`locked_until` never filtered) | `PrivilegedLockoutAlertFunctionalTest` (first case: a locked recipient alerted); `DbalAdministratorAddressBookTest` (unchanged) |
| 3 | Once per locked identity per day; a lockout inside the window is held and alerted once after it | `AlertAdministratorsOfLockoutsTest::aLockoutInsideTheWindowWaitsForTheWindowAndIsThenAlertedOnce`; `Unit/…/Domain/Entity/UserPrivilegedLockoutAlertTest::aLockoutInsideTheWindowIsHeldUntilTheWindowLapses`; functional first case (two ticks, one alert each) |
| 4 | No alert for a non-`ADMIN` lockout; attempts below the lock owe nothing | `AlertAdministratorsOfLockoutsTest::aMembersLockoutAlertsNobody`; `UserPrivilegedLockoutAlertTest::onlyALockTrippedWhileHoldingAdminIsOwedTheAlert`, `…attemptsThatDoNotTripTheLockOweNothing`; `PrivilegedLockoutAlertFunctionalTest::testAMembersLockoutAlertsNobody` |
| 5 | Sign-in lock lifted before the tick is still alerted | `AlertAdministratorsOfLockoutsTest::aLockoutLiftedBeforeTheTickIsStillAlerted`; `UserPrivilegedLockoutAlertTest::aLiftedLockStaysOwedAndAnAlertDischargesIt`; `PrivilegedLockoutAlertFunctionalTest::testALockoutLiftedBeforeTheTickIsStillAlerted` |
| 6 | Second-step lock lifted by a recovery code before the tick: owner told (past tense), administrators alerted, then discharged | `Unit/…/Domain/Entity/TotpFactorRecoveryCodeTest::aLockLiftedBeforeItWasToldStaysOwedUntilANoticeReportsIt`, `…aLockToldBeforeItWasLiftedOwesNothingMore`, `…aNoticeOfTheLaterLockAlsoDischargesTheLiftedOne`; `Unit/…/Application/NotifySecondStepNoticesTest::aLockLiftedByARecoveryCodeBeforeTheTickIsStillToldAndAlerted`; `Functional/Iam/Identity/LiftedSecondStepLockNoticeFunctionalTest` |
| 7 | A disable proven by the lifting code alerts the administrators of an `ADMIN`, nobody else's | `Unit/…/Application/DisableTotpFactorTest::anAdministratorsLockLiftedByTheCodeThatDisablesIsAlertedToTheOtherAdministrators`, `…aMembersLockLiftedByTheCodeThatDisablesIsToldToItsOwnerAlone` |
| 8 | Mail failure is best effort: nothing reached → nothing stamped, retried; one reached → stamped; failure logged without the address | `AlertAdministratorsOfLockoutsTest::theWindowIsStampedOnlyBehindASendThatReachedSomeone`; `SendAccountLockedEmailBestEffortTest::testTheAdministratorAlertReportsItsOutcomeAndLogsAFailureWithoutTheRecipient`; `SendSecondStepNoticeEmailBestEffortTest` (lifted-lock case) |
| 9 | No other administrator: discharged; identity gone: nothing | `AlertAdministratorsOfLockoutsTest::withNoOtherAdministratorTheAlertIsDischarged`, `…anIdentityGoneSinceItWasListedIsAlertedNothing` |
| 10 | The failing request does no mail work | functional first case (no alert before the tick, the row stamped); the trip is a domain write only (`User::recordFailedAttempt`) |
| 11 | Nothing exercisable, no account named | `Unit/…/Mail/SymfonyAccountLockedEmailSenderTest::testTheAdministratorAlertNamesNoAccountAndCarriesNothingExercisable`; `SymfonySecondStepNoticeEmailSenderTest::testTheLiftedLockNoticeTellsTheLockInThePastAndSendsItsOwnerToChangeThePassword`, `…testTheAdministratorAlertNamesNobody` |
| 12 | Wired on the identity tick | `Unit/…/Messenger/Maintenance/IdentityMaintenanceScheduleTest`; functional tests drive the handlers |
| 13 | Registries agree | `SensitiveRecipientAddressGateTest`, `BestEffortReportChannelGateTest`, `ScheduleConsumptionGateTest` |

## Review record

The three review layers (Blind Hunter, Edge Case Hunter, Acceptance Auditor) are owed; none has run.

## Spec Change Log

- 2026-12-01: implemented on the branch; decisions recorded in the memlog and ADR D9. `SPEC.md` and `stories.yaml`
  unchanged (the contract already names both audiences and the tick). Status `in-review`.

## Verification

Not run locally: the session has PHP 8.3, no `api/vendor` and no Docker, so no PHPStan, PHPUnit, Behat, Rector,
php-cs-fixer, PHPMD, deptrac or migration ran. `php -l` passed on every changed PHP file and lines were checked at
≤ 120 characters. CI judges the rest.
