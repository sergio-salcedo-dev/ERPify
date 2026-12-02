---
title: 'mfa-7: Close the four open limits of the administrators'' lockout alert'
type: 'feature'
created: '2026-12-02'
status: 'in-review'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-optional-two-step-verification/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-optional-two-step-verification/integration-points.md'
  - '{project-root}/docs/adr/two-step-verification.md'
---

## Intent

Contract: the `mfa-7` entry of `../stories.yaml` (description and `invoke_dev_with`) is the owner's contract and
prevails over any summary here. Read with `SPEC.md` CAP-7 (re-derived 2026-12-02) and `PRODUCTION_SECURITY_CHECKLIST.md`
§7, "Seven limits of the administrators' alert".

**Problem:** four limits of the mfa-5 alert stayed open. (1) The second-step lock had one stamp for two audiences, so
reaching the owner hid an administrator never told and the reverse. (2) A disable or a reset alerted the
administrators after its commit with no obligation behind it, so a fault lost the alert and nothing recorded whether it
went. (6) The mail sweeps had no wall-clock budget, in the worker the audit prune and the erasure re-sweep share. (7)
The privileged lockout was identified by a one-second instant, so a lockout re-tripped inside the reported one's second
read as reported.

**Approach:** the administrators' alerts that are not windowed stamps become rows of a new state-oriented table, written
by the act that owes them and deleted by the delivery that discharges them; every mail sweep stops at a one-minute
budget; the sign-in lockout is counted by ordinal.

## Decisions taken here (named for review)

The persistence shape — a new state-oriented table owned by Iam/Identity, one row per owed alert (`id`, `user_id`,
`kind`, `created_at`, `attempts`, `next_attempt_at`), written in the act's transaction, deleted on delivery or erasure,
no column on `identity_user`, no Messenger outbox, `user_id` a person reference erased by `EraseIdentitySubject` — is
the owner's decision of 2026-12-02. Everything else below is *director under the owner's delegation, 2026-12-02*
(memlog).

- **The lock's row is written by the refusal that locks, not by the disable or reset (director).** The obligation is
  born where the lock is: `VerifySecondStep` writes `second-step-lock` in the unit that commits the tenth refusal. The
  disable then has nothing to write (deleting the factor never reaches the row), and limit (1) closes with no new
  column: the factor's stamp becomes the owner's alone. Writing it at the disable or reset instead would have needed a
  second stamp per audience on the factor to know whether it was still owed, and a lock nobody disables or resets would
  still have had one stamp for two audiences. **Flagged to the owner** as the one point where the row's lifecycle reads
  differently from "written in the transaction of a disable or reset"; the reset's own `factor-reset` row is written in
  its transaction exactly as decided.
- **Every lock owes a row; privilege is read at delivery.** The refusal does the same work for every identity (no
  role-dependent statement on the second step), and a lock of an identity that does not hold `ADMIN` at delivery is
  deleted untold. The reset decides privilege under its row lock and writes `factor-reset` only for an `ADMIN` target,
  as it alerted before.
- **No extra column beyond the owner's six.** The entity uses `Identifiable` and its own `created_at` rather than
  `AggregateRoot`, so there is no `updated_at`; `attempts` and `next_attempt_at` are the only state that moves.
- **Delivery (`DeliverOwedAdministratorAlerts`, own message of `identity_maintenance`).** Rows earliest due first, at
  most 100 a tick. Reaching one administrator deletes the row and records the kind's own action,
  `SECOND_FACTOR_LOCK_ADMINISTRATORS_ALERTED` or `SECOND_FACTOR_RESET_ADMINISTRATORS_ALERTED` (`ordinary`, no metadata,
  on the identity's resource, under `IdentityRowLock` after the delete); reaching nobody counts an attempt and puts the
  row off 5 minutes doubling to 6 hours, never dropping it; nobody to tell, an identity gone or a non-`ADMIN` lock
  deletes it unrecorded. A new message rather than a call in another handler, for the closed-EntityManager reason.
- **`AlertOtherAdministratorsBestEffort` retired.** Nothing is sent to an administrator after a disable's or reset's
  commit any more; its `observability` binding and its `BestEffortReportChannelGateTest` line go with it.
- **Budget (`MailSweepBudget`, one minute, read before each candidate).** Applied to the four mail sweeps
  (`NotifyLockedIdentities`, `AlertAdministratorsOfLockouts`, `NotifySecondStepNotices`,
  `DeliverOwedAdministratorAlerts`). Isolation in a separate worker was declined: a transport, a compose pairing and a
  replica pin more, for what the budget already bounds. The owners' sweep keeps one instant for query and stamp; the
  budget reads the clock separately, and `readsTheClockOnceForTheWholeSweep` now pins the instant rather than a count.
- **Per-lockout identity = an ordinal.** `privileged_lockout_seq` / `privileged_lockout_reported_seq` replace the two
  instants; `markAdministratorsAlertedOfLockout` never lowers the reported ordinal. The migration maps an owed lockout to
  1 against 0 and a reported one to 1 against 1.
- **Replica pin.** A new mailing tick and two new evidence actions, so the pin's wording in `CLAUDE.md`,
  `api/CLAUDE.md`, the quickref, `compose.prod.yaml` and the schedule gate names `DeliverOwedAdministratorAlertsMessage`,
  and §7's reopen condition counts more delivery rows than act rows on one resource.
- **Migration** `Version20261202120000`: the table and its two indexes, a backfill of a `second-step-lock` row for every
  lock still untold (in force and unstamped, or lifted untold) because until now the factor's stamp also stood for the
  administrators, and the ordinal columns. `down()` restores the instants at the migration's second, owed stays owed.

## Code map

Paths under `api/`.

- Migration: `migrations/2026/Version20261202120000.php`.
- Domain: `Entity/OwedAdministratorAlert.php`, `Enum/AdministratorAlertKind.php`,
  `Repository/OwedAdministratorAlertRepository.php`; `Entity/User.php` (ordinals).
- Application: `DeliverOwedAdministratorAlerts.php`, `MailSweepBudget.php`; `VerifySecondStep.php` (owes the lock's row);
  `ResetSecondFactor.php` (owes `factor-reset` in its transaction); `DisableTotpFactor.php` (no administrators' send);
  `NotifySecondStepNotices.php` (owner only, budget); `NotifyLockedIdentities.php`, `AlertAdministratorsOfLockouts.php`
  (budget; ordinal); `RecordLockoutNoticeAuditBestEffort.php` (`recordAdministratorsAlertedOf`);
  `EraseIdentitySubject.php` (deletes the rows); `AlertOtherAdministratorsBestEffort.php` deleted.
- Infrastructure: `Persistence/Doctrine/DoctrineOwedAdministratorAlertRepository.php`,
  `DbalOwedAdministratorAlertPersonReferences.php`, `DbalPrivilegedLockoutDirectory.php`;
  `Messenger/Maintenance/DeliverOwedAdministratorAlerts{Message,Handler}.php`, `IdentityMaintenanceSchedule.php`.
- Registries and config: `.person-reference-policy` (`$id` non-person, `$userId` person :: `EraseIdentitySubject`),
  `.audit-evidence-actions` (two `ordinary`), `.person-address-parameter-policy`
  (`DeliverOwedAdministratorAlerts::send($recipient)`), `config/services.yaml`, `BestEffortReportChannelGateTest`.
- Records: ADR D6, D8, D9 amended and D10 added; §7 (seven limits closed, replica pin, the mfa-5 lifted-lock item,
  the bounded/coarse item); `docs/architecture-api.md`; `docs/deployment-guide.md`; `SPEC.md` CAP-7; the replica-pin
  wording in `CLAUDE.md`, `api/CLAUDE.md`, `docs/claude-code-quickref.md`, `compose.prod.yaml`,
  `tests/Support/ScheduleConsumption.php`, `ScheduleConsumptionGateTest`.

## Acceptance → test matrix

Paths under `api/tests/`.

| # | Acceptance | Test |
|---|---|---|
| 1 | One record per audience for the second-step lock | `Unit/.../NotifySecondStepNoticesTest::anAdministratorsLockIsToldToTheOwnerAloneAndStaysOwedWhenTheOwnerIsNotReached`, `NotifySecondStepLiftedLockNoticesTest`, `VerifySecondStepLockAlertTest` |
| 2a | The lock's row is written in the locking unit, once | `Unit/.../VerifySecondStepLockAlertTest`; `Functional/.../OwedAdministratorAlertFunctionalTest::testTheLockAndTheResetEachOweAnAlertThatOutlivesTheFactorAndTheTickDeliversThem` |
| 2b | The reset's row is written in its transaction; a refused reset owes nothing | `Unit/.../ResetSecondFactorAdministratorAlertTest`; `Functional/.../OwedAdministratorAlertFunctionalTest::testARefusedResetOwesNothing` |
| 2c | Nothing is mailed to an administrator from a disable or reset | `DisableTotpFactorAdministratorAlertTest`, `ResetSecondFactorAdministratorAlertTest`, `SecondFactorResetConfirmationFunctionalTest`, `ResetSecondFactorCommandTest` |
| 2d | Delivered, discharged and recorded; retried with backoff and never dropped; privilege at delivery | `Unit/.../DeliverOwedAdministratorAlertsTest`, `Unit/.../Domain/Entity/OwedAdministratorAlertTest`; functional delivery as 2a |
| 2e | The erasure deletes the rows; the detective source reads them | `EraseIdentitySubjectTest::testDeletesTheAlertsStillOwedAboutTheSubjectAndNoOtherOnes`, `OwedAdministratorAlertFunctionalTest::testTheIdentityErasureDeletesTheAlertsOwedAboutTheSubjectAlone`, `PersonReferenceSourcesPageTheirReadTest`, `php.lint.person-reference` |
| 6 | Each mail sweep stops at its budget and leaves the rest owed | `MailSweepBudgetTest`, `AlertAdministratorsOfLockoutsTest::pastItsBudgetTheSweepLeavesTheRestOwedForTheNextTick`, `DeliverOwedAdministratorAlertsTest::pastItsBudgetTheSweepLeavesTheRestOwedAndUntouched` |
| 7 | Two lockouts in one stored second are two | `UserPrivilegedLockoutAlertTest::aSecondLockoutAtTheSameInstantStaysOwedAfterTheFirstIsReported`; against Postgres `PrivilegedLockoutAlertFunctionalTest::testALockoutTrippedInTheReportedOnesStoredSecondIsStillOwed` |
| — | The tick is scheduled | `IdentityMaintenanceScheduleTest` |

## Verification

Run locally (PHP 8.5, the primary checkout's vendor tree, no database): PHPStan, Rector (dry run), php-cs-fixer
(dry run), PHPMD and phpcs on every changed PHP file; the whole `tests/Unit` suite (the gates included). Six failures
there are environmental and untouched by this story (the filesystem resilience probes need a `nonroot` user). Not run
locally: the functional tests, Behat, `php.lint.doctrine` (schema against migrations) and deptrac with the database;
CI is the verifier for those. The three review layers are owed.
