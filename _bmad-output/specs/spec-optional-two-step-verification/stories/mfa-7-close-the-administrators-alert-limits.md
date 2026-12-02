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
by the act that owes them and deleted by the delivery that discharges them; every send of a mail sweep is checked
against a 15-second budget; the sign-in lockout is counted by ordinal.

## Decisions taken here (named for review)

The persistence shape — a new state-oriented table owned by Iam/Identity, one row per owed alert (`id`, `user_id`,
`kind`, `created_at`, `attempts`, `next_attempt_at`), written in the act's transaction, deleted on delivery or erasure,
no column on `identity_user`, no Messenger outbox, `user_id` a person reference erased by `EraseIdentitySubject` — is
the owner's decision of 2026-12-02, and so are the lock's row being written by the locking refusal and the per-send
budget in place of a separate mail worker (both 2026-12-02, memlog). Everything else below is *director under the
owner's delegation, 2026-12-02* (memlog).

- **The lock's row is written by the refusal that locks, not by the disable or reset (director).** The obligation is
  born where the lock is: `VerifySecondStep` writes `second-step-lock` in the unit that commits the tenth refusal. The
  disable then has nothing to write (deleting the factor never reaches the row), and limit (1) closes with no new
  column: the factor's stamp becomes the owner's alone. Writing it at the disable or reset instead would have needed a
  second stamp per audience on the factor to know whether it was still owed, and a lock nobody disables or resets would
  still have had one stamp for two audiences. It was flagged to the owner as the one point where the row's lifecycle
  reads differently from "written in the transaction of a disable or reset", and **the owner accepted it on
  2026-12-02** (memlog), so it is the owner's decision; the reset's own `factor-reset` row is written in its
  transaction exactly as decided.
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
- **Budget (`MailSweepBudget`, 15 seconds, read before every send — owner, 2026-12-02).** Applied to the four mail
  sweeps (`NotifyLockedIdentities`, `AlertAdministratorsOfLockouts`, `NotifySecondStepNotices`,
  `DeliverOwedAdministratorAlerts`); the first refusal ends the sweep. A candidate cut short after reaching someone is
  discharged; one cut short before reaching anyone stays owed (an owed row counts the attempt); one refused before its
  first send is untouched. The owner replaced isolation in a separate worker with this per-send budget. The owners'
  sweep keeps one instant for query and stamp; the budget reads the clock separately, and
  `readsTheClockOnceForTheWholeSweep` pins the instant rather than a count.
- **Order (review).** `NotifyLockedIdentities` serves the lock nearest to lapsing first (`locked_until, id`), since its
  notice is lost with the lock; `AlertAdministratorsOfLockouts` and `NotifySecondStepNotices`, which back off nothing,
  shuffle their candidates each tick (`Random\Randomizer`, registered in `config/services.yaml`).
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
- Application: `DeliverOwedAdministratorAlerts.php` (per-send budget, poison row put off), `MailSweepBudget.php`; `VerifySecondStep.php` (owes the lock's row);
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
| 2f | A row whose delivery throws is put off, reported by class, and does not end the tick; an unknown kind is skipped | `DeliverOwedAdministratorAlertsTest::aRowWhoseDeliveryThrowsIsPutOffReportedAndTheSweepGoesOn`, `…::aRowThatCannotBePutOffEndsTheTickWithItsOwnFault`; `Functional/.../OwedAdministratorAlertFunctionalTest::testARowOfAnUnknownKindIsSkippedAndTheOthersAreStillDue` |
| 2g | The erasure counts the alerts it deleted | `EraseIdentitySubjectTest::testDeletesTheAlertsStillOwedAboutTheSubjectAndNoOtherOnes`, `…::testARunThatDeletesOnlyAnOwedAlertStillErasedSomething`, `IdentityErasureResultTest`, `FulfilIdentityErasureResultTest`, `EraseIdentitySubjectCommandCategoriesTest`, `AuditLogEntryMetadataVocabularyTest` |
| 6 | Every send of each mail sweep is within its budget; the first refusal ends the sweep and leaves the rest owed | `MailSweepBudgetTest`; `NotifyLockedIdentitiesTest::pastItsBudgetTheSweepStopsAtTheFirstSendItRefusesAndLeavesTheRestOwed`; `NotifySecondStepNoticesTest::pastItsBudgetTheSweepLeavesTheRestOwedForTheNextTick`, `…::aBudgetSpentBetweenTwoMailsOfOneOwnerDischargesOnlyWhatWasTold`; `AlertAdministratorsOfLockoutsTest::pastItsBudgetTheSweepLeavesTheRestOwedForTheNextTick`, `…::aBudgetSpentMidCandidateAfterReachingSomeoneStampsAndRecordsIt`, `…::aBudgetSpentMidCandidateWithNobodyReachedLeavesItOwed`; `DeliverOwedAdministratorAlertsTest::pastItsBudgetTheSweepLeavesTheRestOwedAndUntouched`, `…::aBudgetSpentMidRowAfterReachingSomeoneDischargesTheRowAndStops`, `…::aBudgetSpentMidRowWithNobodyReachedPutsTheRowOff` |
| 6b | No candidate starves the others: lapse-first order, rotation | `NotifyLockedIdentitiesTest::theLockNearestToLapsingIsServedFirstWhenTheBudgetAllowsOne`, `Functional/.../DoctrineLockedIdentityDirectoryTest::testItOrdersTheIdentitiesByTheLockNearestToLapsing`; `AlertAdministratorsOfLockoutsTest::aCandidateWhoseSendsAlwaysFailDoesNotStarveTheOthersAcrossTicks`, `NotifySecondStepNoticesTest::anOwnerWhoseSendAlwaysFailsDoesNotStarveTheOthersAcrossTicks` |
| 7 | Two lockouts in one stored second are two | `UserPrivilegedLockoutAlertTest::aSecondLockoutAtTheSameInstantStaysOwedAfterTheFirstIsReported`; against Postgres `PrivilegedLockoutAlertFunctionalTest::testALockoutTrippedInTheReportedOnesStoredSecondIsStillOwed` |
| — | The tick is scheduled | `IdentityMaintenanceScheduleTest` |

## Verification

Run locally (PHP 8.5, the primary checkout's vendor tree, no database): PHPStan, Rector (dry run), php-cs-fixer
(dry run), PHPMD and phpcs on every changed PHP file; the whole `tests/Unit` suite (the gates included). Six failures
there are environmental and untouched by this story (the filesystem resilience probes need a `nonroot` user). Not run
locally: the functional tests, Behat, `php.lint.doctrine` (schema against migrations) and deptrac with the database;
CI is the verifier for those. The three review layers ran on 2026-12-02 (Review below).

## Review

Three layers, 2026-12-02, as parallel read-only passes over `ba26d3ef..0d6fb645`: **Blind Hunter** (adversarial, no
spec), **Edge Case Hunter** (branches and boundaries) and **Acceptance Auditor** (ACs, matrix, registries, record).
Their findings, deduplicated, and what became of each; the decisions are recorded in the memlog (the owner's on limit
6, the director's on the rest, under the owner's delegation).

| # | Finding | Outcome |
|---|---|---|
| 1 | The budget was read before each candidate only, so one candidate's recipients × a send was still unbounded, and four one-minute budgets could take most of a tick | **Patched** — read before every send in all four sweeps (and before each of the second-step sweep's three mails); the first refusal ends the sweep; cut short after reaching someone discharges, before reaching anyone leaves it owed (an owed row counts the attempt); 15 s per sweep; `MailSweepBudget` and ADR D10 state the real bound (4 × 15 s plus one send's overrun each, `MAILER_SMTP_TIMEOUT` bounding each SMTP operation, not the send) |
| 2 | Limit 6 was pinned in two sweeps only, and no test failed if a check went | **Patched** — budget tests in all four sweeps, mid-candidate ones in the owed-alert and lockout-alert sweeps; each `allowsAnotherSend()` and each stop removed by hand turned a test red |
| 3 | `NotifyLockedIdentities` served by id, though its notice dies with the lock, and its docblock said the next tick finds what the budget left | **Patched** — `ORDER BY locked_until, id` (functional test), a unit test that the lapse-first candidate is served when one send is allowed, docblocks corrected; the lapse loss under sustained slowness is stated in D10 and opened in §7. Excluding already-notified rows in SQL **declined**: `LockedIdentityDirectory` keeps the notice policy out of SQL on purpose, and with a per-send budget such a row costs a read, not a send |
| 4 | `NotifySecondStepNotices` and `AlertAdministratorsOfLockouts` stamp only on success and back off nothing, so one hanging address at the head of `ORDER BY id` starved everyone behind it | **Patched** — candidates shuffled each tick through an injected `Random\Randomizer` (service in `config/services.yaml`), seeded in tests; starvation tests across ticks |
| 5 | A row whose delivery threw ended the tick for every row behind it, on every tick; an unknown stored `kind` failed the hydration of the whole batch | **Patched** — caught per row, reported on `observability` by class only (`BestEffortReportChannelGateTest` pin, `services.yaml` binding), put off by `recordFailedDelivery`; re-thrown only when the row cannot be put off (closed unit of work); `due()` filters to the known kinds (functional test) |
| 6 | The erasure deleted the owed alerts without counting them, so the operator's consent list and the compliance entry under-reported what was destroyed | **Patched** — `owedAdministratorAlertsDeleted` in both results, `erasedAnything()`, `ERASED_CATEGORIES`, `owed_administrator_alerts_deleted` on `GDPR_ERASURE_EXECUTED` declared in `AuditMetadataKey` |
| 7 | The migration used `LOCALTIMESTAMP` (session time zone), had no `IF [NOT] EXISTS`, and `down()` lost every owed lock alert | **Patched** — UTC instants, `IF [NOT] EXISTS` on CREATE/DROP, `down()` clears the factor stamp where a lock alert is owed (a duplicate rather than a loss); the docblock states that `factor-reset` rows and lifted locks already told to their owner are lost on rollback |
| 8 | `compose.prod.yaml`'s replica-pin sentence named three mailing ticks, not the owed alerts | **Patched** |
| 9 | The story, D10 and §7 still described the lock-row trigger as awaiting the owner after the owner accepted it | **Patched** — recorded as the owner's decision of 2026-12-02, with the per-send budget replacing isolation |
| 10 | §7 carried open residuals inside a ticked item, and read "more ALERTED than LOCKED" as if parity proved something | **Patched** — residuals moved to an open item with a reopen condition; the comparison reworded as one-way |
| 11 | `DoctrineOwedAdministratorAlertRepository::save()` duplicated `owe()` (Sonar php:S4144, PR #1345) | **Patched** — `save()` flushes a row `due()` returned and refuses an unmanaged one; `owe()` persists a new row |
| — | Cap the attempts of an owed row | **Declined** — the owner's "retried, never dropped" stands; the missing alarm on the oldest row's age is open in §7 |
| — | Record privilege when the alert is owed | **Declined** — mfa-5 D-d reads it at delivery |
| — | A per-row claim before sending | **Declined** — the replica pin is the accepted control (§7) |
