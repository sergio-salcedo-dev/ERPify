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
> `ADMIN`. Implemented on the branch; the three review layers ran in the director's session and the patch round below
> applied them, with three more owner decisions (locked-factor confirmation, the caller in the alert, the factorless
> administrator residual accepted).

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
`StaticAuthorizationPolicy`. Body `{currentPassword, code?, confirmLockedFactor?}` (`ResetSecondFactorRequest`,
`#[StrictRequestPayload]`). Order: the permission, then `CurrentPasswordProofThrottle`, then `ProveActorPassword` (the
caller's password, then the caller's own code), then `ResetSecondFactor::run($id, LockedFactorConfirmation)`. The proof comes before the id is read, so the route is never
an existence oracle.

| Case | Answer |
|---|---|
| Reset of an enabled factor (a locked one only with `confirmLockedFactor: true`) | **204**. The row, its codes and its key are gone (`credential-retired`), every session of the target is revoked, and `SECOND_FACTOR_RESET` is recorded. The owner is mailed; every other active administrator is alerted when the target holds `ADMIN` |
| Missing permission | 403 `forbidden`, nothing spent |
| Wrong caller password / caller's code missing or refused | 403 `invalid-current-password` / `invalid-second-factor-code`, before the target is read |
| Shared password budget spent | 429 |
| Malformed id / no identity | 400 `invalid-uuid` / 404 `user-not-found`, after the proof |
| Id is the caller's own | **409 `self-second-factor-reset-forbidden`**, before the transaction; security row from `SelfTargetedActRefusalAuditListener` |
| No factor, or only a pending one | 409 `second-factor-not-enrolled` |
| Locked factor without `confirmLockedFactor: true` | **409 `second-factor-locked-confirmation-required`**, under the factor's lock, after the proof; nothing written |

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
- **Owner mail** (`sendFactorResetNotice`): neutral — "Two-step verification on your ERPify account was reset" — so
  it holds for the command line too, and it promises no password-only sign-in (the target may be suspended or
  locked out). It says every session was ended and carries `UntoldSecondStepFacts`, the same owed facts as the
  disable notice, plus `lockedWhenDeleted`: a locked factor's reset tells the owner that someone else very likely
  knows the password and to change it now. It is best effort and sent after the commit. The owed-facts sentence is
  one private method shared by the disable and reset notices (boy scout, same file).
- **Locked factor (owner, 2026-11-30).** `LockedFactorConfirmation` (`Given`/`Withheld`) reaches the use case from
  `confirmLockedFactor` or `--confirm-locked`. Withheld over a locked factor raises
  `LockedFactorResetUnconfirmed` (409, `Conflict`) inside the transaction after the factor lock, so it rolls
  back with nothing written and answers only a caller who proved the password.
- **The mint-time window (Edge #7 / Blind #2) is recorded, not closed.** Refusing an accepted `SecondStep` at mint
  when no factor exists any more would add a read to every second-step sign-in, and it would close nothing: that
  login held the password and a code, so it gains nothing the password alone does not give after the reset. The
  untouched per-identity code budget is recorded with it (§7, ADR D6).
- **No helper is shared with `DisableTotpFactor`** (Rule of Three: two callers). The reset joins
  `CredentialRetiredDestroyReasonGateTest`'s pin by name.
- **A pending factor is no reset** (409, as the disable). The target's status is not checked, and the email-keyed
  lockout is untouched (`users.unlock` stays its lever).
- **`secondFactorEnabled` and `secondFactorLocked`** on `UserDetailResource` are read by `UserResourceMapper` through
  `TotpFactorRepository::stateOf()` (`SecondFactorState`), one unlocked statement. They are a display hint, and the
  reset decides under the lock. Because `toDetailResource` also serves the roles and status PATCHes, those responses
  carry them too. Each of the three costs one query (the Behat budgets moved by +1, unchanged by the second bit).
- **Command line** `identity:second-factor:reset <email> [--dry-run] [--force] [--confirm-locked]` extends
  `ConfirmedErasureCommand`, which gained `actVerb()`/`actPastParticiple()` hooks so it prints reset wording. The
  preflight now runs before anything reads the subject, as `EraseIdentitySubjectCommand` does; only `--dry-run` reads
  first (it was asked for, and reports enabled / locked). It reads no secret. Every read runs inside `try`. Exit
  codes: 0 reset or nothing to reset, 1 a read or the reset failed, 2 an address naming nobody, a locked factor
  without `--confirm-locked`, or a run that needs `--force`. Argv redaction is structural and needs no change.

## Code map

Paths under `api/`.

- Domain: `Exception/{SelfSecondFactorResetForbidden,LockedFactorResetUnconfirmed}.php`,
  `Enum/SecondFactorState.php`, `Repository/TotpFactorRepository.php` (`stateOf`).
- Application: `ResetSecondFactor.php`; `SecondStepNoticeEmailSender.php` and `SendSecondStepNoticeEmailBestEffort.php`
  (`sendFactorResetNotice`, `sendFactorResetAdministratorAlert`); `Resource/UserDetailResource.php`
  (`secondFactorEnabled`, `secondFactorLocked`); `LockedFactorConfirmation.php`; `UntoldSecondStepFacts.php`
  (`lockedWhenDeleted`); `Iam/Session/Application/RevokeAllSessions.php` (docblock: the nested caller);
  `Shared/Console/Infrastructure/ConfirmedErasureCommand.php` (act-name hooks).
- Infrastructure: `Controller/UserResetSecondFactorController.php`, `Http/ResetSecondFactorRequest.php`,
  `Cli/ResetSecondFactorCommand.php`, `Http/UserResourceMapper.php` (factor state),
  `Persistence/Doctrine/DoctrineTotpFactorRepository.php` (`stateOf`), `Mail/SymfonySecondStepNoticeEmailSender.php`,
  `Security/{PermissionCatalog,StaticAuthorizationPolicy}.php`.
- Registries: `.route-manifest.json`, `.credential-proof-policy` (line + header), `.audit-evidence-actions`
  (`SECOND_FACTOR_RESET => ordinary`), `.person-address-parameter-policy` (`ResetSecondFactorCommand::{dryRun,
  resetAndReport,identityIdOf}($email)`),
  `.bounded-context-allowlist`, `tools/deptrac/deptrac.yaml`.
- Functional scene shared by the two reset classes: `tests/Functional/Iam/Identity/DrivesTheAdministrativeReset.php`.
- Gates and tests updated: `CredentialProofGateTest` (authority pin), `CredentialRetiredDestroyReasonGateTest`
  (+`ResetSecondFactor.php`), `SubjectAuditWriteSerialisationGateTest` (`locking-read`, 15 sites),
  `SensitiveRecipientAddressGateTest` (6 sites), `SelfTargetedRefusalMarkerGateTest` (5),
  `SelfTargetedActForbiddenTest`, `PermissionCatalogTest`, `StaticAuthorizationPolicyUsersResourceTest`,
  `UserResourceMapperTest`, `UserRowContractTest`, `UserPatch{Roles,Status}ControllerTest`,
  `SendSecondStepNoticeEmailBestEffortTest`, `SymfonySecondStepNoticeEmailSenderTest`, the recording double, and
  `features/backoffice/users/{get,roles,status}.feature` (8 elements, query budgets +1), the detail key-set goldens
  (`UserDetailResponseGoldenFunctionalTest`, `UserPatch{Roles,Status}FunctionalTest`,
  `UserEntityNeverReachesTheSerializerStructuralTest`), `DoctrineTotpFactorRepositoryTest`, the probing and
  in-memory factor repositories, `ConfirmationGuardAdjacencyGateTest` (docblock). The PWA's `isUserPrimitives`
  guard admits the extra fields; its type gains them with mfa-6.
- Unchanged: `.person-reference-policy`, `PersonReferenceSource`, `.persistent-transport-policy`, `AuditMetadataKey`,
  `.audit-resource-types`, `.public-access-exemptions`, `csrf.yaml`, `rate_limiter.yaml`. **No migration.**
- Records: ADR `two-step-verification.md` (status, D6, D8, Consequences), `docs/api-error-contract.md`,
  `docs/architecture-api.md`, `docs/rules/security.md`, `docs/deployment-guide.md`, `docs/claude-code-quickref.md`,
  `docs/development-guide-api.md`, `api/docs/postman`, `PRODUCTION_SECURITY_CHECKLIST.md` §7 (the "before mfa-4" item
  closed; four residuals added; three items reworded), root `CLAUDE.md`, `SPEC.md` CAP-5/CAP-8, `stories.yaml`
  mfa-4/mfa-6.

## Acceptance → test matrix

Paths under `api/tests/`.

| # | Acceptance | Test |
|---|---|---|
| 1 | Another administrator's reset deletes the row and codes, tombstones the key `credential-retired`, ends every session; 204 | `Functional/Iam/Identity/SecondFactorResetFunctionalTest::testAnotherAdministratorResetsTheFactorEndsTheTargetsSessionsAndRetiresItsKey`; `Unit/…/Application/ResetSecondFactorTest::anotherAdministratorsResetDeletesTheFactorRetiresItsKeyAndEndsEverySession` |
| 2 | Row, key and sessions inside one unit of work | `ResetSecondFactorTest::theRowItsKeyAndTheSessionsGoInsideTheUnitOfWork` |
| 3 | Identity → factor → sessions lock order; both rows held while deciding | `ResetSecondFactorTest::theIdentityRowThenTheFactorRowThenTheSessionsAreLocked`; `Functional/…/SecondFactorResetLockFunctionalTest` (second connection, `NOWAIT`) |
| 4 | Afterwards the target signs in with the password alone and enrols again (201) | `SecondFactorResetFunctionalTest::testTheTargetThenSignsInWithThePasswordAlone` |
| 5 | A locked factor is reset only on an explicit confirmation (409 otherwise, decided under the lock), and the owner is told to change the password now | `SecondFactorResetConfirmationFunctionalTest::testALockedFactorIsResetOnlyWhenTheCallerConfirmsIt`; `ResetSecondFactorTest::aLockedFactorIsNotResetWithoutAnExplicitConfirmation`, `…aConfirmedResetOfALockedFactorTellsTheOwnerAfterTheCommit`, `…aConfirmationIsIgnoredForAFactorThatIsNotLocked`; `SymfonySecondStepNoticeEmailSenderTest::testTheResetOfALockedFactorTellsTheOwnerToChangeThePasswordNow` |
| 6 | Self-target: 409 before any transaction, nothing removed, the `SELF_TARGETED_ACT_REFUSED` row written | `ResetSecondFactorTest::aSelfResetIsRefusedBeforeTheTransaction`; `SecondFactorResetFunctionalTest::testASelfResetIsRefusedAndRemovesNothing`; `SelfTargetedActForbiddenTest` |
| 7 | Caller proof first (budget, password, caller's code) before the id is read | `Unit/…/Controller/UserResetSecondFactorControllerTest`; `SecondFactorResetFunctionalTest::testAWrongCallerPasswordIsRefusedBeforeTheTargetIsRead`, `…testACallerHoldingAFactorMustProveItsCode` |
| 8 | 409 no/pending factor, 404, 400 after the proof; 403 without the permission | `ResetSecondFactorTest` (`aPendingFactorIsNoReset`, `anIdentityWithoutAFactorIsNoReset`, `anAbsentIdentityIsNotFound`, `aMalformedIdIsRefusedBeforeAnythingIsRead`); `SecondFactorResetFunctionalTest::testAProvenCallerIsToldOfAnAbsentFactorAnAbsentIdentityAndAMalformedId`, `…testAnIdentityWithoutThePermissionIsRefused` |
| 9 | Audited `SECOND_FACTOR_RESET`, no metadata, actor = caller or `system` | `ResetSecondFactorTest` (metadata `[]`, `theConsolesSystemActorResets`); `SecondFactorResetFunctionalTest` (`resetRowsActedBy`); `ResetSecondFactorCommandTest` (`actor_type = 'system'`) |
| 10 | Owner mailed after the commit, neutrally, saying the sessions ended, nothing exercisable; a mailer outage keeps the reset | `ResetSecondFactorTest::aConfirmedResetOfALockedFactorTellsTheOwnerAfterTheCommit`, `…aMailerOutageDoesNotUndoTheCommittedReset`; `SymfonySecondStepNoticeEmailSenderTest::testTheResetNoticeSaysTheSessionsEndedAndCarriesWhatTheRowStillOwed`; `SendSecondStepNoticeEmailBestEffortTest` |
| 11 | ADMIN target: every other active administrator alerted, the caller included, no account named; non-ADMIN: nobody | `ResetSecondFactorTest::anAdministratorsResetAlertsEveryOtherActiveAdministratorTheActingOneIncluded`; `SecondFactorResetConfirmationFunctionalTest::testAnAdministratorTargetAlertsTheOtherActiveAdministratorsTheCallerIncluded`; `SymfonySecondStepNoticeEmailSenderTest::testTheResetAlertNamesNobody` |
| 12 | The reconciler stays silent on the reset's tombstone; only the disable, the reset and the reconciler name the label | `SecondFactorResetFunctionalTest` (first case); `Unit/Gate/CredentialRetiredDestroyReasonGateTest` |
| 13 | Command line: sole administrator reset as `system`, no secret read, sessions ended; an ADMIN target alerts the other active administrators under `system`; case and padding of the address folded | `Functional/…/ResetSecondFactorCommandTest::testItResetsTheSoleAdministratorsFactorAsTheSystemAndEndsItsSessions`, `…testAnAdministratorTargetAlertsTheOtherActiveAdministratorsUnderTheSystemActor`, `…testAnAddressSpelledWithOtherCaseAndPaddingNamesTheSameIdentity` |
| 14 | Command line: dry run reports the lock and wins over `--force`; locked without `--confirm-locked` (2); unaskable run without `--force` (2); answer "no"; address naming nobody (2); nothing to reset (0) | `ResetSecondFactorCommandTest` (one case each) |
| 15 | `secondFactorEnabled` / `secondFactorLocked` on the detail, one statement | `UserResourceMapperTest::testDetailResourceStatesWhetherTheIdentityHoldsAnEnabledOrLockedSecondFactor`; `DoctrineTotpFactorRepositoryTest::testTheStateTellsAPendingAnEnabledAndALockedFactorApart`; the four detail goldens; `features/backoffice/users/get.feature`; `SecondFactorResetFunctionalTest` (before/after) |
| 15b | A failure of the reset's last write rolls back the factor, the key, the sessions and the revocation's event together on Postgres | `Functional/…/SecondFactorResetLockFunctionalTest::theWholeResetRollsBackWhenItsLastWriteFails` |
| 16 | Registries agree | `CredentialProofGateTest`, `SubjectAuditWriteSerialisationGateTest`, `SensitiveRecipientAddressGateTest`, `PersonAddressParameterGateTest`, `SelfTargetedRefusalMarkerGateTest`, the permission tests, `php.lint.route-manifest`, `php.lint.audit-evidence`, `php.lint.bounded-context`, `php.deptrac`, `ConfirmationGuardAdjacencyGateTest` |

## Review record

The three layers (Blind Hunter, Edge Case Hunter, Acceptance Auditor) ran in the director's session on 2026-11-30
over `80b0a2a0`, together with CI's first run; the director deduplicated them and the owner decided the open forms.
Every item was applied in the patch round after `80b0a2a0`.

| # | Finding (source) | Resolution |
|---|---|---|
| CI-1 | PHPStan: `??` on an offset `assertCount` narrowed, redundant `assertInstanceOf` (`SecondFactorResetFunctionalTest`) | removed; `$found[0]` read directly |
| CI-2 | Rector: nullable-object ternary, NewlineBeforeNewAssignSet, catch variable names, a non-asserting test | applied; the controller test now asserts the refusal type for each target instead of counting |
| CI-3 | php-cs-fixer / `StackedDocblockGateTest`: an orphan `@param` block above a new test | removed (it belongs to `send()`, which keeps its own) |
| CI-4 | PHPMD CBO 13 on `ResetSecondFactorCommandTest` | reasoned suppression, as the sibling functional tests |
| CI-5 | PHPUnit: four goldens pin the detail key set | updated deliberately, with `secondFactorLocked`; the structural test now pins a key set per view |
| B-MAJOR | Resetting a LOCKED factor hands the account to whoever holds the password, silently (Blind) | owner: `secondFactorLocked` on the detail, explicit confirmation (`confirmLockedFactor` / `--confirm-locked`, else 409 under the lock), owner told to change the password now; residual in §7 and D6 |
| B2 / E7 | A login whose code was accepted just before the reset mints after it; the code budget is not cleared | recorded (§7, D6), not closed: the login holds the password and a code, so it gains nothing; a mint-time read on every sign-in was declined |
| B3 / E3 / F6 | `RevokeAllSessions` docblock described only post-commit callers | docblock names the nested caller and what nesting means |
| B4 | No test proves the nested units roll back together on Postgres | `theWholeResetRollsBackWhenItsLastWriteFails` (failing audit write) |
| B5 / E1 | The command read the subject before the preflight | preflight first; only `--dry-run` reads first; exit 1 documented as "a read or the reset failed" |
| E2 | Owner mail claimed "an administrator" (false on the command line) and promised a password-only sign-in | neutral wording, no promise; non-`ACTIVE` targets stay resettable |
| E4 / F10 | `ConfirmedErasureCommand` printed "nothing was erased" for a reset | `actVerb()` / `actPastParticiple()` hooks; gate docblock updated |
| E5 | No test for an upper-cased or padded address, nor `--dry-run` with `--force` | both added |
| E6 | Seeded keys left in `dek_keystore` | each reset test deletes the scopes it seeded |
| F3 | No proof the target can enrol again | the sign-in test now enrols (201) |
| F4 | The self-refusal's audit row not asserted | asserted (`SELF_TARGETED_ACT_REFUSED`, its `refusal` metadata) |
| F5 | No command-line test of the administrators' alert | added (another active administrator, actor `system`) |
| F7 | ADR D5 said "a reset" ambiguously | "a password reset"; the lift is "the administrative reset (D6)" |
| F8 | "console" used for the back-office UI; deployment guide | "back-office"; the guide says API now, button with mfa-6 |
| F9 | Ordinals, the policy header list, a feature comment | erasures are the tenth–twelfth pins; the reset joins the header's authority paragraph; comments updated |
| F11 | ADR over length | rewrapped and trimmed to 167 lines without dropping a decision |
| CI-6 | Lint round 2 on `440113a4`: phpcs brace on an empty closure; PHPMD class length (`UserPatchRolesFunctionalTest` 402, `SecondFactorResetFunctionalTest` 461), a 31-character catch variable, CBO 13 on `UserResourceMapperTest` | closure spelled on two lines; the goldens' key list on one line; the reset functional class split in two (`SecondFactorResetConfirmationFunctionalTest` holds the locked-factor and alert cases) over a shared `DrivesTheAdministrativeReset` trait; the exception renamed `LockedFactorResetUnconfirmed` (problem type unchanged); reasoned suppression |
| O2 / O3 | The caller in the alert; the factorless administrator residual | owner confirmed and accepted (memlog) |

## Spec Change Log

- 2026-11-30: planned for the spec checkpoint (`66245a63`).
- 2026-11-30: the owner's three answers recorded in the memlog; implemented on the branch; `SPEC.md` CAP-5/CAP-8 and
  `stories.yaml` mfa-4/mfa-6 re-derived. Status `in-review`.
- 2026-11-30: review round applied (table above), with the owner's locked-factor decision; `SPEC.md` CAP-5 and
  `stories.yaml` mfa-4/mfa-6 re-derived again. Status stays `in-review`.

## Verification

Not run locally: the session has PHP 8.3, no `api/vendor` and no Docker, so no PHPStan, PHPUnit, Behat, Rector,
php-cs-fixer, PHPMD, deptrac or `debug:router` ran. `php -l` passed on every changed PHP file, and lines were
checked at ≤ 120 characters. The route manifest line was written by hand, sorted. CI judges the rest. The Behat query
budgets in `get`, `roles` and `status` features were raised by one by reasoning (one `COUNT` query per detail
response), not by measurement; the second bit is read in the same statement, so the patch round leaves them as they
were. The patch round was likewise checked by `php -l`, a line-length scan and a scripted approximation of Rector's
NewlineBeforeNewAssignSet only.
