---
title: 'mt-4: Runtime database role and row-level security, proven on Bank'
type: 'feature'
created: '2026-12-28'
status: 'in-progress'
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

A FrankenPHP worker in `prod` mode (one worker, one persistent connection, its backend pid read at each step), driven through
Caddy with a real sign-in: `GET /api/v1/backoffice/banks` as organization A, then a request with nobody signed in. The dev stack
cannot show this: there a listener closes the connection at every request, so a test over it would be green for the wrong reason.

| What happened inside A's request | Inside, afterwards | Next request, nobody signed in |
| --- | --- | --- |
| nothing special | A, 3 of 6 banks | no organization, 0 banks, 0 totals |
| an exception, answered 500 | A | same |
| a transaction rolled back | A, 3 | same |
| a savepoint rolled back | A, 3 | same |
| a transaction left open | A, 3 | same |
| a query in `kernel.terminate` | A, 3 | same |
| the connection dropped and opened again (another pid) | A, 3 | same |

What the idle connection *holds* after A's request is still A. No statement can run under it: the value is compared before each
one. Only the driver's native handle goes around that, and a gate refuses it in `api/src`.

The alternatives, in SQL on PostgreSQL 19:

| Alternative | Result |
| --- | --- |
| `SET LOCAL` | outside a transaction it warns and does nothing, and most reads run outside one |
| `SET` when a unit of work starts, clear when it ends | **leaks**: a clear inside a transaction or a savepoint that is later rolled back is undone, and A is back; a clear in an aborted transaction fails |
| `SET` compared before every statement, forgotten after any end of a transaction | chosen |

Unset, empty and `nope` all read as no organization: zero rows, no error, and a write is refused.

