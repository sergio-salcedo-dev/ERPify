# Isolation options and their cost in this codebase

Two questions, in this order. Both are the owner's (OQ-1, OQ-2). Counts come from `brownfield.md`.

## 1. Does the application need tenancy at all? (OQ-1)

| Option | What it is | Cost here | What it buys |
| --- | --- | --- | --- |
| (a) One stack per customer | Each customer gets its own compose project: database, API, PWA, worker, scheduler, scanner, preview sidecar, Mercure. `organization:provision` runs once per stack, as today. | No application code. Per customer: one host or one slice of a host, one backup and restore drill, one certificate, one upgrade and migration run, one secret set, one erasure ledger. Upgrades fan out to N stacks. | The strongest isolation there is, by construction. Per-customer restore, export and offboarding are trivial. This epic is not needed. |
| (b) Shared stack, application tenancy | One stack serves every organization; every tenant-owned row carries the organization. | This epic: 12 tenant-owned tables, 204 query sites, 69 routes, 23 commands, 34 handlers. A defect is a cross-customer disclosure. | One upgrade, one backup, a new customer costs one CLI call. Small customers are affordable. |
| (c) Application tenancy, dedicated stack on request | (b), and a customer who needs it gets a stack of their own, which the per-project compose naming already allows. | The same as (b). | (b), plus an answer for the customer who demands physical separation. |

**Recommendation: (c).** The roadmap describes a multi-company SaaS for small and mid-sized builders and
calls Phase H the prerequisite for a second customer; a full stack per small customer prices them out, and
every module built before tenancy is one more to migrate after it (9 business tables today, 24 planned
back-office modules). Stated honestly: with a handful of large customers and no self-service ambition, (a) is
cheaper, safer and immediate. If the owner picks (a), this epic reduces to mt-11's provisioning notes and the
folder closes.

## 2. How is isolation enforced inside one stack? (OQ-2)

### (1) Explicit column and explicit predicate

Every repository names `organization_id = :organizationId`. Auditable in review and readable by a source gate.
Cost: all 204 query sites are visited once, 38 ORM lookups by id must become queries that carry the tenant
(`find($id)` cannot express it). Weakness: a forgotten predicate leaks and nothing at runtime notices; the
source gate reads text and cannot judge a statement assembled at runtime (`isolation-gates.md`).

### (2) Doctrine SQL filter

One filter appends the predicate to every ORM query. Implicit and cheap for the 90 ORM sites, and blind to
the 114 raw DBAL calls (56%), which is where Documents (17 files), the audit trail and the event store live.
`getReference`, native queries and DQL with the filter disabled bypass it; a filter is also a per-request
toggle a sweep must switch off, and nothing shows in the code under review. Discarded as the primary
mechanism: it covers the minority of this codebase's queries and hides the rule where it does apply.

### (3) PostgreSQL row-level security

A policy per table compares `organization_id` with a per-connection setting. Enforced by the database for ORM
and raw SQL alike. Costs measured against this tree:

- **Role split first.** The application connects as a superuser, which bypasses every policy. A runtime role
  (no superuser, no `BYPASSRLS`, not the table owner, or tables under `FORCE ROW LEVEL SECURITY`) and an owner
  role for migrations must exist in dev, both test lanes, CI, the rehearsal overlay and prod.
- **Worker mode.** The connection outlives the request, so a session-level setting leaks into the next
  request on that worker unless it is set at the start of every request, message and command and cleared at
  the end; `SET LOCAL` only helps inside a transaction, and many reads run outside one. No pooler exists, so
  session scope is otherwise safe; adding one later in transaction mode would break it and is recorded as a
  constraint on that decision.
- **Tenant-less work.** Schedules, prunes, the scan sweep, projections, reconcilers and erasure run across
  organizations. Each needs an explicit, registered way to see all rows (a second connection on a bypass role),
  and that path is the new place a leak can hide.
- **Append paths.** `event_store` and `audit_log` need `WITH CHECK` policies so an insert cannot stamp another
  organization; rows with no organization need a policy of their own.
- **Test lanes.** `FixturesContext` drops and clones a database, fixtures and `TRUNCATE` run as owner, and a
  functional test must set the context before it seeds.
- **Diagnostics.** A missing context returns zero rows, which reads as an empty list; the application-level
  fail-closed check is what turns that into an error.

Alone it would also leave uniqueness, indexes and the fingerprint untouched: the column and tenant-led
indexes are needed in every option but (4).

### (4) Schema or database per tenant

No column and no predicate. Cost: 29 tables times N, migrations fanned out and partially failing, Doctrine
bound to one schema per request (`search_path` switching in worker mode has the leak problem of (3) with no
policy behind it), one messenger queue, scheduler, projection checkpoint and erasure ledger per tenant, and
cross-tenant platform sweeps rewritten as loops. Discarded: it carries most of the operational cost of option
(a) of question 1 without its isolation of processes and secrets.

### (5) Explicit column, gated predicate, row-level security behind it

(1) as the rule a reviewer and a gate can read, (3) as the control that holds when (1) is forgotten. This is
the only combination that meets Phase H's acceptance as written: a tenant-scoped query cannot return another
organization's rows even when a repository forgets its filter.

**Recommendation: (5), staged.** mt-3 scopes Bank with the explicit predicate and its gate; mt-4 builds the
role split and the policy on `bank` alone and proves the worker-mode reset through the running Caddy before
any other context depends on it. If mt-4 shows the reset or the test lanes cannot be made reliable, the epic
continues on (1) with its gate and the harness, and the residual is recorded in
`PRODUCTION_SECURITY_CHECKLIST.md` §7 rather than implied closed.

| | (1) | (2) | (3) | (4) | (5) |
| --- | --- | --- | --- | --- | --- |
| Covers raw DBAL (114 calls) | yes, by hand | no | yes | yes | yes |
| Holds when a query forgets | no | ORM only | yes | yes | yes |
| Readable in review | yes | no | policy only | n/a | yes |
| New infrastructure | none | none | roles, per-connection setting | per-tenant schemas | roles, per-connection setting |
| Query sites touched | 204 | about 114 | 0, plus sweeps | 0, plus sweeps | 204 |
