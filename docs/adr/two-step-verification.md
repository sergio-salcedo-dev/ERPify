# ADR — Optional two-step verification: where the second step sits, how it meets recovery, and how its secret is sealed and shredded

> **Status:** accepted (D1–D4 implemented by mfa-1, D5 by mfa-2, D7–D8 and D6's codes by mfa-3, D6's resets by mfa-4, D9 by mfa-5) · **Date:** 2026-11-28, D5 amended 2026-11-29, D7–D8 added and D6 amended 2026-11-30, D9 added 2026-12-01 · **Scope:** `api/src/Iam/Identity`, `api/config/packages/rate_limiter.yaml`, `api/.credential-proof-policy`, and every path that mints a session or re-proves a password.

## Context

Anyone holding an administrator's password owns the back-office. The owner chose an **optional** second factor,
off by default for everyone including `ADMIN`, that each person turns on when they want: TOTP first, with
single-use recovery codes, behind a port so WebAuthn can follow without touching login. No SMS, no "remember
this device", no enforcement flag. It answers the MFA half of DW-42; the lockout-DoS half stays accepted risk,
because the email-keyed lockout fires on wrong passwords before any second factor exists to help.

Two facts of the tree shape the design. There is no partially-authenticated state: `IS_AUTHENTICATED_FULLY` is
the only level, and a session is minted in `LoginSuccessEvent` (`SessionMintingSuccessListener`, priority -128)
or through `ReauthenticateDevice` on five other paths. And crypto-shredding leaves an eternal `dek_keystore`
tombstone that `DbalSubjectErasureReconciler` anti-joins, with no date bound, against a `GDPR_SUBJECT_ERASED`
row whose `metadata.encryption_scope_id` names the same scope — `metadata` being the one `audit_log` column no
erasure rewrites.

## Decisions

**D1 — The factor sits behind a port with fixed parameters, implemented in house.** `Domain/TotpAlgorithm` draws the
secret, answers which time step a code matches, and builds the `otpauth://` URI; `Rfc6238TotpAlgorithm` implements it
over `hash_hmac` (HMAC-SHA1, six digits, 30 s step, one step either side), tested with the RFC 6238 vectors. The use
cases only learn "this code matches step N", so a WebAuthn adapter fits beside it. Changing a parameter invalidates
every enrolled identity. *Discarded:* a TOTP library (supply-chain surface on the module that guards login, for forty
lines against published vectors).

**D2 — A state-oriented aggregate, one per identity, pending until a code confirms it, and only for a while.**
`TotpFactor` (`identity_totp_factor`, `user_id` and `scope_id` unique) holds the sealed secret, `enabled_at`,
`last_accepted_step`, and for a pending enrolment `enrolment_started_at` and `failed_confirm_attempts`. A pending row
gates nothing; only a code computed from the secret enables it. It closes 10 minutes after it started or at its 5th
wrong code and then answers the confirmation like no enrolment (409 `second-factor-not-enrolled`); only a new enrolment
behind the password restarts it (new secret, same scope, zeroed count). An enabled factor is never restarted (409
`second-factor-already-enabled`). The step a code matched is stored and a code at or before it is refused; when two
steps of the window share a code the later one is accepted. **No domain event**: the audit trail records each transition
inside the transaction after the identity's locking read, and an event would put a person's id into `event_store` for no
reader. **An activation is treated like a password change (owner, 2026-11-28):** after the commit every session is
revoked, the asking device signed back in and the owner mailed, best effort. *Discarded:* columns on `identity_user`
(read on every admission); event sourcing (the owner's call); a TTL or a cap alone.

**D3 — Enabling re-proves the password; acts proven by the factor itself are a proof class of their own.** `POST
/me/second-factor/totp` creates a credential, so it is `credential-affecting`: the shared `CurrentPasswordProofThrottle`
bucket, then the password **before** the factor is read or locked, so a refused re-proof writes nothing. **The
`code-proof` class (owner, 2026-11-28, built by mfa-3)** holds the acts proven by the factor — the confirmation and the
disable (D8): the action spends a budget of its own, recognised by the `SecondFactorProofBudget` interface it
implements, before it invokes a use case that verifies the proof through the factor port or the one second step
(`VerifySecondStep`, or `ProveCurrentPassword` which reaches it); no two routes share a budget class, and a route that
also re-proves the password meets the `credential-affecting` rules too. A WebAuthn assertion joins by implementing the
budget and adding its verifier. The confirmation needs no password (owner, option 1b): its secret was issued behind that
re-proof and shown only in its response, so a session can at most enable the **owner's** authenticator. Its wall is D2's
cap (≤1.5×10⁻⁵ per enrolment); its own `second_factor_confirm_per_identity` bucket is an **attenuator** (`lock_factory:
null`), never D5's budget. Every route that verifies a code against an ENABLED factor spends D5's one persisted counter,
never a counter of its own (owner, 2026-11-29). **Reopen** if any route lets a session start or restart an enrolment
without the password.

**D4 — The secret is sealed under a random scope with an identity-bound associated data, and every deletion of a factor
row destroys its key in the same transaction (random scope confirmed by the owner, 2026-11-28).** `TotpSecretVault` is
the one place a secret is sealed or opened: `EncryptionScopeId::of('TotpFactor', <scope id minted with the row>)`,
lower-cased because keystore scopes compare exactly, with associated data `identity_totp_factor.sealed_secret:<canonical
user id>`, so a sealed value copied onto another identity's row does not authenticate there. The scope is random because
the tombstone and its evidence outlive the person: a scope named by the person would keep their id in both for ever.
`EraseIdentitySubject` deletes the factor and tombstones its key with `DestroyReason::Erasure` in its transaction and
reports the scope, which `FulfilIdentityErasure` writes as `encryption_scope_id` on `GDPR_SUBJECT_ERASED`; a
`DbalTotpFactorPersonReferences` source reports a `user_id` that outlived its identity. Opening is a registered read of
the crypto boundary; both crypto outcomes become the marker-less `SecondFactorIntegrityFailure` (500), since no path
leaves a row behind its destroyed key. The secret is returned only in the enrolment's 201 (`Cache-Control: no-store`).
The disable and mfa-4's reset destroy the key as `credential-retired` (D8). *Residual:* a dump taken before the erasure
restores the factor with the identity row (`PRODUCTION_SECURITY_CHECKLIST.md` §7).

**D5 — The second step sits after the credential it follows and before anything is minted or spent, on every path; the
code travels in the same request, so nothing is pending (owner, 2026-11-29, after the architect).** One verifier
(`VerifySecondStep`) decides it everywhere, in a unit of work of its own that COMMITS before the business operation's,
with the identity's row locked and then the factor's: no identity under the lock answers like a refusal; no enabled
factor answers "not required"; on a session-opening flow an identity no longer `ACTIVE` answers like a refusal; no code
evaluates nothing; a code over 32 characters is refused with nothing spent or counted; a code spends
`second_factor_code_per_identity`, is matched — also against a locked factor, whose match is discarded — and is accepted
(last accepted step, count zeroed) or refused (counted, `SECOND_FACTOR_CODE_REFUSED`, the tenth adding
`SECOND_FACTOR_LOCKED`). The code of the step already accepted is refused uncounted, `SECOND_FACTOR_CODE_REPLAYED`
(owner). Committing first lets a refusal's count stand however the request ends; the cost is that an accepted code stays
spent when the operation it guarded is refused, and the business unit locks the identity row again (never nested).
*Discarded:* a refusal type the transaction manager commits through (a second exit from its contract). *Pre-session
flows.* `POST /login` with a correct password and no `code` answers 401 `second-factor-required`; a refused code answers
the firewall's uniform 401 (`unauthenticated`, `Invalid credentials.`). Reset completion and recovery redemption prove
`code?` after their link or secret and before the KDF, the consumption and any session. *The gate.*
`SecondStepLoginGate` on `LoginSuccessEvent` at priority 64 — above the framework's listeners (0) and the lockout clear
(-64), rotation (-96) and mint (-128) — decides by passport, never by the body, and fails closed; `ReauthenticateDevice`
takes a `SecondStep` statement from its caller and refuses one that does not cover the identity. *Every password
re-proof* requires the acting identity's code after the password, decided once in `ProveCurrentPassword` and, through
it, `ProveActorPassword` (403 `invalid-second-factor-code`). *Timing.* The code step holds no hasher: every sign-in
costs exactly the firewall's one password verification, pinned structurally (`SecondStepKeyDerivationTest`). *The wall.*
A hard lock at 10 consecutive refusals (`failed_code_attempts`, `second_step_locked_at`), reset only by an accepted
code, never by a password, a password reset, a redemption, an unlock, a deploy or time; a locked factor refuses every
app code until a recovery code (D7) or the administrative reset (D6), which deletes the factor. Per guess p ≤ 3×10⁻⁶;
over 30 days P ≤ (9k + 10)·3×10⁻⁶, under 10⁻³ while k, the owner's accepted second steps, stays ≤ 35. *Notices (owner,
2026-11-29)* from the identity maintenance tick, never the request: the owner once per lock, the other active
administrators too for an `ADMIN` — also for a lock a recovery code lifted first (D9) — and the owner when an accepted
code cleared 3 or more refusals (accumulated until a sent notice reports them); an attacker spending at most 2
guesses per owner success stays silent (§7). *Discarded:* a stored pending login (a new aggregate or a new anonymous
route, and neither can continue a redemption); an escalating lock (ordinary use misses the bound); auto-expiry;
unlocking through `backoffice_user_unlock` (an `ordinary` route a stolen session could drive); a counter per route.

**D6 — Recovery never bypasses an enabled factor; losing the device is recovered by codes, by another administrator or
by the command line.** The recovery secret and the reset link may reach the second step, never past it. Recovery codes
are D7. *The administrative reset (mfa-4; owner, 2026-11-30).* `POST /backoffice/users/{id}/second-factor/reset`
(`users.resetSecondFactor`, `credential-affecting`) re-proves the CALLER's password and own code (`ProveActorPassword`)
before the id is read, and never the caller's own factor (409 `self-second-factor-reset-forbidden` before the
transaction: aimed at oneself it is the disable without its code). `ResetSecondFactor` locks the identity row, the
factor row, then the sessions; deletes the row, destroys the key as `credential-retired` (D8), **revokes every session
inside the same transaction** (no credential changes, so nothing native signs a session out behind a failed best-effort
revoke) and records `SECOND_FACTOR_RESET` (`ordinary`); a pending or absent factor is no reset (409). **A locked factor
is reset only on an explicit confirmation** (`confirmLockedFactor`, `--confirm-locked`; else 409
`second-factor-locked-confirmation-required`, decided under the factor's lock after the proof): ten wrong codes behind
the right password mean the reset leaves the account to that password. After the commit, best effort, the owner is
mailed neutrally (reset, sessions ended, what the row owed as in D8; for a locked factor: someone else very likely knows
the password, change it now); for an `ADMIN` target every other active administrator is alerted, **the caller included**
(a stolen session's real owner is best placed to notice the act); no mail names the account or the actor.
`identity:second-factor:reset <email>` runs the same use case as `system` for the last administrator: no secret read
(recovery ADR D5), the erasure commands' confirmation, exits 0/1/2. The back-office detail states `secondFactorEnabled`
and `secondFactorLocked` (mfa-6 builds the button). *Residuals (§7):* an administrator without a factor of their own
resets with the password alone; after a locked reset whoever holds the password can sign in until the owner changes it;
a login whose code was accepted just before the reset still mints a session after it (gaining nothing the password alone
would not); the code budget is left as it was. *Discarded:* reusing `users.unlock` (an `ordinary` route); keeping the
sessions (the owner decided a reset starts the account clean); a revoke after the commit (the only barrier, failing
silently).

**D7 — Recovery codes are digests on the factor row, keyed by the factor's own secret, presented as a code, and the one
code a locked factor still takes (owner, 2026-11-28; mfa-3).** Ten codes of twelve Crockford base32 characters (60 bits
each, shown `XXXX-XXXX-XXXX`; case, whitespace and dashes of any kind dropped, `I`/`L`/`O` folded) are shown once
(`Cache-Control: no-store`) by the activation's 200 and by `POST /me/second-factor/recovery-codes`
(`credential-affecting`, password then a code — an issue only ever follows an ACCEPTED code, so a factor still pending
when the step read it issues nothing). An issue replaces every earlier code and mails the owner after its commit; two
racing issues both succeed in turn and the last committed holds. The row keeps `recovery_code_digests`: HMAC-SHA256
under the factor's secret over a purpose label and the folded code (`RecoveryCodeAlgorithm`). *Keyed by the secret*
because it is held only sealed: a copy of the database cannot test a guess, destroying the key shreds the digests too,
and no deployment secret has to be rotated. *Fast* because 60 bits against the budget and the lock are out of reach
online, while a KDF would add one to every second step. `VerifySecondStep` opens the secret once and digests a
recovery-shaped code instead of matching it (the shape is the presenter's choice, so no oracle), and spends it by
removing its digest under the factor row's lock in its own unit, so two requests cannot both spend one; a code not held
is refused and counted. Accepting one zeroes the count, lifts the lock, records `SECOND_FACTOR_RECOVERY_CODE_USED` and
owes the owner a notice the tick sends with the number of codes used, nothing exercisable. A recovery code spent by the
proof stays spent if the generation or disable that follows fails (D5's cost); with the last code that leaves mfa-4's
reset. *Discarded:* code rows in a table of their own (a child aggregate for ten strings the row already serialises
under its lock); a separate recovery field; a lock that also refuses recovery codes; a mail in the request.

**D8 — Disabling deletes the row and retires its key in one transaction, tells the owner what the row still owed, and
its tombstone is excluded from the subject-erasure reconciliation by reason and scope (mfa-3; mfa-4's reset is the
second writer of the label).** `POST /me/second-factor/totp/disable` (`code-proof`, `second_factor_disable_per_identity`
plus the shared password budget) re-proves the password, then an app or recovery code spending D5's counter (owner, Dc);
then, under the identity row and the factor row, it reads what the row still owes — codes used, refusals cleared, a lock
not told — deletes the row and destroys the key as `DestroyReason::CredentialRetired`, records `SECOND_FACTOR_DISABLED`
(204), and after the commit mails the owner, best effort, that two-step verification was turned off with those facts,
since the tick can no longer send them (director, 2026-11-30). **No session is revoked**: a disable removes a factor
rather than replacing a credential an attacker could hold a session by, and the mail is the owner's signal. The
reconciler's invariant is that every ERASURE tombstone answers to erasure evidence; a disable or a reset erased nobody,
so a `credential-retired` tombstone on a `TotpFactor:` scope is left out (both conditions required; an identity erasure
of a factor stays `erasure` and reconciled). The reason is written by the destroying statement itself and
first-writer-wins keeps it; `CredentialRetiredDestroyReasonGateTest` pins the files that may write it. *Discarded:*
evidence the reconciler accepts (`GDPR_SUBJECT_ERASED` would assert an erasure that did not happen; a new evidence
action would make the Shared reconciler read an Iam token and keep a row per disable from the prune for ever).

**D9 — A privileged lock is alerted to the other active administrators from the tick, and the obligation outlives the
lock (mfa-5; CAP-7).** "Locked" covers both locks: the sign-in lockout (`User::lockedUntil`, the CAP-7 case) and
D5's second-step lock. *Sign-in lockout.* The tenth failed attempt on an identity holding `ADMIN` also stamps
`privileged_lockout_at` in the row write the lock already takes (no extra statement, no mail: the failing request's
work does not depend on the role). `AlertAdministratorsOfLockouts`, on its own five-minute message of
`identity_maintenance`, alerts every `ACTIVE` administrator but the locked one — `AdministratorAddressBook`, which never
reads `locked_until`, so a locked administrator is still a recipient — at most **once per locked identity per day**
(`privileged_lockout_alerted_at`, stamped behind a send that reached anyone; with no other administrator the alert is
discharged). A lockout inside the window is held, not dropped, and the first tick after it reports it. *Second-step
lock.* Its alert stays D5's once per lock with the owner's notice (owner, Db): a lock is lifted only by a recovery code
or a reset, so the attacker cannot amplify it, and sharing the sign-in window would let a cheap sign-in lockout silence
the alert about a known password for a day. *Lifted before the tick.* The obligation is the stamp, never the lock: an
unlock, a password reset, a redeemed recovery secret or a password change leaves `privileged_lockout_at`; a recovery
code that lifts an untold second-step lock keeps its instant in `lifted_lock_untold_at` until a notice reports it — the
owner told in the past tense, the administrators alerted — and a disable proven by that code alerts the administrators
after its commit, since the row that owed it goes. *Recipients and content:* the alerts name no account, carry nothing
exercisable, and include the acting administrator where there is one (D6). *Discarded:* filtering `locked_until`
(closed and rejected: whoever locks the others out would choose who hears); mail in the failing request (timing
oracle); one window for both locks; a second call in the owners' handler (a closed EntityManager after the owners'
sweep fails would silence the administrators); an audit row per alert (the trip is already audited, the mail decides
nothing); a recipient-set decided at trip time.

## Consequences

Since mfa-2 an enabled factor is asked for on every path and its code is bounded by the persisted lock; since mfa-3 a
recovery code lifts the lock and the owner can disable the factor or reissue its codes; since mfa-4 another
administrator, or the command line for the last one, resets a factor whose owner holds neither the device nor a code;
since mfa-5 the other administrators hear of every locked administrator, a lifted lock included.
The PWA's second step, panel and the back-office reset action wait for mfa-6. Every story of the epic amends this record
rather than opening another.