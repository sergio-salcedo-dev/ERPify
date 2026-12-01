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

Contract: the `mfa-5` entry of `../stories.yaml` (description and `invoke_dev_with`) is the owner's contract and
prevails over any summary here. Read with `SPEC.md` CAP-7 (re-derived 2026-12-01) and the constraint "The
privileged-lockout alert runs from the maintenance schedule only, carries nothing exercisable, and never filters
`locked_until` in the active-administrator directory".

**Problem:** nothing told the other administrators when an administrator was locked out of signing in. The second-step
lock did alert them (mfa-2), but a recovery code that lifted the lock before the next tick discharged the lock's notice
and the alert with it (§7 residual from mfa-3).

**Approach:** the obligation is a stamp on the row that owns it, written when the lock trips and kept through any lift;
a maintenance tick sends the alert and discharges exactly what it reported, behind a send that reached someone. Nothing
is mailed from the failing request.

## Decisions taken here (named for review)

Decisions marked *director* were taken by the director under the owner's delegation on 2026-12-01 (memlog).

- **"Locked" covers both locks.** CAP-7's sign-in lockout (`User::lockedUntil`) is new here; D5's second-step lock
  alert existed and is made durable here. ADR D9.
- **Cadence (director, D-b).** CAP-7's once-per-locked-identity-per-day window applies to the sign-in lockout; the
  second-step lock keeps the owner's once-per-lock cadence (Db), for the owner's notice and the alert alike. Sharing the
  window would let a cheap sign-in lockout silence the alert about a known password for a day.
- **Sign-in lockout state.** Three nullable columns on `identity_user`: `privileged_lockout_at`, stamped by
  `User::recordFailedAttempt()` on the tripping attempt when the identity holds `ADMIN` (in the row write the lock
  already takes: no extra statement, no mail, no role-dependent work in the request);
  `privileged_lockout_reported_at`, the lockout the last alert reported; `privileged_lockout_alerted_at`, when it left
  (the window). `User::lockoutOwedToAdministrators($staleFrom)` answers the lockout owed now or `null`;
  `markAdministratorsAlertedOfLockout($reported, $at)` discharges exactly `$reported` (director, D-h), so a lockout
  tripped while the alert is in flight, the same second included, is held, never dropped. `clearLockout()` touches none
  of them, so any lift before the tick leaves the alert owed.
- **Privilege read at different moments (director, D-d).** Sign-in: at the trip (a demoted or suspended identity is
  still reported). Second-step: at the tick, or at the disable or reset that deletes the row. Changing roles needs a
  re-proven administrator. Recorded in ADR D9 and §7.
- **Held, not dropped.** A lockout inside the window stays owed and the first tick after the window reports it; with no
  other active administrator the alert is discharged rather than kept for one appointed later.
- **Delivery evidence (director, D-a).** Each delivered sign-in alert writes `ACCOUNT_LOCKOUT_ADMINISTRATORS_ALERTED`
  (`ordinary`, no metadata: who was told would put other people's identities on this subject's row) on the locked
  identity, through `RecordLockoutNoticeAuditBestEffort::recordAdministratorsAlerted()` under the identity row lock,
  after the stamp, as `ACCOUNT_LOCKOUT_NOTIFIED` records the owner's notice. The class's single write site is shared by
  both actions, so `SubjectAuditWriteSerialisationGateTest` (one `row-lock` site per file) is unchanged and true.
- **Recipients.** `AdministratorAddressBook::activeAdministratorsOtherThan($locked)`: every `ACTIVE` administrator but
  the locked identity, a locked administrator included (`locked_until` never filtered; `DoctrineActiveAdministratorDirectory`
  untouched). No mail names an account, a time, a count, or carries a link.
- **A message of its own on `identity_maintenance`.** `AlertAdministratorsOfLockoutsMessage` every five minutes, no new
  schedule or transport. Not a second call in `NotifyLockedIdentitiesHandler`: a failed commit there closes the shared
  EntityManager and would silence the administrators. Empty payload; no person id on a transport.
- **Second-step lock, durable through the lift.** `identity_totp_factor.lifted_lock_untold_at` keeps an untold lock's
  instant when a recovery code lifts it, until a notice reports it (`TotpFactor::untoldLock()`;
  `markLockNoticeSent()` discharges a lifted lock at or before the one reported).
- **One mail for one event (CI round).** The owner's notice of a lifted lock (`sendLiftedLockNotice`, past tense, sends
  the owner to change the password) stands for the refusals the lifting code cleared, so the cleared-refusals notice is
  not sent beside it for the same codes; if the owner's mail fails, the refusals stay owed and are told on their own
  next tick. The mail carries no count, as the cleared-refusals notice carries none. The disable notice tells such a
  lock as "had locked" rather than "several wrong codes" for the same reason.
- **Deleting acts (director, D-f, D-g).** A disable or an administrative reset deleting a row that still owed a lock
  sends the administrators' lock alert after its commit (the reset in addition to its own reset alert — two mails rather
  than a folded wording), through `AlertOtherAdministratorsBestEffort`, which reads the address book and sends inside a
  `Throwable` guard reported on the `observability` channel, so nothing can fail the committed act.
- **Expand-only migration.** `Version20261201120000` adds four nullable columns without defaults (`IF NOT EXISTS` /
  `IF EXISTS`), so the previous image still inserts after a rollback. No GUID column.
- **Accepted residuals (director, D-e)**, §7: a decoy lockout opens the window and the held alert carries no time; the
  N·(N−1) a-day bound; per-row tick starvation; an identity erasure dropping owed alerts; discharge with no recipient.

## Code map

Paths under `api/`.

- Migration: `migrations/2026/Version20261201120000.php`.
- Domain: `Entity/User.php` (the three privileged-lockout columns, the stamp in `recordFailedAttempt`,
  `lockoutOwedToAdministrators`, `markAdministratorsAlertedOfLockout`); `Entity/TotpFactor.php` (`liftedLockUntoldAt`,
  `untoldLock`, the lift in `acceptRecoveryCode`, `markLockNoticeSent`); `Repository/PrivilegedLockoutDirectory.php`.
- Application: `AlertAdministratorsOfLockouts.php`; `AlertOtherAdministratorsBestEffort.php`;
  `RecordLockoutNoticeAuditBestEffort.php` (`recordAdministratorsAlerted`, one shared write);
  `AccountLockedEmailSender.php` / `SendAccountLockedEmailBestEffort.php` (`sendAdministratorAlert`);
  `SecondStepNoticeEmailSender.php` / `SendSecondStepNoticeEmailBestEffort.php` (`sendLiftedLockNotice`);
  `OwedSecondStepNotice.php` (`lockInForce`, `owedLockWasLifted`); `NotifySecondStepNotices.php` (lifted-lock
  de-duplication); `DisableTotpFactor.php`, `ResetSecondFactor.php` (the guarded fan-out).
- Infrastructure: `Persistence/Doctrine/DbalPrivilegedLockoutDirectory.php`, `DbalSecondStepNoticeDirectory.php`;
  `Messenger/Maintenance/AlertAdministratorsOfLockouts{Message,Handler}.php`, `IdentityMaintenanceSchedule.php`;
  `Mail/SymfonyAccountLockedEmailSender.php`, `Mail/SymfonySecondStepNoticeEmailSender.php`.
- Config and registries: `config/services.yaml` (observability binding of `AlertOtherAdministratorsBestEffort`),
  `.audit-evidence-actions` (`ACCOUNT_LOCKOUT_ADMINISTRATORS_ALERTED => ordinary`), `SensitiveRecipientAddressGateTest`
  (six sites), `BestEffortReportChannelGateTest` (`AlertOtherAdministratorsBestEffort.php`). Unchanged and still true:
  `SubjectAuditWriteSerialisationGateTest`, `AuditMetadataKey`, `.person-reference-policy`,
  `.person-address-parameter-policy`, `.persistent-transport-policy`, `php.lint.schedule-consumption`, Behat budgets.
- Records: ADR `two-step-verification.md` (D5 notices, D6 trimmed to decisions, D7/D8 trimmed, D9; 171 lines),
  `PRODUCTION_SECURITY_CHECKLIST.md` §7, `docs/architecture-api.md`, `docs/deployment-guide.md`, `SPEC.md` CAP-7, the
  memlog, and the count-free scheduler-pin wording in `CLAUDE.md`, `api/CLAUDE.md`, `docs/claude-code-quickref.md`,
  `compose.prod.yaml`, `ScheduleConsumptionGateTest`, `tests/Support/ScheduleConsumption.php`.

## Acceptance → test matrix

Paths under `api/tests/`.

| # | Acceptance | Test |
|---|---|---|
| 1 | A sign-in lockout of an `ADMIN` alerts every other active administrator, not the locked one, within one tick, and the delivery is recorded | `Unit/…/Application/AlertAdministratorsOfLockoutsTest::everyOtherActiveAdministratorIsAlertedAndTheDeliveryRecorded`; `Functional/Iam/Identity/PrivilegedLockoutAlertFunctionalTest::testEveryOtherActiveAdministratorIsAlertedOnceAndTheLockedOneIsNot` |
| 2 | A locked-but-active administrator is a recipient | `PrivilegedLockoutAlertFunctionalTest` (first case); `DbalAdministratorAddressBookTest` |
| 3 | Once per locked identity per day; a lockout inside the window held and alerted once after it; a later lockout past the window alerted again | `AlertAdministratorsOfLockoutsTest::aLockoutInsideTheWindowWaitsForTheWindowAndIsThenAlertedOnce`; `Unit/…/Domain/Entity/UserPrivilegedLockoutAlertTest::aLockoutInsideTheWindowIsHeldUntilTheWindowLapses`; `PrivilegedLockoutAlertFunctionalTest::testALaterLockoutPastTheWindowIsAlertedAgain` |
| 4 | The alert discharges the lockout it reported; one tripped in flight, same second included, stays owed | `AlertAdministratorsOfLockoutsTest::aLockoutTrippedWhileTheAlertIsInFlightStaysOwed`; `UserPrivilegedLockoutAlertTest::anAlertDischargesOnlyTheLockoutItReported` |
| 5 | No alert for a non-`ADMIN` lockout; attempts below the lock owe nothing | `AlertAdministratorsOfLockoutsTest::aMembersLockoutAlertsNobody`; `UserPrivilegedLockoutAlertTest::onlyALockTrippedWhileHoldingAdminIsOwedTheAlert`, `…attemptsThatDoNotTripTheLockOweNothing`; `PrivilegedLockoutAlertFunctionalTest::testAMembersLockoutAlertsNobody` |
| 6 | Lifted, demoted or suspended before the tick: still alerted | `AlertAdministratorsOfLockoutsTest::aLockoutLiftedOrAnIdentityDemotedBeforeTheTickIsStillAlerted`; `UserPrivilegedLockoutAlertTest::aLiftedLockStaysOwedAndAnAlertDischargesIt`; `PrivilegedLockoutAlertFunctionalTest::testALockoutLiftedBeforeTheTickIsStillAlerted` |
| 7 | The failing sign-in does no mail work and stamps the row | `PrivilegedLockoutAlertFunctionalTest::testTheFailingSignInStampsTheRowAndMailsNothing` (through `LoginAttemptRegistrar`) |
| 8 | Second-step lock lifted by a recovery code before the tick: one past-tense mail to the owner (standing for the cleared refusals), administrators alerted, then discharged | `Unit/…/Domain/Entity/TotpFactorLiftedLockNoticeTest::aLockLiftedBeforeItWasToldStaysOwedUntilANoticeReportsIt`, `…aLockToldBeforeItWasLiftedOwesNothingMore`, `…aNoticeOfTheLaterLockAlsoDischargesTheLiftedOne`, `…aNoticeOfTheLiftedLockAloneLeavesTheLaterOneOwed`; `NotifySecondStepLiftedLockNoticesTest::aLockLiftedByARecoveryCodeBeforeTheTickIsStillToldAndAlerted`, `…aLiftedLockWhoseOwnersMailFailedLeavesTheClearedRefusalsOwed`; `NotifySecondStepRecoveryNoticesTest::aCodeThatLiftedALockIsToldWithTheRefusalsItCleared` (updated); `Functional/Iam/Identity/LiftedSecondStepLockNoticeFunctionalTest` |
| 9 | A disable proven by the lifting code: the owner's disable notice tells the lock; the administrators of an `ADMIN` alerted, nobody else's; an unreadable address book never fails it | `DisableTotpFactorAdministratorAlertTest::anAdministratorsLockLiftedByTheCodeThatDisablesIsAlertedToTheOtherAdministrators`, `…aMembersLockLiftedByTheCodeThatDisablesIsToldToItsOwnerAlone`, `…anUnreadableAddressBookNeverFailsTheCommittedDisable`; `Functional/Iam/Identity/TotpDisableFunctionalTest::testALockedFactorRefusesAnAppCodeAndARecoveryCodeDisablesIt` (updated) |
| 10 | A reset of an `ADMIN`'s factor that owed a lock alert sends it too; an unreadable address book never fails it | `Unit/…/Application/ResetSecondFactorAdministratorAlertTest` (four cases, the moved reset-alert case included); `AlertOtherAdministratorsBestEffortTest` |
| 11 | Mail failure is best effort: nothing reached → nothing stamped or recorded, retried; one reached → stamped | `AlertAdministratorsOfLockoutsTest::theWindowIsStampedOnlyBehindASendThatReachedSomeone`; `SendAccountLockedEmailBestEffortTest::testTheAdministratorAlertReportsItsOutcomeAndLogsAFailureWithoutTheRecipient`; `SendSecondStepNoticeEmailBestEffortTest` |
| 12 | No other administrator: discharged and saved; identity gone: nothing | `AlertAdministratorsOfLockoutsTest::withNoOtherAdministratorTheAlertIsDischarged`, `…anIdentityGoneSinceItWasListedIsAlertedNothing` |
| 13 | Nothing exercisable, no account named | `SymfonyAccountLockedEmailSenderTest::testTheAdministratorAlertNamesNoAccountAndCarriesNothingExercisable`; `SymfonySecondStepNoticeEmailSenderTest::testTheLiftedLockNoticeTellsTheLockInThePastAndSendsItsOwnerToChangeThePassword`, `…testTheAdministratorAlertNamesNobody` |
| 14 | Wired on the identity tick | `IdentityMaintenanceScheduleTest`; the functional tests drive the handlers |
| 15 | Registries agree | `SensitiveRecipientAddressGateTest`, `BestEffortReportChannelGateTest`, `SubjectAuditWriteSerialisationGateTest`, `php.lint.audit-evidence`, `ScheduleConsumptionGateTest` |

## Review record

CI round 1 on `7eb0d605` and the three review layers (Blind Hunter, Edge Case Hunter, Acceptance Auditor) ran in the
director's session on 2026-12-01; the director decided D-a to D-h under the owner's delegation. Every item below is
applied on the branch after `7eb0d605`.

| # | Finding (source) | Resolution |
|---|---|---|
| CI-1 | Rector: three files (assertInstanceOf over assertNotNull, quote escape, blank line before assignment sets) | applied |
| CI-2 | PHPMD: `TotpFactor` 404 lines; `else` in a test helper | docblocks tightened and the lift written through `untoldLock()` (394 lines); `??=` default closure |
| CI-3 | PHPUnit: injected `FixedClock` disagreeing with the ambient clock | the sweep helper `SystemClock::set()`s the tick's instant first |
| CI-4 | PHPUnit: disable notice now says "had locked"; three owner mails for one lifting | "had locked" kept and the functional test aligned; the lifted-lock notice absorbs the cleared-refusals notice for the same lifting (one mail), tests updated deliberately |
| D-a / F7 | No evidence that the administrators were told | `ACCOUNT_LOCKOUT_ADMINISTRATORS_ALERTED` per delivered alert; §7 and docs no longer say otherwise |
| D-b / F6 | Window vs once-per-lock ambiguous; deployment guide wrong | sign-in windowed, second-step once per lock; `SPEC.md` CAP-7 re-derived; guide fixed |
| D-c / F13 | Who closed the §7 lift item | the director under the owner's delegation; memlog |
| D-d / Blind 2 | Privilege read at the trip vs at the tick | kept; ADR D9 and §7 |
| D-e / Blind 4, 7 | Decoy window, flood bound, per-row starvation | accepted in §7 |
| D-f / Edge 4, Blind 3 | Post-commit alert could 500 a committed disable/reset | `AlertOtherAdministratorsBestEffort` |
| D-g / Edge 5, Blind 1 | A reset deleting an owed lock alert lost it | the reset sends the lock alert too |
| D-h / Edge 3, Blind 6 | Stamp could discharge a lockout tripped in flight or in the same second | `privileged_lockout_reported_at`, discharge by the lockout read |
| F4 | Address list as a parameter without `#[SensitiveParameter]` | loop inlined |
| F5 | Schedule docblock "only two share a table" | reworded |
| F8 / Blind 5 | AC10 not proven through the sign-in path; ambient rows | `LoginAttemptRegistrar` case; ambient lockout stamps cleared inside the rolled-back transaction |
| F9 | Demoted before tick; discharge not asserted saved | both tested |
| F10 / Edge 9 | Functional recipients not filtered to seeded addresses | filtered |
| F11 | Docblock attributed the lifted-lock behaviour to the owner | attributed to the director under delegation |
| F12 | §7 acceptance unnamed; erasure path missing | named, path added |
| F14 / Edge 6 | Migration comment change-relative; no `IF [NOT] EXISTS` | rewritten |
| Edge 7 | Re-lock arm untested end to end | functional case |
| Edge 8 | Later-lock discharge never exercised alone | split into two cases |
| Edge 2 | `TotpFactor` class length | 394 lines, no suppression needed |
| Auditor | Scheduler-pin wording counted ticks | count-free in all six places, naming the three ticks that mail before stamping (own wording: the Auditor's exact texts were not in the hand-off) |
| CI-5 | `StackedDocblockGateTest`: the moved reset-alert case left its docblock above another test | docblock moved with its test into `ResetSecondFactorAdministratorAlertTest` |
| CI-6 | Functional: no `ACCOUNT_LOCKOUT_ADMINISTRATORS_ALERTED` row in `PrivilegedLockoutAlertFunctionalTest` | root cause in the test, not production: `DbalIdentityRowLock` runs in a transaction of its own and throws `LogicException` inside an open one, which `RecordLockoutNoticeAuditBestEffort` swallows by design (a post-send projection must not fail the tick), so the test's outer rolled-back transaction made the row unwritable. Seeds are now committed and deleted in `tearDown` (identity, audit, events), as the other lockout-notice functional tests do; ambient lockouts are marked reported in `setUp` |
| CI-7 | PHPMD `TooManyPublicMethods` on three test classes | split, no suppression: `DisableTotpFactorAdministratorAlertTest` (scene shared through `DrivesTheTotpDisable`), `NotifySecondStepLiftedLockNoticesTest`, `TotpFactorLiftedLockNoticeTest` |
| Auditor | ADR over length | D6 current state left to `architecture-api.md`, D5 arithmetic to §7, D7/D8/D9 trimmed: 171 lines |

## Spec Change Log

- 2026-12-01: implemented (`7eb0d605`); status `in-review`.
- 2026-12-01: CI round 1 and the review round applied (table above); `SPEC.md` CAP-7 re-derived (D-b). Status stays
  `in-review`.

## Verification

Not run locally: the session has PHP 8.3, no `api/vendor` and no Docker, so no PHPStan, PHPUnit, Behat, Rector,
php-cs-fixer, PHPMD, deptrac or migration ran. `php -l` passed on every changed PHP file and lines were checked at
≤ 120 characters. CI judges the rest.
