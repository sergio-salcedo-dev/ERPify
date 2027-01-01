# ADR — Identity & Invitation lifecycle: multi-tenant-ready identity, invitation-first onboarding, session registry

> **Status:** accepted — implemented (tenancy operation deliberately deferred, D2) · **Date:** 2026-07-06 · **Scope:** promotes the shipped `Backoffice/Identity` into a top-level `Iam/` context (`Identity` + `Invitation` + `Session`) and a new `Organization/` context (`Organization` + `Membership`); adds the four identity/auth state machines — identity lifecycle, invitation, authentication lockout, session — behind two transversal invariants (pre-identity indistinguishability, token opacity). Extends the auth/RBAC subsystem ([`auth-rbac-subsystem.md`](./auth-rbac-subsystem.md)) and the RBAC authorization model ([`rbac-authorization-model.md`](./rbac-authorization-model.md)) **without revoking either**: the `Role`/permission grammar is the authorization plane and stays orthogonal to this identity plane. Domain input: the UX run `ux-ERPify-2026-07-06` (four state machines + two invariants + the three-moments rule) and its adversarial security review, whose working artifacts landed with this ADR in PR #458 (commit `4ccb2f92`) and are kept by git.

## Context

The auth foundation shipped: a stateful session firewall, a framework-free `User` in `Iam/Identity`, and CLI-only user creation (`organization:administrator:create`). There is no public onboarding, no invitation, no email verification, no password recovery, no account lifecycle, no lockout state, and no server-side session registry — a user is either created by CLI or absent, and a session is a bare Symfony session with no revocation surface. The UX run reframed access as a first-class public surface and ratified a domain backbone of **four orthogonal state machines** (identity, invitation, authentication, session), **two transversal invariants** (pre-identity indistinguishability; total token opacity) and the **three-moments rule** (`credentials → identity → admission → session`, never `credentials → session`). Its security review hardened the invariants into concrete backend contracts (constant-time, token-in-URL hygiene, CSRF + session regeneration, revoke-all-on-reset, stateless walls). This ADR fixes the backend that realizes that model. It keeps the **identity plane** (who you are, whether you are admitted) separate from the **authorization plane** (what you may do — RBAC, sibling ADR) and from the **tenancy plane** (org self-signup, tenant switching, cross-tenant data scope), which is modelled as ready but not operated (D2).

## Decisions

### D1 — Promote the identity subsystem to a top-level `Iam/` context and a sibling `Organization/` context

`auth-rbac-subsystem.md` D2 set an explicit promotion trigger: move `User` out of `Backoffice/Identity` "when IAM capabilities emerge (password reset, login attempts, sessions, …)". They now emerge at once, so it fires. `Backoffice/Identity` → **`Iam/Identity`** (the `User` aggregate + identity lifecycle + lockout state); new sibling modules **`Iam/Invitation`** and **`Iam/Session`**; a separate top-level **`Organization/`** context owns **`Organization`** and **`Membership`**. Identity, tenancy, and authorization are three planes with different reasons to change; collapsing them is the smell. Each module keeps the ERPify per-aggregate isolation — no object graph crosses a module boundary; cross-module references are by id (`private string $userId`, `organizationId`), deptrac-registered per module.

*Discarded:* keeping the subsystem under `Backoffice/` — accretes an entire IAM subsystem under a business-area context (a naming lie) and only defers the promotion churn until Frontoffice client login forces a larger move. *Discarded:* one `Iam/` umbrella that also holds `Organization`+`Membership` — conflates tenancy with identity, so every future business context referencing an organization would couple to `Iam`.

**Sequencing note (coordinate with RBAC):** the RBAC slice packages its authorization core in `Backoffice/Identity/Infrastructure/Security` and its epic is already cut. Promotion moves that target — either this promotion lands first and RBAC targets `Iam/Identity/Infrastructure/Security`, or RBAC ships to `Backoffice/Identity` and the promotion moves both. The order is a cut-time decision the addendum flags.

### D2 — Multi-tenant-ready domain, tenancy operation deferred to its own ADR

The domain is born knowing tenancy: every aggregate carries an `organizationId` (an id, never a typed relation), and `Membership(userId, organizationId, roles)` is the authoritative user↔organization link — so a user is never "global" and roles are always org-scoped. An installation holds several organizations, created by CLI, a person may belong to several, change from one to another and leave one ([`tenancy-model.md`](tenancy-model.md) D21 to D23). Deferred to that ADR: public org self-signup, the end of an organization, and **enforcement** of cross-tenant row-level scope — the RBAC `subject:` gate stays unevaluated (consistent with `rbac-authorization-model.md` D9). Building strictly single-tenant and migrating later is disproportionately painful (ownership, URLs, invitations, audit, RBAC, APIs); baking the id-level seam now is near-free and forward-compatible.

*Discarded:* strictly single-tenant with no organization concept — the later single→multi migration is the exact pain this avoids. *Discarded:* full multi-tenant operation now — out of scope; self-signup is a deferred extension point, and modelling readiness ≠ operating tenancy.

> **Superseded in part** — 2026-08-19, [#549](https://github.com/sergio-salcedo-dev/ERPify/issues/549): `Membership(userId, organizationId)` carries no roles; `identity_user.roles` is the single role authority, so nothing can disagree with it across the context boundary no constraint spans. The org-scoping seam is untouched — a user has one membership in each organization they belong to ([`tenancy-model.md`](./tenancy-model.md) D21), and none once their invitation is revoked unaccepted (D15). Only the identity plane carries an `organizationId` (`membership`, `iam_invitation`, `iam_session`); the business aggregates (`bank`, `bank_account`, `image`) carry none yet, and scoping them is the tenancy ADR's. Genuinely org-scoped authority (D2 of [`authorization-model-boundaries.md`](./authorization-model-boundaries.md)) reopens the question deliberately, and needs a column `membership` does not have.

> **Continued in** [`tenancy-model.md`](./tenancy-model.md) — 2026-12-28: the dedicated tenancy ADR this decision defers to. It answers several organizations per installation, several memberships per person, roles per membership, removal of a member while their identity survives, and row-level enforcement; public self-signup stays out. "One organization per installation" and the deferred switch above are what this decision found and no longer hold: a person may belong to several and change between them (D21 there). The roles are the membership's again, which takes back the note of #549 above (D4 there).

> **Superseded in part** — 2026-12-29: `Membership` carries `roles` and `status` again, and `identity_user.roles` is gone. The membership is the one role authority, so the argument of #549 (two copies that can disagree) does not return with it. The business aggregates carry an `organizationId` too, all of them, which that note said they did not. The sentence "a user is never global and roles are always org-scoped" is now what the schema says. [`tenancy-model.md`](./tenancy-model.md) D4.

### D3 — Two parallel state machines force `User` to be born `INVITED`

The identity machine (`INVITED → ACTIVE`, then `ACTIVE → SUSPENDED` or `ACTIVE → DEACTIVATED`, plus the terminal `INVITED → REVOKED`; no `PENDING` — `SUSPENDED` is the reversible wall by intent, but no transition back to `ACTIVE` is implemented yet) and the invitation machine (`CREATED → SENT → …`) are **live simultaneously** (the accept surface projects `Invitation=SENT ∧ Identity=INVITED`). For both to hold state at once — and for roles to be assigned before acceptance (a user is never active without already belonging to the org) — the `User` and its `Membership` must exist in `INVITED` before the token is accepted. Consequences: `User.status` is an enum with those cases — `REVOKED` was added later, when invitation revocation gained a console surface: withdrawing the delivery record has to withdraw the identity it provisioned, or the register keeps a person at `INVITED`, carrying the roles that were being granted, for as long as the installation lives. It is deliberately distinct from `DEACTIVATED` (a withdrawn invitation is not a retired member) and deliberately a state rather than a deletion (the invitation already put that person's id in the reproducible log, so removing the row would strand references whose erasure has a declared owner); `HashedPassword` is **nullable until `ACTIVE`** (`INVITED` = identity + membership provisioned, credential not yet set); assigned roles live on `Membership`, leaving `Invitation` a pure token/delivery aggregate.

*Discarded:* creating the `User` only on acceptance (always-complete User) — cannot hold the pre-assigned membership/roles the model requires, nor the two machines in parallel.

> **Superseded in part** — 2026-08-19, [#549](https://github.com/sergio-salcedo-dev/ERPify/issues/549): the roles pre-assigned to an `INVITED` identity live on that identity, not on its `Membership`. The rest of D3 stands — both machines still require `User` and `Membership` to exist before acceptance.

> **Superseded in part** — 2026-12-29: the identity machine is `INVITED → ACTIVE → DEACTIVATED`, plus `INVITED → REVOKED`. `SUSPENDED` left it: a suspension is one organization's decision about one member, so it is a status of the `Membership` (`ACTIVE ⇄ SUSPENDED`, and the way back exists), while `DEACTIVATED` stays the end of the account. The roles pre-assigned to an invited person live on their membership, as this decision first said.
>
> **Superseded in part** — 2026-12-30: `DEACTIVATED` left it too, see D3a.
>
> **Superseded** — 2026-12-29: **a person exists here from the moment they accept.** The `User` and its `Membership` are no longer created before it: the invitation carries the address and the roles, so nothing has to exist to hold them, and accepting creates both. What this decision discarded is what is built, and its two reasons are gone: the roles have a place before acceptance, and the two machines no longer run in parallel. `INVITED` and `REVOKED` stay in the enum for the identities earlier versions left, which hold no membership and which nobody sees; accepting an invitation to one of those addresses puts that identity in service. *Discarded:* going on creating the identity at the invitation — it is one person's row that several organizations would share before the person had said anything to any of them, and the difference between an address that has one and an address that does not is what [`tenancy-model.md`](./tenancy-model.md) D17 has to hide.

### D3a — No organization retires an account

An account belongs to a person, who may work for several organizations, now or later. An organization's administrator
could set `DEACTIVATED` on somebody who worked for that organization alone, and with it take from them every other one
that invited them afterwards: the link of the second organization answered that it was not valid, to the person and to
nobody else. So the state is gone (owner, 2026-12-29: an organization decides about its own; director under that
decision, 2026-12-30: how). An organization has two acts over somebody: it **suspends** its membership, which ends their
sessions there and can be lifted, or it **removes** the person from itself. Erasing an account stays what the law asks
for, and unlocking or resetting a second factor what its holder needs; none of the three takes the account from its
person for good while it exists.

- The identity machine is `INVITED → ACTIVE`, plus `INVITED → REVOKED`. A person's account is in service from the first
  credential until it is erased, so `User::ensureActive()` is a floor and not a wall anybody is expected to meet: 409
  `invalid-identity-transition`, with no type of its own.
- Whoever was retired before is suspended in the organization that had them and their account is in service again. That
  is what the act meant there, and an administrator can lift it; left retired, no screen could bring them back. A CHECK on
  the column refuses the value, so the previous image gets an error instead of writing what this one cannot read.
- The events and the rows of the trail that say who was retired are still read, with their names.

*Discarded:* keeping the act for the operator's console — nobody asked for it, and suspension or erasure answers what it
would be used for; keeping it while the person has no other organization, which was the defect, since the next organization
comes later; migrating to `ACTIVE` with the membership untouched, which lets in somebody shut out on purpose; removing the
membership in the migration, which loses the roles and the history of who worked there.

### D4 — Admission is a `UserChecker` that makes the three-moments rule mechanical

The rule `credentials → identity → admission → session` (never `credentials → session`) is realized by Symfony's `UserCheckerInterface` plus one `CheckPassportEvent` listener. **Every admission refusal runs BEFORE the password is verified**: `checkPreAuth` refuses an identity that is not `ACTIVE`, `SuspendedMemberLoginRefusalListener` somebody no organization lets work, and `LockedIdentityLoginRefusalListener` (priority 128, between `UserCheckerListener` at 256 and `CheckCredentialsListener` at 0) refuses a lockout in force (D7). Each pays the pre-identity timing floor and raises a plain account-status exception, which `expose_security_errors: None` re-wraps into `BadCredentialsException` — so every refusal is the uniform 401 of D10. `checkPostAuth` admits whatever reached it. No session, cookie or resumable token exists unless admission passes.

Refusing after verification — the first form of this decision — makes the walls an **oracle on the password**: a correct password answers 403, a wrong one 401, so a lock or a suspension stops nothing — the lock counts no failure while it stands, and a suspension stops no attempt — and the one differing answer confirms the guess. Refusing before verification costs the login its post-identity specificity, which is the trade D12 records.

The lock is refused in a listener rather than in `checkPreAuth` because `Security::login()` runs `checkPreAuth` too: the device re-authentications after a reset, a change of password and a recovery-secret redemption all sign in through it, and the redemption signs in **before** it clears the lock it exists to lift. The listener acts only on a passport carrying unresolved `PasswordCredentials`, which those flows do not.

One refusal still lands after verification, by construction: a suspension that commits between the password check and the session mint is graded by the session stage as `account-suspended` (403). That window is a race on an administrator's write, not a property an anonymous caller can drive, and closing it would mean reading the status under lock before verifying — the mint already does that read, which is why the race grades rather than leaks a session.

*Discarded:* minting the session then checking status — violates the three-moments rule and leaks a partial-auth artifact. *Discarded:* the post-verification walls this decision first specified — the oracle above.

> **Superseded in part** — 2026-12-29: a suspension is no longer an account status, so `checkPreAuth` does not refuse it. `SuspendedMemberLoginRefusalListener` does, beside the lockout's and for the same reason: it reads the person's memberships before the password is verified, and refuses when no organization lets them work. The rule of this decision, that no refusal follows a verified password, is unchanged. *Discarded:* leaving the refusal to the mint, which knows the organization already and costs no second read — the right password would then answer differently, first in the body (403) and, with the body made uniform, in the `Set-Cookie` of the session the login had started.

### D5 — `Invitation` aggregate; acceptance mints identity + first session under CSRF + session regeneration

`Iam/Invitation` owns `Invitation` (`organizationId`, `invitedUserId`, `tokenHash`, `expiresAt`, `status: CREATED→SENT→ACCEPTED|REVOKED|EXPIRED`). The raw token never persists — only its hash (D6). Acceptance is a **net-new POST outside the login firewall** that validates the token, flips `User INVITED→ACTIVE`, sets the password, marks `Invitation ACCEPTED`, **regenerates the session id** (anti-fixation on the privilege jump), and mints the first `Session`. As an unauthenticated state-changing POST that mints a session, it carries a same-origin `Origin` check (the `LoginOriginListener` pattern) **and** a CSRF token — it is the first consumer that wires the stateless double-submit token the sibling ADR left `wire-on-consumer`. Resend invalidates the prior token and issues a new one (in place, on the same row); revoke → `REVOKED`, in one transaction with the identity's own `INVITED → REVOKED` and the removal of its membership (D15), so a pulled invitation cannot leave a live-looking member behind. A TTL lapse changes no status: the token is refused by its date, and `EXPIRED` is a state of the aggregate that nothing writes yet.

*Discarded:* carrying roles on the `Invitation` — roles belong to `Membership` (D3); the invitation is delivery only.

> **Superseded in part** — 2026-08-19, [#549](https://github.com/sergio-salcedo-dev/ERPify/issues/549): the alternative stands, its reason does not. Roles are not on `Membership` either; the invitation is delivery only because the identity it provisions carries them.

> **Superseded in part** — 2026-12-29: they are on `Membership` (D2 above), so the reason first given here holds: the invitation is delivery only because the membership it provisions carries the roles.

> **Superseded in part** — 2026-12-29: **the invitation is not delivery only: it states whom it is for and what it offers.** It holds the `address` and the `roles` while it is pending and drops both when it ends, whichever way. `invitedUserId` is the id the register shows for it, minted for it alone; whoever accepts replaces it with theirs, which is another one also for somebody new.
>
> The address is stored in clear. It is compared on each invitation, on each acceptance and on each erasure, which encryption would prevent, and `identity_user.email` is in clear beside it. What bounds it is how long it stays. One is pending for each address in each organization, by a unique index: inviting again is refused until it is accepted or withdrawn. One organization may invite an address five times a day (`InvitationCreateThrottle`, 429), because withdrawing and inviting again would go round the limit on sending again.
>
> Accepting asks for one of two things, and which one depends on the address and never on what was sent. A person with no account sets a password. A person with one proves it, with the password it has and the second factor when it has one, and nothing of the account is written. A new password sent for an address that has an account answers 409 `invitation-for-existing-account`, to somebody who holds the link that only that mailbox received. The proof has a budget of its own for each account (`InvitationAccountProofThrottle`). *Discarded:* the budget its owner spends, which a link in other hands could drain in every organization.
>
> `EXPIRED` has a writer: 30 days after its link lapsed a pending invitation ends by itself (`EndExpiredInvitations`, daily), so the address of somebody who never answered does not stay. The window is the administrators', who can send it again meanwhile. It is a sweep over every organization in one statement, so it publishes no event.
>
> *Discarded:* signing in first and accepting afterwards — the link would have to survive a sign-in and the choice of an organization, and the page would hold a credential in the browser meanwhile. *Discarded:* a route that answers the name of the organization to whoever holds a link, so that the page could show it: it would be one more public reader of a token, and the mail that carries the link says it. *Discarded:* accepting without the account's credentials — whoever reads one mail of the person would enter as them.

### D6 — A shared `SingleUseToken` building block in `Shared/Token`

Invitation acceptance and password reset need the identical mechanism: a high-entropy, single-use, TTL-bound, hashed-at-rest, constant-time-verified opaque token. Both consume one **`Shared/Token`** capability (`Domain/SingleUseToken` value + `Infrastructure/` CSPRNG generator + hasher) rather than two hand-rolled verifiers. This is security-critical code where a subtle divergence (a non-constant-time compare, a mis-applied TTL) is a vulnerability, so the "must not diverge" argument overrides the plain Rule-of-Three that would wait for a third consumer. `Shared/` is the placement because two modules (`Iam/Invitation`, `Iam/Identity`) consume it and cross-module code lives in `Shared/` — mirroring `Shared/Uuid`, `Shared/Clock`.

*Discarded:* two independent token verifiers extracted only at a third use — the divergence risk in security code is the cost the Rule-of-Three does not price.

### D7 — Authentication lockout is a persisted domain `LockedUntil`, complementary to the existing rate-limiter

`login_throttling` (Symfony's per-IP+email cache-backed rate-limiter) already defends against spray; it stays. It spends its budget on `LoginFailureEvent`, which the authenticator dispatches only after the failure handler returns, so the handler returns and the uniform 401 is thrown by the event's last listener (`UniformLoginFailureListener`): a handler that throws silences the throttle while leaving it declared (`LoginThrottleSpendFunctionalTest`). The authentication machine's `LockedUntil(T)` is a **different, complementary** concept: an **observable, persisted** account lock on the identity, set after N failed attempts for a resolved identity, enforced **before the password is verified, on interactive password login only** (D4), answered with the uniform pre-identity 401, and **cleared by a successful reset** (D-b), a recovery-secret redemption, a change of password from a live session, an administrator's unlock, or TTL (the first successful login after it lapses resets the counter). The ephemeral throttler cannot carry observable account state nor be "cleared by reset"; the two are orthogonal and both required.

A locked login is refused without verifying, so it neither counts a failure nor extends the lock: the lock runs its fixed `LOCK_DURATION` from the attempt that set it, and an attacker can re-arm it only once it has lapsed. The owner learns of it through D14, not through the login response.

*Discarded:* collapsing to the throttler alone — it is not persistible, observable, nor reset-clearable. *Discarded:* counting or extending the lock on a locked attempt — it lets anyone holding an address keep an account shut indefinitely, for no gain the fixed window does not already buy.

### D8 — Server-side `Session` registry with a fail-closed admission gate; native storage, logical revocation

`Iam/Session` owns a framework-free `Session` aggregate (`id` UUID v7, `userId`, `organizationId`, `createdAt`, device label, ip, `status: Active|Revoked`, and an absolute non-null `expiresAt`) as the **single source of truth** of the session lifecycle. Symfony keeps its **native session storage**; the domain never learns the framework session id — Infrastructure stores the domain `SessionId` in the Symfony session bag (`iamSessionId`, an adapter detail, never part of the domain contract) and the per-request **Session Admission Gate** reads it back, loading the record and forcing logout unless `status=Active` **and** the session has not passed its `expiresAt`. The gate is **fail-closed and part of the auth TCB**: every authenticated request traverses it; if it cannot decide (store unavailable), the request does not proceed (D12). Logical revocation (marking `Revoked`) suffices precisely because the gate is the trust boundary — a revoked session is inert on its next request; physical payload deletion is left to the handler's GC. That GC is the framework's, over the native session payload — it never reaches the registry table, whose rows are bounded instead by an age-based retention sweep (`iam:session:prune`, plus a daily tick) that deletes and writes no state. Two enforcement paths: credential-change de-authentication rides the firewall's `refreshUser`/`hasUserChanged` (the `Session` record is updated in step, for "my sessions" / audit coherence — complementary, not redundant); administrative revocation ("log out this device / all others", suspend, remove) uses the registry + gate, and the comparison of the first path includes the lifecycle status, so a copy of an identity no longer `ACTIVE` is never admitted. The comparison behind the first path is **ours, not Symfony's default**: `SecurityUser` implements `EquatableInterface`, whose sole consumer in the security stack is that hook, because the default reads the credential straight off the copy deserialised from the session — a copy that reaches the comparison through no user provider, so a stored hash `HashedPassword` refuses escapes from inside the firewall as a marker-less 500 on every request the cookie is sent with, where the provider's fail-closed guards only the row it loads. Owning it means owning what it guarantees, so each clause it compares is pinned by its own failing test: the credential (on which both replacement flows rest when they swallow a failed revoke), the role set (so a revocation bites on the next request, compared order-insensitively since column order is not a fact about the identity), the lifecycle status (so a session never outlives an identity's being in service), and an unreadable credential, which is equal to nothing and takes the token with it. Reset revokes **all** sessions; an authenticated "my account" change revokes **all but the current**.

*Discarded:* unifying the aggregate with the storage backend (a custom `SessionHandler` over the table) — SRP: it fuses framework session mechanics (serialization, GC, locking) with a domain aggregate, concerns that change for different reasons. *Discarded:* `PdoSessionHandler`/Redis now — YAGNI on a single node; the domain is unchanged if a shared store is later needed, which is itself an explicit re-decision (below). *Discarded:* no registry (native sessions only) — cannot enumerate, distinguish "current", or revoke. *Discarded (II-7):* a persisted `Expired` status — expiry is a **temporal predicate** (`expiresAt <= now`) that the gate and the "my sessions" projection both apply, so persisted `status` carries only the actor-driven lifecycle (`Active→Revoked`); materializing `Expired` would need a writer (a write on the read path, or a scheduled sweeper) for a state redundant with `expiresAt`. Reintroduce `Expired` only if a real transition ever materializes it — the retention sweep is not that writer, since it removes rows rather than transitioning them. *Discarded:* a policy-free port (`findById` in place of `findActiveById`, every caller applying `Session::isActive()` itself) — the **port method name is what makes the predicate impossible to omit**. A bare lookup demotes a TCB rule from enforced-by-construction to enforced-by-convention at every call site, where a future consumer that forgets it earns a silent authentication bypass that compiles and passes PHPStan, deptrac and the suite; and caducity is exactly the axis the aggregate does not guard (`revoke()` guards `status`, never expiry). `Iam/Invitation`'s pure `findById` is no counter-example: its accept flow is safe **by design**, not by luck — the emailed token is a selector-verifier, so a caller necessarily holds a secret and the only thing to do with one is `Invitation::verify()`, and that flow reaches the row through a separate `findByIdForUpdate()`. Neither lever exists here: a `SessionId` arrives from a cookie carrying no secret, and there is no second read method to carry the obligation. `findActiveById` is then the cheapest must-use encoding available — it obliges the caller to resolve admissibility without inventing a type to carry it.

**Forward-path clause:** stable for single-node deployments. If the operating model evolves to shared session storage (multi-node, blue/green, autoscaling), a **new ADR** reopens the `PdoSessionHandler`-plus-registry vs unified-handler trade-off — not an automatic drift to `PdoSessionHandler`.

### D9 — Password reset is uniform, revokes all sessions, and clears the lock

Forgot-password responds **uniformly for every identity state** (same status, same observable work, whether or not the account exists) and issues a `SingleUseToken` (D6). A successful reset sets the new password, **revokes all sessions** (not "the others" — reset follows credential compromise and starts from no current session, so a literal "all but current" could spare the attacker), **clears `LockedUntil`** (D-b, recovery bridges the lock), and if the identity is non-`ACTIVE` lands on the post-identity wall (D-c) granting nothing.

### D10 — Invariant 1 (pre-identity indistinguishability) is a timing + status + shape contract

Indistinguishability is not copy parity. Login walks the **same path** whether or not the account exists — always hashing a dummy password (the existing timing-equalised `UserProvider`, elevated to contract) — so latency does not leak. HTTP **status and response shape are uniform** across every refusal a password login can meet — {non-existent, wrong password, non-eligible identity (`INVITED`), withdrawn identity (`REVOKED`), `SUSPENDED`, lockout in force} — and the last four are refused before verification (D4), so the answer is the same whether or not the password was right. Forgot-password uses an **invariant status** and does **identical in-band work on every branch** regardless of account existence or state — the budget claim, the same timing floor and one request attribute — then answers 202. The reset itself (a `FOR UPDATE` supersede transaction, the token insert and the synchronous mail send for an `ACTIVE` identity) runs on `kernel.terminate`, after the response is on the wire (`PasswordResetRequestListener`), so no branch's work shows in its latency. The plaintext token is minted and mailed inside that one process: nothing is dispatched to Messenger and `SendEmailMessage` stays unrouted, so it never reaches a persisted transport. Accepted residuals: a request killed before its terminate phase loses the reset (the requester re-asks, as after a refused mail), and a worker busy in terminate is slower to take the next request — an effect on the server, not on the response being measured, though a requester who times a second request queued behind a saturated worker pool could infer load, so worker capacity and a bounded mail timeout bound that channel. The rate-limiter must not break neutrality: a throttled response stays within the uniform pre-identity failure shape rather than surfacing a distinguishable "too many attempts". It pays the same floor as every other branch, and its bucket is keyed by the address as typed and the IP, the same whether or not an identity carries the address, so the latency reports the caller's own spending and nothing about the account.

### D11 — Invariant 2 (token opacity) is URL-hygiene plus one opaque message

The token is high-entropy, single-use, TTL-bound, hashed at rest (D6). The ratified `?token=` URL is kept but hardened: token screens send **`Referrer-Policy: no-referrer`** (overriding the global `strict-origin-when-cross-origin`) so the token does not ride the `Referer` to same-origin subrequests; the client **strips the token from the URL** after reading it (`history.replaceState`); the token is **redacted in access logs** (infra handoff). Every token death (used / revoked / expired / already-accepted / non-existent) collapses to a single opaque message — never the reason — and the accept screen never reveals the invitee email.

### D12 — Error contract: specificity graded by the trust level reached, and a password alone reaches none on login

Error specificity is a function of the trust level attained, not of the error kind: **pre-identity, everything is indistinguishable; post-identity, a response may be specific when it aids resolution without materially widening the attack surface.** The decision turns on what counts as identity: treating a correct password as proof makes every specific login wall an oracle on the password (D4). **On login, a password proves nothing a refusal may then reveal**: identity is proven only by a second factor the attacker does not already hold — control of the mailbox (a valid reset or invitation token) or possession of a recovery secret. Mapping, all through the RFC 9457 pipeline (never a hand-rolled body):

- **Pre-identity (login):** `unauthenticated` (401, uniform for non-existent / wrong password / `INVITED` / `REVOKED` / `SUSPENDED` / locked) and `invalid-token` (a single opaque marker for every token death). The login form's single message therefore names every exit — check the email, use a recovery secret, contact the administrator — because it cannot say which one applies.
- **Post-identity (reset, invitation accept, recovery-secret redemption):** `account-suspended` (403, specific), reached only by a presenter holding a valid token or secret, who could learn the same by redeeming it. There is no `account-locked` type: a lock is lifted by the very flows that prove identity, so there is nothing post-identity to say about it.
- **Session stage:** the race in D4 — a status write landing between verification and mint — still answers `account-suspended`.
- **Infrastructure:** when the admission gate cannot decide (store down/timeout), a distinct **operational** type (503-family) — never reusing an identity type, so an availability failure never projects as an identity outcome.

The cost is real and accepted: a suspended member typing the right password sees the same message as a stranger, and learns why only from their administrator or by redeeming a recovery secret they saved — not from the reset flow, which mints no token for a non-`ACTIVE` identity, so only a link issued before the status changed reaches the wall. *Discarded:* keeping the 403 walls after verification — the oracle. *Discarded:* answering 403 without verifying — it names the status of any account to anyone holding its address. *Discarded:* verifying and then always answering 401 — it spends the KDF on every attempt against a walled account and still needs the timing floor, for no difference on the wire.

> **Superseded in part** — 2026-12-29: a suspended person's account is `ACTIVE`, so two sentences above change for them. The reset flow mints them a token and mails the link, and the reset succeeds without opening a session (the password is theirs, not the organization's), and answers 200 with `reason: access-suspended` where a 204 would mean signed in, since the uniform 401 of the next sign-in would explain nothing; so does the accept or the change that a suspension overtakes. Their attempts count towards the lockout, the right password like a wrong one. The mapping stands: the uniform 401 at login, the specific 403 for a recovery secret.

> **Superseded in part** — 2026-12-30: **an account of no organization meets the same wall at the sign-in** (D10). It reached the mint, so the right password answered 500 and a wrong one 401. `SuspendedMemberLoginRefusalListener` refuses it before the password is read, and writes the gap in the log without the address. The 500 is left to whoever proved the account by a link or a recovery secret. A forgotten password still mails them a link: the request answers the same 202 as for an address with no account and does its work after the answer, and an invitation sent to an address with an account asks for the password that account has, so without the link nobody who forgot it could join the organization that invites them. *Discarded:* mailing nothing, as for an address with no account.

Adding the `invalid-token` marker and the account-status types updates [`../api-error-contract.md`](../api-error-contract.md) (NFR26).

### D13 — One acquisition order over the identity plane's three write tables, and the erasure is the member that conforms

> **Extended** — 2026-12-29: an act that can leave an organization without an administrator also locks the organization's
> row, between the invitation and the identity, and the membership comes after both ([`tenancy-model.md`](./tenancy-model.md) D20).

Five write paths lock more than one of `iam_invitation`, `identity_user` and `identity_password_reset_token`
inside one transaction, and two pairs disagreed — an ABBA in each, surfacing as `40P01` and a 503 with nothing
in the code to explain it. The order is fixed at **`iam_invitation` → `identity_user` →
`identity_password_reset_token`**, and what fixes it is not a probability estimate about which race is likelier
but which path **cannot move**, which is a different reason per pair. `AcceptInvitation` arrives holding a
token and learns which identity the invitation concerns only from the row it has already locked — zero degrees
of freedom, so it pins the first pair and `RevokeInvitation` follows it. In the second pair every participant
knows both ids up front, so freedom selects nobody; what pins the reset paths is their own correctness — the
user row lock **is** the forgot path's supersede mutex (taken after the delete+insert, two concurrent requests
leave both tokens live) and the status re-read under it is what walls a completion an administrator has just
suspended. `FulfilIdentityErasure` is pinned by neither: it holds the subject's id before its transaction
opens. It therefore conforms to both, and never defines. *Discarded:* keeping the erasure's order and demanding
the other four yield — three of them cannot, and the fourth has no reason to. *Discarded:* a declared total
order over all seven resources the erasure touches — only two pairs close a cycle, and nothing can enforce a
total order (neither deptrac nor PHPStan sees statement order), so declaring one would be unfalsifiable.

The purge that leads still follows the administrator refusal — the **unlocked** one. In front of it, a
transaction about to abort would take write locks on `iam_invitation`, and the contention would fall on the
very pair the order exists to keep apart. The rollback hides the damage; the waiting does not.

**A second, locking refusal was added behind the purge (#655), and it is a deliberate narrowing of that
property rather than an abandonment of it.** The unlocked reading decides nothing: it takes no lock, so a
concurrent grant commits between it and the `DELETE` it guards and an administrator is erased having never
been demoted — with no `USER_ROLES_CHANGED` ahead of it in the trail, which is the entire reason the refusal
exists. Deciding requires holding at commit; holding requires locking the subject's `identity_user` row; and
that row cannot be acquired before `iam_invitation` without inverting the order the accept path is unable to
reverse. So the deciding guard goes behind the purge, and a doomed transaction takes invitation write locks
**only in the race case** — the ordinary refusal, where the subject was already an administrator when the
request arrived, is still served by the unlocked reading in front and still costs nothing. Keeping both is
what buys that, and both are pinned: deleting the locked one reds
`AdministratorErasureRaceFunctionalTest`, deleting the unlocked one reds `FulfilIdentityErasureTest`.

*Enforcement, because nothing in the pre-existing suite went red in either direction:* `ErasureLockOrderTest`
asserts the acquisition **sequence** over the use cases (a call-count assertion cannot see an order), and
`ErasureLockOrderFunctionalTest` measures it against the real adapters — a second connection asking, with
`FOR UPDATE NOWAIT`, what the transaction holds at each acquisition instant. Two instruments because neither
implies the other: an adapter that stopped locking leaves the first green, a reordering leaves a per-adapter
lock test green.

*Within `iam_invitation` the same reasoning applies to the two statements that lock a set rather than a row,
and they reach one direction by different routes:* `findSentByInvitedUserForUpdate` carries `ORDER BY id`,
while `deleteAllForInvitedUser` — a bulk `DELETE`, which admits no ordering — takes its rows through an ordered
locking read first. Without that read a revocation and an erasure of one invitee could walk shared rows in
opposite directions; the cost is one round trip on an operation that runs once per person. The lock read is
unfiltered by status because the delete is, and locking a narrower set than the one being deleted would hand
the difference back to the plan.

*What none of this proves:* **no `40P01` is ever observed.** The image carries neither `pcntl` nor the
procedural `pgsql` extension, so two transactions cannot be made to run *concurrently* inside a test process,
and every ordering claim here rests on acquisition instants and statement order instead.

That is a bound on concurrency, not on two-transaction tests, and the distinction became load-bearing with
#655: a contender only has to be *blocked* when the first transaction holds a lock, so where it holds none the
interleaving is deterministic on two connections in one process, and where it does hold one the contender's
`lock_timeout` turns "blocked" into an assertable outcome.
`AdministratorErasureRaceFunctionalTest` drives both. What stays out of reach is a genuine deadlock, which
needs each side to hold and wait at once.

> **Extended** — 2026-12-29: **the address goes before all of them.** Inviting, accepting and erasing each hold an advisory lock on the address first, because the address is what the three have in common and there may be no row to lock. The order is the address, `iam_invitation`, `identity_user`, `membership`. An erasure that arrives second finds the person the acceptance created; one that arrives first ends the invitation, and the link answers `invalid-token`. The acceptance reads which account the address has before the lock, to know what to ask for, and again under it: an account that appeared or went meanwhile is refused and nothing is written.

### D14 — Lockout observability is detective-only, and its delivery channel is why it may carry nothing exercisable

D7's lock is observable in principle and was observed by nobody: `UserLocked` reached `event_store` and had no
consumer, so an administrator whose account is driven into the lock by anyone who knows their address learned
about it by failing to sign in. Two projections close that, and **both only report**: a `security` row in
`audit_log` per committed lockout, and a notice to the account owner.

**Neither adds an edge to the recovery graph, and that is derived rather than asserted.** The notice is
delivered by email — the same namespace an attacker consumes to trip the lock in the first place — so by D1 of
[`administrative-recovery-channel.md`](./administrative-recovery-channel.md) it may carry no token, selector,
unlock link or recovery-channel identifier. It states the fact and the order to recover in (*evict first,
rotate after*). The recovery graph therefore still has exactly the two edges #602 counted; what changes is that
the subject is told, not what they can do about it.

**The notice is emitted by a scheduler tick, never by the failing request**, and that placement is the security
property rather than a performance one. On the request, the tenth attempt against a resolved identity would
cost an SMTP round trip while an unknown address returned immediately — a timing oracle against D10. Off the
request the channel is closed by construction, not by a latency property a later listener could erode.

**The audit row is written post-commit and best-effort.** `event_store` already holds the durable `UserLocked`
in the lock's own transaction, so the row is a projection of a fact that survives without it; writing it inside
that transaction would let a failed `INSERT` roll back the brute-force defence, and silently, since PostgreSQL
answers `COMMIT` on an aborted transaction with a `ROLLBACK` tag. The consequences are accepted and named: the
projection is eventual, and concurrent threshold crossings produce one row per committed event rather than one
per logical transition.

Suppression is one notice per identity per day, persisted on the subject's own row (`lockout_notified_at`) so
it survives redeployment, is shared by every worker, and dies with the `DELETE` that erases the person —
minting no new person reference. It is stamped only behind a send that reported success: reserving the window
first would turn a mailer outage into a day of silence about a live lock.

*Discarded:* an administrative unlock — it presupposes a second reachable administrator, which is exactly what
the vulnerable installation does not have. *Discarded:* closing the unlocked-read race behind the counter to
make "exactly one row" true — it makes the denial cheaper without adding a recovery lever. *Discarded:* a
cache-backed suppression bucket — a 24-hour guarantee that dies on redeploy, does not hold between workers, and
has no seedable clock to test against.

### D15 — Revoking an invitation removes the membership it granted

The membership exists before acceptance (D3) because the invitation grants it, not because the person joined. When
the invitation is withdrawn unaccepted, that person belongs to no organization, so `RevokeInvitation` removes the row
through `PurgeUserMembership`, the use case `Organization` publishes, in the transaction that withdraws the identity:
the mirror of `SendInvitation` calling `GrantMembership`. No event and no audit row of its own: the revocation already
records who withdrew whom.

It goes only with an identity this call moves `INVITED → REVOKED`. An invitation left `SENT` beside a person already
in service is retired without touching their membership. The membership is deleted after the invitation and identity
rows are locked (D13), as in the erasure. The status read under those locks settles a race with the acceptance:
whichever commits first wins, and the other finds the invitation spent or the identity moved on. The outcomes are a
member with an accepted invitation, or a `REVOKED` identity with no membership, and nothing between.

**The acceptance locks the identity too.** The schema admits two live invitations for one person, and revoking one by
its id meets the acceptance of the other on the identity row alone; read unlocked, the acceptance would write
`ACTIVE` over a committed withdrawal and leave a person in service with no membership. The cost is that this row is
held while the password is hashed. Only the holder of a valid token reaches that point, and only writers of that one
person wait; a role or status change waiting there keeps the active-administrator set locked, so another one waits
for the same single hash. Every path over an existing invitation locks the identity before it publishes, because publishing takes the
projections' checkpoint row and holds it to the commit: one that published first would deadlock with an acceptance
holding the person. *Discarded:* hashing before the locks — a dead token would then buy a hash.

**A lapsed invitation is not a revocation.** Nothing moves it: it stays `SENT` past its date, its token is refused, and
the identity and the membership stay pending, so an administrator can still resend it or revoke it.

A `REVOKED` identity still holds its address, so inviting it again is refused until the person is erased; the new
invitation then grants one new membership. The erasure refuses anybody carrying `ADMIN`, so an invited administrator is
given another role first, which a `REVOKED` identity accepts like any other.

Rows left by earlier revocations are corrected by a data migration, which also withdraws the identities that a version
revoking the invitation alone had left `INVITED` for ever. An old image that serves after it leaves such rows again;
the repair is in [`../deployment-guide.md`](../deployment-guide.md), "Rollback".

**The organization that provisioned a withdrawn identity still reaches it**, to list and to erase it, although it is no
longer a member: the invitation states it (`provisions_identity`), is never deleted but by the erasure, and is the same row
through a resend. An invitation to somebody who already had an identity never states it, and withdrawing it withdraws the
invitation alone: the identity is what another organization made of it. A resend of one goes out whatever that identity
is, so the answer says nothing about it ([`tenancy-model.md`](./tenancy-model.md) D17).

*Discarded:* hiding `REVOKED` members in the list — the row would go on stating a belonging to every other reader of
the table. *Discarded:* a reaction to `InvitationRevoked` in `Organization` — it imports an `Iam` event to do later,
and in a second place, what the revocation can do in its own transaction. *Discarded:* bringing a `REVOKED` identity
back to `INVITED` on a new invitation — it reopens the terminal state of D3. *Discarded:* a console sweep for the
existing rows — a step somebody has to remember, for a set that only an old image adds to.

> **Superseded** — 2026-12-29: there is no membership to remove, because the invitation grants none (D3). Withdrawing it ends the invitation and nothing else: no person was created, the row leaves the register and the address can be invited again at once. So `provisions_identity` is gone, and with it what an organization kept seeing of somebody it had withdrawn.

## Load-bearing implementation challenges

- **Gate coverage is a security invariant, not a feature:** the Session Admission Gate must run inside the firewall's authenticated context on every request and fail closed; a route that authenticates but bypasses it re-opens revoked sessions.
- **Constant-time across identity states:** the dummy-hash path must also cover the credential-less states `INVITED` and `REVOKED` (no stored password, left by earlier versions) and forgot-password, or timing re-enumerates what the copy hides.
- **Session regeneration at two privilege jumps:** invitation-accept and reset both mint a session and must regenerate the id; neither goes through `json_login`.
- **Promotion churn:** moving shipped `Backoffice/Identity` code (`User`, `SecurityUser`, provider, authenticator, `SecurityActorContextFactory`) to `Iam/` touches `security.yaml`, deptrac, and coordinates with the in-flight RBAC placement.

## Implementation

Cut as its own epic with `bmad-create-epics-and-stories`; the scoped architecture addendum that localized each decision to a PR and gave the dependency DAG landed with this ADR in PR #458 (commit `4ccb2f92`) and is kept by git. Bootstrap of the first organization + first admin stays CLI-only; credentials are never seeded in migrations; dev/test via Alice fixtures.
