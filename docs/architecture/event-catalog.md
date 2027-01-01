# Event Catalog

The registry of every event ERPify emits — the contract surface a consumer (a projector, a
real-time client, a future BI/CRM/public-API integration) depends on. This is **current-state
reference**; the *why* behind the event backbone lives in the ADRs
([`event-driven-architecture.md`](../adr/event-driven-architecture.md),
[`event-store-and-projections.md`](../adr/event-store-and-projections.md)) and the runtime wiring in
[`architecture-api.md`](../architecture-api.md) (*Async & messaging*).

> **Source of truth & upkeep.** The authoritative list is the set of concrete
> `Erpify\Shared\Event\Domain\DomainEvent` subclasses, discovered at compile time by
> `RegisterDomainEventsPass` (which fails the build on an `eventName` collision). That pass does **not**
> write this file — this catalog is hand-maintained. When you add, rename, or version an event, update
> it here too. The *Adding or evolving an event* checklist at the foot keeps the two in sync.

## Reading this catalog

An event is observed on three independent surfaces; do not conflate their shapes:

| Surface | What it is | Contract owner |
|---------|-----------|----------------|
| **`event_store`** | The permanent domain-event log (replay, projections, integrations) — append-only, with a closed set of sanctioned mutations, the GDPR erasure being the only one today. | `DomainEvent::toPrimitives()` + the row envelope (§ Domain events, § Stored event row). |
| **Mercure** | The real-time wire message pushed to connected PWA clients. | A per-aggregate reactor (`RefreshRealtimeOnBankChanged`, `RefreshRealtimeOnBankAccountChanged`) — a **different** shape from the stored payload (§ Realtime wire contract). |
| **Audit log** | Durable access-audit rows in `audit_log` (the operational / actor audit axis), written through the `AuditLogger` seam. | Non-`DomainEvent` messages (§ Non-domain signals). |

Two invariants hold everywhere:

- **Canonical key = `(eventName, eventVersion)`**, never the PHP FQCN (which is refactor-fragile). The
  store, the mapper, and every subscriber key off the stable `eventName` string.
- **Envelope ⊥ payload.** `aggregateId` / `eventId` / `occurredOn` live on the store row, **never** in
  `toPrimitives()`. The payload carries domain state only.

## Naming & conventions

- **`eventName`** — `erpify.<context>.<aggregate>.<fact>`, past tense (`erpify.backoffice.bank.created`).
  Stable across class renames.
- **`aggregateType`** — `<Context>.<Aggregate>` (`Backoffice.Bank`), declared once per aggregate.
- **`eventVersion`** — schema version of the payload; defaults to `1`, bumped only when the payload
  shape changes (paired with an `Upcaster` — § Versioning).
- **Payload policy** — a **state event** (full snapshot) by default; a delta/thin shape only when a
  real consumer needs the diff ([ADR D10](../adr/event-store-and-projections.md)).

## Domain events

The `event_store` axis. Five aggregate types emit today — **Backoffice.Bank**, **Backoffice.BankAccount**,
**Iam.Identity**, **Iam.Invitation** and **Iam.Session** — each event recorded inside its own aggregate and
published by its use case through the `EventBus` port inside the write transaction (atomic with the aggregate
row — no dual-write).

**Routing is per event, and most events are not routed.** Only eight events go to the **`async`** transport
(Doctrine outbox → `messenger_worker`, at-least-once): the seven `Backoffice.*` events and
`ImageDeletionRequested`, the argued exception of `docs/adr/image-deletion-signal-transport.md`, created only by `ImageAttachment` (`Shared/Images`) when an owner's image is replaced, removed or compensated. The rest are unrouted, which
means `SendMessageMiddleware` hands them straight to their handlers *in the caller*, inside the write
transaction. Whether an event may be routed at all is governed by the persisted-transport rule below.

### Backoffice.Bank (`aggregateType: Backoffice.Bank`)

| `eventName` | ver | Producer (use case) | Payload | Consumers |
|-------------|:---:|---------------------|---------|-----------|
| `erpify.backoffice.bank.created` | 1 | `BankCreator` | `BankSnapshot` (full) | Mercure · email · `bank_count` (+1) |
| `erpify.backoffice.bank.updated` | 1 | `BankUpdater` | `BankSnapshot` (full) | Mercure · email |
| `erpify.backoffice.bank.deleted` | 1 | `BankDeleter` | *empty* `{}` (id in envelope) | Mercure · `bank_count` (−1) |

A change of the bank's logo records **no event**: `Bank::changeLogo()` is a decision, `BankSnapshot` carries no logo, and
the change is traced by the audit diff (`logoImageId` and `updatedAt` in the `BANK_UPDATED` row) and the release of the
replaced image by `ImageDeletionRequested`. A logo-only change therefore pushes nothing to Mercure.

Source: [`api/src/Backoffice/Bank/Domain/Event/`](../../api/src/Backoffice/Bank/Domain/Event/BankCreatedDomainEvent.php).

### Iam.Identity (`aggregateType: Iam.Identity`)

The identity lifecycle events are recorded by the `User`/`PasswordResetToken` aggregates, are appended to
`event_store`, and are **unrouted** — every one of them. For this aggregate that is a rule, not a
wire-on-consumer default awaiting its first consumer:

> An "aggregate id alone" payload is safe on a persisted transport **if and only if** the aggregate is not a
> natural person. `Iam.Identity`'s aggregate is a user, so the envelope id IS the personal datum and an empty
> payload proves nothing. `async` and `failed` are Doctrine tables no erasure path touches — `async`
> unbounded, `failed` swept at 30 days — so a queued id outlives the erasure the application confirmed to
> the subject.

Declared in [`api/.persistent-transport-policy`](../../api/.persistent-transport-policy) and enforced by
`make php.lint.persistent-transport`, which resolves each event to the transports Messenger would
actually send it through — walking class parents, interfaces, namespace wildcards, the bare `'*'` and
`#[AsMessage]` (including the attribute inherited from a parent or an interface, and every repetition of it).
Its blind spots are enumerated in the registry header; the load-bearing ones are `TransportNamesStamp`, plain
non-`DomainEvent` messages, and the payload (as opposed to the aggregate id).

The consumed events today:

| `eventName` | ver | Producer (use case) | Payload | Consumers |
|-------------|:---:|---------------------|---------|-----------|
| `erpify.iam.identity.password-reset-completed` | 1 | `CompletePasswordReset` (recorded by `User::resetPassword()`) | *empty* `{}` (user id in envelope — **not** PII-free: the id is the subject) | password-changed email, sent in process |
| `erpify.iam.identity.password-changed` | 1 | `ChangeMyPassword` (recorded by `User::changePassword()`) | *empty* `{}` (same envelope shape, same subject id) | password-changed email, sent in process |
| `erpify.iam.identity.password-invalidated` | 1 | `SecureAccount` (recorded by `User::invalidatePassword()`) | *empty* `{}` (same envelope shape, same subject id) | none, and no mail: the address may be the intruder's to read |

Recorded, with no consumer today. They are not a lesser tier: the three recovery-secret lifecycle events in
particular are the **durable** record of their transitions, and the `audit_log` rows beside them are prunable
projections of the same facts — `security` rows are swept at 365 days while a recovery secret is valid for
ten years, so the projection cannot be the record. `…redeemed` is appended in the same transaction that
deletes the secret, which is what makes "emitted only once the consumption is persisted" checkable rather
than an ordering habit. One recovery-secret audit row projects no event at all —
`RECOVERY_SECRET_REDEMPTION_COMPENSATED`, written when a redemption's session was admitted and then revoked
because the consuming transaction refused. The event died with that rollback, so there the prunable
projection is the *only* durable trace, and the asymmetry is the point rather than an oversight: nothing
persisted for an event to attest. `RECOVERY_SECRET_REDEMPTION_INTERRUPTED` is its sibling for the one
redemption that commits without consuming — its own session was revoked before the lock, so it evicted every
session and withheld the consumption. What persisted there is at most a session-context
`erpify.iam.session.all-revoked` naming no cause — and nothing at all when no other session was active, since
the bulk facts are recorded only over a revocation that flipped a row — so the audit row is the only record
attributing that eviction to the recovery channel.

| `eventName` | ver | Producer (use case) | Payload |
|-------------|:---:|---------------------|---------|
| `erpify.iam.identity.password-reset-requested` | 1 | `RequestPasswordReset` (recorded by `PasswordResetToken::issue()`) | *empty* `{}` |
| `erpify.iam.identity.recovery-secret-minted` | 1 | `MintRecoverySecret` (recorded by `RecoverySecret::mint()`) | *empty* `{}` |
| `erpify.iam.identity.recovery-secret-redeemed` | 1 | `RedeemRecoverySecret` (recorded by `RecoverySecret::redeem()`) | *empty* `{}` |
| `erpify.iam.identity.recovery-secret-revoked` | 1 | `RevokeRecoverySecret` (recorded by `RecoverySecret::revoke()`) | *empty* `{}` |
| `erpify.iam.identity.locked` | 1 | `LoginAttemptRegistrar` (recorded by `User::recordFailedAttempt()`) | `lockedUntil` |
| `erpify.iam.identity.suspended` | 1 | *none*: decoded from stored rows only; `erpify.organization.membership.suspended` replaces it | *empty* `{}` |
| `erpify.iam.identity.deactivated` | 1 | *none*: decoded from stored rows only; no act retires an account | *empty* `{}` |
| `erpify.iam.identity.roles-changed` | 1 | *none*: decoded from stored rows only; `erpify.organization.membership.roles-changed` replaces it | `roles` (the resulting set) |
| `erpify.iam.identity.invitation-revoked` | 1 | *none*: decoded from stored rows only; withdrawing an invitation touches no identity | *empty* `{}` |

A change of a user's avatar records **no event**: `User::changeAvatar()` is a decision, no identity event carries an
avatar, and the change is traced by the explicit `UserAvatar` audit row of the write and, for the replaced image, by
`ImageDeletionRequested`. The identity erasure queues the same request for the avatar the identity holds.

**None of the three recovery-secret events carries the selector, and that is an invariant rather than an
omission.** The selector is the row's primary key and therefore a denial capability — whoever learns one can
spend that selector's redemption budget and hold the channel shut in silence — so every event on that
aggregate names the USER, following the reset convention rather than the invitation divergence
[`administrative-recovery-channel.md`](../adr/administrative-recovery-channel.md) D1 records.

Being unrouted means the handlers run inside the caller, in the write transaction — the shape every unrouted event
in the app already has. `RunProjectionsOnDomainEvent` is one and touches nothing, because no projector consumes it. The notification is deliberately **not**
one of those handlers: `CompletePasswordReset` sends it itself, after the commit and after the session
revocation, best-effort. A blocking mailer must be able neither to roll the reset back nor to delay the
teardown this flow exists to perform.

### Organization.Membership (`aggregateType: Organization.Membership`)

What an organization decides about one of its members. The aggregate id is the **membership's**, not the person's, and
the person is `userId` in the payload, where an erasure's rewrite of the log finds it by value. Each is an
`OrganizationDomainEvent`, so its row names the organization. Unrouted: handled in process, never queued.

| `eventName` | ver | Producer (use case) | Payload |
|-------------|:---:|---------------------|---------|
| `erpify.organization.membership.suspended` | 1 | `ChangeUserStatus` (recorded by `Membership::suspend()`) | `userId` |
| `erpify.organization.membership.reinstated` | 1 | `ChangeUserStatus` (recorded by `Membership::reinstate()`) | `userId` |
| `erpify.organization.membership.roles-changed` | 1 | `ChangeUserRoles` (recorded by `Membership::changeRoles()`) | `userId`, `roles` (the resulting set) |

### Iam.Session (`aggregateType: Iam.Session`)

Classified `person` in `api/.persistent-transport-policy`, so every event here is unrouted and handled in
process. None has a consumer today. The two bulk facts are published by use cases rather than recorded on an
aggregate, because their revocations are directed UPDATEs that hydrate no row — and **only when the UPDATE
flipped at least one row**: the port returns its affected-row count, and a revocation over an identity with
nothing active (never signed in, already signed out everywhere, or "sign out my other devices" with this
device the only one) records no fact, while the operation itself still succeeds.

| `eventName` | ver | Producer (use case) | Payload |
|-------------|:---:|---------------------|---------|
| `erpify.iam.session.started` | 1 | `StartSession` (recorded by `Session::start()`) | `userId` |
| `erpify.iam.session.revoked` | 1 | `RevokeSession`; `StartSession` for the session the same browser's cookie correlated before a re-login, when that row is still admissible under its row lock, whichever identity owns it — so its `userId` need not be the identity whose login emitted it (recorded by `Session::revoke()`) | `userId` |
| `erpify.iam.session.all-revoked` | 1 | `RevokeAllSessions`; `EvictOtherSessions` when the session it was to keep was already revoked (the interrupted recovery redemption) | *empty* `{}` |
| `erpify.iam.session.others-revoked` | 1 | `RevokeOtherSessions` (sign out my other devices); `EvictOtherSessions` on every completed recovery redemption | `keptSessionId` |

Neither bulk event names its cause, so `…others-revoked` from a recovery redemption and from the owner's own
"sign out my other devices" are the same fact; the recovery-secret audit rows are what attribute it.

#### `BankSnapshot` — the shared payload

Created and updated carry the same value object so they stay byte-identical in the store; they share
the VO, **not** a supertype (which would couple their schemas). Source:
[`BankSnapshot.php`](../../api/src/Backoffice/Bank/Domain/Event/BankSnapshot.php).

| Field | Type | Notes |
|-------|------|-------|
| `name` | `string` | |
| `shortName` | `string` | |
| `createdAt` | `string` | ISO-8601 |
| `updatedAt` | `string` | ISO-8601 |

`erpify.backoffice.bank.updated` is a **full snapshot by design**, not a delta: its consumer (Mercure)
pushes the whole new state to the client. `erpify.backoffice.bank.deleted` carries an **empty payload**
— a deletion is identified by its `aggregateId` (envelope) alone.

### Backoffice.BankAccount (`aggregateType: Backoffice.BankAccount`)

Recorded inside the `BankAccount` aggregate; every payload is **PII-free** — never the IBAN, holder
name, BIC or alias, which are read through the authenticable HTTP endpoint, never the event log. The
only consumer is the realtime reactor: no email, no projector. Each is an `OrganizationDomainEvent`: the organization
travels in the envelope (`tenant_id`), never in the payload.

| `eventName` | ver | Producer (use case) | Payload | Consumers |
|-------------|:---:|---------------------|---------|-----------|
| `erpify.backoffice.bankaccount.created` | 1 | `BankAccountCreator` | `BankAccountSnapshot` (full) | Mercure |
| `erpify.backoffice.bankaccount.updated` | 1 | `BankAccountUpdater` | `BankAccountSnapshot` (full) | Mercure |
| `erpify.backoffice.bankaccount.status_changed` | 1 | `BankAccountStatusChanger` | `{ bankId, fromStatus, toStatus }` (delta) | Mercure |
| `erpify.backoffice.bankaccount.deleted` | 1 | `BankAccountDeleter` | `BankAccountSnapshot` (full) | Mercure |

Source: [`BankAccountCreatedDomainEvent.php`](../../api/src/Backoffice/BankAccount/Domain/Event/BankAccountCreatedDomainEvent.php).

#### `BankAccountSnapshot` — the shared payload

Composed by `created` / `updated` / `deleted` through the `CarriesBankAccountSnapshot` trait —
horizontal composition, so each event stays a direct `DomainEvent` child with no shared supertype while
the VO owns the serialization contract. `status_changed` does **not** compose it: a transition is
described by its endpoints (`fromStatus` / `toStatus`), not the current snapshot. Source:
[`BankAccountSnapshot.php`](../../api/src/Backoffice/BankAccount/Domain/Event/BankAccountSnapshot.php).

| Field | Type | Notes |
|-------|------|-------|
| `bankId` | `string` | Owning bank id — the realtime collection topics are keyed by it |
| `status` | `string` | |
| `createdAt` | `string` | ISO-8601 |
| `updatedAt` | `string` | ISO-8601 |

Unlike `erpify.backoffice.bank.deleted` (empty payload), `erpify.backoffice.bankaccount.deleted`
**carries the snapshot**: the realtime publisher addresses the per-bank collection topic by the owning
`bankId`, read off the snapshot rather than re-queried from a just-deleted row.

## Realtime wire contract (Mercure)

A **separate contract** from the stored payload: a per-aggregate reactor publishes a thin refetch
signal to the hub through `RealtimePublisher`, always **private** and for the one organization the event names. The PWA reconciles by refetching through the
authenticable read — it never renders state from the wire message. Delivery is at-least-once; clients
reconcile by `id`, so a re-applied update or delete is a no-op.

Every topic below is written after `urn:erpify:org:<organizationId>:`
([`RealtimeTopic`](../../api/src/Shared/Realtime/Domain/RealtimeTopic.php)). An authorize route answers its topics, by name, and the
cookie it sets names those of every feed the caller may read.

### Bank

Owned by the reactor
[`RefreshRealtimeOnBankChanged`](../../api/src/Backoffice/Bank/Infrastructure/Messenger/RefreshRealtimeOnBankChanged.php).
The wire shape is the snapshot's four fields plus `id`, and adds `accountCount`, resolved at publish
time via `BankAccountCountEnricher::countFor()`, and `logoImageId`, resolved at publish time through the
`BankLogoReader` port (one scalar read of the column per event, `null` for a bank without a logo or one already gone).

Topics ([`MercureBankTopic`](../../api/src/Backoffice/Bank/Domain/MercureBankTopic.php)):

- `collection()` = `backoffice:banks` — list-level changes.
- `forBank(id)` = `backoffice:bank:<id>` — a single bank's detail.
- `detail()` = `backoffice:bank:{id}` (RFC 6570) — subscriber authorization only
  ([`BankRealtimeAuthorizeController`](../../api/src/Backoffice/Bank/Infrastructure/Controller/BankRealtimeAuthorizeController.php)).

| Triggering event | Topics | Message |
|------------------|--------|---------|
| created | `collection()` | `{ "type": "bank.created", "bank": { id, name, shortName, createdAt, updatedAt, accountCount, logoImageId } }` |
| updated | `collection()`, `forBank(id)` | `{ "type": "bank.updated", "bank": { …same fields… } }` |
| deleted | `collection()`, `forBank(id)` | `{ "type": "bank.deleted", "id": "<bankId>" }` |

### BankAccount

Owned by the reactor
[`RefreshRealtimeOnBankAccountChanged`](../../api/src/Backoffice/BankAccount/Infrastructure/Messenger/RefreshRealtimeOnBankAccountChanged.php).
The broadcast is **PII-free** — `{ type, id, bankId }` only, never IBAN / holder name / BIC / alias.
Every change publishes to **all three** topics at once (global collection, the owning bank's accounts
collection, the account's detail). The `status_changed` domain event folds into the wire
`bank_account.updated` type — there is **no distinct `status_changed` wire type** (a transition and a
descriptive edit signal the same "refetch").

Topics ([`MercureBankAccountTopic`](../../api/src/Backoffice/BankAccount/Domain/MercureBankAccountTopic.php)):

- `collection()` = `backoffice:bankaccounts` — global list-level changes across every bank's
  accounts; consumed by the standalone accounts list.
- `bankCollection()` = `backoffice:bank:{bankId}:accounts` (RFC 6570); `forBank(bankId)`
  is the concrete per-bank accounts collection — consumed by a bank's nested accounts list.
- `detail()` = `backoffice:bankaccount:{id}` (RFC 6570); `forAccount(id)` is the
  concrete per-account topic — consumed by the standalone detail page.
- Subscriber authorization
  ([`BankAccountRealtimeAuthorizeController`](../../api/src/Backoffice/BankAccount/Infrastructure/Controller/BankAccountRealtimeAuthorizeController.php))
  grants all three (the global collection plus both templates) in the subscriber cookie.

| Triggering event | Topics | Message |
|------------------|--------|---------|
| created | `collection()`, `forBank(bankId)`, `forAccount(id)` | `{ "type": "bank_account.created", "id": "<accountId>", "bankId": "<bankId>" }` |
| updated · status_changed | `collection()`, `forBank(bankId)`, `forAccount(id)` | `{ "type": "bank_account.updated", "id": "<accountId>", "bankId": "<bankId>" }` |
| deleted | `collection()`, `forBank(bankId)`, `forAccount(id)` | `{ "type": "bank_account.deleted", "id": "<accountId>", "bankId": "<bankId>" }` |

## Non-domain signals

The operational / actor audit axis records no business fact, stays out of the domain language, and never
enters the `event_store` — so it is not a `DomainEvent`. It is also **not a Messenger message**: an
`AuditLogger->log(...)` call writes its `audit_log` row **synchronously** via `AuditLogWriter`, with no
queue (ADR D3.1). A `BANK_ACCOUNTS_VIEWED` `activity` entry from `BankAccountSearcher`, for example, is
best-effort (a write miss is swallowed inside `AuditLogger` and never 5xxs the read) and carries a PII-free
payload (`action`, `level`, `actor_type`, `correlation_id`, `resource_type`/`resource_id` — never the IBAN).

Source: [`BankAccountSearcher.php`](../../api/src/Backoffice/BankAccount/Application/BankAccountSearcher.php)
(producer) and the [`AuditLogger`](../../api/src/Shared/Audit/Application/AuditLogger.php) seam. The full
audit axis is documented in [`audit-activity-log.md`](../adr/audit-activity-log.md).

## Read models & projections

Derived, replayable read state — distinct from reactors. A **projector** is a deterministic,
idempotent derivation replayable from `sequence` 0; a **reactor** (`<Effect>On<Event>`) is a
non-deterministic external effect (email, Mercure) that runs **live only** and is **never** re-run on
replay ([ADR D6](../adr/event-store-and-projections.md)).

**`bank_count`** — the reference projector
([`BankCountProjector`](../../api/src/Backoffice/Bank/Application/Projection/BankCountProjector.php)):

- Subscribes to `erpify.backoffice.bank.created` (`+1`) and `erpify.backoffice.bank.deleted` (`−1`).
- Read model `BankCountReadModel` (DBAL upsert; not `COUNT(*)`).
- Read path: `GET /api/v1/backoffice/banks/count` → `{ "total": <int> }`
  ([`BankCountController`](../../api/src/Backoffice/Bank/Infrastructure/Controller/BankCountController.php)).
- Rebuild: `make sf c='event:projection:rebuild bank_count'` (or `--all`) — truncate + checkpoint 0 +
  catch-up; each organization's total then matches its own `COUNT(*)`, proving reproducibility.

Catch-up is driven by `ProjectionRunner` under a per-projection checkpoint (`SELECT … FOR UPDATE` →
exactly-once, ordered) — the same mechanism live and on rebuild. Live, it is fired by
[`RunProjectionsOnDomainEvent`](../../api/src/Shared/Event/Infrastructure/Messenger/RunProjectionsOnDomainEvent.php),
which handles **every** `DomainEvent` and brings forward only the projectors that consume the delivered one, from the
permanent log (never the delivered message — so a missed or duplicated delivery cannot corrupt a read model). A projector
may consume only events routed to a transport, because an unrouted one is handled inside its publisher's transaction
([ADR D11](../adr/event-store-and-projections.md)). Each page stops below any
event another open transaction may still commit, and a tick every minute projects what was held back
([ADR D6](../adr/event-store-and-projections.md)).

## Consumer matrix

### Bank

| Consumer | Kind | created | updated | deleted | Effect |
|----------|------|:---:|:---:|:---:|--------|
| `RefreshRealtimeOnBankChanged` | reactor | ● | ● | ● | Mercure publish (live only) |
| `SendEmailOnBankChanged` | reactor | ● | ● | | Notification email to each active administrator of the event's organization; one `(eventId, handler)` claim for them all |
| `BankCountProjector` | projector | ● | | ● | `bank_count` read model `±1` |
| `RunProjectionsOnDomainEvent` | trigger | ● | ● | ● | Brings `BankCountProjector` forward; nothing consumes an update |

### BankAccount

| Consumer | Kind | created | updated | status_changed | deleted | Effect |
|----------|------|:---:|:---:|:---:|:---:|--------|
| `RefreshRealtimeOnBankAccountChanged` | reactor | ● | ● | ● | ● | Mercure publish (live only) |
| `RunProjectionsOnDomainEvent` | trigger | ● | ● | ● | ● | No BankAccount projector today, so it touches nothing |

### Iam.Identity

| Consumer | Kind | password-reset-completed | password-changed | password-invalidated | Effect |
|----------|------|:---:|:---:|:---:|--------|
| `RunProjectionsOnDomainEvent` | trigger | ● | ● | ● | No Identity projector, so it touches nothing |

The password-changed notification has **no** consumer row: it is not a reactor. Its two producers send it
directly, post-commit and best-effort. Without a persisted transport there is no at-least-once redelivery,
so the `(eventId, handler)` dedup claim that an async reactor needs has nothing left to guard — delivery moves
from at-least-once to at-most-once, which is the right trade for a notification and the one
`RevokeSessionsBestEffort` already makes beside it. The retry paths that remain (HTTP retry, double submit,
a replayed use case) die on a guard rather than on a claim: the reset token's single-use `consume()` for
`CompletePasswordReset`, and for `ChangeMyPassword` the current-password check, which a replay of the same
body can no longer satisfy once the credential has been replaced.

## Stored event row

What a `DomainEvent` becomes in the `event_store` (raw DBAL; full rationale in
[ADR D4](../adr/event-store-and-projections.md)). Integrators read the log by `sequence`.

| Column | Meaning |
|--------|---------|
| `sequence` | `BIGINT IDENTITY` — global deterministic order; the replay/checkpoint cursor. |
| `event_id` | UUID v7, `UNIQUE` — stable identity (idempotent re-append). |
| `aggregate_id` | the subject's id (envelope). |
| `aggregate_type` | e.g. `Backoffice.Bank`. |
| `aggregate_version` | per-stream `MAX+1`. **Informative** where `tenant_id` is `NULL`: the stream `UNIQUE` spans that column, PostgreSQL defaults to `NULLS DISTINCT`, and two concurrent appends may record the same version. For an event of an organization the `UNIQUE` is live and the append locks the stream first, so the versions are 1, 2, 3… with none repeated. Decision: [`event-store-and-projections.md`](../adr/event-store-and-projections.md). |
| `event_name`, `event_version` | the canonical key. |
| `payload` | JSONB object — `toPrimitives()` (domain state only), `{}` when empty (top-level coercion only). Rows written before the coercion hold `[]` and are accepted without backfill, as for `metadata`. |
| `metadata` | JSONB object, `{}` when empty (top-level coercion only) — `correlation_id` (the id of the unit of work that published the event; absent on rows written before it was recorded on rows a person's erasure rewrote, and on events declared `StoredUncorrelated`); `causation_id` and actor stay reserved. Rows written before the coercion hold `[]` and are accepted without backfill (a backfill would be another sanctioned mutation, ADR D12); a reader treating it as an object bounds by `jsonb_typeof(metadata) = 'object'`. |
| `tenant_id` | UUID — the organization of an `OrganizationDomainEvent`, `NULL` for the rest. One closed `CHECK` (`event_store_organization_presence`) lists the three aggregate types whose events never name one and refuses any other that does not; a foreign key refuses an organization that does not exist. |
| `occurred_on` | TIMESTAMPTZ — **domain** time (envelope). |
| `recorded_on` | TIMESTAMPTZ — **system** time (when persisted). |

When the event is **routed**, it is also enqueued on the Doctrine transport in that same transaction —
permanent log + ephemeral delivery, atomic ([ADR D8](../adr/event-store-and-projections.md)). Most events are
not routed (see *Domain events* above), and for those the `event_store` row is the only durable write.

## Versioning & evolution

- `eventVersion` is the payload schema version (default `1`). Bump it when an event's `toPrimitives()`
  shape changes.
- A stored `payload` is **never rewritten**; an `Upcaster` transforms an old version forward **on read**
  (chain empty / `NullUpcaster` today).
- **An upcaster is not always the answer, and the first bump proved it.** The six `Iam.Invitation` events are
  at `eventVersion` 2: v1 was keyed by the invitation id and carried the `invitedUserId` in its payload, v2
  names the invited user in the `aggregate_id` and carries nothing. (Of an invitation nobody has accepted that id is
  nobody's: only the acceptance names a person.) An upcaster transforms the **payload** and
  never sees the aggregate column, so it could not have repaired a v1 row — it would have been a half-migration
  wearing the shape of a guarantee. The rows are deliberately not migrated: with no upcaster registered, a
  stored v1 row resolves no class in `ReflectionDomainEventMapper` and **fails loudly on read** instead of
  rehydrating a wrong subject. Write an upcaster when a payload gains, loses or renames a field; when the
  *meaning of the aggregate id* changes, the honest outcome is a loud failure.
- Adding a field a consumer needs the diff for goes on **that one event** (a delta shape or a
  `changedFields` entry), never a speculative global field ([ADR D10](../adr/event-store-and-projections.md)).

## Adding or evolving an event

To keep this catalog true:

1. **New event** — add `<Fact>DomainEvent extends DomainEvent` under
   `<Context>/<Aggregate>/Domain/Event/` with `eventName` `erpify.<ctx>.<agg>.<fact>` and
   `aggregateType`. `record()` it in the aggregate; `publish(...)` it from the use case via `EventBus`
   inside the write transaction.
2. **Classify its aggregate** — a line in
   [`api/.persistent-transport-policy`](../../api/.persistent-transport-policy) declaring whether the
   aggregate denotes a natural person. A new `aggregateType` with no line fails
   `make php.lint.persistent-transport`.
3. **Decide the transport, don't default it** — routing to `async` is a choice, not a step. An event whose
   aggregate is a person may not reach a persisted transport at all: leave it unrouted and its handlers run
   in the caller, inside the write transaction, which is how most events in this app already live. Route to
   `async` only for a non-person aggregate that needs the work off the request. `allow_no_handlers: false`
   is not a reason to route: `RunProjectionsOnDomainEvent` handles every `DomainEvent`, so an unrouted event
   always has a handler. A routed event may reach only `async` and/or `sync`:
   `RequireTransactionalPublishMiddleware` refuses any other sender at the first publication, and
   `make php.lint.persistent-transport` refuses a routing key or an `#[AsMessage]` naming one at build time.
4. **Wire consumers** — reactors as `<Effect>On<Event>` (`#[AsMessageHandler]`); projectors implementing
   `Projector` with their `subscribedTo()` and a read model, over routed events only
   (`ProjectedEventsAreRoutedGateTest`). An unrouted event gets no at-least-once
   redelivery, so a reactor on one needs no dedup claim — and a blocking or failing effect on one belongs in
   the use case post-commit, not in a handler that would run inside the transaction.
5. **Evolve a payload** — bump `eventVersion`, and add the matching `Upcaster` unless what changed is the
   meaning of the `aggregate_id`, which no upcaster can reach (see *Versioning & evolution* above).
6. **Update this file** and its `index.md` entry.
