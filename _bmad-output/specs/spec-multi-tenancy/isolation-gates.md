# The gates that hold isolation

Four controls with different eyes. None is sufficient alone; each lists what a green does not prove. Engines
live in `api/tests/Support/`, kernel-free gate tests in `api/tests/Unit/Gate/`, each classified in
`api/.artifact-gate-placement`; one that needs the database sits in `api/tests/Functional/Gate/`, outside that
registry. All are wired into `php.quality` and `php.quality.dry-run`.

## G1. Table registry: `api/.tenancy-table-policy` (`make php.lint.tenancy`)

One line per table:

```
bank                     => tenant-owned
document_custody         => tenant-owned
bank_account             => tenant-owned :: unscoped until mt-5
identity_user            => identity
audit_log                => shared-log :: organization_id nullable
dek_keystore             => shared-log :: keyed by scope
projection_checkpoint    => platform :: one row per projector
```

- **Universe** is asked of the migrated test database (`information_schema.tables`), not of Doctrine
  metadata: `event_store`, `audit_log`, `dek_keystore`, `messenger_messages` and others are raw-DBAL tables a
  metadata walk does not return. The gate is therefore a functional test and fails, rather than skips, with no
  database.
- **Directions:** every table classified; no line for a table that is gone; a `tenant-owned` table has
  `organization_id uuid NOT NULL`, a foreign key to `organization`, at least one index led by it, and no unique
  index that omits it unless the line says `global-unique <index>: <reason>`; a `shared-log` line stating
  a nullable column has it; an `unscoped until mt-N` suffix is the only way a tenant-owned table may lack the
  column, and mt-15 asserts none remains.
- **Entity side:** every Doctrine entity mapped to a `tenant-owned` table declares an `organizationId`
  property, and the property is constructor-set with no setter (an organization never changes).
- **Blind:** it never judges a classification. `platform` over a business table passes, and review is the only
  control on that direction.

## G2. Predicate gate: a tenant-owned query names the tenant (`make php.lint.tenancy`, kernel-free)

Reads `api/src` with `token_get_all`.

- **ORM:** a file that builds a query (`createQueryBuilder`, `createQuery`) over an entity G1 maps to a
  tenant-owned table must bind `:organizationId` in that query. `find(`, `findBy(`, `findOneBy(` and
  `getReference(` on such an entity are refused outright: a lookup by id alone is the cross-tenant read, so a
  repository loads by `(organizationId, id)` through a query.
- **Raw SQL:** a string literal containing `FROM`, `JOIN`, `INTO`, `UPDATE`, `DELETE FROM` or `TRUNCATE`
  followed by a tenant-owned table name must sit in a statement whose literals also contain `organization_id`.
- **Exemptions:** `api/.tenant-bypass-allowlist`, one line per **method** and reason, so a second query added beside an exempt one is still refused (platform sweeps: the scan
  sweep, prunes, projections, reconcilers, erasure). The gate rejects a line that is not live: the method must
  exist and still hold a tenant-owned statement without the predicate.
- **Falsified on the tree** when written: a planted query without the predicate, a predicate in a comment, a
  `find()` on a tenant-owned entity, a grouped import alias and a stale allowlist line each red it.
- **Blind, by construction:** a statement assembled from constants, `sprintf` or concatenation across
  literals (Documents does this; the per-table grep is a lower bound); a table name taken from metadata; a
  predicate that binds the wrong value; an `OR` that escapes the predicate's precedence; a query in a file the
  walk does not classify as touching a tenant-owned table. G3 and G4 exist for these.

## G3. Two-tenant functional harness (`make php.unit`, functional suite)

Proves behaviour, route by route, and covers a new route by construction.

- **Registry** `api/.tenant-isolation-policy`, one line per route name of `api/.route-manifest.json`:
  `tenant-scoped :: <clause>...`, `identity-scoped` (acts only on the caller: `/me`, sessions, the caller's avatar),
  `anonymous` (must also match `api/.public-access-exemptions`) or `platform`. Each clause is one probe, and one that
  does not pass yet ends in ` until mt-N`. Completeness and staleness are checked against the manifest, so a new route
  fails until it is classified. The clause grammar, and how a story settles a clause, are in the registry's header and
  nowhere else.
- **Each clause is judged alone:** a settled one must pass and an owed one must fail, so a clause that an earlier
  story settles loses its mark then. What a run shows able to fail is therefore the owed clauses; a settled one was
  shown so once, by breaking production, and the story file records it. The kernel-free half, registry against
  manifest, OpenAPI, sort maps and field maps, is `TenantIsolationPolicyGateTest` in `make php.lint.tenancy`.
- **Every probe starts with a control:** the same request, sent by the organization that owns what it names, has to
  succeed. A read has to show something of its own and a write has to change its own rows, and the row the other
  organization then names has to be there to compare. A `5xx` or a `429` is a failure and never a refusal.
- **Seed:** two organizations, each with two administrators, a member, somebody invited and one row of every
  tenant-owned aggregate, built through the domain factories, with a different number of banks each; and one audit
  entry that belongs to neither. Sentinel values, never counts alone: a purge and reload restores a count.
- **Generic probes**, run for every `tenant-scoped` route with a data provider:
  1. **Foreign id** in the path, or in the query string as a parameter or a filter. Organization A's session,
     organization B's id: the answer equals, in status, headers and body, the answer for an id that does not exist.
     That is 404, except where the line declares what the route answers about an absent id (409 for the predecessor of a
     version, 410 for an upload). A route that refuses some states is asked about a row in each.
  2. **No effect.** B's rows, its events, its audit rows, its keys, its erasure-ledger entries and its stored
     documents are unchanged, compared by content.
  3. **Collections.** Every list and search route, every sort and each page of a cursor walk, from both
     organizations: every row the seed gave the caller, no sentinel of the other, and apart from that a count equal to
     the caller's own rows and a cursor that is an invalid one for the other organization.
  4. **Foreign id in the body.** The UUID-formatted request properties are derived from `api/openapi.json`;
     each must have a probe sending B's id (a bank account naming B's bank, evidence naming B's document), and
     a new UUID property without one fails. Operations listed in `api/.openapi-untyped-operations` declare
     theirs by hand in the registry line.
  5. **Uniqueness.** A value B already holds (bank short code, IBAN, idempotency key) is answered under A exactly as a
     free one, once every id and value sent are put aside. B itself is refused the repeat.
- **After every write that succeeds,** each new row of a table with an `organization_id` carries the caller's.
- **Per-route probe** only where a route has no id and no collection (an export, a counter): the registry line
  names the assertion, and both organizations ask.
- **Blind:** the registry's header lists it. Mails and realtime get their own assertions in mt-3, mt-8 and mt-10;
  commands and handlers are G4's.

## G4. Entry-point registry: `api/.tenant-entry-points` (`make php.lint.tenancy`)

Every `#[AsCommand]`, every `#[AsMessageHandler]` and every message a schedule emits, derived by reflection:

```
Erpify\…\RefreshRealtimeOnBankChanged     => tenant-bound :: stamp
Erpify\…\ScanDueDocumentsMessage          => platform :: every document whose scan is due
organization:provision                     => platform :: creates the tenant
iam:invitation:create                      => tenant-bound :: --organization :: unscoped until mt-8
```

- `tenant-bound :: stamp` requires the handler to carry `#[TenantBound]`, which is all the gate reads: that the
  message was stamped and the context restored is behaviour, held by `TenantStampPropagationFunctionalTest`. A
  message a schedule emits may not reach such a handler; `tenant-bound :: --organization` requires the command to declare the option
  and refuse to run without it when the installation holds more than one organization.
- From mt-3, which writes `api/.tenant-bypass-allowlist` with G2: a `platform` handler or command must appear there
  if it touches a tenant-owned table.
- **Blind:** it proves the declaration, never the wiring, nor that a handler uses the context it was given.

## G5. Database enforcement (mt-4)

- **Presence:** `pg_policies` holds a policy for every `tenant-owned` table of G1 and each has row security
  forced; the runtime role answers `rolsuper = false` and `rolbypassrls = false` (asked of the server, since a
  role declared in compose and a role connected are different claims).
- **Efficacy:** through the runtime connection, `SELECT … FROM <table>` with no predicate returns only the
  context's organization, returns zero rows with no context, and an `INSERT` stamping another organization is
  refused. Run for every tenant-owned table from one data provider fed by G1.
- **Reset:** two consecutive requests through the running Caddy on one worker, the second with no session,
  prove the setting of the first is gone; the same for two consecutive messages on the worker.
- **Blind:** the bypass connection, a database-side writer, and a policy whose expression is wrong in a way
  the two seeded organizations do not exercise.

## What no gate here proves

That a classification is right; that a platform sweep, which sees every organization by design, does not hand
one organization's row to another's user; that a backup, a log sink or an object store separates
organizations. Those are review's and `PRODUCTION_SECURITY_CHECKLIST.md` §7's.
