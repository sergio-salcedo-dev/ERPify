# ADR — Optional two-step verification: where the second step sits, how it meets recovery, and how its secret is sealed and shredded

> **Status:** accepted (D1–D4 implemented by mfa-1, D5 by mfa-2, D7–D8 and D6's codes by mfa-3, D6's resets by mfa-4, D9 by mfa-5, D10 by mfa-7) · **Date:** 2026-11-28, D5 amended 2026-11-29, D7–D8 added and D6 amended 2026-11-30, D9 added 2026-12-01, D10 added and D9 amended 2026-12-02 · **Scope:** `api/src/Iam/Identity`, `api/config/packages/rate_limiter.yaml`, `api/.credential-proof-policy`, and every path that mints a session or re-proves a password.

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
app code until a recovery code (D7) or the administrative reset (D6), which deletes the factor; the bound it buys is
worked in §7. *Notices (owner, 2026-11-29)* from the identity maintenance tick, never the request: the owner once per
lock, the other active administrators too for an `ADMIN` — also for a lock a recovery code lifted first (D9) — and the
owner when an accepted code cleared 3 or more refusals (accumulated until a sent notice reports them); an attacker
spending at most 2 guesses per owner success stays silent (§7). *Discarded:* a stored pending login (a new aggregate
or a new anonymous route, and neither can continue a redemption); an escalating lock (ordinary use misses the bound);
auto-expiry; unlocking through `backoffice_user_unlock` (an `ordinary` route a stolen session could drive); a counter
per route.

**D6 — Recovery never bypasses an enabled factor; losing the device is recovered by codes, by another administrator or
by the command line.** The recovery secret and the reset link may reach the second step, never past it; recovery codes
are D7. *The administrative reset (mfa-4; owner, 2026-11-30)* — current state in `docs/architecture-api.md` — re-proves
the CALLER's password and own code (`ProveActorPassword`) before the id is read, refuses the caller's own factor before
the transaction (aimed at oneself it is the disable without its code), and in one transaction locks the identity row,
the factor row and then the sessions, deletes the row, retires the key (D8), **revokes every session inside the same
transaction** (no credential changes, so nothing native signs a session out behind a failed best-effort revoke) and
records `SECOND_FACTOR_RESET`. **A locked factor is reset only on an explicit confirmation**, decided under the factor's
lock after the proof: ten wrong codes behind the right password mean the reset leaves the account to that password,
and the owner's notice says so. After the commit, best effort and unable to fail the reset, the owner is mailed; for an
`ADMIN` target the transaction also owes every other active administrator an alert, **the caller included** (a stolen
session's real owner is best placed to notice the act), delivered from the tick (D10). The command line runs the same use case as
`system` for the last administrator, reading no secret. *Residuals (§7):* an administrator without a factor of their
own resets with the password alone; after a locked reset the password alone signs in until it is changed; a login
whose code was accepted just before the reset still mints after it; the code budget is left as it was.
*Discarded:* reusing `users.unlock` (an `ordinary` route); keeping the sessions; a revoke after the commit.

**D7 — Recovery codes are digests on the factor row, keyed by the factor's own secret, presented as a code, and the one
code a locked factor still takes (owner, 2026-11-28; mfa-3).** Ten codes of 60 bits are shown once (`no-store`) by the
activation and by `POST /me/second-factor/recovery-codes` (`credential-affecting`, password then an ACCEPTED code); an
issue replaces every earlier code and mails the owner after its commit. The row keeps `recovery_code_digests`, an
HMAC-SHA256 under the factor's secret (`RecoveryCodeAlgorithm`). *Keyed by the secret* because it is held only sealed: a
database copy cannot test a guess, destroying the key shreds the digests, and no deployment secret has to rotate. *Fast*
because 60 bits against the budget and the lock are out of reach online, while a KDF would cost every second step.
`VerifySecondStep` digests a recovery-shaped code instead of matching it (the shape is the presenter's choice, so no
oracle) and spends it under the factor row's lock; a code not held is refused and counted. Accepting one zeroes the
count, lifts the lock (its notice stays owed, D9), records `SECOND_FACTOR_RECOVERY_CODE_USED` and owes the owner a
notice. A code spent by the proof stays spent if the act that follows fails (D5's cost). *Discarded:* code rows in a
table of their own; a separate recovery field; a lock that also refuses recovery codes; a mail in the request.

**D8 — Disabling deletes the row and retires its key in one transaction, tells the owner what the row still owed, and
its tombstone is excluded from the subject-erasure reconciliation by reason and scope (mfa-3; mfa-4's reset is the
second writer of the label).** `POST /me/second-factor/totp/disable` (`code-proof`) re-proves the password, then an app
or recovery code spending D5's counter (owner, Dc); under the identity and factor rows it reads what the row still owes
— codes used, refusals cleared, a lock not told — deletes the row, destroys the key as `CredentialRetired` and records
`SECOND_FACTOR_DISABLED`; after the commit it mails the owner those facts (director, 2026-11-30); the administrators'
alert of a lock is not its to send (D10). **No session is revoked**: a disable removes a factor rather than replacing a credential. A disable
or a reset erased nobody, so a `credential-retired` tombstone on a `TotpFactor:` scope is left out of the reconciliation
(both conditions required); `CredentialRetiredDestroyReasonGateTest` pins the files that may write the label.
*Discarded:* evidence the reconciler accepts (`GDPR_SUBJECT_ERASED` would assert an erasure that did not happen; a new
evidence action would make the Shared reconciler read an Iam token and keep a row per disable for ever).

**D9 — A privileged lock is alerted to the other active administrators from the tick, and the obligation outlives the
lock (mfa-5; director under the owner's delegation, 2026-12-01).** Both locks count. *Sign-in lockout (CAP-7).* The
tenth failed attempt on an identity holding `ADMIN` counts the lockout (`privileged_lockout_seq`) in the row write the
lock already takes: no extra statement, no mail, privilege decided at the trip. An ordinal, not an instant (mfa-7):
an instant is stored to the second, so a lockout re-tripped inside the reported one's second read as reported. `AlertAdministratorsOfLockouts`, on its own
five-minute message of `identity_maintenance`, alerts every `ACTIVE` administrator but the locked one
(`AdministratorAddressBook`, which never reads `locked_until`) **at most once per locked identity per day**: it
discharges the lockout it read (`privileged_lockout_reported_seq`) and opens the window when it sent
(`privileged_lockout_alerted_at`), both behind a send that reached someone, so a lockout tripped in flight, or inside
the window, is held for the first tick after it; with no other administrator the alert is discharged. Each delivered
alert is recorded `ACCOUNT_LOCKOUT_ADMINISTRATORS_ALERTED` (`ordinary`), as the owner's notice is. *Second-step lock.*
Owner notice and alert stay **once per lock** (Db), each audience on its own record (D10), privilege read at delivery: a lock is lifted only by a recovery code
or a reset, so it cannot be amplified, and sharing the sign-in window would let a cheap sign-in lockout silence the
alert about a known password for a day. *Lifted before the tick.* An unlock, reset link, recovery secret or password
change leaves the lockout counted; a recovery code lifting an untold lock keeps it owed to the owner in
`lifted_lock_untold_at` until a notice reports it — one past-tense mail that stands for the refusals the code
cleared — while the administrators' alert lives in its own row (D10), which no lift, disable or reset reaches.
*Discarded:* filtering `locked_until` (whoever locks the others out would choose who hears); mail in the failing request
(timing oracle); one window for both locks; a second call in the owners' handler (a failed commit there closes the
shared EntityManager); dropping a lockout inside the window.

**D10 — The administrators' alerts of a second-step lock and of a reset are rows written by the act, and every mail
sweep is budgeted (mfa-7; the table, the lock's row written by the locking refusal and the per-send budget are the
owner's decisions of 2026-12-02, the rest director under the owner's delegation, 2026-12-02).** `identity_owed_administrator_alert` holds one state-oriented row per owed alert: `id`,
`user_id`, `kind` (`second-step-lock`, `factor-reset`), `created_at`, `attempts`, `next_attempt_at`, nothing more.
*Written by the act, in its unit.* The refusal that locks writes `second-step-lock` for every identity (the request
does the same work whatever the roles; privilege is read at delivery); the reset of an `ADMIN` writes `factor-reset`
in its transaction, so a refused reset owes nothing. The disable writes none: the lock's row already exists, and
deleting the factor never touches it. This gives each audience of a lock its own record — the factor's stamp is now
the owner's alone — and leaves no post-commit alert to lose. *Delivered by `DeliverOwedAdministratorAlerts`* on its
own message of `identity_maintenance`, earliest due first: reaching one administrator deletes the row and records
`SECOND_FACTOR_LOCK_ADMINISTRATORS_ALERTED` or `SECOND_FACTOR_RESET_ADMINISTRATORS_ALERTED` (`ordinary`, no
metadata; one per owed alert, so more of them than of `SECOND_FACTOR_LOCKED` / `SECOND_FACTOR_RESET` on a resource is
a duplicate); reaching nobody counts an attempt and puts the row off 5 minutes, doubling to 6 hours, never dropping
it; nobody to tell, an identity gone or a lock of a non-`ADMIN` deletes it unrecorded. A row whose delivery throws
is reported on `observability` by its exception's class and put off on the same backoff, so it falls behind the
others; only a row that cannot even be put off (the unit of work is gone) ends the tick. A row of a kind this release
does not know is skipped by `due()`, not hydrated. The identity erasure deletes the subject's rows and counts them
(`owedAdministratorAlertsDeleted`, `owed_administrator_alerts_deleted` on `GDPR_ERASURE_EXECUTED`);
`DbalOwedAdministratorAlertPersonReferences` reports any it missed. *Budget (owner, 2026-12-02).* Every send of the
four mail sweeps is checked against a 15-second wall-clock budget (`MailSweepBudget`); the first refusal ends the
sweep, a candidate cut short after reaching someone is discharged, one cut short before reaching anyone stays owed
(an owed row counts the attempt). The bound is four × 15 s plus one send's overrun per sweep, a send being an SMTP
conversation whose every operation `MAILER_SMTP_TIMEOUT` (3 s) bounds — not a bound on the conversation. *Order.* The
owner's lockout notice is owed only while the lock holds, so its candidates come lock-nearest-to-lapsing first; a
notice whose lock lapses before a budget reaches it is still lost under sustained mailer slowness (§7). The
administrators' lockout alert and the second-step notices stamp only on success and back off nothing, so they serve
their candidates in a fresh random order each tick and one hanging mailbox cannot starve the rest. *Discarded:*
columns on `identity_user` or the factor (the owner); the Messenger outbox (a person's id on a persisted transport);
a second stamp column per audience on the factor (a row cannot outlive its factor); a separate worker for the mail
sweeps (owner, 2026-12-02: a transport, a pairing and a replica pin more, for what a per-send budget bounds); a
budget read only before each candidate (one candidate's recipients × a send was unbounded); an attempt cap on owed
rows (the owner's "retried, never dropped"; the missing alarm on the oldest row's age is in §7); privilege recorded
at owe time (mfa-5 D-d reads it at delivery); a per-row claim (the replica pin is the accepted control).

## Consequences

Since mfa-2 an enabled factor is asked for on every path and its code is bounded by the persisted lock; since mfa-3 a
recovery code lifts the lock and the owner can disable the factor or reissue its codes; since mfa-4 another
administrator, or the command line for the last one, resets a factor whose owner holds neither the device nor a code;
since mfa-5 the other administrators hear of every locked administrator, a lifted lock included; since mfa-7 that
alert and a reset's are rows that no fault after the act can lose, and the mail sweeps are budgeted;
since mfa-6 the PWA asks for the code at sign-in, reset completion and recovery redemption, beside the password on every
re-proof (`GET /me` states `secondFactorEnabled`), offers the profile panel to enrol, see the recovery codes once and
disable, and the back-office reset on the user detail. Every story of the epic amends this record
rather than opening another.