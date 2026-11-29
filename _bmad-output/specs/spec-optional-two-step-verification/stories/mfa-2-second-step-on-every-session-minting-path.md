---
title: 'mfa-2: Second step on every session-minting path'
type: 'feature'
created: '2026-11-29'
status: 'in-review'
baseline_commit: 'fbcaf7f'
route: 'dispatch'
review_loop_iteration: 0
warnings: ['oversized']
context:
  - '{project-root}/_bmad-output/specs/spec-optional-two-step-verification/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-optional-two-step-verification/integration-points.md'
  - '{project-root}/docs/adr/two-step-verification.md'
  - '{project-root}/docs/adr/administrative-recovery-channel.md'
---

> **Spec checkpoint passed — the owner decided on 2026-11-29, after consulting the architect** (memlog): D0 = C
> (stateless, the code rides with its credential), Da = hard lock at 10, Db = yes (plus the administrators' alert
> for an `ADMIN`), Db' = yes, Dc = yes (recorded for mfa-3), Dd = yes; plus a general rule — every route that re-proves
> a password also requires the acting identity's code — and eight architect corrections that supersede this file
> where they differ: no KDF in any outcome of the code step (it pays no `PreIdentityTimingFloor`; the invariant is one
> password verification per sign-in, pinned structurally), one gate deciding by authenticator and passport at priority
> 64 (above 0, not -32), a domain exception rather than an authentication exception from `LoginSuccessEvent`, the
> lock's DoS holders in §7, the `ReauthenticateDevice` backstop, redeem ordering, and the confirmation's proof from
> its own transaction. Implemented on the branch; the record is ADR D5. **Second owner pass (2026-11-29, after the
> three review layers):** O1 — the second step commits in a unit of its own before the business operation, everywhere
> (no `CommittedRefusal`); O2 — the owner's own accepted code repeated is refused uncounted with its own audit row;
> O3 — the cleared-failures threshold stays at 3, with the under-threshold residual in §7. Where this file's intent
> contract still says otherwise, the as-built sections below and ADR D5 win.

<intent-contract>

## Intent

**Problem:** CAP-2 does not exist. An identity with an enabled TOTP factor (mfa-1) still gets a session from its
password alone on every path that mints one, and nothing persisted bounds guessing that factor's code.

**Approach:** One verifier decides the second step for every path: it reads the identity's factor, and when it is
enabled it requires a code, checks it under the factor row's lock against a persisted consecutive-failure counter, and
returns a proof that the one place that signs a device in (`ReauthenticateDevice`) and a fail-closed backstop on
`LoginSuccessEvent` both demand. The code travels in the same request as the credential that precedes it (password,
reset link, recovery secret), so no pending-login state is stored anywhere (§ *Pending state*, decision D0). Refused
codes collapse into the login's uniform 401 and pay no key derivation at all: every outcome costs the one password
verification the firewall makes, pinned structurally (`SecondStepKeyDerivationTest`).

**Contract:** `stories.yaml` entry `mfa-2` is the owner's contract, read with `SPEC.md` and `integration-points.md`:

> **description:** CAP-2: pending-login state, the code step, and the gate over login, reset-password, invitation
> accept, change-password and recovery redeem, with uniform failures and structural indistinguishability tests.
>
> **invoke_dev_with:** Read integration-points.md first. The gate sits above priority -64 on LoginSuccessEvent and in
> ReauthenticateDevice; clear the firewall token when withholding the mint; code attempts use their own limiter and
> never the email-keyed lockout. That limiter is only an attenuator, so add a persisted per-factor consecutive-failure
> counter for the enabled factor (owner, 2026-11-28): on the factor row, counted under its lock, committed even when
> the request fails, reset only by an accepted code (TOTP or recovery), never by a correct password, a deploy or time,
> never touching failed_attempts or locked_until, bounding a sustained 30-day attack to at most 1e-3; settle at the
> spec checkpoint whether its lock notifies the owner and whether the disable route spends it. Close the
> PRODUCTION_SECURITY_CHECKLIST section 7 item on guessing an enabled factor's code.

## Boundaries & Constraints

**Decided by the owner (do not reopen):** optional and off by default for everyone; the second step only after a
correct password, with no observable difference revealing which accounts have it (D10, `PreIdentityTimingFloor`,
structural proof only); the recovery secret and the reset link never bypass an enabled factor and may reach the
second step; code attempts spend their own per-identity budget and never feed `failed_attempts`/`locked_until`; the
persisted per-factor counter with the properties quoted above and the ≤10⁻³ / 30-day bound (2026-11-28); recovery
codes, the `code-proof` gate class and the recovery-code sign-in mail belong to mfa-3; disable and reset to mfa-3 and
mfa-4; activation revokes every session (mfa-1, shipped).

**Always:**
- Every path that signs a device in obtains a `SecondStep` proof from the one verifier before `Security::login()`
  runs, and the `LoginSuccessEvent` backstop refuses a mint for an identity with an enabled factor that arrives
  without one (fail closed: token cleared, session invalidated, nothing minted).
- A withheld mint clears token storage (`setToken(null)`) **and** invalidates the native session, in that order.
- The factor row is locked after the identity row (the erasure's order, `ErasureLockOrderTest`), in a unit of work of
  its own that commits before the business operation runs (O1), so a refused code's count stands however the request
  ends and an accepted code stays spent if the operation is refused.
- `SecondFactorCodeThrottle` is spent once per evaluated code, before evaluating it, on every second-step path; the
  enrolment confirmation spends `SecondFactorConfirmThrottle`, its own bucket.
- A refused code — wrong, at or before `last_accepted_step`, outside ±1 step, malformed, or presented to a locked
  factor — answers the login's uniform 401 (`unauthenticated`, title `Invalid credentials.`) after the same work (one
  spend, one match, one count, one audit row) and no key derivation. The code of the last accepted step itself (O2)
  and a code over 32 characters are refused alike and not counted.

**Never:** a stored pending-login state of any kind (unless the owner picks D0's alternative); a code evaluated
before the credential it follows has been verified; the counter reset by a correct password, a password reset, a
recovery-secret redemption, the administrator's email unlock, time or a deploy; a mail or any other I/O beyond the
counter, the audit row and the floor on a refusal; WebAuthn, "remember this device", per-role enforcement.

## I/O & Edge-Case Matrix

Rows marked ⟨D…⟩ depend on the open decision named.

| Case | Expected |
|---|---|
| Login, identity without a factor, with or without a `code` field | unchanged: 204 + session / uniform 401; a `code` is never read |
| Login, unknown email, walled, locked, or wrong password — factor or not, `code` or not | the uniform 401 as today; the factor is never read, the counter never touched |
| Login, factor enabled, correct password, no `code` (or `""`) | 401 `second-factor-required`; token cleared, native session invalidated, no `iam_session` row, `failed_attempts`/`locked_until` untouched, counter untouched, no code budget spent — the same answer whether the factor is locked or not |
| Login, factor enabled, correct password, accepted code | 204 + session; `last_accepted_step` advanced, counter zeroed, email lockout cleared by the existing listener |
| Login, factor enabled, correct password, refused code | uniform 401; counter +1 committed; one `SECOND_FACTOR_CODE_REFUSED` row; token cleared, no session |
| 10th consecutive refusal ⟨Da⟩ | as above, plus `second_step_locked_at` set and one `SECOND_FACTOR_LOCKED` row |
| Locked factor, correct or wrong code ⟨Da⟩ | uniform 401, same work shape as a wrong code (the code is still matched and the result discarded); counter +1 |
| Locked factor, owner notice ⟨Db⟩ | one mail within one `identity_maintenance` tick, once per lock, nothing exercisable; never from the request |
| Accepted code clearing ≥ 3 consecutive failures ⟨Db'⟩ | one detective mail to the owner on the next tick |
| Code budget spent (10 / 15 min) | 429 `rate-limited` + `Retry-After`, before the factor is locked |
| Two concurrent requests with the same correct code | exactly one accepted; the other is a refusal (+1) |
| Reset completion, factor enabled, no `code` | 401 `second-factor-required` after the link verifies; link not consumed, password unchanged, no session revoked, no mail |
| Reset completion, refused / accepted code | uniform 401, link live, counter +1 / the existing 204 flow, device signed back in with the proof |
| Recovery redeem, factor enabled, no `code` | 401 `second-factor-required` after the secret verifies; nothing established, secret live, no audit row |
| Recovery redeem, refused / accepted code | uniform 401, secret live, counter +1 / the existing flow (session, eviction, consumption, lockout cleared) |
| Change password, factor enabled ⟨Dd⟩ | recommended: `code` required in the same body; missing or refused → 403 `invalid-second-factor-code`, password unchanged, counter +1 when a code was evaluated |
| Confirm enrolment (mfa-1) | unchanged wire; the device is signed back in with the proof the confirming code produced |
| Invitation accept | unchanged wire; the verifier answers "not required" for an `INVITED` identity (invariant below), the backstop covers a violation |
| Administrator email unlock, password reset, redeem, 31 days later | the counter and the lock are unchanged |
| Identity erased | counter and lock go with the factor row (no new column, no new person reference) |

</intent-contract>

## Open decisions (spec checkpoint)

Each is a genuine owner call; the recommendation is the assistant's.

**D0 — Where the pending login lives (amends ADR D5's "pending state").** ADR D5 and `integration-points.md` say the
second step needs "a short-lived, single-use, attempt-capped pending state held outside the firewall token". Options
(argued in full under § *Pending state*):
- **C — no stored state; the code travels with the credential it follows (recommended).** First request without a
  code answers `second-factor-required`; the client repeats the same request with `code`. Single use comes from
  `last_accepted_step`, the attempt cap from the persisted counter, expiry and device binding become meaningless
  because nothing is pending. Reset and redeem get stronger: without the code the link and the secret are not spent
  and the password is not changed. Cost: the PWA keeps the typed password in memory between the two submits; a
  successful MFA login pays two password verifications.
- **B — challenge in the native session**, read by a new anonymous route. Cannot carry the redeem continuation without
  storing the recovery secret or reordering redemption, so redeem would need C anyway.
- **A — server-side challenge row.** A new table and aggregate (owner's persistence call), a person reference, an
  erasure join, a prune; same redeem problem.

**Da — Lock shape.** Bound per guess p ≤ 3 × 10⁻⁶ (six digits, at most three accepted steps). Owner successes reset the
counter by the owner's own rule, so the bound depends on k = accepted second steps in 30 days.
- **Hard lock at 10 consecutive failures until a recovery code (mfa-3) or an administrator reset (mfa-4)
  (recommended, as the director proposes).** P ≤ (9k + 10) · 3 × 10⁻⁶: 3.0 × 10⁻⁵ with no owner activity, ≤ 10⁻³ while
  k ≤ 35 (sessions last seven days, so one device is ~5 a month). Residual: whoever holds the password locks the
  second step at will in ten requests; the correct code is refused until a recovery code or a reset.
- **Escalating lock, 15 minutes doubling per tranche of 10.** 12 tranches fit in 30 days → P ≤ 3.6 × 10⁻⁴ with no owner
  activity, but each success resets the level, so a daily owner login gives the attacker 7 tranches a day → P ≈ 6.3 ×
  10⁻³, and a weekly one ≈ 1.3 × 10⁻³: **it misses the bound** at ordinary use. Keeping the level across successes
  fixes that and locks a person who mistypes for weeks. Residual: lock periods up to 21 days at the attacker's choice.
- **Not safe to ship to a deployment before mfa-3 and mfa-4:** until then nothing in the product unlocks a hard-locked
  factor (no recovery code, no disable, no reset), so ten requests by a password holder end the account. Safe on
  `main` today because ERPify has no deployment. **Proposed sequence:** keep the hard lock in mfa-2 and widen the §7
  release gate from "mfa-6 not before mfa-2 and mfa-3" to "no deployment that serves the enrolment routes — API or
  PWA — before mfa-3 and mfa-4 are merged"; story order already puts both before mfa-5/mfa-6. Pulling mfa-4's console
  reset forward is the fallback if a deployment date appears first. Rejected: auto-expiry (the owner forbade time),
  and letting `backoffice_user_unlock` clear it (an `ordinary` route a stolen administrator session could drive).

**Db — Notify the owner when the lock trips.** Recommended **yes** (as the director proposes): the correct code is
refused while locked, so without a notice the owner reads "invalid credentials" and nothing tells them their password
is known. Sent from the `identity_maintenance` tick (the `NotifyLockedIdentities` pattern: `second_step_lock_notified_at`
stamp, once per lock), never from the request, nothing exercisable in it. **Db' (sub-decision):** also mail when an
accepted code clears ≥ 3 consecutive failures — recommended yes, because that is what keeps the attacker who stays
under the lock visible once k grows past the bound's assumption. Cost: a mail after three own typos; threshold 3 is
the knob.

**Dc — mfa-3's disable route spends the same counter.** Recommended **yes** (as the director proposes): one counter per
factor is the only way the 30-day bound holds across routes, and the lock then also blocks disabling. Residual: a
stolen session without the password can lock the owner's second step through the disable route; the alternative, a
counter per route, multiplies the guess budget by the number of code routes.

**Dd — Change password while a factor is enabled.** `ChangeMyPassword` re-signs the device after replacing the
password (`ChangeMyPasswordController.php:96`).
- **Step-up: `code` required in the same body when the factor is enabled (recommended).** The re-login carries the
  proof; missing or refused → 403 `invalid-second-factor-code` (the mfa-1 type, 403 because a 401 on this route would
  trip the PWA's session-expiry bounce). Spends the code budget and the counter, after the password re-proof, so only
  a password holder spends them. Stops a stolen session plus a phished password (an adversary-in-the-middle kit takes
  both) from replacing the password and evicting the owner. Needs `/me` to state whether a factor is enabled (mfa-6).
- **Carried by the session:** no code; the session already passed the second step. True for every session minted once
  mfa-2 ships, false for one minted on the password alone between mfa-1's merge and mfa-2's (dev databases only).
- **Withhold the re-login:** the change commits and the device is signed out until a full login. Literal reading of
  CAP-2; signs everyone out on every password change.

**Not open, recorded so nobody re-asks:** redeem asks for the code (owner, 2026-11-22); the counter columns sit on the
existing `TotpFactor` aggregate and its table, so under C or B there is no new aggregate and no persistence decision
(under A there would be).

## Code map

Paths under `api/src/Iam/`. "Minted" is where a session row and a token come into being today.

| Path | Minted today | Gate goes | Withheld mint clears | Reaches an enabled factor? |
|---|---|---|---|---|
| Login `POST /api/v1/backoffice/login` (`identity_login`, `json_login`, `Identity/Infrastructure/Http/LoginController.php:21`) | `AuthenticatorManager` puts the token in storage before dispatching `LoginSuccessEvent`; `ClearLockoutOnLoginSuccess.php:62` (-64), `RotateSessionIdOnLogin.php` (-96), `SessionMintingSuccessListener.php:89` (-128) | `SecondStepLoginGate` at priority **64** (above Symfony's own at 0 and every application listener): on a password sign-in it reads `code` from the JSON body, runs the verifier, records the verdict on the passport for the mint's re-check, and on anything but a pass throws after clearing | in a `catch`: `setToken(null)`, `getSession()->invalidate()`, rethrow; a throw also stops the -64/-96/-128 listeners | yes |
| Reset completion `POST …/reset-password` (`Identity/Infrastructure/Http/CompletePasswordResetController.php`) | `ReauthenticateDeviceBestEffort` at `:76` → `ReauthenticateDevice.php:69` `Security::login()`, after `CompletePasswordReset.php:94-116` committed, revoked and mailed | in `CompletePasswordReset::complete()` after `ensureActive()` and **before** the KDF and the transaction: the verifier with the request's `code` | nothing to clear: no login is attempted without the proof | yes |
| Invitation accept `POST …/invitations/accept` (`Invitation/Infrastructure/Http/AcceptInvitationController.php:80`) | same BestEffort re-login after `AcceptInvitation` committed | the verifier, called for uniformity | as above | **no, provably:** accept requires an `INVITED` identity (`AcceptInvitation.php:78`); `INVITED` is created only by `User::invite()` with a fresh UUID (`User.php:167`, `InviteUser.php:56`) and no transition enters it (`User.php:177/224/273/288`); a factor row is written only by `EnrolTotpFactor`, which calls `ensureActive()` first. A test pins it; the backstop fails closed if it ever breaks |
| Change password `POST /api/v1/me/password` (`Identity/Infrastructure/Controller/ChangeMyPasswordController.php:96`) | BestEffort re-login after `ChangeMyPassword.php:101-129` | ⟨Dd⟩ decided: the code after the password re-proof, committed before the change's own transaction (O1) | as reset | yes |
| Recovery redeem `POST …/recovery/redeem` (`Identity/Infrastructure/Http/RedeemRecoverySecretController.php:99-102`) | `RedeemRecoverySecret.php:155` `$establishSession()` → `ReauthenticateDevice` (direct, not BestEffort), **before** the consuming transaction `:243` | in `redeem()` after step 2 (`ensureActive()`, `:153`) and before step 3 (`:155`) | nothing to clear without the proof; the existing `setToken(null)` + `invalidate()` at `:114-115` stays for the revoked-in-flight retry | yes — the channel exists for a locked-out administrator, the population most likely to enable a factor |
| **Sixth caller, not in `integration-points.md`:** confirm enrolment `POST /api/v1/me/second-factor/totp/confirm` (mfa-1, `Identity/Infrastructure/Controller/ConfirmTotpFactorController.php:67`) | BestEffort re-login after `ConfirmTotpFactor.php:86-128` enabled the factor and revoked every session | the proof is the confirming code itself; `ConfirmTotpFactor` returns it | — | yes, by construction: it has just enabled one. Gating it without the proof would sign the enabling device out and log `critical` in `ReauthenticateDeviceBestEffort` |

Seams and constraints read from the tree:
- `ReauthenticateDevice::reauthenticate(string)` (`:55`) gains a `SecondStep` parameter and stays blind to its caller:
  it sets a request attribute naming the proven identity and calls `Security::login()`; the backstop listener reads
  it. `ReauthenticateDeviceBestEffort` swallows every `Throwable` into a `critical` log line, so a caller that would
  meet the requirement must decide before calling, never by catching.
- `Security::login()` dispatches `LoginSuccessEvent` but no `CheckPassportEvent`, so `ClearLockoutOnLoginSuccess` runs
  on every re-login and `LockedIdentityLoginRefusalListener` (128) on none: an accepted code on reset or redeem
  succeeds over an email lock, as those flows do today.
- A throw from a `LoginSuccessEvent` listener is outside `AuthenticatorManager`'s `AuthenticationException` catch: no
  failure handler, no `LoginFailureEvent`, no `login_throttling` spend — which is what keeps code attempts off the
  email-keyed namespaces. It reaches `kernel.exception` and the RFC 9457 pipeline, and the response still carries the
  (now anonymous) session cookie, as `ClearLockoutOnLoginSuccess`'s docblock measures.
- The uniform 401 body is `unauthenticated` / `Invalid credentials.`; `docs/api-error-contract.md` row "erased while
  the login was in flight" is the precedent for a domain exception producing it byte for byte (`Unauthenticated`
  marker, no context, same title).
- The PWA routes login on `problem.type` (`pwa/src/context/backoffice/user/domain/LoginOutcome.ts`,
  `infrastructure/ApiLoginRepository.ts`) and today maps any unknown 401 to `invalid-credentials`; login, reset, accept
  and redeem are exempt from the 401 session-expiry bounce (`FetchHttpClient.ts` `isAuthHandshakeEndpoint`), so a 401
  `second-factor-required` there is safe before mfa-6. `/me/password` is not exempt, hence 403 in Dd.
- `TotpFactor` (`Identity/Domain/Entity/TotpFactor.php`) holds `failed_confirm_attempts` for the pending enrolment;
  `ConfirmTotpFactor` is the commit-on-failure template. `SecondFactorCodeThrottle` and
  `second_factor_code_per_identity` exist (10 / 15 min, `lock_factory: null`, filesystem pool: attenuator).

## Pending state (D0)

The second step must hold four properties: it exists only after the preceding credential verified; it cannot be
replayed; it cannot be guessed past the bound; it cannot outlive or escape the device that started it.

- **C, recommended — the code rides with the credential.** Nothing is pending, so expiry, binding and erasure have no
  subject. Replay: a code is single use through `last_accepted_step` under the factor lock. Guessing: every attempt
  re-presents and re-verifies the password (one KDF unit, the floor's own cost) and spends the counter. No oracle:
  the factor is read only after `CheckCredentialsListener` resolved the password (login) or the link/secret verified
  (reset, redeem), so `second-factor-required` is visible only to a holder of the credential, exactly as the 204 is
  today. Reset and redeem stop spending a credential the second step then refuses — the link holder can no longer
  change an MFA owner's password, and the redemption ordering (session before consumption) is untouched. Costs: the
  PWA keeps the password in component memory between the submits (never storage; `PasswordInput` rules); a
  successful MFA login verifies the password twice; ADR D5's sentence on the pending state is amended.
- **B — native-session challenge** (`{user id, purpose, issued at, nonce}` in the server-side session, id rotated at
  issue and at the mint, five-minute expiry, removed on success): binding to the cookie and expiry are real, the
  attempt count in it is not a wall (the password re-mints it). It needs a new anonymous route with its origin
  guard, a stateless CSRF id, a public-access exemption, a manifest and a credential-proof line, and it still cannot
  continue a redemption, whose consumption re-verifies the secret under lock.
- **A — server-side row:** revocable and countable, at the price of a new aggregate (owner decision), a person
  reference with its policy line, `PersonReferenceSource` and erasure join, a lock-order slot and a prune; the redeem
  problem is the same.

## Wire contract (assuming C)

| Route | Request | New answers |
|---|---|---|
| `POST /api/v1/backoffice/login` | `{email, password, code?}` | 401 `second-factor-required` (correct password, factor enabled, no code); uniform 401 for a refused code; 429 `rate-limited` for the code budget |
| `POST /api/v1/backoffice/reset-password` | `{token, password, code?}` (DTO gains `?string $code`, `Length(max: 32)`, `#[SensitiveParameter]`, no content rule: a malformed code is a refusal, never a 422) | same three |
| `POST /api/v1/backoffice/recovery/redeem` | `{secret, code?}` | same three |
| `POST /api/v1/me/password` ⟨Dd⟩ | `{currentPassword, newPassword, code?}` | 403 `invalid-second-factor-code`; 429 |
| confirm, accept | unchanged | — |

- `second-factor-required`: the `Unauthenticated` marker with `type()` overridden (the `SessionNoLongerActive` shape),
  also `RoutineOutcome` so it stays out of Sentry; English title; no extension member (a WebAuthn method list is
  YAGNI until that adapter exists). One new `type`; no new marker; a section in `docs/api-error-contract.md`.
- mfa-6 adds `LoginProblemType.SECOND_FACTOR_REQUIRED` and an outcome routed by `problem.type`; until then the PWA
  reads it as invalid credentials, harmless because the PWA offers no enrolment before mfa-6.
- **Credential-proof gate:** C adds no route. The `anonymous` lines of `identity_login`, `identity_reset_password` and
  `identity_redeem_recovery_secret` get their reason extended ("…; an identity with an enabled second factor also
  presents a code, which spends `second_factor_code_per_identity` and the factor's persisted counter"); nothing
  needs mfa-3's `code-proof` class, which classifies session-authenticated routes proven by a code (disable, confirm).
  `iam_me_change_password` stays `credential-affecting`. Under B the new route would be `anonymous :: the challenge in
  the native session proves the password`, plus its exemption, CSRF id and manifest entry.

## Persisted counter (owner, 2026-11-28; shape ⟨Da⟩)

- **Columns** (new migration; mfa-1's is merged): `failed_code_attempts INT NOT NULL DEFAULT 0` (consecutive refusals of
  the enabled factor — separate from `failed_confirm_attempts`, which belongs to the pending enrolment),
  `second_step_locked_at TIMESTAMP NULL`, and ⟨Db⟩ `second_step_lock_notified_at TIMESTAMP NULL`. None is a person
  reference; all go with the row on erasure.
- **Lock and commit (as built, O1):** the verifier opens a unit of its own, locks the identity row then the factor
  row (`findByIdForUpdate`, `findByUserIdForUpdate`), matches the code (also when locked, result discarded), and either
  accepts (`last_accepted_step`, counter 0) or counts (+1, lock at 10, audit row); the unit commits and returns the
  verdict, and the caller throws on it. The caller's business transaction runs afterwards and locks the identity row
  again — the two never nest.
- **Reset rules:** zeroed only by an accepted code (TOTP now, recovery code in mfa-3 — which also clears the lock);
  untouched by step 1, password reset, redeem, `UnlockUserAccount`, time and deploys; deleted with the row by disable,
  reset and erasure. Never reads or writes `identity_user.failed_attempts`/`locked_until`, and password failures never
  touch it.
- **Audit (CAP-9):** `SECOND_FACTOR_CODE_REFUSED`, `SECOND_FACTOR_CODE_REPLAYED` (O2) and `SECOND_FACTOR_LOCKED`,
  `security`, resource `User`, no metadata, inside the verifier's unit after the identity's locking read; all three
  `ordinary` in `.audit-evidence-actions`. Refusals
  while locked still write a row; their volume is bounded by the code budget (an attenuator), accepted as prunable.

## Registries, gates and records the implementation touches

- `api/.credential-proof-policy` (three reasons), `api/.audit-evidence-actions` (two actions),
  `api/.person-address-parameter-policy` and the mail gates `SensitiveRecipientAddressGateTest` /
  `BestEffortReportChannelGateTest` ⟨Db⟩, `SubjectAuditWriteSerialisationGateTest` (two locking-read writers),
  `ErasureLockOrderTest` (the verifier's order), `.behat-step-vocabulary` if steps are added, `.artifact-gate-placement`
  if a gate test is added. Unchanged under C: `.route-manifest.json`, `.public-access-exemptions`, `csrf.yaml`,
  `.person-reference-policy`, the schedule-consumption pair (a message added to the existing `identity_maintenance`
  schedule mints no transport).
- Records: ADR `two-step-verification.md` D5 amended (verifier, proof, backstop, D0's choice, the counter's shape and
  bound) and D3's "every later route" sentence; `docs/api-error-contract.md` (new section, `second-factor-required`);
  `docs/architecture-api.md`; `docs/rules/security.md` if the "credential plus code in one request" pattern is new
  there; `SPEC.md` / `integration-points.md` re-derived through the memlog (sixth caller, D0).
- **§7 closes:** "can be enabled but is not yet asked for at sign-in" and "no persisted wall bounds guessing an enabled
  factor's code". **§7 opens or amends:** the hard-lock denial by a password holder (accepted risk, owner); the bound's
  assumption k ≤ 35 and its detective cover ⟨Db'⟩; the release gate widened to mfa-3 and mfa-4 ⟨Da⟩; under Dd's
  "carried by the session", the dev-only sessions minted on a password alone before mfa-2.

## Acceptance → test matrix

Structural tests count calls on doubles; none reads a clock to judge latency. Paths under `api/tests/`.

| # | Acceptance | Test |
|---|---|---|
| 1 | Login without a factor unchanged; a `code` is ignored | `Functional/Iam/Identity/LoginSecondStepFunctionalTest::testAnIdentityWithoutAFactorIgnoresACodeItWasNeverAskedFor`; `Unit/…/Security/SecondStepLoginGateTest::aPasswordSignInWithoutAFactorPassesAndKeepsItsToken` |
| 2 | Correct password + enabled factor + no code → `second-factor-required`, nothing admitted, cookie authenticates nothing | `LoginSecondStepFunctionalTest::testACorrectPasswordAloneAnswersSecondFactorRequiredAndAdmitsNothing`; `SecondStepLoginGateTest::aPasswordSignInWithAnEnabledFactorAndNoCodeIsWithheldAsSecondFactorRequired`, `…aBodyThatIsNotJsonCarriesNoCode` |
| 3 | Accepted code → 204, session, counter 0, step advanced | `LoginSecondStepFunctionalTest::testAnAcceptedCodeSignsTheDeviceIn`; `Unit/…/Application/VerifySecondStepTest::aFreshCodeIsAcceptedSpentAndBecomesTheLastAcceptedStep` |
| 4 | A refusal answers the wrong-password 401, counted, audited | `LoginSecondStepFunctionalTest::testARefusedCodeAnswersExactlyWhatAWrongPasswordAnswersAndIsCounted`; `VerifySecondStepTest::everyRefusalDoesTheSameWork`; `SecondStepLoginGateTest::aCodeThatIsNotAStringIsRefusedAndCounted`; `Unit/…/Domain/Exception/SecondStepRefusedTest` |
| 5 | T1 password step: no key derivation reachable from the code step, one verification per sign-in | `Unit/…/Security/SecondStepKeyDerivationTest` (constructor graph, through every port's implementations, with a planted-carrier falsification); the pre-identity opacity suites are unchanged |
| 6 | T2 code step: every counted refusal does the same work; the replay and the over-length code are refused uncounted | `VerifySecondStepTest::everyRefusalDoesTheSameWork`, `…aLockedFactorRefusesTheRightCodeWithTheSameWork`, `…theCodeOfTheStepAlreadyAcceptedIsRefusedRecordedAndNotCounted`, `…aCodeLongerThanAnyCodeIsRefusedWithNothingSpentOrCounted`; `LoginSecondStepFunctionalTest::testTheCodeOfTheStepAlreadyAcceptedIsRefusedRecordedAndNotCounted`; `SecondStepLoginGateTest::aCodeLongerThanAnyCodeIsRefusedWithoutBeingCounted` |
| 7 | T3 step 1: locked and unlocked factor answer a missing code alike | `LoginSecondStepFunctionalTest::testALockedAndAnUnlockedFactorAnswerAMissingCodeAlike`; `VerifySecondStepTest::anEnabledFactorWithoutACodeEvaluatesNothing` |
| 8 | Lock at 10; right code refused while locked; one notice per lock; notice on a success clearing ≥ 3 | `VerifySecondStepTest::theTenthRefusalLocksTheFactorAndRecordsTheLock`; `LoginSecondStepFunctionalTest::testTheTenthRefusalLocksTheSecondStepAndTheRightCodeIsThenRefused`; `Unit/…/Application/NotifySecondStepNoticesTest` (incl. the in-flight interleavings); `Unit/…/Domain/Entity/TotpFactorSecondStepTest`; `Functional/Iam/Identity/DbalSecondStepNoticeDirectoryTest`, `DbalAdministratorAddressBookTest`; `Unit/…/Mail/SymfonySecondStepNoticeEmailSenderTest` |
| 9 | Counter unmoved by step 1, reset, redeem, unlock, +31 days | `Functional/…/SecondStepCredentialFlowsFunctionalTest::testAResetOrARedemptionWithoutACodeLeavesTheCountWhereItWas`; `VerifySecondStepTest::timeNeitherResetsTheCountNorLiftsTheLock`. Unlock: structural only — `UnlockUserAccount` holds no factor repository |
| 10 | Code budget before the lock; a 429 leaves the counter alone; the confirmation cannot drain it | `LoginSecondStepFunctionalTest::testASpentCodeBudgetAnswers429AndLeavesTheCountAlone`, `…testADrainedConfirmationBudgetLeavesTheSignInBudgetWhole`; `VerifySecondStepTest::aSpentBudgetRefusesBeforeAnythingIsMatchedOrCounted`; `Unit/…/Security/SecondFactorCodeBudgetTest` |
| 11 | Same correct code twice → one acceptance | unit over the lock contract: `VerifySecondStepTest::theIdentityRowIsLockedBeforeTheFactorRow` plus the replay refusal; no two-connection race test |
| 12 | Reset and redeem rows | `SecondStepCredentialFlowsFunctionalTest::testAResetLinkWithoutTheCodeSpendsNothingAndWithItCompletes`, `…testAResetLinkWithARefusedCodeSpendsNothingAndCountsTheRefusal`, `…testARecoverySecretWithoutTheCodeEstablishesNothingAndWithItRedeems` |
| 13 | Change password and every other re-proof take the code | `SecondStepCredentialFlowsFunctionalTest::testChangingThePasswordRequiresTheCodeAfterThePassword`, `…testAnActOfAuthorityRequiresTheActorsCode`, `…testEveryReProofAcceptsTheRightCode` (seven routes); `Unit/…/Application/ProveCurrentPasswordSecondStepTest`, `ProveActorPasswordTest` |
| 14 | Confirm re-signs the device with the statement the use case minted | `Functional/…/TotpEnrolmentFunctionalTest`; `Unit/…/Application/ConfirmTotpFactorTest`; `Unit/Gate/SecondStepStatementGateTest` |
| 15 | An `INVITED` identity cannot hold a factor; accept states "not required" | `Unit/…/Application/EnrolTotpFactorTest::anInvitedIdentityCannotStartAnEnrolment`; `SecondStepStatementGateTest` |
| 16 | Backstop and mint-time re-check: no session for an enabled identity without an accepted code | `Unit/…/Security/ReauthenticateDeviceTest`; `SessionMintingSuccessListenerTest::testAFactorEnabledSinceTheGateDecidedRefusesTheMint` and siblings; `SecondStepLoginGateTest` (programmatic-login cases) |
| 17 | The gate runs above the framework's listeners (0) and the lockout clear (-64) | `SecondStepLoginGateTest::theGateRunsBeforeAnythingIsResetClearedOrMinted` |
| 18 | Erasure removes counter and lock with the row | `Functional/…/TotpFactorErasureFunctionalTest` |

## Implementation (as built)

Commits on the branch, in order: the counter and lock on `TotpFactor`; `VerifySecondStep`, `SecondStep`,
`SecondFactorRequired` / `SecondStepRefused` and the audit actions; `ReauthenticateDevice` taking the statement and
`SecondStepLoginGate` at priority 64 with the six callers wired; reset and redeem taking `code`; every password re-proof
taking it (`ProveCurrentPassword`, `ProveActorPassword`); the notices on the `identity_maintenance` tick; the records.
Then the CI fixes, and the review batch (O1–O3, P1–P17) logged below.

## Spec Change Log

- 2026-11-29: spec checkpoint drafted; five decisions put to the owner (D0, Da, Db/Db', Dc, Dd).
- 2026-11-29: the owner decided D0 = C, Da = hard lock, Db/Db' = yes, Dc = yes, Dd = yes and the general rule on every
  password re-proof; the architect's eight corrections adopted (memlog). Implemented: `VerifySecondStep`,
  `ProveSecondStepAtSignIn`, `SecondStepLoginGate` (priority 64), `SecondStep` statements through
  `ReauthenticateDevice` with its backstop, the code on reset, redeem and every password re-proof, the hard lock and
  its notices on the `identity_maintenance` tick, `CommittedRefusal` in `Shared/Persistence`. Status `in-review`.
- 2026-11-29: after the three review layers, the owner decided O1 (the second step commits in its own unit before the
  operation; `CommittedRefusal` removed), O2 (a replay of the last accepted step is refused uncounted and audited) and
  O3 (threshold 3 kept, residual in §7); the patches P1–P17 applied. Status stays `in-review`.

## Review Triage Log

**The three layers ran on 2026-11-29, in this session, as parallel read-only subagents over the branch: Blind Hunter,
Edge Case Hunter and Acceptance Auditor.** Their findings were deduplicated by the coordinator; three needed the
owner (O1–O3), the rest were patches. Each is listed with its outcome; the commits are on the branch after `d2160976`.

| # | Finding | Outcome |
|---|---|---|
| O1 | A refused count committed through an exception the transaction manager special-cased (`CommittedRefusal`): a second exit from the boundary's contract, and the code step nested inside the business transaction | **decision (owner): applied.** `VerifySecondStep` runs and commits its own unit (identity row, then factor row); the provers verify the password outside any lock and call it before the business transaction, which re-locks the identity row; `CommittedRefusal`, its slot, its test and its double removed; ADR D5, `architecture-api.md`, `rules/security.md`, `ErasureLockOrderTest` and `EraseIdentitySubject` comments updated (Acceptance Auditor #2). Behat counts re-derived to +4 (roles 29 / 8, status 29, erase 32), not measured |
| O2 | The owner's own accepted code typed twice counted toward the lock and the notice | **decision (owner): applied.** Refused alike, `SECOND_FACTOR_CODE_REPLAYED` row, not counted; unit and functional tests; registry line |
| O3 | §7 claimed the cleared-failures notice exposes an attacker who stays under the lock; ≤ 2 guesses per owner success stay silent | **decision (owner): threshold kept at 3**; §7 sentence corrected and the residual recorded with its bound; ADR D5 reworded |
| P1 | The confirmation route spent the sign-in's code bucket, so a stolen session could 429 the owner's next sign-in | patched: `SecondFactorConfirmThrottle` on its own literal bucket `second_factor_confirm_per_identity`; budget test, limits test, functional drain test, docs |
| P2 | A factor enabled after the gate decided "not required" still got a session | patched: the gate records its verdict on the passport and the minting listener refuses (uniform 401) when the identity now holds an enabled factor without an accepted code; residual window documented in the listener |
| P3 | The lock notice told the owner to change the password, which the locked step refuses | patched: "contact … to unlock the second step, then change your password"; the cleared notice keeps "Change it"; sender test |
| P4 | Notices stamped what they never reported (a second clearing, a re-tripped lock) | patched: `+=` accumulation, `OwedSecondStepNotice` carries the observed lock instant and count, the stamp discharges only those; entity and sweep interleaving tests |
| P5 | `ProveActorPassword` ignored the locked read's answer | patched by O1: the code step's own locked read answers an identity gone as a wrong password; test |
| P6 | A non-string code was JSON-encoded into the evaluated string; no length ceiling at the gate | patched: a fixed non-matching value for any non-string code; over-length codes refused uncounted by the verifier; tests |
| P7 | The sign-in step did not re-check `ACTIVE` under the row lock | patched: `verifyActive()` for session-opening flows, applied once a factor is found enabled — without one the mint's own wall keeps answering 403 `account-suspended` / `account-deactivated` (`LoginRacingASuspensionFunctionalTest`); re-proofs keep `verify()` (revocation is open to every status); tests |
| P8 | The confirmation's statement was asserted by the adapter, and nothing pinned who may mint one | patched: `ConfirmedTotpFactor` carries the statement; `SecondStepStatementGateTest` pins both call-site sets, registered `home` |
| P9 | No accepted-code case on seven re-proof routes; no refused-code reset | patched: data-provider functional test over the seven routes; refused-code reset test |
| P10 | Missing: locked vs unlocked alike, counter vs reset/redeem/unlock/+31 days, 429 leaves the count, `INVITED` holds no factor | patched: functional and unit tests listed in the matrix; unlock covered structurally only |
| P11 | The two DBAL read models had no functional test; the admin read must never filter `locked_until` | patched: `DbalSecondStepNoticeDirectoryTest`, `DbalAdministratorAddressBookTest` (a password-locked admin is still alerted) |
| P12 | `IdentityMaintenanceSchedule` docblock still counted five jobs | patched: counts, rationale, catch-up and deploy paragraphs |
| P13 | Stale lines in this file; matrix not mapped; empty triage log | patched: this revision |
| P14 | Change-relative comments ("now runs", "no longer") | patched in the three features and `TotpEnrolmentFunctionalTest`; counts re-derived under O1 |
| P15 | The serialisation gate's `VerifySecondStep` line said nothing of its own unit | patched: comment on the population line |
| P16 | `SecondStepKeyDerivationTest` stopped at interfaces and could not fail | patched: walks every implementation in `api/src`, with a planted-carrier falsification; classified `mirrored` |
| P17 | Postman requests lacked the optional `code` | patched on the four requests the collection holds |
| CI | Run 46318358152: PHPStan on the removed committed-refusal test; Rector `RecastingRemovalRector` on the gate test | the first vanished with O1; the cast removed |
| CI 2 | Run 46322856216: the sign-in step walled a suspended identity without a factor as a refused code (401 instead of the mint's 403, four `LoginRacingASuspensionFunctionalTest` cases); the budget test read a stale docblock; Rector, cs-fixer, phpcs and PHPMD findings on the new code (`VerifySecondStep::decide` complexity among them) | fixed: the status check follows the factor read; the verifier's evaluation is a method of its own with the audit rows still written in the locked unit; the budget test reads the constructor; style findings applied. Behat measured the re-derived counts green (29 / 8 / 29 / 32) |
| Sonar | New-code coverage 62.5 % on PR #1326 | tests added with `CoversClass` for every file the gate listed as uncovered (sender, best-effort sender, both DBAL reads, `hasEnabledFactor`, `SecondStep`, the handler, both exceptions, the gate's edge branches, the sweep's gone-row branches, `SignInGrant`, `OwedSecondStepNotice`, the code throttle's 429) |

## Verification

**Commands:** `make php.stan` on every changed PHP file; `make php.unit c='--filter "SecondFactor|SecondStep|TotpFactor|Login|Reset|Redeem|ChangePassword|Reauthenticate|ErasureLockOrder|Notice"'`;
`make php.behat` for the touched features; `make php.quality` at the end; `make php.lint.credential-proof`,
`make php.lint.audit-evidence`, `make php.lint.error-contract` explicitly.
