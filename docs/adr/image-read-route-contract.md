# ADR — The image read route: a per-consumer authorization frontier, no audit, a bounded cache

> **Status:** accepted · **Date:** 2026-09-25 (decided 2026-08-31, when the images epic closed) · **Scope:** `GET /api/v1/images/{imageId}` in `Shared/Images` — who may read it, whether a read is audited, how long a client may reuse the response, and what the digest in its `ETag` commits to.
>
> Narrows the read-path paragraph of [`images-vs-documents-conservation-contract.md`](./images-vs-documents-conservation-contract.md) D6, which asked the serving story to declare a voter or argue the route public, and to audit the read "like any other". The first slice ships no consumer, and both halves of that sentence turn out to need one. The failure signal of the same route is a separate record: [`image-read-failure-signal-bound.md`](./image-read-failure-signal-bound.md).

## Context

The first slice of `Shared/Images` ships the pipeline, the `Image` aggregate, the storage port and one read route, and **no consumer** of its own: the first (`Bank.logoImageId`, see `D1:logo`) arrived with the consumer epic and the second is `User.avatarImageId` (`D1:avatar`). The module holds identity, digest, media type and dimensions — never an owner, a filename or a classification — so it cannot tell a company logo from a person's face, by construction rather than by omission.

The route is therefore an **infrastructure proof**, not a product API: it shows that canonical bytes cross the module boundary without exposing where they live. Every decision below follows from that one fact, and each carries the condition under which it stops holding. Current-state description of the route: [`../architecture-api.md`](../architecture-api.md) ("Shared image read surface").

## Decisions

### D1 — Authentication is the whole frontier only where a consumer's policy says so; there is no ownership voter

The route requires a full session (`IS_AUTHENTICATED_FULLY`, the firewall's `^/api` rule) and carries no `#[IsGranted]`: any authenticated caller may read any fungible image. A dependent image — one carrying an origin — is never served here (`images-vs-documents-conservation-contract.md` D8). The intended meaning is **not** "any back-office user may read any image for ever" but "authentication is the complete frontier only for a consumer whose own policy says so". The first consumer, the bank logo, is `D1:logo` below; each further consumer owes its own paragraph.

Three properties hold alongside it and are pinned by tests:

- An unauthenticated request is refused **before anything is resolved** — before the identifier's syntax is checked and before any lookup — so a caller without a session cannot distinguish a malformed id from an absent one from a live one.
- **An `ImageId` is never an authorization mechanism and never a secret.** Knowing one grants nothing without a session. It is UUIDv7, time-ordered and cheaper to enumerate within a window than a v4; that residual, and the limiter that bounds it, is item five of the `Shared/Images` block in `PRODUCTION_SECURITY_CHECKLIST.md` §7.
- **Every consumer brings its own read policy.** This is the half that makes the rest defensible, so it is a registry rather than a sentence: `ImageConsumerAuthorizationGateTest` derives, from `api/src`, every property outside `Shared/Images` whose name ends in `image_id` (in any case) and every ORM column named so, and requires an entry `<file>::<property> => anchor` for each, where the anchor is a `` `D1:<name>` `` token recorded in this section. The diff that wires a consumer adds its entry and its paragraph together, and the paragraph states the three things a consumer owes — who may read the image (audience), whether the read is audited and under which per-consumer type (D2), and the cache window (D3) — or why that consumer is content with the defaults of this record. An anchor this section lacks, and a holder with no entry, both red the gate; so does an entry whose holder was deleted.
- **The read and write routes carry a per-identity-and-route budget.** The owner-scoped avatar read spends the same read bucket under its own route key, and `GET /api/v1/images/{imageId}` spends `image_read_per_identity_route` (600 per minute, keyed by an HMAC of the identity and the route) before anything is looked up, a `304` included, because a `304` costs the same verified read as a `200`. The number is sized against a list page, where N rows cost N reads, and sits beside the per-IP `anonymous_api` bucket rather than replacing it.

A registered consumer is a `file::property` line in the gate's `REGISTRY` and an anchor paragraph in this section; the list of anchors is this section itself.

**`D1:logo` — the bank logo (`Bank::$logoImageId`).** Audience: the authenticated session, through this shared route and no other. A logo is a company mark, not personal data, and a session that can read a bank row has nothing to gain by being refused its logo; an owner-scoped route would add a per-row lookup to every list page for no policy it could enforce. Audit: the read writes no row (D2); were D2 ever to audit it, a `BankLogo` type would be non-person. The write is traced by the entity's own `BANK_UPDATED` diff, which holds the id and the timestamp and no bytes. Cache: the one-hour window of D3 stands, so a replaced or removed logo stays visible to a client that fetched it for up to an hour, and an open client that is not told of a logo-only change shows the old id until its next load (`PRODUCTION_SECURITY_CHECKLIST.md` §7 item six). Write: `bank.write`, through `PUT`/`DELETE /api/v1/backoffice/banks/{id}/logo`. The Resource DTOs carry the id as a presence flag and a cache key, never a URL.

**`D1:avatar` — the user avatar (`User::$avatarImageId`).** An avatar is a natural person's data, so unlike a logo it is not served by this route to a session that knows its id: no Resource DTO carries the id (the user list and detail expose `hasAvatar` and nothing else), and the one way to read an avatar is the owner-scoped `GET /api/v1/backoffice/users/{id}/avatar`, which resolves the image only through the target's current `avatarImageId` and takes no image id from the request. Audience: the user themself or a caller holding `users.read`, decided by `UserAvatarVoter` before the action runs (so a refused caller learns nothing about whether the user exists); a user who holds none is a 404 `user-avatar-not-found`. Write: only the user themself, an administrator included, through `PUT`/`DELETE` on the same path — no permission is minted, and an administrator can neither set nor clear another person's face (a caller whose id differs is a 403 `avatar-owner-only`, before the id is validated and before the body is read). Audit: the read writes no row — `AuditPolicy` excludes a route name ending in `_avatar_get` by name, so a list page of N users is not N rows — and each write writes one explicit `security` row of the person-denoting type `UserAvatar` (`USER_AVATAR_SET`, `_REPLACED`, `_REMOVED`) in the transaction of the mutation and the queued release, naming the user and never the image; `User` is not an `AuditedEntity`, so no diff exists to carry it, and the type's erasure owner is `FulfilIdentityErasure`. Cache: `no-store`, not the window of D3 — an erased person's avatar must stop being retrievable when the queue drains, and no finite window satisfies a zero deletion promise (the case D3 reserved). A refused cross-user write (`403 avatar-owner-only`) writes no row either: it is a `Forbidden` domain exception, which the access-denied audit listener (Symfony `AccessDeniedException` only) never sees. Residual, recorded rather than closed: a leaked or enumerated avatar id still reaches this shared route with its one-hour cache, because closing it needs a kind on `Image`, which the module refuses by construction (`PRODUCTION_SECURITY_CHECKLIST.md` §7).

**Discarded: a generic ownership voter.** There is no consumer relation to vote on, so a voter would be a permission invented ahead of the thing it governs, and its semantics would be guessed rather than derived.

**Discarded: gating the route behind a permission granted to no role.** Suggested by an external review as the safe default and measured: it answers 403 to every caller, which does not defer the decision — it deletes the slice.

**Discarded: treating the opaque identifier as the control.** Unguessable is not authorised, and a v7 identifier is not even strongly unguessable.

### D2 — A read writes no `audit_log` row; classification is per consumer, never per `Image`

`api/.audit-resource-types` classifies each `resource_type` once, as person-denoting or not. A single `Image` type would be person-denoting for an avatar and non-person for a bank logo, and one string cannot be both. The classification is therefore made **per consumer** — `BankLogo` and `UserAvatar` are different types even if they share the `image` table — on the day that consumer exists. Until then the read is not audited at all.

The mechanism is the route name: it begins `shared_`, which is the `AuditPolicy` exclusion that fits object serving. That prefix is the only thing making "zero rows" true, so renaming the route out of it silently reverses this decision.

The `resource_id` crosswalk (issue #555), which the conservation ADR named as the blocker for an audited image row, is closed and implemented; it is not what forces this decision. The type ambiguity is.

**Discarded: auditing `Image` generically as `person`.** Conservative, but it attaches erasure obligations and an acceptance scenario to a type whose rows are mostly logos, and it would still be wrong the other way for the rows that are faces — the classification is a property of the consumer, not of the pixels.

### D3 — `Cache-Control: private, max-age=3600, immutable`

- **`private`** because the route requires authentication; a shared cache must never serve one caller's response to another.
- **`immutable`** because the slice exposes no operation that replaces the bytes of an existing `ImageId` — only creation and deletion, never an in-place update.
- **One hour, not one year.** Immutability of the **identifier** does not imply indefinite cacheability of the **bytes**. The correctness argument for a year is sound — the representation never changes — but the module's contract is *reliable deletion*, and deletion is a lifecycle event distinct from mutation: with a year, every viewer keeps serving a deleted image for up to a year with no request reaching the server. That is indefensible in a module that cannot tell a logo from an avatar.

- **`Vary: Cookie`** because `private` bounds *who* may hold the copy, not *when* it stops describing the request that made it: authentication is a session cookie, so without it the browser keeps serving the bytes to whoever holds the tab after logout, with no request reaching a server that could refuse. The same argument as the hour, applied to a trust boundary the hour does not reach.

What leaves the process is not this string: the `main` firewall is stateful, so Symfony's session listener rewrites the header on `kernel.response`, adding `must-revalidate` and an `Expires`. That is accepted rather than opted out of — `immutable` governs the fresh phase and `must-revalidate` the stale one, and the rewrite shortens a copy's life after an erasure rather than lengthening it.

`3600` is a **prior, not a measurement**: no deletion SLA is declared from which to derive a reuse window. The bank logo keeps the hour (`D1:logo`); where the deletion promise is zero the answer is `no-store`, not a smaller number, which is what the avatar's owner route sends (`D1:avatar`).

**Discarded: `max-age=31536000`.** The value the requirement originally asked for; right on the correctness axis, wrong on the erasure axis.

A conditional request is answered `304` only after the same verified read as a `200`, so a matching `If-None-Match` never vouches for an object already gone; the cost of that choice is recorded in the architecture page and in §7.

### D4 — `Range` is ignored

A `Range` header is ignored and the full body is always returned with `200` — never `206`, never `416` — and no `Accept-Ranges` is advertised. Nobody has asked for partial content, and a partial implementation of that contract commits the route to edge cases (multipart ranges, `If-Range`, the interaction with a verified read) that nothing exercises. Declared, not forgotten; the first consumer serving large images reopens it.

**Discarded: honouring single ranges only.** It looks like the cheap half of the contract, but a `206` still has to be served from a verified read of the whole object, so it saves transfer without saving I/O, and it binds the route to `If-Range` semantics before anything needs them.

### D5 — The canonicalization is an implicit version 1

The `ETag` is derived from the digest, and the digest is `SHA-256` over the bytes the current `ImageProcessor` emits. A change of encoder, compression parameters or metadata handling therefore changes the digest of the same source image without anything declaring a contract change. No version field is persisted: with a single producer and no business need it would reopen the aggregate's minimal schema for nothing. The current algorithm is **v1 by being the only one**, and the trigger to version it explicitly is **the first change to that algorithm in merged code** — not before. This matters more the day the digest enters a URL (the variant scheme of the conservation ADR), which is when it becomes irreversible.

## Consequences

- Wiring a consumer is not an increment on this route: it owes an authorization answer (D1), a per-consumer audit classification (D2), and a re-examination of the cache window against whatever deletion promise that consumer makes (D3). The gate forces the first of the three into its diff; the other two are held only by this record. The bank logo and the user avatar each record all three in `D1:logo` and `D1:avatar`.
- Residuals opened by the route — enumeration, the self-limiting inversion of a `304` loop, the failure signal — live in `PRODUCTION_SECURITY_CHECKLIST.md` §7 and in [`image-read-failure-signal-bound.md`](./image-read-failure-signal-bound.md), not here.
