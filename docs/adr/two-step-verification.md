# ADR — Optional two-step verification: where the second step sits, how it meets recovery, and how its secret is sealed and shredded

> **Status:** accepted (D1–D4 mfa-1, D5 mfa-2, D7–D8 and D6's codes mfa-3, D6's reset mfa-4, D9 mfa-5, D10 mfa-7) · **Date:** 2026-11-28, amended through 2026-12-29 · **Scope:** `api/src/Iam/Identity`, `api/config/packages/rate_limiter.yaml`, `api/.credential-proof-policy`, and every path that mints a session or re-proves a password.

## Context

Anyone holding an administrator's password owns the back-office. The owner chose an **optional** second factor, off by
default for everyone including `ADMIN`: TOTP first, with single-use recovery codes, behind a port so WebAuthn can follow
without touching login; no SMS, no "remember this device", no enforcement flag. It answers the MFA half of DW-42; the
lockout-DoS half stays accepted risk, since the email-keyed lockout fires on wrong passwords before any second factor
exists to help. Two facts of the tree shape the design. There is no partially-authenticated state:
`IS_AUTHENTICATED_FULLY` is the only level, and a session is minted in `LoginSuccessEvent`
(`SessionMintingSuccessListener`, priority -128) or through `ReauthenticateDevice` on five other paths. And
crypto-shredding leaves an eternal `dek_keystore` tombstone that `DbalSubjectErasureReconciler` anti-joins, with no date
bound, against a `GDPR_SUBJECT_ERASED` row whose `metadata.encryption_scope_id` names the same scope — the one
`audit_log` column no erasure rewrites.

## Decisions

**D1 — The factor sits behind a port with fixed parameters, implemented in house.** `Domain/TotpAlgorithm` draws the
secret, answers which time step a code matches and builds the `otpauth://` URI; `Rfc6238TotpAlgorithm` implements it
over `hash_hmac` (HMAC-SHA1, six digits, 30 s step, one step either side), tested with the RFC 6238 vectors. Use cases
learn only "this code matches step N", so a WebAuthn adapter fits beside it. Changing a parameter invalidates every
enrolled identity. *Discarded:* a TOTP library (supply-chain surface on the module guarding login, for forty lines
against published vectors).

**D2 — A state-oriented aggregate, one per identity, pending until a code confirms it, and only for a while.**
`TotpFactor` (`identity_totp_factor`, `user_id` and `scope_id` unique) holds the sealed secret, `enabled_at`,
`last_accepted_step` and, while pending, `enrolment_started_at` and `failed_confirm_attempts`. A pending row gates
nothing; only a code computed from the secret enables it, within 10 minutes and before its 5th wrong code, after which
it answers like no enrolment (409 `second-factor-not-enrolled`) until a new enrolment behind the password restarts it
(new secret, same scope, zeroed count). An enabled factor is never restarted (409 `second-factor-already-enabled`). A
code at or before the stored step is refused; when two steps of the window share a code the later is accepted. **No
domain event**: the audit trail records each transition after the identity's locking read, and an event would put a
person's id into `event_store` for no reader. **An activation is treated like a password change (owner, 2026-11-28):**
after the commit every session is revoked, the asking device signed back in and the owner mailed, best effort.
*Discarded:* columns on `identity_user` (read on every admission); event sourcing (the owner's call).

**D3 — Enabling re-proves the password; acts proven by the factor itself are a proof class of their own.** `POST
/me/second-factor/totp` is `credential-affecting`: the shared `CurrentPasswordProofThrottle` bucket, then the password
**before** the factor is read or locked, so a refused re-proof writes nothing. **The `code-proof` class (owner,
2026-11-28, built by mfa-3)** — the confirmation and the disable (D8) — spends a budget of its own (a
`SecondFactorProofBudget`; no two routes share one) before a use case verifying the proof through the factor port or
`VerifySecondStep`; a route also re-proving the password meets the `credential-affecting` rules too, and a WebAuthn
assertion joins by implementing the budget and its verifier. The confirmation needs no password (owner, option 1b): its
secret was issued behind that re-proof and shown only in its response, so a session can at most enable the **owner's**
authenticator; its wall is D2's cap (≤1.5×10⁻⁵ per enrolment), its `second_factor_confirm_per_identity` bucket only an
**attenuator** (`lock_factory: null`). Every route verifying a code against an ENABLED factor spends D5's one persisted
counter (owner, 2026-11-29). **Reopen** if any route lets a session start or restart an enrolment without the password.

**D4 — The secret is sealed under a random scope with identity-bound associated data, and every deletion of a factor row
destroys its key in the same transaction (random scope confirmed by the owner, 2026-11-28).** `TotpSecretVault` alone
seals and opens, under `EncryptionScopeId::of('TotpFactor', <scope id minted with the row>)` (lower-cased: keystore
scopes compare exactly) with associated data `identity_totp_factor.sealed_secret:<canonical user id>`, so a sealed value
copied onto another identity's row does not authenticate. The scope is random because the tombstone and its evidence
outlive the person, and a scope named by the person would keep their id in both for ever. `EraseIdentitySubject` deletes
the factor and tombstones its key (`DestroyReason::Erasure`) in its transaction, the scope reported as
`encryption_scope_id` on `GDPR_SUBJECT_ERASED`; `DbalTotpFactorPersonReferences` reports a `user_id` that outlived its
identity. Opening is a registered crypto-boundary read whose two outcomes both become the marker-less
`SecondFactorIntegrityFailure` (500), since no path leaves a row behind its destroyed key. *Residual
(`PRODUCTION_SECURITY_CHECKLIST.md` §7):* a dump taken before the erasure restores the factor with the identity row.

**D5 — The second step sits after the credential it follows and before anything is minted or spent, on every path; the
code travels in the same request, so nothing is pending (owner, 2026-11-29, after the architect).** One verifier,
`VerifySecondStep`, decides it everywhere, in a unit of work that COMMITS before the business operation's, locking the
identity's row and then the factor's. A missing identity, or on a session-opening flow one no longer `ACTIVE`, answers
like a refusal; no enabled factor answers "not required"; no code evaluates nothing; a code over 32 characters is
refused uncounted. A code spends `second_factor_code_per_identity` and is matched — also against a locked factor, whose
match is discarded — then accepted (step stored, count zeroed) or refused (counted, `SECOND_FACTOR_CODE_REFUSED`, the
tenth adding `SECOND_FACTOR_LOCKED`); the already-accepted step's code is refused uncounted,
`SECOND_FACTOR_CODE_REPLAYED` (owner). Committing first lets a refusal's count stand however the request ends; the cost:
an accepted code stays spent if the guarded operation is refused, and the identity row is locked twice (never nested).
*Paths.* `POST /login` with the right password and no `code` answers 401 `second-factor-required`, a refused code the
firewall's uniform 401; reset completion and recovery redemption prove `code?` after their link or secret and before the
KDF, the consumption and any session. `SecondStepLoginGate` (priority 64, ahead of the lockout clear, rotation and mint)
decides by passport, never by the body, and fails closed; `ReauthenticateDevice` refuses a `SecondStep` statement not
covering the identity. Every password re-proof asks the acting identity's code after the password, in
`ProveCurrentPassword` and through it `ProveActorPassword` (403 `invalid-second-factor-code`). The code step holds no
hasher, so a sign-in costs exactly one password verification. *The wall.* A hard lock at 10 consecutive refusals
(`failed_code_attempts`, `second_step_locked_at`), reset only by an accepted code — never by a password, a reset, a
redemption, an unlock, a deploy or time — so a locked factor refuses every app code until a recovery code (D7) or the
administrative reset (D6); the bound is worked in §7. *Notices (owner, 2026-11-29)* go from the maintenance tick, never
the request: to the owner once per lock, to the other active administrators too for an `ADMIN` (D9), and to the owner
when an accepted code cleared 3 or more refusals (§7). *Discarded:* a stored pending login (a new aggregate or anonymous
route, neither continuing a redemption); a refusal type the transaction manager commits through; an escalating lock or
auto-expiry; unlocking through the `ordinary` `backoffice_user_unlock`; a counter per route.

**D6 — Recovery never bypasses an enabled factor; losing the device is recovered by codes, by another administrator or
by the command line.** The recovery secret and the reset link may reach the second step, never past it; recovery codes
are D7. *The administrative reset (mfa-4; owner, 2026-11-30)* re-proves the CALLER's password and own code
(`ProveActorPassword`) before the id is read, refuses the caller's own factor (that is the disable without its code),
and in one transaction locks the identity, the factor and the sessions, deletes the row, retires the key (D8), **revokes
every session** (no credential changes, so nothing native would sign a session out behind a failed best-effort revoke)
and records `SECOND_FACTOR_RESET`. **A locked factor is reset only on an explicit confirmation**, decided under the
factor's lock after the proof, because ten wrong codes behind the right password mean the reset leaves the account to
that password; the owner's notice says so. The owner is mailed after the commit, best effort; an `ADMIN` target owes
every other active administrator of their organization an alert from the tick (D10), **the caller included** (a stolen session's real owner is
best placed to notice). The command line runs the same use case as `system` for the last administrator. Residuals in §7.
*Discarded:* reusing `users.unlock` (an `ordinary` route); a revoke after the commit.

**D7 — Recovery codes are digests on the factor row, keyed by the factor's own secret, presented as a code, and the one
code a locked factor still takes (owner, 2026-11-28; mfa-3).** Ten 60-bit codes are shown once (`no-store`) by the
activation and by `POST /me/second-factor/recovery-codes` (`credential-affecting`, password then an ACCEPTED code),
which replaces every earlier code and mails the owner after its commit. `recovery_code_digests` is an HMAC-SHA256 under
the factor's secret (`RecoveryCodeAlgorithm`): held only sealed, so a database copy cannot test a guess, destroying the
key shreds the digests and no deployment secret has to rotate; fast, because 60 bits are out of reach online behind the
budget and the lock, while a KDF would cost every second step. `VerifySecondStep` digests a recovery-shaped code instead
of matching it (the shape is the presenter's choice: no oracle) and spends it under the factor row's lock; a code not
held is refused and counted. Accepting one zeroes the count, lifts the lock (its notice stays owed, D9), records
`SECOND_FACTOR_RECOVERY_CODE_USED` and owes the owner a notice; it stays spent if the act that follows fails (D5).
*Discarded:* a table of code rows; a lock that also refuses recovery codes; a mail in the request.

**D8 — Disabling deletes the row and retires its key in one transaction, tells the owner what the row still owed, and
its tombstone is excluded from the subject-erasure reconciliation by reason and scope (mfa-3; the reset is the second
writer of the label).** `POST /me/second-factor/totp/disable` (`code-proof`) re-proves the password, then an app or
recovery code spending D5's counter (owner, Dc); under the identity and factor rows it reads what the row still owes
(codes used, refusals cleared, a lock not told), deletes the row, destroys the key as `CredentialRetired`, records
`SECOND_FACTOR_DISABLED` and after the commit mails the owner those facts (director, 2026-11-30); the administrators'
lock alert is not its to send (D10). **No session is revoked**: it removes a factor and replaces no credential. A
disable or reset erased nobody, so a `credential-retired` tombstone on a `TotpFactor:` scope (both conditions) is left
out of the reconciliation; `CredentialRetiredDestroyReasonGateTest` pins the files that may write the label.
*Discarded:* `GDPR_SUBJECT_ERASED` as evidence (it asserts an erasure that did not happen); a new evidence action (the
Shared reconciler would read an Iam token and keep a row per disable for ever).

**D9 — A privileged lock is alerted to the other active administrators from the tick, and the obligation outlives the
lock (mfa-5; director under the owner's delegation, 2026-12-01).** Both locks count. *Sign-in lockout (CAP-7).* The
tenth failed attempt counts the lockout (`lockout_seq`) in the row write the lock already takes
— no extra statement, no mail, privilege decided at the tick from the memberships; an ordinal, since an instant stored to the second would
miss a re-trip inside it. `AlertAdministratorsOfLockouts`, on its own five-minute `identity_maintenance`
message, writes one owed alert (D10) for each organization where the locked person is an active administrator, **after a
wait that doubles** (`LockoutAlertPace`): none before the first, then 1, 2, 4, 8 and 16 hours and a day from there on,
starting again after two days without an alert. In the same transaction it discharges the lockouts it read
(`lockout_reported_seq`) and starts the wait (`lockout_alerted_at`, `lockout_alert_run`), so one tripped in flight or
inside the wait is held for the next alert, which says how many it stands for and when the latest was: behind one decoy
the news of a real lockout is an hour late, not a day. The bound is five alerts in any 24 hours per locked person and
recipient, one a day under an attack that never stops. *Discarded:* one alert a day (the decoy hides the real one for
the day); a shorter fixed wait (an hour is 24 mails a day for ever); a number of alerts a day (spent in its first
minutes, it holds the next as long as the day did).
A lockout of anybody else is discharged with no mail. Privilege was read at the trip while roles were on the account;
they are the membership's since ([`tenancy-model.md`](./tenancy-model.md) D20), and an attempt has no organization to ask. *Second-step lock.* Owner notice and alert stay **once per lock** (Db), each
audience on its own record (D10), privilege read at delivery: only a recovery code or a reset lifts it, so it cannot be
amplified, and sharing the sign-in wait would let a cheap lockout hold back the alert about a known password. The
owner's notice reports a lock by its ordinal (`second_step_lock_seq`), since a stored instant cannot tell two locks in
one second apart.
*Lifted before the tick.* An unlock, reset link, recovery secret or password change leaves the lockout counted, for its
owner too: the sign-in notice is owed by the ordinal (`lockout_notified_seq`), not by the lock, and is worded in the past
tense when the lock is over. *Discarded:* that notice owed only while the lock holds (fifteen minutes of a slow mail
server lose it) and derived from `locked_until` (a lift, or the next failed attempt, clears it). A
recovery code lifting an untold lock keeps it owed to the owner (`lifted_lock_untold_at`) until one past-tense notice,
and the administrators' alert keeps its own row (D10), which no lift, disable or reset reaches. *Discarded:* the address
book filtering `locked_until` (whoever locks the others out would choose who hears); mail in the failing request (timing
oracle); a second call in the owners' handler (a failed commit there closes the shared EntityManager).

**D10 — The administrators' alerts of a second-step lock and of a reset are rows written by the act, and every mail
sweep is budgeted (mfa-7; the table, the lock's row written by the locking refusal and the per-send budget are the
owner's decisions of 2026-12-02, the rest director under the owner's delegation, 2026-12-02).**
`identity_owed_administrator_alert` holds one state-oriented row per owed alert (`id`, `user_id`, `kind` —
`sign-in-lock`, `second-step-lock` or `factor-reset` — `created_at`, `attempts`, `next_attempt_at`, `occurrences`, `last_occurred_at`, `overdue_reported_at`, and the `organization_id` it is told to, `NULL` until
it is worked out for an act that had none in context), written by the act in its unit: by
the locking refusal for every identity (same work whatever the roles; privilege is read at delivery), by the reset of an
`ADMIN` in its transaction (a refused reset owes nothing); the disable writes none and never touches the lock's row.
Each audience of a lock thus has its own record and no post-commit alert can be lost. `DeliverOwedAdministratorAlerts`,
on its own `identity_maintenance` message, serves the earliest due first: reaching one administrator deletes the row and
records `SECOND_FACTOR_LOCK_ADMINISTRATORS_ALERTED` or `SECOND_FACTOR_RESET_ADMINISTRATORS_ALERTED` (`ordinary`, no
metadata, one per owed alert); reaching nobody counts an attempt and backs off from 5 minutes, doubling to 6 hours,
never dropping it. *An operator hears when that goes on too long:* an hourly tick
(`ReportOverdueAdministratorAlertsHandler`) reads the alert owed for the longest and, from a day on, writes one `error`
line on `observability`, again only each time its age doubles (`overdue_reported_at`) — a line per tick would never end.
Nobody to tell, an identity gone or a non-`ADMIN` lock deletes it unrecorded. A throwing delivery is
backed off the same way (reported on `observability`); only a row that cannot be put off ends the tick. The identity
erasure deletes and counts the subject's rows; `DbalOwedAdministratorAlertPersonReferences` reports any it missed.
*Budget (owner, 2026-12-02).* Every send of the four mail sweeps is checked against a 15-second wall-clock budget
(`MailSweepBudget`): the first refusal ends the sweep, a candidate cut short after reaching someone is discharged, one
cut short before stays owed. The bound is four × 15 s plus one send's overrun per sweep (`MAILER_SMTP_TIMEOUT`, 3 s,
bounds each SMTP operation, not the conversation). *Order.* The owners' two notices and the
administrators' lockout alert stamp only on success, so they take a fresh random order each tick and one hanging mailbox
cannot starve the rest. Residuals in §7. *Discarded:* columns on
`identity_user` or the factor (the owner); the Messenger outbox (a person's id on a persisted transport); a separate
worker for the mail sweeps (owner, 2026-12-02: a transport, a pairing and a replica pin more, for what a per-send budget
bounds); a budget read only before each candidate (unbounded per candidate); an attempt cap (the owner's "retried, never
dropped"); privilege recorded at owe time (mfa-5 D-d); a per-row claim (the replica pin is the accepted control).

## Consequences

Current state (routes, PWA panels): [`architecture-api.md`](../architecture-api.md). Every story of the epic amends this
record rather than opening another.
