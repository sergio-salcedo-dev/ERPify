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
bank_account             => tenant-owned
image                    => tenant-owned :: with rows of nobody, shown by proven key id: a person's avatar
identity_user            => identity
audit_log                => shared-log :: organization_id nullable :: held by policy
event_store              => shared-log :: tenant_id nullable :: held by policy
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
  a nullable column has it, and one stating `organization_id nullable` owes `held by policy`: the foreign key, an index led
  by the column and one forced policy whose text the gate compares (`event_store`, whose column is `tenant_id`, has three,
  one per command, compared by text too); an `unscoped until mt-N` suffix is the only way a tenant-owned table may lack the
  column. A `tenant-owned` line that says
  `with rows of nobody, shown by proven key <column>: <reason>` (`image`) has the column nullable instead, and still owes the
  foreign key, the index and the policies of that shape; without the clause a nullable column is refused, and with it a column
  that is `NOT NULL` or a table whose policies are not of that shape is.
  `no policy until mt-<n>: <reason>` is the only way it may lack its policy. mt-15 asserts none of either remains.
- **Entity side:** every Doctrine entity mapped to a `tenant-owned` table declares an `organizationId`
  property, and the property is constructor-set with no setter (an organization never changes).
- **Blind:** it never judges a classification. `platform` over a business table passes, and review is the only
  control on that direction.

## G2. Predicate gate: a tenant-owned query names the tenant (`make php.lint.tenancy`, kernel-free)

Reads `api/src` with `token_get_all`.

- **ORM:** each owned source of a query (`from`, `join`, `update`, `delete`, whoever made the builder) owes a condition of
  its own, `<alias>.organizationId = :organizationId`, that no `OR`, `NOT` or later call weakens. `find()`,
  `getReference()` and `getRepository()` on such an entity are refused outright: a lookup by id alone is the cross-tenant
  read, so a repository loads by `(organizationId, id)` through a query. An entity named through a constant or a variable
  is refused as if it were owned.
- **SQL and DQL:** each owned table a statement names, wherever it names it, owes a comparison of its own column with a
  bound value. An insert names the column instead, and an upsert may only meet a row of the same owner.
- **Exemptions:** `api/.tenant-bypass-allowlist`, one line per **method** and reason, so a second query added beside an exempt one is still refused (platform sweeps: the scan
  sweep, prunes, projections, reconcilers, erasure). The gate rejects a line that is not live: the method must
  exist and still hold a tenant-owned statement without the predicate.
- **Falsified on the tree** when written: a planted query without the predicate, a predicate in a comment, a
  `find()` on a tenant-owned entity, a grouped import alias and a stale allowlist line each red it.
- **Blind:** the header of `api/.tenant-bypass-allowlist`, each line pinned in `TenantPredicateBlindSpotGateTest`. G3 and
  G4 exist for these.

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
- **Blind:** the registry's header lists it. Mails get their own assertions in mt-3 and mt-8, realtime in
  `RealtimeIsolationAtTheHubTest`, which reads the streams of a real hub;
  commands and handlers are G4's.

## G4. Entry-point registry: `api/.tenant-entry-points` (`make php.lint.tenancy`)

Every `#[AsCommand]`, every `#[AsMessageHandler]` and every message a schedule emits, derived by reflection:

```
Erpify\…\RefreshRealtimeOnBankChanged     => tenant-bound :: stamp
Erpify\…\ScanDueDocumentsMessage          => platform :: every document whose scan is due
organization:provision                     => platform :: creates the tenant
iam:invitation:create                      => tenant-bound :: --organization
```

- `tenant-bound :: stamp` requires the handler to carry `#[TenantBound]`, which is all the gate reads: that the
  message was stamped and the context restored is behaviour, held by `TenantStampPropagationFunctionalTest`. A
  message a schedule emits may not reach such a handler; `tenant-bound :: --organization` requires the command to declare the option
  and refuse to run without it when the installation holds more than one organization.
- What a `platform` handler or command does to a tenant-owned table is G2's to judge and not this gate's: G2 reads the
  method that holds the query, whoever calls it, and that method is what `api/.tenant-bypass-allowlist` exempts.
- **Blind:** it proves the declaration, never the wiring, nor that a handler uses the context it was given.

## G5. Database enforcement (mt-4)

As built, all in `make php.lint.tenancy`:

- **Presence** (`TenancyTablePolicyGateTest`, with G1's rules; `TenancyPolicyShapeGateTest` shows each wider policy refused): every `tenant-owned` table G1 does not owe has row security
  forced and exactly one policy, permissive, for every command, whose `USING` and `WITH CHECK` are the recipe's expression.
  A line with `read by proven key <column>: <reason>` (`membership`, `iam_session`, `iam_invitation`) has exactly one more,
  `FOR SELECT`, whose expression names that column; any other second policy, and any third, is refused.
  A line with `with rows of nobody, shown by proven key <column>: <reason>` (`image`) has two of its own: one for every command
  that reads and changes the organization's rows alone, refuses to answer a connection that acts for nobody, and lets that
  connection insert a row of nobody; and one `FOR SELECT` that shows a row of nobody, and never an organization's, by that
  column.
  Nothing in `public` reads a table as its owner: no view without `security_invoker`, no materialized view, no `SECURITY
  DEFINER` function.
  A line may owe the policy alone: `no policy until mt-<n>: <reason>`. The role is asked of the server at every boot
  (`database:roles:assert`) and in `RowSecurityEfficacyGateTest`, since a role declared in compose and a role connected are
  different claims.
- **Estimate** (`RowSecurityEstimateGateTest`, the same provider): over 200 organizations the planner expects the rows an
  organization has in each table within an order of magnitude, through the policies' own text on a table without indexes. The same text written bare is shown to
  fail, and the event names of `event_store` are as many as the code declares. The
  plans of the real statements have their own tests.
- **Efficacy** (`RowSecurityEfficacyGateTest`, provider fed by G1): through the runtime connection, a `SELECT` with no
  predicate returns only the context's organization and no rows with none, and an `INSERT` or an `UPDATE` that stamps another
  organization is refused.
- **Projection** (`ProjectedPersonEventGateTest`): only `DbalEventStore::stream()` reads
  events across organizations, by the names of the registered projectors, none of them an event about a person.
- **Reset, requests** (`RowSecurityResetGateTest`): requests through a FrankenPHP the test starts, one worker
  in `prod` mode with a persistent connection: the first organization reads and ends in one of seven ways (by itself, an
  exception, a transaction left open or rolled back, a savepoint rolled back, a dropped connection, a query once the answer
  has left), and the very next request is an anonymous one of the application. The test resets nothing itself. Not the development stack's Caddy, which was
  the plan: there a listener closes the connection at every request, so a green would say nothing. It asserts that both
  requests used the same backend and that the idle connection still held the first organization.
- **Reset, messages**: `TenantStampPropagationFunctionalTest`, consecutive messages on one worker.
- **Holders** (`DatabaseRoleHoldersGateTest`): who names the `sweep` connection, by any spelling of its injection, the driver's
  native handle, the setting or the owner's URL in `api/src` and `api/config`, and that the server process drops both
  credentials. `SweepConnectionHoldersGateTest` asks the compiled container the same question, service locators included.
- **No filtered queue**: the `sweep` connection sets `row_security = off`, so a role the policies hold gets 42501 and not an
  empty list (`DocumentSweepsAcrossOrganizationsFunctionalTest`, which also makes that connection read-only while the sweeps run).
- **Boot** (`DatabaseRoleBootGateTest`): runs the entrypoint with a stand-in `php`: provision, migrate, provision again, then the
  check as the application itself, whose refusal starts no server; and no start without the owner's URL.
- **Blind:** a pooler in transaction mode, the sweep connection, a database-side writer, an SQL injection that sets the organization itself, and a policy
  whose expression is wrong in a way two organizations do not exercise.

## What no gate here proves

That a classification is right; that a platform sweep, which sees every organization by design, does not hand
one organization's row to another's user; that a backup, a log sink or an object store separates
organizations. Those are review's and `PRODUCTION_SECURITY_CHECKLIST.md` §7's.
