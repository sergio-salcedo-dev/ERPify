---
title: 'mfa-4: Administrator reset and operator console command'
type: 'feature'
created: '2026-11-30'
status: 'ready-for-dev'
baseline_commit: '49bce7d7'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/specs/spec-optional-two-step-verification/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-optional-two-step-verification/integration-points.md'
  - '{project-root}/docs/adr/two-step-verification.md'
  - '{project-root}/docs/adr/administrative-recovery-channel.md'
---

> **Spec checkpoint pending.** This file is the plan a person reviews before implementation. Paths are under `api/`.

<intent-contract>

## Intent

**Problem:** an owner who has lost both the authenticator and every recovery code is shut out of every sign-in and
every password re-proof for good (`PRODUCTION_SECURITY_CHECKLIST.md` §7, "No deployment … before mfa-4"). The hard
lock (D5) is also lifted only by a recovery code, so a lost device plus a tripped lock has no way out either.

**Approach:** one use case, `ResetSecondFactor`, that deletes the target's enabled factor row and retires its key in
one transaction, exactly as `DisableTotpFactor` does, minus the code proof (the target does not hold one). Two
drivers. A back-office route lets another administrator run it after re-proving their OWN password and code
(`ProveActorPassword`, D11), and it refuses self-targeting before the transaction (`UnlockUserAccount`'s pattern).
An operator console command runs it by email as the `system` actor, for the case where no other administrator exists.

**Contract:** `stories.yaml` entry `mfa-4`, read with `SPEC.md` CAP-5 and CAP-9:

> CAP-5: the admin reset route with caller password re-proof and self-reset refusal, audited, plus the console command
> for the last-administrator case. — Follow UnlockUserAccount for the self-target refusal and ProveActorPassword for
> the caller proof; model the command on organization:administrator:create and add its parameters to
> .person-address-parameter-policy. A reset deletes the factor row and destroys its key in the same transaction, with
> the evidence or reconciler treatment mfa-3 settles for non-erasure TotpFactor: tombstones.

mfa-3 chose reconciler exclusion (ADR D8): the reset labels the tombstone `DestroyReason::CredentialRetired` on its
`TotpFactor:` scope and writes no erasure evidence.

## Route

`POST /api/v1/backoffice/users/{id}/second-factor/reset`, name `backoffice_user_reset_second_factor`.
`UserResetSecondFactorController` goes in `Iam/Identity/Infrastructure/Controller/`, whose `routes.yaml` resource
mounts at `/api/v1`, so the attribute says `/backoffice/users/{id}/second-factor/reset`, as unlock and erase do. It
is a POST because the proof travels in a body (erase's reason). The body is `ResetSecondFactorRequest`
`{currentPassword: string (NotBlank), code?: string}` under `#[StrictRequestPayload]`, the shape of
`EraseIdentityRequest`.

- **Permission:** `#[IsGranted('users.resetSecondFactor')]`. This is a new permission, added to `PermissionCatalog`
  and `StaticAuthorizationPolicy::EXPLICIT_GRANTS` (ADMIN only). Reusing `users.unlock` was discarded: that route is
  `ordinary` and reopens a sign-in, while this one removes a credential and is classified `credential-affecting`. One
  permission over two proof classes would make the unlock row say something about the reset.
- **Action order:** `#[IsGranted]` runs first, so a refused caller spends nothing. Then
  `CurrentPasswordProofThrottle::ensureWithinBudget($actorId)`. Then
  `ProveActorPassword::ensure($actorId, verify, $request->code)`: the caller's password, then the caller's own
  factor's code if the caller holds one. That proof's unit commits before the reset opens its own. Then
  `ResetSecondFactor::run($id)`. The proof comes before the id is validated or looked up, so the 400, 404 and 409
  answers reach only a caller who has proved the password. The route is never an existence oracle (erase's rule).
- **Responses:**

| Case | Answer |
|---|---|
| Reset of an enabled factor (locked or not) | **204**; the row and its codes are gone; key tombstoned `credential-retired`; `SECOND_FACTOR_RESET` recorded |
| No session | 401 `unauthenticated` |
| Missing permission | 403 `forbidden`; nothing spent |
| Missing `currentPassword` | 422 `validation-failed` |
| Wrong caller password | 403 `invalid-current-password`; the code is not evaluated |
| Caller holds a factor, code missing or refused | 403 `invalid-second-factor-code`; a refusal counts on the CALLER's factor |
| Caller's password budget or code budget spent | 429 |
| Malformed id (after the proof) | 400 `invalid-uuid` |
| Id names no identity | 404 `user-not-found` |
| Id is the caller's own | **409 `self-second-factor-reset-forbidden`**, raised before the transaction; the security row comes from `SelfTargetedActRefusalAuditListener` |
| Target holds no factor, or only a pending one | 409 `second-factor-not-enrolled`, as the disable answers; a pending factor gates nothing and closes by itself (D2) |

`SelfSecondFactorResetForbidden extends DomainException implements Conflict, SelfTargetedActForbidden` is new. No new
marker is needed. `SelfTargetedRefusalMarkerGateTest` holds it to the interface on its own.

## Credential-proof classification

`backoffice_user_reset_second_factor :: credential-affecting`. It is the authority half of D11: the caller re-proves
through the controller-called `ProveActorPassword`, never inside the use case, because the console drives the same
use case with no session. It spends the shared `CurrentPasswordProofThrottle` bucket, and the caller's code step
spends `second_factor_code_per_identity` and the caller's persisted counter (D5). No budget of its own is added; D11
discarded that, because a second bucket doubles the guesses against one password. The route is not `code-proof`:
the code it checks belongs to the caller's factor and proves the caller's password re-proof, never the act on the
target. `CredentialProofGateTest`'s authority pin gains the route, so 13 pinned routes become 14.

</intent-contract>

## Use case `ResetSecondFactor::run(string $userId): void` (Application)

1. `Uuid::ensure($userId)`, then `refuseSelfReset`: `ActorContextFactory::current()->isUser($userId)` raises
   `SelfSecondFactorResetForbidden` before any transaction. The console's `system` actor has no id and can never trip
   this refusal.
2. `transactional`: `users->findByIdForUpdate($userId)` raises `UserNotFound` if it finds no row. Then
   `factors->findByUserIdForUpdate($userId)` raises `SecondFactorNotEnrolled` when the factor is absent or not
   enabled. This is the identity row first, then the factor row: the order of mfa-2, of mfa-3 and of the erasure
   (`ErasureLockOrderTest`). The target's status is not checked: resetting the factor of a suspended or deactivated
   identity is harmless and keeps the lever usable before a reactivation.
3. Under those locks: `UntoldSecondStepFacts::owedBy($factor)` reads what the row still owes the owner: codes used,
   refusals cleared, a lock not yet told. The tick can no longer send these once the row is gone. Then
   `factors->remove($factor)`, then `keystore->destroy(TotpSecretVault::scopeOf($factor->scopeId()),
   DestroyReason::CredentialRetired)`, then `auditLogger->log('SECOND_FACTOR_RESET', SECURITY,
   AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $userId))` with no metadata. The actor (an
   administrator or `system`) comes from the actor context. All three commit together or not at all.
4. After the commit, `SendSecondStepNoticeEmailBestEffort::sendFactorResetNotice($ownerEmail, $untold)`. Its text:
   two-step verification was reset by an administrator, the owner can now sign in with the password alone and enrol
   again from the profile, plus the owed facts. It contains no link, code or token and does not name the actor.

The use case is not extracted into a helper shared with `DisableTotpFactor`. Two callers of a three-line block do not
meet the Rule of Three, and the gate below pins both files explicitly.

**Decisions taken here (named for review):**
- **Mail the owner: yes.** A reset removes a protection the owner chose, done by someone else. Stolen
  administrator sessions, rogue administrators and the vendor console are exactly the actors the owner must hear
  about, and the mail also carries the facts the deleted row owed. It is best effort and sent after the commit,
  like the disable's mail.
- **Revoke the target's sessions: no** (D8's reasoning). A reset removes a factor and replaces no credential, so no
  attacker can be holding a session that the reset legitimises. Revoking would sign out a legitimate owner on their
  remaining devices for no gain. A session obtained before the reset needed the code at that time, and nothing a
  session can do changes with the reset.
- **Other administrators are not alerted.** The audit row (with actor) and the target's mail are the detective
  controls. Alerting administrators is mfa-5's surface, scoped to lockouts. Recorded as a residual in §7.
- **The email-keyed lockout is untouched.** `users.unlock` remains the lever for that lockout. The second-step lock
  disappears with the row.

**Concurrency.** A concurrent second step of the target (`VerifySecondStep`, which takes the same two locks in the
same order) is serialised behind the reset. If it commits first, its code was accepted and the reset then deletes the
row. If the reset commits first, the verifier finds no enabled factor and answers "not required", which is the reset's
intended result: the target uses the password alone. A concurrent disable or recovery-code generation by the target
re-reads under the lock and gets 409 `second-factor-not-enrolled`. Of two concurrent resets, the second gets 409. An
erasure that wins leaves the reset a 404. A reset that wins leaves the erasure no factor to report: its tombstone stays
`credential-retired` and outside the reconciliation, which is correct because no erasure retired that key. The
maintenance tick (`NotifySecondStepNotices`) finds no row, and the reset's mail carries the owed facts. A re-enrolment
afterwards creates a new row under a fresh random scope (`EnrolTotpFactor` mints one when no row exists), so it never
touches the tombstoned key. The caller's own proof unit commits before this transaction opens, so even two
administrators resetting each other never nest locks.

## Console command `identity:second-factor:reset`

`ResetSecondFactorCommand` in `Iam/Identity/Infrastructure/Cli/`, modelled on `organization:administrator:create`
(email argument, `#[SensitiveParameter]` on the method holding it, `ThrowableSummary` on failure). It extends
`ConfirmedErasureCommand`, which supplies `--dry-run`, `--force`, the refusal of a run that cannot be asked, and the
guards of `ConfirmationGuardAdjacencyGateTest`. The reset irreversibly destroys the factor's key, and the base's
dry-run sentence "nothing was erased" stays true.

- **Arguments and options:** `email` (required), `--dry-run`, `--force`. **No password and no code, from argv or from
  a prompt.** The operator already holds root, so a password asked here would protect nothing (recovery ADR D5:
  governance, not continuity).
- **Finding the identity:** `Email::fromString`, then `UserRepository::findByEmail` resolves the id and the command
  prints `Identity <id>: second factor enabled | pending | none` before the preflight. Then `ResetSecondFactor::run($id)`
  runs as `system`. The use case re-reads the row under its lock, so the email→id resolution is no check-then-act on
  anything that can change.
- **Exit codes:** 0 when the factor was reset, when the operator asked for the no-op (`--dry-run` or "no"), or when the
  identity holds no enabled factor (a warning saying "nothing to reset"). 1 when the reset was attempted and failed,
  with every `Throwable` caught around the use case. 2 (`INVALID`) for a malformed email, an email naming no identity,
  or a run that needs `--force` and lacks it.
- **Output:** a success line naming the email and the id. The operator typed both.
- **Argv redaction:** nothing to add. `ConsoleCommandRedactionProcessor` reduces any argv the console error listener
  logs to the command name, by structure, and `ConsoleCommandCarrierGateTest` already covers every command. Catching
  `Throwable` keeps the command's own failures on the discarded DEBUG path. The non-normative command roster in §7
  gains a line.
- **`.person-address-parameter-policy`:** `Erpify\Iam\Identity\Infrastructure\Cli\ResetSecondFactorCommand::resetAndReport($email) => sensitive`
  (the one method holding the raw address; `findByEmail` is already registered). A helper that also takes `$email`
  gets its own line.

## Registries, gates and records to touch

- `.route-manifest.json` (`make sf.routes.manifest`). `.credential-proof-policy` (line above).
  `CredentialProofGateTest` (authority pin).
- `.audit-evidence-actions`: `SECOND_FACTOR_RESET => ordinary`. It is not evidence: the reconciler skips the
  tombstone by reason and scope (D8), and nothing prunes against it.
- `CredentialRetiredDestroyReasonGateTest::REFERENCES` gains `Iam/Identity/Application/ResetSecondFactor.php`, and its
  test name and docblock say "the disable, the reset and the reconciler".
- `SubjectAuditWriteSerialisationGateTest`: `'ResetSecondFactor.php' => 'locking-read'`, and `SITES` goes from 14 to 15.
- `SensitiveRecipientAddressGateTest`: `sendFactorResetNotice($recipientEmail)` on the port, the best-effort wrapper
  and `SymfonySecondStepNoticeEmailSender` (three sites).
- `PermissionCatalog`, `StaticAuthorizationPolicy` and their tests (`StaticAuthorizationPolicyUsersResourceTest`,
  `PermissionCatalogCoversEveryGatedRouteTest`).
- `docs/api-error-contract.md`: a self-refusal table row for `self-second-factor-reset-forbidden`, and the route's
  rows (`make php.lint.error-contract`).
- ADR `two-step-verification.md`: D6 records what was built (route, permission, command, mail, no revocation), D8
  says the reset is the second writer, and the status line and Consequences change: the "no deployment before mfa-4"
  sentence goes. `docs/architecture-api.md`, `api/docs/postman` (the request), `docs/deployment-guide.md` (an
  operator runbook line next to `organization:administrator:create`), and `CLAUDE.md`/quickref only if a make target
  is added (none is planned).
- `PRODUCTION_SECURITY_CHECKLIST.md` §7: close "No deployment … before mfa-4". Re-word the hard-lock item ("reopen …
  when mfa-4 changes what unlocks it": the reset now unlocks). Update the `credential-retired` item ("mfa-4's reset
  joins it", now done). Add residuals: a caller without a factor of their own re-proves with the password alone; the
  other administrators are not told of a reset; the console attributes the act to `system` (recovery ADR D5).
- **Unchanged:** `.person-reference-policy`, `PersonReferenceSource`, `.persistent-transport-policy` (no event, no
  new column), `AuditMetadataKey` (no metadata), `.audit-resource-types` (existing subject type),
  `.public-access-exemptions`, `csrf.yaml`, `rate_limiter.yaml`, the Behat step vocabulary (functional PHPUnit, as in
  mfa-3).
- **Migration: none.** No column changes, and `dek_keystore_destroy_reason_check` already admits `credential-retired`
  (mfa-3's `Version20261130120000`).

## Acceptance → test matrix

Paths under `api/tests/`.

| # | Acceptance | Test |
|---|---|---|
| 1 | Another administrator's reset deletes the row and codes and tombstones the key `credential-retired` in one transaction; 204 | `Functional/Iam/Identity/SecondFactorResetFunctionalTest::testAnotherAdministratorResetsTheFactorAndRetiresItsKey`; `Unit/…/Application/ResetSecondFactorTest::theRowAndItsKeyGoInsideTheUnitOfWork` (`TransactionWitnessingKeystore`) |
| 2 | Identity row is locked before the factor row | `ResetSecondFactorTest::theIdentityRowIsLockedBeforeTheFactorRow`; `ErasureLockOrderTest` stays green |
| 3 | After a reset the target signs in with password only, and a new enrolment gets a fresh scope | `SecondFactorResetFunctionalTest::testTheTargetSignsInWithThePasswordAloneAndCanEnrolAgain` |
| 4 | A locked factor (10 refusals) is reset like any other | `SecondFactorResetFunctionalTest::testALockedFactorIsReset` |
| 5 | Self-target answers 409 before any transaction, writes a security row and no `SECOND_FACTOR_RESET` | `ResetSecondFactorTest::aSelfResetIsRefusedBeforeTheTransaction`; functional 409 case |
| 6 | Caller re-proof: budget then password then caller's code, before the id is read; a wrong password writes nothing | `Unit/…/Controller/UserResetSecondFactorControllerTest` (call order, proof before an invalid id); functional 403 cases |
| 7 | 404 unknown id, 400 malformed id, 409 no or pending factor, 403 without the permission | `ResetSecondFactorTest` and the functional cases |
| 8 | Audited `SECOND_FACTOR_RESET` (SECURITY, subject = target, actor = caller or `system`), no secret or code in metadata | `ResetSecondFactorTest::theResetIsAuditedWithoutMetadata`; functional audit-row assertion |
| 9 | Owner mailed after the commit, with what the row owed and nothing exercisable; no mail on a refusal | `ResetSecondFactorTest::theOwnerIsToldAfterTheCommitWithWhatTheRowStillOwed`; `SymfonySecondStepNoticeEmailSenderTest::testTheResetNoticeCarriesNothingExercisable` |
| 10 | No session of the target is revoked | `SecondFactorResetFunctionalTest::testTheTargetsSessionsSurviveTheReset` |
| 11 | The reconciler stays silent on the reset's tombstone | `SecondFactorResetFunctionalTest` (the reconciler port reports nothing for the retired scope) |
| 12 | A second step held on the target's factor row serialises the reset | `Functional/…/SecondFactorResetLockFunctionalTest` (second connection, `NOWAIT`, the shape of `RecoveryCodeSpendLockFunctionalTest`) |
| 13 | The console resets by email as `system`, reads no secret, and works with a sole administrator | `Functional/Iam/Identity/ResetSecondFactorCommandTest::testItResetsTheSoleAdministratorsFactor` |
| 14 | Console: `--dry-run` changes nothing; non-interactive run without `--force` gives 2; unknown or malformed email gives 2; no factor gives 0 with a warning; a failure gives 1 | `ResetSecondFactorCommandTest` (one case each) |
| 15 | Registries agree | `CredentialProofGateTest`, `CredentialRetiredDestroyReasonGateTest`, `SubjectAuditWriteSerialisationGateTest`, `SensitiveRecipientAddressGateTest`, `PersonAddressParameterGateTest`, `ConfirmationGuardAdjacencyGateTest`, `SelfTargetedRefusalMarkerGateTest`, the permission tests, `php.lint.route-manifest`, `php.lint.audit-evidence`, `php.lint.error-contract` |

## Questions for the owner

1. **No story owns the back-office button for the reset.** mfa-6 covers the user's own panel and the login, not the
   identity console, so as planned this route ships with no UI. **Recommend:** add "reset the second factor from the
   user detail page" to mfa-6, together with a `secondFactorEnabled` boolean on `UserDetailResource` so the button
   shows only when the reset applies. That boolean is a one-line API addition this story can carry if the owner says
   yes. Until then the 409 answers the question.

No persistence-strategy or aggregate-boundary question arises: no new aggregate, table or event. The irreversible act
(the key destruction) is the one the contract and ADR D8 already settled.

## Risks

- **A caller without a factor re-proves with the password alone.** A stolen session plus that administrator's
  password can strip any member's factor. The target still needs their own password to profit from it, gets the mail,
  and the act is audited with its actor. A per-role factor requirement is a non-goal (SPEC). Recorded in §7.
- **The console is governance, not continuity** (recovery ADR D5). Its act is attributed to `system`, not to a person,
  and it must never be cited as the customer's own recovery path.
- **An owed lock notice to administrators is lost** when a reset lands before the tick, the same shape as mfa-3's open
  §7 item (mfa-5 to revisit). The owner's mail still states the lock.
- **The best-effort mail can be lost.** The audit row is the durable record.

## Spec Change Log

- 2026-11-30: planned for the spec checkpoint (no code). Status `ready-for-dev` pending the owner's review.
