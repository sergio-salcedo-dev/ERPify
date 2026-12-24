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
`Membership` exist, the session carries an organization id that nothing reads, and no business table is
scoped. One installation can serve exactly one company. Every module built before tenancy must be migrated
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
- **CAP-4** (conditional on OQ-2)
  - **intent:** Isolation holds when a query forgets its predicate.
  - **success:** With the predicate removed from a repository the database still returns no row of another organization, an unset context returns zero rows, every tenant-owned table has a policy, and the runtime role is neither superuser nor `BYPASSRLS`.
- **CAP-5**
  - **intent:** A reader of the audit trail sees only the trail of their own organization.
  - **success:** The timeline, a record's history and every audit filter return no row attributed to another organization, proven by the harness and by a plan test over a tenant-led index.
- **CAP-6**
  - **intent:** Asynchronous work, projections and realtime updates stay inside the tenant.
  - **success:** The banks total is per organization and survives a rebuild, a notification mail goes only to the organization of the changed row, and a Mercure subscriber of one organization receives no update about another.
- **CAP-7**
  - **intent:** An operator provisions a second organization and its first administrator on a running installation.
  - **success:** The new administrator signs in and sees empty lists, and the first organization's data, sessions and administrators are unchanged.
- **CAP-8** (conditional on OQ-3, OQ-4)
  - **intent:** A person belongs to several organizations and works in one at a time with the role held there.
  - **success:** One identity with two memberships signs in, switches organization, and each permission check answers with the role of the active membership.
- **CAP-9** (conditional on OQ-6)
  - **intent:** An organization removes a person from its own data without touching another organization's records.
  - **success:** After the removal no row of that organization names the person, the other organization's rows and the person's sign-in are intact, and the reconciler reports zero divergence for both.
- **CAP-10**
  - **intent:** A new table, route, command, handler or query cannot merge unscoped.
  - **success:** A planted unclassified table, a tenant-owned table without the column, a repository query without the tenant predicate, an unclassified route and an unclassified handler each turn a gate red in `make php.quality`.

## Constraints

- **The tenant is the Organization, by id.** UUID v7, `Uuid::ensure()` at the edge, never a typed relation; the physical foreign key is kept by a `postGenerateSchema` listener; every new GUID column gets its `non-person` line in `api/.person-reference-policy`.
- **The tenant never comes from the client.** No organization id in a path, query string, body or header; it is read from the server-side session row on each request. OpenAPI paths stay as they are.
- **Cross-tenant equals absent.** 404, never 403; every uniqueness rule a client can probe is per organization, so no status, message or timing tells one organization what another holds.
- **Fail closed.** A tenant-owned read or write with no tenant in context throws; it never widens to every row. Tenant-less execution is explicit: a platform sweep is registered with its reason and works on rows that carry their own organization.
- **Ports and boundaries.** The tenant context is a port in `Shared`; aggregates receive `organizationId` through their factory and it never changes; `Domain/` imports no framework; no context imports `Organization` internals.
- **Every tenant-owned table carries its own column**, children included; a child cannot reference a parent of another organization. Base queries stay fixed-shape with the named placeholder the keyset invariance gate requires.
- **Tenant-led indexes**, each asserted by a plan over a seeded and `ANALYZE`d two-tenant population.
- **The append-only logs keep their closed mutation sets.** Giving `event_store` and `audit_log` a tenant adds no `UPDATE`, `DELETE` or upsert under `api/src`.
- **Each story ships alone and green.** A table or route not yet scoped is recorded `unscoped until mt-N`; the lists only shrink; no second organization can be provisioned while either is non-empty.
- **Reversible migrations** that refuse to backfill unless the installation holds exactly one organization. Plan in `cross-cutting.md`.
- **No person id is queued for tenancy's sake**; `api/.persistent-transport-policy` and `api/.credential-proof-policy` stay satisfied by every new message and route.
- **Review.** Every story owes the three review layers; fourteen owe a recorded adversarial pass (`story-plan.md`).

## Non-goals

- Self-signup, billing, plans, quotas or per-organization rate limits.
- A platform operator principal, a platform back office or impersonation (`authorization-model-boundaries` D1).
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

## Open Questions

Each is the owner's. Options and costs in full: `isolation-options.md` (OQ-1, OQ-2) and `cross-cutting.md`. A
story named under "blocks" does not start until the memlog records the answer.

- **OQ-1 — Deployment and tenancy model.** (a) one stack per customer: no application code, strongest isolation, per-customer host, backup, upgrade and secrets; this epic is unnecessary. (b) one shared stack with application tenancy: this epic. (c) application tenancy, with a dedicated stack still available to a customer who needs one. **Recommendation: (c).** Blocks every story.
- **OQ-2 — Isolation mechanism.** (1) explicit column and predicate; (2) Doctrine SQL filter, blind to 114 of 204 query sites; (3) row-level security alone; (4) schema or database per tenant; (5) explicit column and gated predicate with row-level security behind it. **Recommendation: (5), proven on Bank first with a stated stop condition.** Blocks mt-3 to mt-15; mt-1 and mt-2 do not depend on it.
- **OQ-3 — One organization per user, or several** (aggregate boundary). (a) one membership per user, as today: simplest; a person working for two companies needs two addresses. (b) one global identity with a membership per organization: needs a switcher, roles per membership and a split of user administration. (c) an identity per organization, email unique per organization: sign-in must name the organization first. **Recommendation: (b), delivered after isolation.** Blocks mt-12, mt-13; shapes mt-7, mt-8, mt-14.
- **OQ-4 — Role authority** (aggregate boundary). (a) roles stay on `User`: an administrator of one organization is an administrator of every organization they belong to. (b) roles move to `Membership`, reopening #549 as `authorization-model-boundaries` D2 foresaw. **Recommendation: follows OQ-3; (b) if OQ-3 is (b).** Blocks mt-12.
- **OQ-5 — Uniqueness scopes and who owns the bank catalogue** (aggregate boundary). Each organization keeps its own banks, with name, short code, IBAN and idempotency keys unique per organization; or banks are one platform catalogue, which needs a maintainer that does not exist. Email stays global while the identity is. **Recommendation: per organization.** Blocks mt-3, mt-5.
- **OQ-6 — Erasure across organizations** (who may see whose data). (a) only today's identity erasure: one organization's request would erase another's records. (b) only removal per organization: the account is never erased. (c) both: an organization erases within its own rows; the identity is erased when no membership remains or at the person's request. **Recommendation: (c).** Blocks mt-14.
- **OQ-7 — Audit rows with no organization** (who may see whose data): failed sign-ins for an unknown address, anonymous traffic, scheduler acts. Shown to no organization, or attributed when one can be resolved. **Recommendation: nullable column; a row with none is shown to no tenant; attribution only from the acting session or the affected row.** Blocks mt-9.
- **OQ-8 — Who provisions an organization.** CLI on the host only, or a platform principal with a screen. **Recommendation: CLI only.** Blocks mt-11.
