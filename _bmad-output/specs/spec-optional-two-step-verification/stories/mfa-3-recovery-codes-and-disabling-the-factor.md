---
title: 'mfa-3: Recovery codes and disabling the factor'
type: 'feature'
created: '2026-11-30'
status: 'in-review'
baseline_commit: '40451768'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/specs/spec-optional-two-step-verification/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-optional-two-step-verification/integration-points.md'
  - '{project-root}/docs/adr/two-step-verification.md'
---

<intent-contract>

## Intent

**Problem:** CAP-3 and CAP-4 do not exist. A locked second step is unlocked by nothing in the product, a factor
enabled since mfa-1 holds no recovery codes, and no route turns a factor off; the credential-proof gate has no class
for an act proven by the factor itself.

**Approach:** Recovery codes are digests on the existing `TotpFactor` row, keyed by the factor's own sealed secret,
issued at activation and by a generation route, presented in the same `code` field as an app code at every second
step and spent under the factor row's lock by the one verifier; spending one lifts the lock and owes the owner a
notice from the maintenance tick. A disable route re-proves the password, then a code, then deletes the row and
retires its key in one transaction. A `code-proof` class of the credential-proof gate classifies the confirmation
and the disable by mechanism.

**Contract:** `stories.yaml` entry `mfa-3` is the owner's contract, read with `SPEC.md`:

> **description:** CAP-3 and CAP-4: ten single-use recovery codes at activation, accepted at the second step, and the
> disable route that requires a valid app or recovery code.
>
> **invoke_dev_with:** Classify the code-authenticated disable route with a new code-proof class of the
> credential-proof gate (owner, 2026-11-28): extend .credential-proof-policy and the gate so the action must spend its
> own per-identity second-factor code budget and verify the code before invoking the use case, as a mechanism a
> WebAuthn assertion also fits, never a pinned exception, and move the enrolment's confirmation into that class.
> Accepting a recovery code at the second step mails the identity's owner post-commit, outside the login request's
> timing, with nothing exercisable in it; it also zeroes the per-factor refusal count and lifts the second-step lock
> mfa-2 builds (the one in-product unlock besides mfa-4's reset). The disable route spends that same per-factor
> counter and re-proves the password BEFORE the code (owner, Dc, 2026-11-29). Add a recovery-code generation and
> regeneration route behind a password re-proof that also serves factors enabled before this story (owner,
> 2026-11-28). Disabling deletes the factor row and destroys its key in the same transaction, and either writes
> evidence the subject-erasure reconciler accepts or makes the reconciler exclude non-erasure TotpFactor: tombstones
> (decide which). Store digests only and consume atomically; amend docs/adr/two-step-verification.md.

## I/O & Edge-Case Matrix

| Case | Expected |
|---|---|
| Confirm enrolment with a valid code | 200 `{enabledAt, recoveryCodes[10]}`, `Cache-Control: no-store`; ten digests on the row |
| `POST /me/second-factor/recovery-codes`, password then a valid app or recovery code | 201 `{recoveryCodes[10]}`, no-store; every earlier code retired; `SECOND_FACTOR_RECOVERY_CODES_GENERATED`; owner mailed "codes replaced" after the commit |
| Generation whose proof met a pending factor (confirmed between the two units) | 409 `second-factor-not-enrolled`; nothing issued |
| Generation for a factor enabled before mfa-3 (no codes) | same 201: its first codes |
| Generation: wrong password / missing or refused code / no enabled factor | 403 `invalid-current-password` (code not evaluated) / 403 `invalid-second-factor-code` / 409 `second-factor-not-enrolled` |
| Sign-in, reset, redeem or any re-proof with a held recovery code | accepted like an app code; digest removed; count zeroed; lock lifted; `SECOND_FACTOR_RECOVERY_CODE_USED`; notice owed |
| Same recovery code a second time (or under a concurrent request) | refused and counted like a wrong code (spent under the factor row lock) |
| Locked factor, app code / recovery code | refused and counted / accepted, lock lifted |
| Recovery code use | owner mailed from the `identity_maintenance` tick with the number of codes used since the last such notice, nothing exercisable; the login request sends nothing |
| `POST /me/second-factor/totp/disable`, password then a valid code | 204; row and codes deleted, key tombstoned `credential-retired`, `SECOND_FACTOR_DISABLED`; reconciler silent; owner mailed "turned off" with what the row still owed; no session revoked |
| Disable: wrong password | 403 `invalid-current-password`; the code is not evaluated, no count |
| Disable: missing / refused code | 403 `invalid-second-factor-code`; a refusal counts on the factor's one counter |
| Disable: own budget spent | 429 before the use case, nothing counted |
| Disable or generation: no enabled factor | 409 `second-factor-not-enrolled` |

</intent-contract>

## Decisions taken here (named for review)

- **Evidence vs reconciler exclusion — exclusion by the tombstone's reason AND scope type**
  (`DestroyReason::CredentialRetired` on a `TotpFactor:` scope; narrowed after the review, the writers pinned by
  `CredentialRetiredDestroyReasonGateTest`). The reconciler's invariant is that every ERASURE tombstone answers to erasure evidence; a
  disable erased nobody. The reason is written by the statement that destroys the key (no second write can be
  missing) and first-writer-wins keeps it; an identity erasure of a `TotpFactor:` scope stays `erasure` and
  reconciled. One enum case, one predicate, one migration altering the `dek_keystore` check; mfa-4's reset passes the
  same reason. *Discarded:* evidence the reconciler accepts — `GDPR_SUBJECT_ERASED` would assert an erasure that did
  not happen; a new evidence action would make the Shared reconciler read an Iam action token, keep one row per
  disable out of the prune for ever and owe mfa-4 a metadata shape. Neither option was unsound, and the choice moves
  no persistence or aggregate boundary, so it was not escalated. ADR D8.
- **Recovery codes live on the existing `TotpFactor` row** (`recovery_code_digests` JSON, `recovery_codes_used_pending_notice`),
  as mfa-2's counter does: no new aggregate, no new table, no new person reference, spent under the lock the second
  step already holds (user row, then factor row). *Discarded:* a child table of code rows.
- **Digest:** HMAC-SHA256 keyed by the factor's own secret (held only sealed), over a purpose label and the folded
  code; 12 Crockford base32 characters, 60 bits. No slow KDF (high entropy; the second step adds no KDF, D5's
  invariant), no new deployment secret (an application-wide key would unmatch every code on rotation), and destroying
  the factor's key shreds the digests too. ADR D7.
- **One `code` field** for app and recovery codes, told apart by shape inside `VerifySecondStep` (the secret is
  opened once either way). The shape is the presenter's own choice, so the branch is no oracle.
- **The `code-proof` class** recognises the budget by the `SecondFactorProofBudget` interface (implemented by
  `SecondFactorConfirmThrottle` and the new `SecondFactorDisableThrottle`) and the verification by the port it calls
  (`TotpAlgorithm::matchingStep`, `VerifySecondStep::verify/verifyActive`, `ProveCurrentPassword::ensure`); a
  `code-proof` route whose use case proves through `ProveCurrentPassword` is held to the `credential-affecting` rules
  too. WebAuthn joins by implementing the budget and listing its verifier.
- **The disable spends a bucket of its own** (`second_factor_disable_per_identity`, 10 / 15 min) at the controller,
  plus the shared password budget; the second step behind it spends the sign-in's code budget and the factor's
  counter only after the password verified, so a stolen session cannot drain the sign-in's budget through it.
- **A recovery code that lifts a lock** adds the cleared refusals to the owner's pending cleared-failures notice, so
  the lock's trace survives its lifting; the lock notice and the administrators' alert of a lock lifted before the
  next tick are not sent (§7, open, mfa-5 to revisit).
- **Notice from the tick, not the request:** the use is a counter on the row, sent by `NotifySecondStepNotices` like
  mfa-2's notices (read under the locks, sent outside them, discharged by the number told, which the notice states),
  and stamped only on the factor it was read from (the factor id travels in `OwedSecondStepNotice`).
- **The disable tells the owner, and what the row still owed** (director, 2026-11-30): `UntoldSecondStepFacts` read
  under the factor lock before the deletion, one best-effort mail after the commit; no session revocation (ADR D8).
- **Regeneration tells the owner** (director, 2026-11-30): one best-effort mail after the commit; the activation
  already mails. A generation only ever follows an ACCEPTED code (`codeAccepted`), like the disable.
- **Double-submitted regeneration** (director, accepted): both succeed in turn, the last committed holds; mfa-6 offers
  the act once and keeps the response that came last (ADR D7).
- **A recovery code spent by the proof stays spent** if the generation or disable that follows fails (D5's cost; with
  the last code, mfa-4's reset) — ADR D7.

## Code map

Paths under `api/`.

- Domain: `src/Iam/Identity/Domain/RecoveryCodeAlgorithm.php` (port), `IssuedRecoveryCodes.php`,
  `Domain/Entity/TotpFactor.php` (`replaceRecoveryCodes`, `acceptRecoveryCode`, notice counter, `clearRefusals`),
  `src/Shared/Crypto/Domain/DestroyReason.php` (`CredentialRetired`).
- Application: `VerifySecondStep.php` (recovery branch, `SECOND_FACTOR_RECOVERY_CODE_USED`), `ConfirmTotpFactor.php` /
  `ConfirmedTotpFactor.php` (codes at activation), `GenerateRecoveryCodes.php`, `DisableTotpFactor.php`,
  `Resource/{RecoveryCodesResource,TotpFactorEnabledResource}.php`, the fourth notice in
  `NotifySecondStepNotices.php`, `OwedSecondStepNotice.php`, `SecondStepNoticeEmailSender.php`,
  `SendSecondStepNoticeEmailBestEffort.php`.
- Infrastructure: `Security/CrockfordRecoveryCodeAlgorithm.php`, `Security/SecondFactorProofBudget.php`,
  `Security/SecondFactorDisableThrottle.php`, `Security/SecondFactorConfirmThrottle.php` (implements the budget),
  `Controller/{DisableTotpFactor,GenerateRecoveryCodes}Controller.php`, `Http/{DisableTotpFactor,GenerateRecoveryCodes}Request.php`,
  `ConfirmTotpFactorController.php` (codes, no-store), `Mail/SymfonySecondStepNoticeEmailSender.php`,
  `Persistence/Doctrine/DbalSecondStepNoticeDirectory.php`,
  `src/Shared/Audit/Infrastructure/Persistence/DbalSubjectErasureReconciler.php` (excludes `credential-retired`).
- Review round: `Application/UntoldSecondStepFacts.php`, the replaced and disabled notices on the notice sender
  family, `Shared/Crypto/Domain/EncryptionScopeId::SECOND_FACTOR_TYPE`, `Unit/Gate/CredentialRetiredDestroyReasonGateTest`,
  test doubles `TransactionWitnessingKeystore` and `Functional/…/ProbingTotpFactorRepository`.
- Schema: `migrations/2026/Version20261130120000.php` (two columns; the `dek_keystore_destroy_reason_check` widened,
  `down()` relabels to `erasure`).
- Config: `config/packages/rate_limiter.yaml` (`second_factor_disable_per_identity`).
- Registries and gates: `.route-manifest.json` (two routes), `.credential-proof-policy` (`code-proof` class, three
  lines), `.audit-evidence-actions` (three `ordinary` actions), `.artifact-gate-placement` (`CodeProofRulesGateTest`),
  `tests/Support/{CodeProofRules,CredentialProofRules}.php`, `CredentialProofGateTest` (code-proof sweep, pins),
  `CredentialProofRulesGateTest`, `SensitiveRecipientAddressGateTest` (three sites),
  `SubjectAuditWriteSerialisationGateTest` (two `locking-read` writers, 14 sites), `make/php-quality.mk`.
  Unchanged: `.person-reference-policy` (no new column holds a person id), `.persistent-transport-policy` (no event),
  `AuditMetadataKey` (no metadata), `.public-access-exemptions`, `csrf.yaml`.
- Records: ADR `two-step-verification.md` (D3, D4, status; D7, D8), `docs/api-error-contract.md`,
  `docs/architecture-api.md`, `docs/rules/security.md`, `PRODUCTION_SECURITY_CHECKLIST.md` §7, root `CLAUDE.md`.

## Acceptance → test matrix

Paths under `api/tests/`.

| # | Acceptance | Test |
|---|---|---|
| 1 | Ten codes at activation, shown once, digests only at rest | `Functional/Iam/Identity/TotpEnrolmentFunctionalTest` (`assertActivationShowedTenRecoveryCodesOnce`); `Unit/…/Application/ConfirmTotpFactorTest::anActivationIssuesTenRecoveryCodesHeldAsDigests` |
| 2 | Code format and entropy (≥ 50 bits), folding, keyed digest, no digest for an app code | `Unit/…/Infrastructure/Security/CrockfordRecoveryCodeAlgorithmTest` |
| 3 | Consume once; regeneration invalidates every earlier code | `Unit/…/Domain/Entity/TotpFactorRecoveryCodeTest`; `Unit/…/Application/GenerateRecoveryCodesTest::aNewIssueRetiresEveryEarlierCode`; `Functional/…/RecoveryCodesFunctionalTest::testAGenerationIssuesTenCodesOnceAndRetiresEveryEarlierCode` |
| 4 | Accepted at the second step, refused and counted the second time | `Unit/…/Application/VerifySecondStepRecoveryCodeTest`; `RecoveryCodesFunctionalTest::testARecoveryCodeSignsInOnceAndLiftsTheLock` |
| 5 | Locked factor + recovery code unlocks and zeroes the count | `VerifySecondStepRecoveryCodeTest::aLockedFactorAcceptsARecoveryCodeAndIsUnlocked`; `TotpFactorRecoveryCodeTest::aRecoveryCodeLiftsTheLockAndZeroesTheRefusals`; `RecoveryCodesFunctionalTest::testARecoveryCodeSignsInOnceAndLiftsTheLock` |
| 6 | Use mailed post-commit from the tick with its count, nothing exercisable, not in the request; stamped only on its factor | `RecoveryCodesFunctionalTest::testTheUseOfARecoveryCodeIsMailedToTheOwnerFromTheMaintenanceTick` and `…SignsInOnce…` (`assertEmailCount(0)`); `Unit/…/Application/NotifySecondStepRecoveryNoticesTest` (incl. `usesBetweenTwoTicksAreToldTogetherWithTheirCount`, `aFactorEnrolledInPlaceOfTheNoticedOneIsNotStamped`); `Unit/…/Mail/SymfonySecondStepNoticeEmailSenderTest::testTheRecoveryCodeNoticeCountsTheUsesAndCarriesNothingExercisable`; `SendSecondStepNoticeEmailBestEffortTest` |
| 7 | Generation behind password then an ACCEPTED code; serves factors without codes; mails the owner | `GenerateRecoveryCodesTest` (incl. `aFactorPendingAtTheProofIssuesNothingEvenIfEnabledBeforeTheIssue`, `aWrongPasswordIssuesNothingAndLeavesTheCodeUnevaluated`, `theOwnerIsToldTheCodesWereReplacedAfterTheCommit`); `RecoveryCodesFunctionalTest` (first three cases); `SymfonySecondStepNoticeEmailSenderTest::testTheReplacedCodesNoticeSaysTheEarlierCodesStoppedWorking` |
| 8 | Disable: password before code, counter spent, own budget, 409 without a factor | `Functional/…/TotpDisableFunctionalTest`; `Unit/…/Application/DisableTotpFactorTest` |
| 9 | Disable deletes the row and destroys its key in one transaction; reconciler silent on that scope type only | `TotpDisableFunctionalTest::testThePasswordThenAnAppCodeDisableTheFactorAndRetireItsKey`; `DisableTotpFactorTest::theRightPasswordThenAnAppCodeDeleteTheFactorAndRetireItsKey`, `…theRowAndItsKeyGoInsideTheUnitOfWork` (fails outside the closure), `…theIdentityRowIsLockedBeforeTheFactorRow`; `Functional/Shared/Audit/SubjectErasureReconcilerFunctionalTest::testItIgnoresARetiredCredentialButNotAnErasureOfTheSameKindOfScope`; `Unit/Gate/CredentialRetiredDestroyReasonGateTest` |
| 10 | Locked factor: app code refused and counted, recovery code disables; the owner is mailed what the row owed | `TotpDisableFunctionalTest::testALockedFactorRefusesAnAppCodeAndARecoveryCodeDisablesIt`; `DisableTotpFactorTest::aRecoveryCodeDisablesALockedFactor`, `…theOwnerIsToldAfterTheCommitWithWhatTheRowStillOwed`; `SymfonySecondStepNoticeEmailSenderTest::testTheDisableNoticeCarriesWhatTheRowStillOwed` |
| 10b | One recovery code cannot be spent twice by concurrent requests | `Functional/…/RecoveryCodeSpendLockFunctionalTest` (row held from a second connection while the code is spent, then refused) |
| 11 | `code-proof` class, mechanism-based, no shared budget, confirmation moved into it | `Unit/Gate/CredentialProofGateTest::testEveryCodeProofRouteSpendsItsOwnBudgetBeforeTheProofIsVerified`, `…testTheSecondFactorActsStayClassifiedAsCodeProof`; `Unit/Gate/CodeProofRulesGateTest` (falsification incl. `testEveryImplementationIsABudgetAndNoTwoRoutesShareOne`); `CredentialProofRulesGateTest::testTheCodeProofClassParses` |
| 12 | Disable and confirm buckets are their own | `Unit/…/Security/SecondFactorCodeBudgetTest` (`theDisableSpendsItsOwnBucketAtTheControllerEdge`) |
| 13 | Whitespace and dashes of any kind folded; invalid UTF-8 is no recovery code | `CrockfordRecoveryCodeAlgorithmTest` (spelling and refusal providers) |

## Spec Change Log

- 2026-11-30: implemented on the branch in one dispatch session; the evidence-vs-exclusion decision taken as
  exclusion by reason (above, ADR D8). Status `in-review`.
- 2026-11-30: the review round below applied (director's decisions on the disable and regeneration notices, the
  reconciler narrowing, the generation's `codeAccepted`). Status stays `in-review`.

## Review record

The three layers (Blind Hunter, Edge Case Hunter, Acceptance Auditor) ran in the director's session on 2026-11-30
over the merged branch; the director deduplicated them and decided the open forms. Every item was applied in the
patch round after `d8a4380f`.

| # | Finding (layer) | Resolution |
|---|---|---|
| CI | API Lint on `d8a4380f`: PHPStan offsets and `array_unique` input, Rector (`toldCount` non-static, newline before a new assign set), php-cs-fixer (`;` on its own line), PHPMD (`TotpFactor` TooManyMethods, a test's CBO) | fixed in the files named; `TotpFactor` and the notice test carry a reasoned suppression |
| 1 | The generation discarded its proof's verdict: a factor pending at the step and confirmed before the issue got codes without any code (Edge) | `codeAccepted` required, as the disable does; `GenerateRecoveryCodesTest::aFactorPendingAtTheProofIssuesNothingEvenIfEnabledBeforeTheIssue` |
| 2 | A disable deleted the notices its row owed, its own proof's recovery-code use included (all three) | director: the owed facts read under the lock, one best-effort "turned off" mail after the commit; no session revocation (ADR D8); §7 item rewritten as decided; functional test on the recovery-code path |
| 3 | Regeneration told nobody (Blind) | director: best-effort "codes replaced" mail after the commit; unit and functional tests |
| 4 | The reconciler exclusion keyed on the reason alone (Blind, Auditor) | narrowed to the reason on a `TotpFactor:` scope (`EncryptionScopeId::SECOND_FACTOR_TYPE`, which `TotpSecretVault::SCOPE_TYPE` now reads); `CredentialRetiredDestroyReasonGateTest` in `php.lint.audit-evidence`, classified `home`; §7 reworded |
| 5 | Normalisation stopped at ASCII hyphens and spaces (Blind, Edge) | whitespace and dash characters of any kind stripped (`\s`, `\p{Pd}`, UTF-8); a `null` from the replacement is no recovery code; provider extended |
| 6 | The gate let two `code-proof` routes share a budget (Blind) | `CodeProofRules::sharedBudgetViolations` over the tree, falsified in `CodeProofRulesGateTest` |
| 7 | "Once per use" was false for uses between ticks (Edge) | the notice carries and pluralises the count; ADR D7 and the matrix aligned |
| 8 | The stamp could land on a factor enrolled in place of the noticed one (Edge) | the factor id travels in `OwedSecondStepNotice` and the stamp requires it |
| 9 | A recovery code spent by the proof stays spent when the act after it fails (Edge) | recorded in ADR D7 (the last code leaves mfa-4's reset) |
| 10 | Double-submitted regeneration (Blind) | accepted; ADR D7 records that mfa-6 offers the act once and the last response wins |
| 11 | Auditor patches: stale ADR "confirm … ordinary"; §7 confirm item (class, limiter name, ticked yet reopened); no test failing on a destroy or remove outside the transaction; no two-connection double-spend test; a test name; the wrong-password case presented the right code; the locked app-code case unasserted; Postman `code`; the architecture header; ADR length | applied: ADR rewritten to 161 lines without dropping a decision; §7 item re-assessed; `DisableTotpFactorTest::theRowAndItsKeyGoInsideTheUnitOfWork` over `TransactionWitnessingKeystore` and the repository's witness; `RecoveryCodeSpendLockFunctionalTest` (a second connection with `NOWAIT`, the shape of `RecoverySecretLockOrderFunctionalTest`, since two requests cannot race in one PHPUnit process); the rest in place |

The gate of item 4 pins two files rather than one: the disable writes the label and the reconciler reads it, and a
pin that left the reader out would red on the reconciler the moment it was read.

## Verification

Not run locally: the session had PHP 8.3 and no `api/vendor` and no Docker, so no PHPStan, PHPUnit, Behat, Rector,
php-cs-fixer, PHPMD or deptrac ran. `php -l` passed on every changed PHP file; the Crockford adapter (issue, folding,
non-recovery shapes) was executed standalone under PHP 8.3. CI judges the rest.
