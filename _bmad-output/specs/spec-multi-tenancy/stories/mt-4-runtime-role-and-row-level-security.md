---
title: 'mt-4: Runtime database role and row-level security, proven on Bank'
type: 'feature'
created: '2026-12-28'
status: 'in-review'
baseline_commit: '17971072'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/cross-cutting.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/isolation-gates.md'
  - '{project-root}/docs/adr/tenancy-model.md'
---

## Intent

**Problem:** Bank is held to one organization by a predicate each query writes by hand. A query that forgets it, or that no
gate can read, answers with everybody's rows, and the application connects as a superuser, which no policy holds.

**Approach:** the application connects as a role that owns nothing and bypasses nothing; the database holds `bank` and
`bank_count` to the organization of the connection; the connection takes it from the unit of work, statement by statement.

## The stop condition, measured first

**The organization on a connection cannot outlive its request or its message.** The epic goes on.

**The evidence is the committed gate**, `RowSecurityResetGateTest`: it starts a FrankenPHP of its own in `prod` mode (one worker,
one persistent connection, its backend pid read at each step). The first organization reads and its request ends in one of the
ways below; the very next request on that worker is an anonymous `GET /api/v1/backoffice/banks` through the whole application.
The test calls no resetter. The development stack cannot show this: there a listener closes the connection at every request.

| How the first organization's request ended | Next request, nobody signed in |
| --- | --- |
| by itself | 401; no organization in the database, 0 banks; same backend |
| an exception | same |
| a transaction left open | same |
| a transaction rolled back | same |
| a savepoint rolled back | same |
| the connection dropped and opened again | same, on the second backend |
| a query once the answer has left | same |

What the idle connection *holds* after the first request is still that organization. No statement can run under it: the value is
compared before each one. Only the driver's native handle goes around that, and a gate refuses it in `api/src`.

A scratch proof came first and showed less than this record first said. Its probe called the container's resetter itself, and
another request ran between the two it compared, so it did not show what the very next request sees. It decided the design; it is
not the evidence.

The alternatives, in SQL on PostgreSQL 19:

| Alternative | Result |
| --- | --- |
| `SET LOCAL` | outside a transaction it warns and does nothing, and most reads run outside one |
| `SET` when a unit of work starts, clear when it ends | **leaks**: a clear inside a transaction or a savepoint that is later rolled back is undone, and A is back; a clear in an aborted transaction fails |
| `SET` compared before every statement, forgotten after any end of a transaction | chosen |

Unset, empty and `nope` all read as no organization: zero rows, no error, and a write is refused.

Messages, on one worker: the database is told the organization of each message, and nobody's for one that names none, after a
message that was handled and after one whose handler failed.

## Decisions

All are (decision by director under the owner's delegation), in the memlog, with their discarded alternatives in ADR
`tenancy-model` D15. No aggregate boundary, persistence strategy or question of who may see whose data came up beyond D1 to D8.

1. The setting `app.organization_id` is compared before every statement; the end of a transaction forgets what was known.
2. Three roles: the owner stays `POSTGRES_USER`; `erpify_app` and `erpify_sweep` are created by the `php` entrypoint, before and
   after the migrations, from passwords in the environment.
3. Every process asks the server what it is connected as and refuses to boot when a policy would not hold it.
4. The projector and its reset keep the application's connection and name the organization with `actingFor()`. The seed loads as the
   owner and does not use it.
5. The sweep connection has no holder yet. A holder is a reasoned line, and the server process has no credential for it.
6. `membership` owes its policy to mt-8.
7. The reset test starts its own FrankenPHP in `prod` mode.

| Who writes or reads `bank` and `bank_count` | Connection | Why |
| --- | --- | --- |
| requests, handlers, commands | application | held to the organization in context |
| the `bank_count` projector and `event:projection:rebuild` | application, `actingFor()` each event's organization | it writes inside the publisher's transaction, which another connection would not see |
| the reset of `bank_count` before a rebuild | application, organization by organization | `TRUNCATE` ignores policies and is granted to nobody but the owner |
| the read of the total, `GET …/banks/count` | application, organization in context | a plain statement: asked for another organization it answers 0 |
| `hautelook:fixtures:load` | owner | it truncates |
| migrations, `make db.diff`, `make db.shell`, dumps | owner | they change or copy the whole database |

## What each role may do

Asked of the server. `S I U D` are `SELECT`, `INSERT`, `UPDATE`, `DELETE`.

| Table | Needed by the statements in `api/src` | Granted to both roles |
| --- | --- | --- |
| `event_store` | S I U (the erasure rewrites, nothing deletes) | S I U |
| `audit_log` | S I U D (the retention prune deletes) | S I U D |
| `document_custody` | S I U | S I U D. The `D` is not withdrawn: D3 of `documents-custody-log` leaves that decision apart. Listed in the checklist |
| `doctrine_migration_versions` | S | S |
| the rest | S I U D | S I U D |

Refused to `erpify_app`, each tried: `SET ROLE`, `SET SESSION AUTHORIZATION`, `ALTER TABLE`, `DROP POLICY`, `TRUNCATE`,
`CREATE TABLE`, `CREATE FUNCTION`, reading `pg_authid`, `DELETE` on `event_store`. `SET row_security = off` turns a read into an error.

## Measured

**CAP-4.** The predicate removed by hand from `DoctrineBankRepository`:

| | Policies on | Policies off |
| --- | --- | --- |
| the two-organization harness, through HTTP | green | 6 bank clauses red |
| `DoctrineBankRepositoryFunctionalTest`, connected as the owner | 2 red | |

**What answers across organizations.** `ON CONFLICT DO UPDATE` and `DO NOTHING` on another organization's total, and an insert
stamped with it: 42501, the same whether the row exists or not. Uniques are led by the organization. The one that answers is the
primary key (23505, `bank_pkey`), and the server mints every bank id. The foreign key of `bank_account` sees every bank, and
`BankAccountCreator` asks first whether the bank is the organization's.

**Cost.** A `SET` takes 36 µs (median; 47 at p95) and an authenticated list read makes two. The list query over 10000 rows takes
291 µs as `erpify_app` and 217 µs as the owner. The plan keeps the index led by the organization and evaluates the policy's
subquery once (`BankListPlanFunctionalTest`, as `erpify_app`).

**Provisioning.** An empty volume, an existing one, a dump restored on a server without the roles, a new password, and four
provisionings at once: all reach a connected `erpify_app`. The previous flags of `pg_restore` fail on a server without the roles
and roll back; `--no-owner --no-privileges` do not. `frankenphp` without `DATABASE_OWNER_URL`, and `DATABASE_URL` naming the
owner, exit 1.

**Several replicas.** Over two databases of one server, provisioning waits for the other's `CREATE ROLE` and finishes. While another
replica's migration is open after `ENABLE ROW LEVEL SECURITY`, provisioning waits and then fails with `tuple concurrently updated`;
run again, it passes. The container's restart policy does that.

**The process that answers requests**, in a `prod` container under `compose.prod.yaml`: the names in `/proc/1/environ` hold
`DATABASE_URL` and neither `DATABASE_OWNER_URL` nor `DATABASE_SWEEP_URL`.

**Rolling back**, with this branch's `compose.prod.yaml` and a database holding banks. The images are the code and the entrypoint
of each commit in `prod` mode over the development base, because a real production image cannot be built here (PECL is out of reach):

| Image | Compose files | Database | Sign-in | Create | List | Count |
| --- | --- | --- | --- | --- | --- | --- |
| mt-3 | this branch's | as migrated | 204, or 500 while a bank event waits | 500 | 0 banks | 0 |
| mt-3 | its own | as migrated | 204 | 201 | every bank | right |
| mt-3 | this branch's | this migration undone | 204 | 201 | every bank | right |
| the release before mt-3 | this branch's | both undone | 204 | 201 | every bank | right |

So "no database step" is true of the whole release and false of the image alone; `docs/deployment-guide.md` says which is which.

**CI.** The coverage job took 8 min 27 s, the unit one 7 min 5 s and the acceptance one 4 min 16 s (at `d79f91a8`).

**The migration** on a database of its own: up, down, up (2, 0 and 2 policies); `schema:validate` and `migrations:diff` see
no change; `make db.load.fixtures` leaves 31 banks and a total of 31. The migration that gave banks their organization cannot be
undone before this one (exit 7, the policy reads the column); in the other order both `down()` run.

## Acceptance criteria and their tests

| Criterion | Test |
| --- | --- |
| The application connects as a role no policy exempts, asked of the server | `RowSecurityEfficacyGateTest`, `DatabaseRolesFunctionalTest`, `database:roles:assert` at boot |
| The connection follows the context | `RowSecurityConnectionFunctionalTest` |
| Policy on `bank` and `bank_count`, forced | `TenancyTablePolicyGateTest`, `TenancyTableRulesGateTest` |
| Efficacy, one provider fed by G1 | `RowSecurityEfficacyGateTest` |
| Reset between two requests on one worker | `RowSecurityResetGateTest` |
| Reset between two messages | `TenantStampPropagationFunctionalTest` |
| Sweeps on a second connection, holders listed, none in the process that answers requests | `DatabaseRoleHoldersGateTest`, `SweepConnectionHoldersGateTest` |
| Provision, migrate, provision, check; no start on a refusal | `DatabaseRoleBootGateTest` |
| `db.test.prepare`, `db.test.reset` and `FixturesContext` work under the split | both suites; the targets run by hand |
| The harness reads and empties through the owner | `TenantRows::owner()`, `TenantIsolationHarnessTest` |
| No default credential in production, three different passwords | `ProdEnvCheckGateTest`, `ProdEnvTemplateGateTest`, `${VAR:?}` in `compose.prod.yaml` |

**Tests that only pass as the owner**, and why: `DoctrineBankRepositoryFunctionalTest` (it proves the repository's own predicate,
which a policy hides); the case of `DoctrineMembershipRepositoryTest` with two memberships (it drops an index); Behat's
`EntityManagerContext`, SQL steps and fixtures (they plant and read with no organization in context, where the application sees
nothing). The step "I try to execute" stays the application's.

## Falsified

| Broken on purpose | Red |
| --- | --- |
| row security disabled | presence, efficacy and the reset (4) |
| `WITH CHECK (true)` | 3 |
| `NO FORCE` | presence (1) |
| a second permissive policy | 3 |
| `BYPASSRLS` on the runtime role | 5 |
| a connection that compares only once | the reset, all 7 endings (nobody signed in reads 2 banks); the messages, in memory and through Doctrine (2) |
| the organization in context not reset | the reset, all 7 endings |
| a view without `security_invoker`, or with it off, a materialized view, a `SECURITY DEFINER` function | presence, each one |
| the check deleted from the entrypoint | `DatabaseRoleBootGateTest` (4 of 7) |
| a holder of the sweep connection by `#[Target]` or through a service locator | the holders' gates |

## Known limits, and where each is recorded

- What row-level security does not hold (the owner's credential in the container's configuration, SQL that sets the organization
  itself, the primary key, `document_custody`'s `DELETE`): `PRODUCTION_SECURITY_CHECKLIST.md` §7.
- `ILIKE` and the trigram operators run after the policy: ADR D15, the recipe and mt-5.
- No code in `Application/` can enter `TenantContext` for several organizations in one process: the request, the console option and
  the message's stamp are the only entries, and the stamp copies the dispatcher's. The first sweep that runs use cases per
  organization needs one: `docs/rules/database.md`, step 10.
- A pooler in transaction mode would mix organizations: ADR D15, `scaling.md`, checklist §7.
- `membership`'s policy: G1's line and mt-8 in `story-plan.md`.
- A managed PostgreSQL whose administrator is not a superuser: `docs/deployment-guide.md`, *Database roles*.

## Verification

| Command | Exit | Result |
| --- | --- | --- |
| `make php.unit` | 0 | 8201 tests, 89843 assertions, 19 skipped |
| `make php.behat` | 0 | 772 scenarios |
| `make php.stan` | 0 | |
| `make -k php.quality`, `make -k php.quality.dry-run` | 2 | one red member, `composer.check.missing-deps`: the local container has no `apcu`; CI arbitrates it |
| `make shell.lint`, `make db.test.reset` | 0 | |
| `make db.diff` | 2 | "No changes detected", which that command reports as an error |
| `npx vitest run`, `eslint`, `lint:graph`, `tsc`, Prettier over the two message files | 0 | 4136 tests |

Not run: the opt-in scanner and renderer integration tests, the browser suite (no screen changes, two texts of the roadmap page do)
and a deployment on a real server. The production entrypoint and `compose.prod.yaml` were run with `php` and the database, not the whole production stack.

## Where the review layers ran

Blind Hunter, Edge Case Hunter, Acceptance Auditor and the adversarial pass, on pull request #1468, all at `d79f91a8`: nothing grave, no
leak, 26 findings once merged, all applied in the same pull request.
