# Cross-cutting consequences

One section per concern: the rule the epic adopts, the story that delivers it, and the question it waits on.

## Tenant context

- A `TenantContext` port in `Shared` answers the current organization or throws; it is set once per entry
  point and cleared when the unit of work ends (request, message, command), because FrankenPHP workers and
  Messenger workers reuse the process.
- **HTTP:** resolved from the `iam_session` row the admission gate already loads on every request, never from
  the PHP session bag alone and never from the client. Anonymous routes have none.
- **Console:** `--organization=<id>` on tenant-bound commands; optional while the installation holds exactly
  one organization, required from the second.
- **Messenger:** a stamp added on dispatch from the context by a middleware and restored by a listener of the
  worker's delivery events, following PR #1413's correlation stamp. A handler of an event read back from the log takes the tenant from
  the stored event instead. A message with no stamp reaching a tenant-bound handler is rejected to the failure
  transport, not run tenant-less, and a replay of it is refused again and kept.
- **Schedules:** ticks are tenant-less. A sweep works on rows that carry their organization; it never adopts
  one row's organization as its context to then act for a user.
- **Tests and fixtures:** a test helper sets the context; the fixtures seed two organizations from mt-11.

## Uniqueness (OQ-5: per organization)

| Rule today | Becomes |
| --- | --- |
| `bank.name_normalized`, `bank.short_name` | per organization |
| `bank_account.iban` | per organization |
| `document.idempotency_key_hash`, `upload_intent.key_hash` | per organization |
| `document.scope_id`, `upload_intent.scope_id`, `bank_account_evidence.document_id` | stay global: random ids, never client-chosen |
| `identity_user.email` | stays global with the account (OQ-3) |
| `membership.user_id` | becomes `(user_id, organization_id)` in mt-12 |

A global unique on a client-chosen value is an existence oracle across organizations: a 409 tells A what B
holds. The harness asserts the opposite (G3, probe 5). The email is the one deliberate exception, and it is
the one place the oracle survives a global identity: `SendInvitation` creates the identity and its membership
in one transaction, so inviting an address that already belongs to another organization's member must answer
exactly as a fresh address does. Before mt-8 it was a 422 "This email is already in use."; now it is
the fresh answer, and the 422 is only for an address the inviting organization itself has.

## Memberships and roles (OQ-3 (b), OQ-4 (b))

- Isolation (mt-1 to mt-10) is delivered on today's cardinality: one membership per user, roles on `User`.
  Nothing in those stories assumes it stays.
- From mt-12 a person has one identity and one membership per organization. The session names one
  organization; switching mints a new session row. Roles on `User` then mean "administrator of A is
  administrator of B", so `Membership` becomes the role authority and
  `authorization-model-boundaries` D2 is acted on, reopening #549 deliberately.
- The twelve `/backoffice/users` routes acted on the **identity** before mt-12 (status, roles, second-factor reset,
  erasure). With a global identity an administrator of A must not lock, reset or erase a person who also works
  for B. mt-12 splits them: membership acts (remove a member, change the role held here) belong to the
  organization; identity acts (lock, reset the second factor, erase the account) stay with the person and
  with the host's command line: the platform operator sees no users (OQ-8), so it is not a path for them.
  That split is a change of who may do what and is specified under a checkpoint.
- The last-administrator invariant and the lockout alert become per organization in mt-8.
- Convergence phase 2's options A and B (legal entities in scope) sit below the tenant and are not built here.

## Audit trail (roadmap 0.7, OQ-7)

- `audit_log.organization_id`, nullable, stamped by the writer from the context: the change-capture listener,
  the access-log listener and every `AuditLogger` call pass through one writer.
- The timeline, a record's history and every filter take the tenant predicate and an index the plan test names: led by the
  organization for the timeline, the action and the kind of actor; the existing ones for the actor, the resource, the
  correlation and the level, which narrow to a few rows first.
- A row with no organization (a failed sign-in for an unknown address, anonymous traffic, a scheduler act) is
  shown to no organization and not to the platform operator. It is attributed only when the acting session or the
  affected row clearly names an organization. An administrator of A reading the trail sees A's rows only.
- The prune and the reconcilers are platform sweeps, on the sweep connection. The actor and resource anonymisers run on the
  application's, inside the erasure's transaction, and reach the rows that name the person through a second arm of the policy. The closed mutation
  set of `SanctionedLogMutationGateTest` does not grow.
- `AuditMetadataKey` gains no organization key: the column carries it.

## Erasure across organizations (OQ-6 (c))

- Each customer organization is a controller of its own records; a request addressed to A cannot erase B's.
- **Removal from an organization** deletes the membership and anonymises the person's references in
  that organization's rows (audit actor and resource, document uploader and custody actor, invitations);
  **erasure of the identity** remains what it is today and is reachable when no membership remains or at the
  person's own request.
- `PersonReferenceSource` gains the organization axis so the reconciler can report a reference in A that no
  membership in A backs.
- `event_store` anonymisation keeps keying on the person id; the tenant column lets it be bounded to one
  organization's streams.
- Crypto scopes are per resource or per identity and stay as they are; a `Document` or `BankAccount` scope
  belongs to exactly one organization through its row, a `TotpFactor` scope to the identity.

## Documents and Images

- Rows carry the organization; storage keys do not (decision in the memlog). Conservation, custody and the
  erasure ledger rules of `docs/adr/documents-custody-log.md` are unchanged.
- The custody log's one sanctioned mutation and the ingest lock order are untouched; the tenant column is set
  on append and never updated.
- The scan sweep, the reaper and the completion sweep are platform sweeps in G4.
- `GET /images/{imageId}`: `image-read-route-contract` D1 settled that the route carries no object-level
  check. Tenancy tightens it: an image of B is absent for A. mt-7 amended D1. An avatar is of nobody and
  is read through its person's route alone (`docs/adr/tenancy-model.md` D18).

## Keyset cursors

The fingerprint's first member is the real organization (`QueryExecutionTrace::$organizationId`, mt-3), so a cursor
minted under A fails its fingerprint under B. This changes every fingerprint: outstanding cursors are invalidated once, which is
acceptable with no production. Builds on PR #1418's sealed cursor.

## Rate limiters and caches

Limiters keyed on an identity, an email, a selector or a client address stay: none of those is tenant-owned.
`api/.tenant-shared-state` classifies each of the 18, the caches the application reads and the statics of its code (ADR
`tenancy-model.md` D24). One key may be a tenant-owned id, that of an
invitation in `token_action_per_selector`, spent before any organization is known. Per-organization quotas are a non-goal.

## Realtime

Topics carry the organization (`urn:erpify:org:{organizationId}:backoffice:banks`); the subscriber cookie
lists only the session organization's topics, of every feed the caller may read; the publisher takes the organization from the event, not from
ambient context (mt-10). The organization id appears in a topic IRI, which the Mercure hub logs: an
organization id is not a person, and the residual is recorded with the existing Mercure log entry in §7.

## PWA and the contract

- No tenant in any path or request; `api/openapi.json` changes only where `/me` gains the active organization
  (PR #1417 adds the profile read).
- A switcher appears for a person with several organizations (mt-13, after mt-12). For one organization the PWA
  shows its name and nothing else changes.
- Problem types: a cross-tenant id is `not-found`; no new `type` is minted.

## Operations

- `organization:provision` creates the second and later organizations; `organization:administrator:create`
  takes `--organization` (mt-11). A platform operator registers one from a screen through the same use case
  (mt-16, mt-17).
- A shared database is backed up and restored whole. Restoring one organization, exporting one organization
  and offboarding one are not possible with the current tooling; recorded as residuals in §7 by mt-11 and
  named in Non-goals. The Documents erasure ledger replay stays installation-wide.
- Logs, Sentry and the observability stream gain the organization id as a field where the correlation id
  already travels, so an incident can be bounded to a customer (mt-1).

## Migration with no production data

Order: Bank (mt-3), then BankAccount, Documents, Images, identity plane and audit in any order (mt-5 to mt-9).
Each migration adds the column nullable, backfills from the installation's only organization, then sets
`NOT NULL`, the foreign key, the per-organization uniques and the tenant-led indexes; `down()` restores the
previous uniques and drops the column. The backfill aborts when the installation holds zero or several
organizations. Dev and test databases with no organization run `organization:provision` first (the fixtures
do). From the first production deployment the two-release expand and contract of Phase H applies.
