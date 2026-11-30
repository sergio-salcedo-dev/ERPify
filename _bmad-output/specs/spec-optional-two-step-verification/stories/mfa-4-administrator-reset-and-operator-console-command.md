---
title: 'mfa-4: Administrator reset and operator console command'
type: 'feature'
created: '2026-11-30'
status: 'in-review'
baseline_commit: '49bce7d7'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/specs/spec-optional-two-step-verification/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-optional-two-step-verification/integration-points.md'
  - '{project-root}/docs/adr/two-step-verification.md'
  - '{project-root}/docs/adr/administrative-recovery-channel.md'
---

> **Spec checkpoint passed — the owner approved the plan on 2026-11-30 with three answers** (memlog): the reset also
> revokes every session of the target, inside its transaction; the back-office button goes to mfa-6, and mfa-4 adds
> `secondFactorEnabled` to the user detail; the other active administrators are alerted when the target holds
> `ADMIN`. Implemented on the branch; the three review layers are owed.

<intent-contract>

## Intent

**Problem:** an owner who has lost both the authenticator and every recovery code was shut out of every sign-in and
every password re-proof for good. The hard lock (D5) was lifted only by a recovery code, so a lost device plus a
tripped lock had no way out either (`PRODUCTION_SECURITY_CHECKLIST.md` §7, "No deployment … before mfa-4").

**Approach:** one use case, `ResetSecondFactor`, deletes the target's enabled factor row, retires its key and revokes
every session of the target in one transaction, then tells the owner, and the other active administrators for an
`ADMIN` target. There are two drivers. A back-office route lets another administrator run it after re-proving
their own password and code (`ProveActorPassword`, D11), and refuses self-targeting before the transaction
(`UnlockUserAccount`'s pattern). An operator console command runs it by email as `system`, for the case where no
other administrator exists.

**Contract:** `stories.yaml` entry `mfa-4` (re-derived with the owner's answers), read with `SPEC.md` CAP-5 and
CAP-9. The evidence-or-exclusion treatment for the key is mfa-3's exclusion (ADR D8): the tombstone is
`DestroyReason::CredentialRetired` on its `TotpFactor:` scope, and no erasure evidence is written.

## Route

`POST /api/v1/backoffice/users/{id}/second-factor/reset`, `backoffice_user_reset_second_factor`,
`#[IsGranted('users.resetSecondFactor')]`. This is a new permission, ADMIN only, in `PermissionCatalog` and
`StaticAuthorizationPolicy`. Body `{currentPassword, code?}` (`ResetSecondFactorRequest`, `#[StrictRequestPayload]`).
Order: the permission, then `CurrentPasswordProofThrottle`, then `ProveActorPassword` (the caller's password, then the
caller's own code), then `ResetSecondFactor::run($id)`. The proof comes before the id is read, so the route is never
an existence oracle.

| Case | Answer |
|---|---|
| Reset of an enabled factor, locked or not | **204**. The row, its codes and its key are gone (`credential-retired`), every session of the target is revoked, and `SECOND_FACTOR_RESET` is recorded. The owner is mailed; every other active administrator is alerted when the target holds `ADMIN` |
| Missing permission | 403 `forbidden`, nothing spent |
| Wrong caller password / caller's code missing or refused | 403 `invalid-current-password` / `invalid-second-factor-code`, before the target is read |
| Shared password budget spent | 429 |
| Malformed id / no identity | 400 `invalid-uuid` / 404 `user-not-found`, after the proof |
| Id is the caller's own | **409 `self-second-factor-reset-forbidden`**, before the transaction; security row from `SelfTargetedActRefusalAuditListener` |
| No factor, or only a pending one | 409 `second-factor-not-enrolled` |

Credential proof: `credential-affecting`, the authority half of D11. The route is pinned with the three authority
routes in `CredentialProofGateTest` (fourteen pinned routes in all).

</intent-contract>

## Decisions taken here (named for review)

- **Sessions revoked inside the transaction (owner, 2026-11-30).** `ResetSecondFactor` calls the published
  `RevokeAllSessions` directly, not the best-effort wrapper, after the factor row is held. Its nested unit of work
  re-holds the identity row (`FOR KEY SHARE`, already held `FOR UPDATE`) and locks the active sessions. The order is
  identity → factor → sessions. A revoke that fails rolls the reset back. Unlike a password change, the reset changes
  no credential, so nothing would sign a session out natively behind a failed best-effort revoke. This adds a new
  cross-context seam, `.bounded-context-allowlist` and `deptrac.yaml` `skip_violations`. When a live session existed,
  the revocation appends `AllSessionsRevoked` to `event_store` (the existing, unrouted event).
- **The alert includes the acting administrator.** `AdministratorAddressBook::activeAdministratorsOtherThan($target)`
  excludes only the target. A caller whose session was stolen is the person best placed to notice an act they did
  not make. The console path alerts the same set (actor `system`). The alert names no account and no actor, and it
  is sent only when the target holds `ADMIN` (read under the lock).
- **Owner mail** (`sendFactorResetNotice`): it says an administrator reset the factor and that every session was
  ended, and carries `UntoldSecondStepFacts`, the same owed facts as the disable notice. It is best effort and sent
  after the commit. The owed-facts sentence is now one private method shared by the disable and reset notices (boy
  scout, same file).
- **No helper is shared with `DisableTotpFactor`** (Rule of Three: two callers). The reset joins
  `CredentialRetiredDestroyReasonGateTest`'s pin by name.
- **A pending factor is no reset** (409, as the disable). The target's status is not checked, and the email-keyed
  lockout is untouched (`users.unlock` stays its lever).
- **`secondFactorEnabled`** on `UserDetailResource` is read by `UserResourceMapper` through
  `TotpFactorRepository::hasEnabledFactor()`, unlocked. It is a display hint, and the reset decides under the lock.
  Because `toDetailResource` also serves the roles and status PATCHes, those responses carry it too. Each of the
  three costs one query (the Behat budgets moved by +1).
- **Console** `identity:second-factor:reset <email> [--dry-run] [--force]` extends `ConfirmedErasureCommand`: the
  reset irreversibly destroys a key, so it takes the erasure confirmation sequence. It reads no secret. The lookup
  runs inside `try`, so failures stay off the console's CRITICAL path. Exit codes: 0 reset or nothing to reset, 1
  failed, 2 address naming nobody or a run that needs `--force`. Argv redaction is structural and needs no change.

## Code map

Paths under `api/`.

- Domain: `src/Iam/Identity/Domain/Exception/SelfSecondFactorResetForbidden.php`.
- Application: `ResetSecondFactor.php`; `SecondStepNoticeEmailSender.php` and `SendSecondStepNoticeEmailBestEffort.php`
  (`sendFactorResetNotice`, `sendFactorResetAdministratorAlert`); `Resource/UserDetailResource.php`
  (`secondFactorEnabled`).
- Infrastructure: `Controller/UserResetSecondFactorController.php`, `Http/ResetSecondFactorRequest.php`,
  `Cli/ResetSecondFactorCommand.php`, `Http/UserResourceMapper.php` (factor read), `Mail/SymfonySecondStepNoticeEmailSender.php`,
  `Security/{PermissionCatalog,StaticAuthorizationPolicy}.php`.
- Registries: `.route-manifest.json`, `.credential-proof-policy` (line + header), `.audit-evidence-actions`
  (`SECOND_FACTOR_RESET => ordinary`), `.person-address-parameter-policy` (`ResetSecondFactorCommand::resetAndReport($email)`),
  `.bounded-context-allowlist`, `tools/deptrac/deptrac.yaml`.
- Gates and tests updated: `CredentialProofGateTest` (authority pin), `CredentialRetiredDestroyReasonGateTest`
  (+`ResetSecondFactor.php`), `SubjectAuditWriteSerialisationGateTest` (`locking-read`, 15 sites),
  `SensitiveRecipientAddressGateTest` (6 sites), `SelfTargetedRefusalMarkerGateTest` (5),
  `SelfTargetedActForbiddenTest`, `PermissionCatalogTest`, `StaticAuthorizationPolicyUsersResourceTest`,
  `UserResourceMapperTest`, `UserRowContractTest`, `UserPatch{Roles,Status}ControllerTest`,
  `SendSecondStepNoticeEmailBestEffortTest`, `SymfonySecondStepNoticeEmailSenderTest`, the recording double, and
  `features/backoffice/users/{get,roles,status}.feature` (7 elements, query budgets +1).
- Unchanged: `.person-reference-policy`, `PersonReferenceSource`, `.persistent-transport-policy`, `AuditMetadataKey`,
  `.audit-resource-types`, `.public-access-exemptions`, `csrf.yaml`, `rate_limiter.yaml`. **No migration.**
- Records: ADR `two-step-verification.md` (status, D6, D8, Consequences), `docs/api-error-contract.md`,
  `docs/architecture-api.md`, `docs/rules/security.md`, `docs/deployment-guide.md`, `docs/claude-code-quickref.md`,
  `docs/development-guide-api.md`, `api/docs/postman`, `PRODUCTION_SECURITY_CHECKLIST.md` §7 (the "before mfa-4" item
  closed; two residuals added; three items reworded), root `CLAUDE.md`, `SPEC.md` CAP-5/CAP-8, `stories.yaml` mfa-4/mfa-6.

## Acceptance → test matrix

Paths under `api/tests/`.

| # | Acceptance | Test |
|---|---|---|
| 1 | Another administrator's reset deletes the row and codes, tombstones the key `credential-retired`, ends every session; 204 | `Functional/Iam/Identity/SecondFactorResetFunctionalTest::testAnotherAdministratorResetsTheFactorEndsTheTargetsSessionsAndRetiresItsKey`; `Unit/…/Application/ResetSecondFactorTest::anotherAdministratorsResetDeletesTheFactorRetiresItsKeyAndEndsEverySession` |
| 2 | Row, key and sessions inside one unit of work | `ResetSecondFactorTest::theRowItsKeyAndTheSessionsGoInsideTheUnitOfWork` |
| 3 | Identity → factor → sessions lock order; both rows held while deciding | `ResetSecondFactorTest::theIdentityRowThenTheFactorRowThenTheSessionsAreLocked`; `Functional/…/SecondFactorResetLockFunctionalTest` (second connection, `NOWAIT`) |
| 4 | Afterwards the target signs in with the password alone | `SecondFactorResetFunctionalTest::testTheTargetThenSignsInWithThePasswordAlone` |
| 5 | A locked factor is reset and the lock told | `SecondFactorResetFunctionalTest::testALockedFactorIsResetAndTheLockIsTold`; `ResetSecondFactorTest::theOwnerIsToldAfterTheCommitWithWhatTheRowStillOwed` |
| 6 | Self-target: 409 before any transaction, nothing removed | `ResetSecondFactorTest::aSelfResetIsRefusedBeforeTheTransaction`; `SecondFactorResetFunctionalTest::testASelfResetIsRefusedAndRemovesNothing`; `SelfTargetedActForbiddenTest` |
| 7 | Caller proof first (budget, password, caller's code) before the id is read | `Unit/…/Controller/UserResetSecondFactorControllerTest`; `SecondFactorResetFunctionalTest::testAWrongCallerPasswordIsRefusedBeforeTheTargetIsRead`, `…testACallerHoldingAFactorMustProveItsCode` |
| 8 | 409 no/pending factor, 404, 400 after the proof; 403 without the permission | `ResetSecondFactorTest` (`aPendingFactorIsNoReset`, `anIdentityWithoutAFactorIsNoReset`, `anAbsentIdentityIsNotFound`, `aMalformedIdIsRefusedBeforeAnythingIsRead`); `SecondFactorResetFunctionalTest::testAProvenCallerIsToldOfAnAbsentFactorAnAbsentIdentityAndAMalformedId`, `…testAnIdentityWithoutThePermissionIsRefused` |
| 9 | Audited `SECOND_FACTOR_RESET`, no metadata, actor = caller or `system` | `ResetSecondFactorTest` (metadata `[]`, `theConsolesSystemActorResets`); `SecondFactorResetFunctionalTest` (`resetRowsActedBy`); `ResetSecondFactorCommandTest` (`actor_type = 'system'`) |
| 10 | Owner mailed after the commit, saying the sessions ended, nothing exercisable; a mailer outage keeps the reset | `ResetSecondFactorTest::theOwnerIsToldAfterTheCommitWithWhatTheRowStillOwed`, `…aMailerOutageDoesNotUndoTheCommittedReset`; `SymfonySecondStepNoticeEmailSenderTest::testTheResetNoticeSaysTheSessionsEndedAndCarriesWhatTheRowStillOwed`; `SendSecondStepNoticeEmailBestEffortTest` |
| 11 | ADMIN target: every other active administrator alerted, the caller included, no account named; non-ADMIN: nobody | `ResetSecondFactorTest::anAdministratorsResetAlertsEveryOtherActiveAdministratorTheActingOneIncluded`; `SecondFactorResetFunctionalTest::testAnAdministratorTargetAlertsTheOtherActiveAdministratorsTheCallerIncluded`; `SymfonySecondStepNoticeEmailSenderTest::testTheResetAlertNamesNobody` |
| 12 | The reconciler stays silent on the reset's tombstone; only the disable, the reset and the reconciler name the label | `SecondFactorResetFunctionalTest` (first case); `Unit/Gate/CredentialRetiredDestroyReasonGateTest` |
| 13 | Console: sole administrator reset as `system`, no secret read, sessions ended | `Functional/…/ResetSecondFactorCommandTest::testItResetsTheSoleAdministratorsFactorAsTheSystemAndEndsItsSessions` |
| 14 | Console: dry run, unaskable run without `--force` (2), answer "no", address naming nobody (2), nothing to reset (0) | `ResetSecondFactorCommandTest` (one case each) |
| 15 | `secondFactorEnabled` on the detail: an enabled factor only | `UserResourceMapperTest::testDetailResourceStatesWhetherTheIdentityHoldsAnEnabledSecondFactor`; `features/backoffice/users/get.feature`; `SecondFactorResetFunctionalTest` (before/after) |
| 16 | Registries agree | `CredentialProofGateTest`, `SubjectAuditWriteSerialisationGateTest`, `SensitiveRecipientAddressGateTest`, `PersonAddressParameterGateTest`, `SelfTargetedRefusalMarkerGateTest`, the permission tests, `php.lint.route-manifest`, `php.lint.audit-evidence`, `php.lint.bounded-context`, `php.deptrac`, `ConfirmationGuardAdjacencyGateTest` |

## Spec Change Log

- 2026-11-30: planned for the spec checkpoint (`66245a63`).
- 2026-11-30: the owner's three answers recorded in the memlog; implemented on the branch; `SPEC.md` CAP-5/CAP-8 and
  `stories.yaml` mfa-4/mfa-6 re-derived. Status `in-review`.

## Verification

Not run locally: the session has PHP 8.3, no `api/vendor` and no Docker, so no PHPStan, PHPUnit, Behat, Rector,
php-cs-fixer, PHPMD, deptrac or `debug:router` ran. `php -l` passed on every changed PHP file, and lines were
checked at ≤ 120 characters. The route manifest line was written by hand, sorted. CI judges the rest. The Behat query
budgets in `get`, `roles` and `status` features were raised by one by reasoning (one `COUNT` query per detail
response), not by measurement.
