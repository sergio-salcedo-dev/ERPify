---
title: 'mfa-6: PWA second step and profile panel'
type: 'feature'
created: '2026-12-01'
status: 'in-review'
context:
  - '{project-root}/_bmad-output/specs/spec-optional-two-step-verification/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-optional-two-step-verification/integration-points.md'
  - '{project-root}/docs/adr/two-step-verification.md'
  - '{project-root}/docs/api-error-contract.md'
---

## Intent

Contract: the `mfa-6` entry of `../stories.yaml` (description and `invoke_dev_with`) is the owner's contract and
prevails over any summary here. Read with `SPEC.md` CAP-8.

**Problem:** mfa-1..mfa-5 shipped the API of the optional second factor, and no screen used it: an identity with a
factor on could not sign in through the PWA, could not enrol or disable, and every form that re-proves a password
sent no code, so it could only be refused.

**Approach:** one wire shape for every re-proof (`PasswordProof`: the password and an optional code), decided per form
from the session (`/me` now states `secondFactorEnabled`) or from the server's own `invalid-second-factor-code`; one
second-step form shared by the three flows that present a credential before a session exists; one profile panel and
one back-office control.

## Decisions taken here (named for review)

- **`/me` states the factor (API side, in scope per the contract).** `MeResource::secondFactorEnabled`, from
  `TotpFactorRepository::hasEnabledFactor()` — one unlocked statement, the read the back-office detail makes; a pending
  enrolment reads as none, a locked factor as enabled, and nothing else about the factor (no lock, count, date) is on
  the wire. It costs `/me` one query (the session feature's count moves 1 → 2 and says why).
- **A form asks for the code when the session says so, or once the server did.** `useSecondFactorProof()` reads the
  session without requiring a provider and remembers a `invalid-second-factor-code` answer, so a factor enabled in
  another tab after `/me` was read still leads to a form that can succeed. A blank code is refused client-side when
  asked for (it would spend a unit of the shared password-proof budget on a known refusal) and never sent otherwise
  (`passwordProofBody()` leaves it out).
- **`PasswordProof` replaces the bare `currentPassword: string`** on every port that re-proves (roles, status, identity
  erasure, document erasure, change password, recovery-secret mint and revoke, the invitation's ADMIN proof, the
  factor's own routes, the reset). Chosen over a trailing optional `code` argument on each signature: one type names
  the pair, one function builds the body, and a future WebAuthn assertion changes one type rather than ten signatures.
- **The second step repeats the SAME request.** Login, reset completion and recovery redemption keep the credential in
  component state only (never storage, URL or log) and send it again with the code; "Start over"/"Back" drops it. A
  refused code is the API's uniform 401: the login reads it as `invalid-credentials` and the form words it as a refused
  code because it knows it sent one; reset and redeem map "401 to a request that carried a code" to a
  `second-factor-refused` outcome, and still rethrow a 401 without a code as before.
- **One code field for app and recovery codes.** The API tells them apart by shape. `OneTimeCodeInput` (new
  design-system primitive, mapped to `input` for `jsx-a11y`) is plain text with `autocomplete="one-time-code"`,
  `inputMode="text"` and the three text-assist attributes off. Not `<PasswordInput>`: a code is spent on acceptance and
  is read off another screen while typed; the attributes that make `<PasswordInput>` load-bearing (no cloud spell check,
  no autocorrect) are kept.
- **No QR code.** No QR encoder exists in `package.json`, and drawing one through a third-party service would hand the
  secret out. The setup shows the base32 key and the `otpauth://` URI as text, each with a `<CopyButton>`.
- **Recovery codes are shown once.** In the panel's state until "I have saved them" (or leaving the page), one
  `<CopyButton>` for the whole set (one per line), no per-code testid (a test id must not carry a credential), an
  `<output>` announcing the once-only warning (registered in `live-region-surfaces.test.ts`).
- **The profile panel reuses `CurrentPasswordDialog`** for its three proofs (enrol, new codes, disable), so a refused
  password or code stays on its field and every other refusal lands on the panel's persistent `<MutationError>`;
  `already-enabled`/`not-enrolled` also correct the session's flag. A closed enrolment (10 minutes or 5 wrong codes)
  returns to the start with its own sentence beside the banner. Confirming marks the credential as replaced, since the
  API ends every session and signs this device back in.
- **The back-office reset** (`UserSecondFactorControl`, `users.resetSecondFactor`, declared in `Permission`) is offered
  only where the detail says an ENABLED factor exists, never on one's own identity. A locked factor is stated and the
  reset button stays disabled until the administrator ticks the confirmation, sent as `confirmLockedFactor: true`. A
  409 `second-factor-locked-confirmation-required` (a lock after the read) stays on the persistent banner and the
  control states the lock itself — re-reading the detail would unmount the banner — and `second-factor-not-enrolled`
  offers "Reload user" in the banner's action slot.
- **E2E identity.** A dedicated seeded administrator (`E2E_TOTP_*`, `make/pwa.mk` + `constants.ts`): a factor on the
  shared one would break the per-worker password-only session mint. RFC 6238 is a test helper over `node:crypto`
  (`tests/e2e/helpers/totp.ts`), checked here against the RFC's SHA-1 vectors (T=59 → 287082, T=1111111109 → 081804,
  T=2000000000 → 279037); no dependency added.

- **Review round decisions (director, 2026-12-01, under the owner's delegation).**
  - A spent code is never resent: every form empties its code field after any answer to a request that carried one,
    except success, and a failure that was not the code's asks for a new one.
  - The second step's 429 `rate-limited` is its own outcome on login, reset and redeem, worded as "wait". The login
    reads it so only for a request that carried a code, which keeps the first step's existing neutrality (a 429 to the
    password alone stays `invalid-credentials`, as its test pins); reset and redeem read it always.
  - A refused code is the uniform 401 **`unauthenticated`** to a request that carried a code; any other 401 is not
    read as one.
  - A credential the server accepted is never posted again: after `AUTHENTICATED`/`RESET` the held credential is
    dropped and a failed session probe offers only another probe ("Continue"), as the redemption already did.
  - `demandCode()` also corrects the session's `secondFactorEnabled`, since `invalid-second-factor-code` proves an
    enabled factor; the revoke dialog demands it from the revoke's own answer (`revoke()` now resolves to its refusal).
  - While the recovery codes are on screen the credential-replaced reload is held (`holdCredentialReplacementReload()`
    in `credentialReplacement.ts`, honoured by `FetchHttpClient`) and released on acknowledgement, and `beforeunload`
    asks before leaving; a 2xx activation whose body cannot be read is `SecondFactorActivationUnreadable`, reported as
    "very likely on — issue new recovery codes".
  - `passwordProofBody()`/`PasswordProofBody` moved to `context/shared/access/infrastructure/`; `PasswordProof`
    stays in the domain.
  - Accepted residuals, recorded in `PRODUCTION_SECURITY_CHECKLIST.md` §7: the second factor's secrets (setup key,
    `otpauth://` link, recovery codes — and the recovery secret) pass through the system clipboard; the
    one-time-code field is unmasked.

## Code map

- API: `api/src/Iam/Identity/Application/Resource/MeResource.php`, `…/Infrastructure/Http/MeResourceMapper.php`;
  tests `api/tests/Unit/Iam/Identity/Infrastructure/Http/MeResourceMapperSecondFactorTest.php` (new),
  `MeResourceMapperTest.php`, `api/tests/Functional/Iam/Identity/TotpEnrolmentFunctionalTest.php`,
  `api/features/backoffice/identity/session.feature`; `api/docs/postman/erpify-api.postman_collection.json`
  ("Who am I"), `docs/architecture-api.md`.
- Domain/ports: `pwa/src/context/shared/access/domain/{PasswordProof,SecondFactor,SecondFactorRepository}.ts`,
  `Identity.ts`, `Permission.ts`, `IdentityRepository.ts`, `RecoverySecretRepository.ts`;
  `pwa/src/context/backoffice/user/domain/{LoginCredentials,LoginOutcome,ResetPasswordCommand,ResetPasswordOutcome,RedeemRecoverySecretOutcome,RedeemRecoverySecretRepository,ResetSecondFactorRepository,User,…Repository}.ts`,
  `pwa/src/context/shared/documents/domain/DocumentEraser.ts`.
- Adapters: `ApiSecondFactorRepository`, `ApiIdentityRepository`, `ApiRecoverySecretRepository`, `ApiLoginRepository`,
  `ApiResetPasswordRepository`, `ApiRedeemRecoverySecretRepository`, `ApiResetSecondFactorRepository`,
  `ApiChangeUser{Roles,Status}Repository`, `ApiEraseIdentityRepository`, `ApiUserRepository`, `ApiDocumentEraser`;
  `ApiEndpoints.ts` (`IDENTITY.SECOND_FACTOR_*`, `BACKOFFICE.USERS.RESET_SECOND_FACTOR`); `Container.ts`.
- Application: `useSecondFactorProof.ts`, `useRecoverySecret.ts`, `ResetUserSecondFactor.ts`, the three use cases'
  signatures; schemas `secondFactorCode.ts` and the `code` member of the four re-proof schemas and `InviteUserSchema`.
- UI: `components/erpify/OneTimeCodeInput.tsx`, `context/shared/access/infrastructure/ui/SecondFactorCodeField.tsx`,
  `app/(auth)/_components/{SecondStepCodeForm,LoginForm,ResetPasswordForm,RecoveryRedeemForm}.tsx`,
  `app/backoffice/_components/CurrentPasswordDialog.tsx` (`isRefusedPasswordProof`),
  `app/backoffice/profile/_components/{SecondFactorPanel,ProfileView,ChangePasswordForm,MintRecoverySecretForm,RecoverySecretPanel}.tsx`,
  `app/backoffice/users/_components/{UserSecondFactorControl,UserDetailView,InviteUserForm,User*Control}.tsx`,
  `app/backoffice/bank-accounts/[id]/_components/{EraseEvidenceDialog,BankAccountEvidenceSection}.tsx`.
- Gates/registries: `pwa/tests/api-endpoint-contract.test.ts` (five verbs), `pwa/tests/live-region-surfaces.test.ts`,
  `pwa/eslint.config.mjs` + `pwa/tests/eslint/jsxA11yRuleSetGate.test.ts` (`OneTimeCodeInput: "input"`).
- E2E: `pwa/tests/e2e/backoffice/second-factor-real-api.spec.ts`, `pwa/tests/e2e/helpers/totp.ts`,
  `pwa/tests/e2e/constants.ts`, `make/pwa.mk`. Docs: `docs/architecture-pwa.md`.

## Acceptance → test matrix

| Contract item | Test |
|---|---|
| Login: `second-factor-required` routed by `problem.type` to its own `LoginOutcomeKind` | `pwa/tests/context/backoffice/user/SecondStepAdapters.test.ts` |
| Login repeats the SAME credentials with `code`; password in memory only; refused code; recovery code; start over | `pwa/tests/app/(auth)/loginFormSecondStep.test.tsx` |
| Reset completion and recovery redeem: required → code step → same request with code; refused code | `SecondStepAdapters.test.ts`, `pwa/tests/app/(auth)/tokenFlowsSecondStep.test.tsx` |
| `/me` states whether a factor is enabled | `MeResourceMapperSecondFactorTest.php`, `TotpEnrolmentFunctionalTest.php`, `session.feature`, `pwa/tests/context/shared/access/ApiIdentityRepository.test.ts` |
| Every re-proof sends `code` beside `currentPassword` when a factor is on; 403 `invalid-second-factor-code` shown persistently on the field | `changePasswordFormSecondFactor.test.tsx`, `userSecondFactorControl.test.tsx` (the shared dialog), adapter tests of roles/status/erase/document/recovery secret (`passwordProofBody`) |
| Profile panel: enrol, secret shown, confirm, recovery codes once, acknowledge, new codes, disable; persistent errors | `pwa/tests/app/backoffice/profile/secondFactorPanel.test.tsx`, `pwa/tests/context/shared/access/ApiSecondFactorRepository.test.ts` |
| Back-office reset: shown when `secondFactorEnabled`; caller's password and code; locked → stated + explicit `confirmLockedFactor: true`; 409 locked persistent | `pwa/tests/app/backoffice/users/userSecondFactorControl.test.tsx`, `pwa/tests/context/backoffice/user/infrastructure/ApiResetSecondFactorRepository.test.ts`, `ApiUserRepository.test.ts` |
| Endpoints registered in `API_ENDPOINTS` with their verbs | `pwa/tests/api-endpoint-contract.test.ts` |
| Enrol → codes → login with code → login with recovery code → disable; admin reset, UI only | `pwa/tests/e2e/backoffice/second-factor-real-api.spec.ts` (not run here) |

## Verification record

- PWA (Node 22 on the host, `npm ci` exit 0), after the review round: `npm run lint` 0, `npm run lint:graph` 0,
  `npm run format` 0, `npm run typecheck -- --incremental false` 0, `npm run test:unit` 0 (340 files, 2869 passed,
  1 skipped).
- API: `php -l` on every changed PHP file; PHPStan, Rector, php-cs-fixer, PHPMD, PHPUnit and Behat **not run** (no
  vendor, no Docker here) — CI is the verifier.
- E2E: written, **not run** (needs the stack). The TOTP helper was checked against the RFC 6238 vectors above.

## Review record

The three layers (Blind Hunter, Edge Case Hunter, Acceptance Auditor) ran on 2026-12-01 over `87ccb86f`; every
finding was applied in the review-round commit. Decisions are the director's under the owner's delegation.

| # | Finding (layer) | Resolution |
|---|---|---|
| 1 | E2E spec unsafe under `--repeat-each`/retries; its spend missing from the shared admin's proof-budget ledger (Auditor 1, Edge 1) | `testInfo.skip` on repetitions and retries in `beforeAll`; ledger in `recovery-readiness-real-api.spec.ts` updated (7 fresh, 9 worst, 17 theoretical) |
| 2 | A spent code stays in the field and is resent (Blind 1) | Code emptied after any non-success answer in `CurrentPasswordDialog`, `ChangePasswordForm`, `MintRecoverySecretForm`, `InviteUserForm`, `SecondStepCodeForm` and the panel's confirmation (the revoke dialog resets on close); `SECOND_FACTOR_CODE_RENEW_MESSAGE` when the failure was not the code's. Tests in the form suites |
| 3 | 429 on the second step read as a refused code / generic error (Edge 2) | `RATE_LIMITED` outcome on login (with a code), reset and redeem by `problem.type`; `SecondStepCodeForm` "wait" notice. `SecondStepBudget.test.ts`, form tests |
| 4 | A failed `/me` probe after a successful step re-posts the spent credential (Blind 2) | Credential dropped on `AUTHENTICATED`/`RESET`; "Continue" re-probes only. `loginForm.test.tsx`, `loginFormSecondStep.test.tsx`, `resetPasswordForm.test.tsx`, `tokenFlowsSecondStep.test.tsx` |
| 5 | Code demand not remembered across forms; revoke derived it; doc wording (Blind 3, Auditor 4, Edge 4) | `demandCode()` overrides the session; revoke dialog demands it from `revoke()`'s result; `docs/architecture-pwa.md` reworded |
| 6 | Recovery codes destroyed by the credential-replaced reload; unreadable 200 lost silently (Blind 4, Edge 7) | Reload held while codes show + `beforeunload`; `SecondFactorActivationUnreadable`. `credentialReplacementHold.test.ts`, panel tests |
| 7 | Any 401 to a code read as a refused code (Blind 5) | Keyed on `unauthenticated`. `SecondStepBudget.test.ts` |
| 8 | Login password kept in RHF state during the step / behind the wall (Blind 6) | `resetField('password')` on entering the step and before the wall. `loginFormSecondStep.test.tsx` |
| 9 | "Setup closed" shown for a disable's `not-enrolled` (Edge 3) | `enrolmentClosed` state set only by the confirmation. Panel test |
| 10 | Focus lost after acts and when the code field appears (Edge 5, 6) | Panel heading `tabIndex={-1}` as `finalFocus` after a successful act and after acknowledging codes; `useFocusCodeWhenAsked` in the dialog and the three inline forms. Tests in the reset control, invite and mint suites |
| 11 | Missing tests (Auditor 3, 6, 7; Edge 9) | `PasswordProofWire.test.ts` (every adapter), `recoverySecretSecondFactor.test.tsx`, `inviteUserFormSecondFactor.test.tsx`, reset-control lock resubmit and permission cases, `OneTimeCodeInput.test.tsx`, the real 403→demand→409 panel path; `pwa/DESIGN.md` entry and `pwa/CLAUDE.md` rule |
| 12 | Docs still saying the UI waits for mfa-6 (Auditor 2, 5, 8) | ADR `two-step-verification.md`, `docs/architecture-api.md`, `docs/deployment-guide.md`, `PRODUCTION_SECURITY_CHECKLIST.md`, Postman folder description, `ApiInviteUserRepository` docblock |
| 13 | Wire-shape helper in the domain (Auditor 9) | Moved to `context/shared/access/infrastructure/passwordProofBody.ts` |
| 14 | Clipboard exposure; unmasked code field (Auditor 10, Blind 7) | Accepted, §7 — director, 2026-12-01, under the owner's delegation |
| 15 | Story record (coordinator) | This table and the decisions above; status stays `in-review` |
