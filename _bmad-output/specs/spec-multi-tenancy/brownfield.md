# Brownfield: what the tree holds today

Measured on `origin/main` `0d705a05` (2026-12-24); re-measured by mt-1 on `d38199fb` (2026-12-28), before its own
additions, where a figure is not marked otherwise. The table and entry-point inventories now live in
`api/.tenancy-table-policy` and `api/.tenant-entry-points`, which a gate keeps true. Counts are the starting
point of each story, not targets: a story re-measures on its own branch.

## Tables (29 live, 49 migrations)

`media` was created and dropped. Classes: **T** tenant-owned, **I** identity plane (per person, OQ-3 (b)),
**L** shared log that carries tenant rows, **P** platform or operational.

| Table | Class | Context | Carries org today | Global uniques to scope | Story |
| --- | --- | --- | --- | --- | --- |
| `bank` | T | Backoffice/Bank | no | `name_normalized`, `short_name` | mt-3 |
| `bank_count` | T (read model) | Backoffice/Bank | no, singleton `id = 1` | primary key becomes the organization | mt-3 |
| `bank_account` | T | Backoffice/BankAccount | no | `iban` | mt-5 |
| `bank_account_evidence` | T | Backoffice/BankAccount | no | `document_id` (stays global: a document id is unique) | mt-5 |
| `document` | T | Documents | no | `idempotency_key_hash`; `scope_id` stays global | mt-6 |
| `document_series` | T | Documents | no | none | mt-6 |
| `document_custody` | T | Documents | no | `(document_id, seq)` stays | mt-6 |
| `upload_intent` | T | Documents | no | `key_hash`; `scope_id` stays global | mt-6 |
| `image` | T | Shared/Images | no | none | mt-7 |
| `membership` | T | Organization | yes | `user_id` (OQ-3) | mt-12 |
| `iam_invitation` | T | Iam/Invitation | yes | none | mt-8 |
| `iam_session` | T | Iam/Session | yes | none | mt-8 |
| `identity_user` | I | Iam/Identity | no | `email` (OQ-5) | mt-8, mt-12 |
| `identity_password_reset_token` | I | Iam/Identity | no | none | none |
| `identity_recovery_secret` | I | Iam/Identity | no | `user_id` stays | none |
| `identity_totp_factor` | I | Iam/Identity | no | `user_id`, `scope_id` stay | none |
| `identity_owed_administrator_alert` | I | Iam/Identity | no | none | mt-8 |
| `identity_erasure_resweep` | I | Iam/Identity | no | `subject_id` | mt-14 |
| `iam_user_preferences` | I | Iam/Preferences | no | none | none |
| `audit_log` | L | Shared/Audit | no | none | mt-9 |
| `event_store` | L | Shared/Event | `tenant_id`, always `NULL` | `(tenant_id, aggregate_id, aggregate_version)` never armed | mt-3 |
| `messenger_messages` | L | Shared/Event | no (payload) | none | mt-1 (stamp) |
| `handled_domain_event` | L | Shared/Event | no, keyed by event id | none | none |
| `dek_keystore` | L | Shared/Crypto | no, keyed by scope | none | none |
| `organization` | P | Organization | is the tenant | none | mt-11 |
| `projection_checkpoint` | P | Shared/Event | no, one row per projector | none | none |
| `erasure_ledger_override` | P | Documents | no | none | none |
| `cache_items` | P | framework | no (scheduler checkpoints, conditions of the scanner) | none | mt-15 |
| `doctrine_migration_versions` | P | framework | no | none | none |

Totals: 12 tenant-owned (3 already carry the id), 7 identity plane, 5 shared logs, 5 platform.

Facts that shape the plan:

- The identity plane hangs off `identity_user`. With OQ-3 answered (b) those seven tables stay per
  person and reach a tenant only through `membership`.
- `event_store.tenant_id` is reserved and written `NULL`; PostgreSQL treats `NULL`s as distinct, so the stream
  constraint has never fired. Writing a real tenant arms it, and `DbalEventStore` documents that a violation
  propagates untranslated.
- `iam_session` and `iam_invitation` carry `organization_id uuid NOT NULL` with no foreign key to `organization` and
  no index led by it, so neither has the shape G1 asks of a tenant-owned table; mt-8 owes both. `membership` has it,
  and its `UNIQUE (user_id)` is declared global until mt-12.
- `bank_count` is one row. A per-organization total needs the organization on every bank event the projector
  replays, which is why the event store's tenant lands with Bank.
- No role, `GRANT`, policy or trigger exists. The application connects as `POSTGRES_USER`, which the
  `postgres` image creates as a superuser: row-level security is bypassed until a separate runtime role exists.

## Query surface (`api/src`, 1250 PHP files)

| What | Count |
| --- | --- |
| Files importing DBAL `Connection` | 66 |
| Files importing ORM `EntityManagerInterface` | 34 |
| Raw DBAL execution calls | 114 in 48 files |
| ORM query-builder or DQL sites | 52 |
| ORM `find` / `findBy` / `findOneBy` / `getReference` | 38 |
| Search or sort field maps | 6 files |

The call and site counts below the two file counts, and the figures in the next paragraph, are the first
measurement and were not repeated.

Raw DBAL files by context: Documents 17, Iam/Identity 10, Shared/Audit 6, Shared/Event 6, Backoffice/Audit 2,
Shared/Persistence 2, and one each in Bank, Health, Preferences, Crypto, Images. 114 of 204 query sites (56%)
are raw DBAL. Statements naming a table inside one SQL literal: `document` 50, `identity_user` 18, `audit_log`
11, `dek_keystore` 9, `upload_intent` 9, `document_custody` 6. These are lower bounds: statements are also
built from constants and `sprintf`.

## Entry points

| Entry point | Count | Tenant today |
| --- | --- | --- |
| Prod routes (`api/.route-manifest.json`) | 72 | the admitted session puts its organization in context (mt-1); no query reads it |
| Console commands | 23 | `iam:invitation:create` declares `--organization` (mt-1) |
| Message handlers | 34 | a stamp crosses the queue (mt-1); three handlers are `#[TenantBound]` |
| Schedules | 4, emitting 28 messages | none; ticks come from an in-process clock |
| Message classes routed `async` | 9 | none |

Routes by family: banks 9, bank accounts 11 (`/banks/{id}/accounts` among them), users 12, documents 11, `/me` 11, sessions 3, audit 3,
invitations 2, organization 2, images 1, anonymous credential routes 4, health 3.

`SessionMintingSuccessListener` resolves the user's single membership and refuses the sign-in without one.
`Session::organizationId()` was read by nothing before mt-1. The two organization routes of PR #1417 resolve the
caller's organization from its one membership (`ResolveCallerOrganizationId`), which stops being an answer with several.
The correlation stamp of PR #1413 is the pattern the tenant's follows.

## Seams already cut for a tenant

- `QueryExecutionTrace::TENANT_SLOT`: the first member of the keyset fingerprint chain, a constant today.
- `StoredEvent::$tenantId` and the `tenant_id` column.
- `OrganizationRepository`: a singleton documented as replaceable by a lookup by id.
- `MembershipRepository::findByUserId()`: raises on several memberships.
- `ActiveAdministratorDirectory`: the last-administrator invariant, answered for the whole installation.
- `rbac-authorization-model` D9: the voter receives a subject and ignores it.

## Storage, crypto, realtime, limits

- Documents: `<root>/<area>/<shard>/<shard>/<scopeId>`. Images: `<shard>/<shard>/<imageId>`. No organization.
- `EncryptionScopeId` is `TYPE:id` (`BankAccount`, `Document`, `TotpFactor`); `dek_keystore` is keyed by it.
- The Documents erasure ledger is one installation-wide copy outside the database.
- Mercure topics (`urn:erpify:backoffice:banks`, `…:bank:{id}`, the bank-account ones) are installation-wide;
  the subscriber cookie is granted on a permission, not on an organization.
- 14 rate limiters keyed per identity, email, selector or client address; none per organization.

## PWA

Six files mention an organization (menu, roadmap, domain-model page, `Role`, two login adapters). `/me` returns
no organization, there is no switcher, and no path or generated type names a tenant.

## Runtime

FrankenPHP worker mode in dev and prod: the kernel and its database connection outlive a request. No pooler.
Test lanes: PHPUnit on `<db>_test`, Behat on `<db>_test_behat`, the latter dropped and cloned by
`FixturesContext`; 276 functional test files, 78 features.
