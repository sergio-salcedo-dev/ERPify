---
id: SPEC-multi-tenancy
companions:
  - brownfield.md
  - isolation-options.md
  - isolation-gates.md
  - cross-cutting.md
  - story-plan.md
  - ../../../docs/saas-production-roadmap.md
  - ../../../docs/adr/identity-invitation-lifecycle.md
  - ../../../docs/adr/authorization-model-boundaries.md
  - ../../../docs/adr/rbac-authorization-model.md
sources: []
---

> **Canonical contract.** This SPEC and the files in `companions:` are the complete, preservation-validated contract for what to build, test, and validate. Source documents listed in frontmatter are for traceability — consult them only if you need narrative rationale or prose color this contract intentionally omits.

# Operational multi-tenancy (SaaS roadmap Phase H; roadmap modules 0.3, 0.7, 1.1)

## Why

A mandate the product set for itself, with an opportunity cost that grows every week. ERPify is described as
a multi-company SaaS, and Phase H is the stated prerequisite for a second customer; today `Organization` and
`Membership` exist, the session's organization id is read into a context that no query uses yet, and no
business table is scoped. One installation can serve exactly one company. Every module built before tenancy must be migrated
after it: nine business tables and 204 query sites today (`brownfield.md`), twenty-four planned back-office
modules tomorrow. The work is authorization, so a defect is one customer reading another's data.

## Capabilities

- **CAP-1**
  - **intent:** Every tenant-owned row belongs to exactly one organization.
  - **success:** All 29 tables are classified in a registry, every tenant-owned one carries `organization_id NOT NULL` with a tenant-led index, and `make php.lint.tenancy` turns red on an unclassified table or a tenant-owned table without the column.
- **CAP-2**
  - **intent:** A member of one organization can never read, change, delete or infer the existence of another organization's data through any route.
  - **success:** A two-tenant functional harness derived from the route manifest proves for every tenant-scoped route that another organization's id answers 404 identical to an absent one, no foreign id appears in any list, search or cursor page, the foreign row is unchanged after a write attempt, and a value the other organization already holds is accepted rather than answered 409.
- **CAP-3**
  - **intent:** The tenant is known at every entry point, or the entry point is declared tenant-less.
  - **success:** Every route, console command, message handler and schedule message is classified in a registry, a queued message is handled under the organization that dispatched it, and a tenant-owned repository reached with no tenant throws instead of returning rows.
- **CAP-4**
  - **intent:** Isolation holds when a query forgets its predicate.
  - **success:** With the predicate removed from a repository the database still returns no row of another organization, an unset context returns zero rows, every tenant-owned table has a policy, and the runtime role is neither superuser nor `BYPASSRLS`.
- **CAP-5**
  - **intent:** A reader of the audit trail sees only the trail of their own organization.
  - **success:** The timeline, a record's history and every audit filter return no row attributed to another organization, proven by the harness and by a plan test over a tenant-led index.
- **CAP-6**
  - **intent:** Asynchronous work, projections and realtime updates stay inside the tenant.
  - **success:** The banks total is per organization and survives a rebuild, a notification mail goes only to the organization of the changed row, and a Mercure subscriber of one organization receives no update about another.
- **CAP-7**
  - **intent:** A further organization and its first administrator are provisioned on a running installation, from the host's command line; the same use case serves the platform screen (CAP-11).
  - **success:** The new administrator signs in and sees empty lists, and the first organization's data, sessions and administrators are unchanged.
- **CAP-8**
  - **intent:** A person belongs to several organizations and works in one at a time with the role held there.
  - **success:** One identity with two memberships signs in, switches organization, and each permission check answers with the role of the active membership.
- **CAP-9**
  - **intent:** An organization removes a person from its own data without touching another organization's records.
  - **success:** After the removal no row of that organization names the person, the other organization's rows and the person's sign-in are intact, and the reconciler reports zero divergence for both.
- **CAP-10**
  - **intent:** A new table, route, command, handler or query cannot merge unscoped.
  - **success:** A planted unclassified table, a tenant-owned table without the column, a repository query without the tenant predicate, an unclassified route and an unclassified handler each turn a gate red in `make php.quality`.
- **CAP-11**
  - **intent:** A platform operator, a principal above every organization and a member of none, registers organizations from a screen and sees only their records.
  - **success:** The operator signs in through a boundary of their own with a second factor, lists each organization's name, state and first administrator, and registers one whose administrator then signs in; every route of an organization refuses the operator, every platform route refuses an organization's administrator, and no operator request reads a bank, a document, a user or an audit row of any organization.

## Constraints

- **The tenant is the Organization, by id.** UUID v7, `Uuid::ensure()` at the edge, never a typed relation; the physical foreign key is kept by a `postGenerateSchema` listener; every new GUID column gets its `non-person` line in `api/.person-reference-policy`.
- **The tenant never comes from the client.** No organization id in a path, query string, body or header; it is read from the server-side session row on each request. OpenAPI paths stay as they are.
- **Cross-tenant equals absent.** 404, never 403; every uniqueness rule a client can probe is per organization, so no status, message or timing tells one organization what another holds.
- **Fail closed.** A tenant-owned read or write with no tenant in context throws; it never widens to every row. Tenant-less execution is explicit: a platform sweep is registered with its reason and works on rows that carry their own organization.
- **Ports and boundaries.** The tenant context is a port in `Shared`; aggregates receive `organizationId` through their factory and it never changes; `Domain/` imports no framework; no context imports `Organization` internals.
- **Every tenant-owned table carries its own column**, children included; a child cannot reference a parent of another organization. Base queries stay fixed-shape with the named placeholder the keyset invariance gate requires.
- **Tenant-led indexes**, each asserted by a plan over a seeded and `ANALYZE`d two-tenant population.
- **The append-only logs keep their closed mutation sets.** Giving `event_store` and `audit_log` a tenant adds no `UPDATE`, `DELETE` or upsert under `api/src`.
- **Each story ships alone and green.** A table (G1) or an entry point (G4) not yet scoped is recorded `unscoped until mt-N`, a table that has the column and not the policy `no policy until mt-N`, a probe a route does not pass yet (G3) `until mt-N`, and the lists only shrink. No second organization can be provisioned, by command or by screen, while any of the three registries holds such a line; what refuses one until mt-11 is `ProvisionOrganization`, which accepts one organization per installation. Since mt-15 the marks do not exist: the parser refuses them.
- **Reversible migrations** that refuse to backfill unless the installation holds exactly one organization. Plan in `cross-cutting.md`.
- **No person id is queued for tenancy's sake**; `api/.persistent-transport-policy` and `api/.credential-proof-policy` stay satisfied by every new message and route.
- **Review.** Every story owes the three review layers; eighteen of the twenty-one owe a recorded adversarial pass (`story-plan.md`).

## Non-goals

- Self-signup, billing, plans, quotas or per-organization rate limits.
- For the platform operator of CAP-11: impersonation, support access to an organization's data, and anything beyond listing and registering organizations (`authorization-model-boundaries` D1). The audit rows of no organization are not shown to the operator either.
- Legal entities beneath an organization and roles per legal entity (convergence phase 2, options A and B); per-organization settings (phase 3).
- Schema-per-tenant or database-per-tenant.
- Restore, export or offboarding of a single organization; moving data between organizations. Recorded as residuals by mt-11.
- Sharing a row between organizations, a platform-wide catalogue of banks.
- Per-organization feature flags or module enablement; custom domains or subdomains per organization.
- Putting the organization into storage keys or encryption scope strings.

## Success signal

- On a running installation an operator provisions a second organization; its administrator signs in, sees empty banks, documents and audit screens, and creates a bank with the short code the first organization already uses. No route, list, cursor, mail, realtime update or audit row of either shows the other's, and a pull request that adds a table or a route without scoping it cannot go green.

## Assumptions

- The tenant is the `Organization`; a legal entity is a later scope beneath it.
- No production data exists when a story runs; from the first production deployment Phase H's two-release expand and contract applies.
- One PostgreSQL instance and no connection pooler; adding one in transaction mode would break a per-connection setting.
- PR #1413, PR #1417 and PR #1418 merge before the stories that build on them (mt-1, mt-8, mt-3).

## Answered Questions

The owner's answers, recorded in the memlog. Options and costs in full: `isolation-options.md`.

- **OQ-1 — Deployment and tenancy model.** (b): one shared application for every company (2026-12-28). A
  dedicated stack for a customer who asks for one, (c), was offered and not taken up: neither chosen nor
  excluded.
- **OQ-2 — Isolation mechanism.** (5): explicit column and gated predicate in the code, with row-level security
  behind it (2026-12-28).
- **OQ-3 — One organization per user, or several.** (b): one account per person, a membership per organization,
  with a switcher (2026-12-28).
- **OQ-4 — Role authority.** (b): roles per organization, on `Membership` (2026-12-28).
- **OQ-5 — Uniqueness scopes and the bank catalogue.** Every organization keeps its own banks and accounts; two
  may hold the same bank or IBAN without learning it (2026-12-28).
- **OQ-6 — Erasure across organizations.** (c): each organization erases the person from its own data; the
  account goes when no organization remains or when the person asks (2026-12-28).
- **OQ-7 — Audit rows with no organization.** Shown to no organization and not to the platform operator;
  attributed only when the session or the affected row clearly names one (2026-12-28).
- **OQ-8 — Who provisions an organization.** A platform screen with a platform user above the organizations, who
  sees only each organization's record (name, state, first administrator) and can register one (2026-12-28). The
  recommendation had been the command line only; support access was offered and not chosen.

How they are delivered (Bank first and the stop condition of mt-4, isolation before several memberships, the email
global with the account, the command line as the bootstrap) is the design's and not the owner's: ADR D13.

## Open Questions

The owner's. A story named under "blocks" does not start until the memlog records the answer.

- **OQ-9 — What the platform operator is** (aggregate boundary). (a) An `Identity` with a flag: reuses sign-in,
  lockout, second factor and recovery as they are; every read, session and administration route over identities
  must then exclude it for ever, and `iam_session` requires an organization the operator does not have. (b) An
  aggregate of its own, with its own table, firewall and session: no route of an organization can reach it by
  construction; costs a second, narrow credential lifecycle (password, second factor, lockout; recovery by
  command line only). (c) An `Identity` plus a separate platform grant: one person holds both with one password;
  one stolen password then reaches both planes. **Recommendation: (b).** Blocks mt-16, and mt-17 through it.
