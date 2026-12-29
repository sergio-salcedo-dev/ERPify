---
title: 'mt-9: Tenant-scoped audit trail'
type: 'feature'
created: '2026-12-29'
status: 'in-review'
baseline_commit: 'd845c0b7'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/cross-cutting.md'
  - '{project-root}/docs/adr/audit-activity-log.md'
  - '{project-root}/docs/adr/tenancy-model.md'
---

## Intent

**Problem:** `audit_log` does not say whose a row is, so the timeline, a record's history and the export show every organization's
trail to whoever may read one.

**Approach:** the column, stamped by the single writer from the organization the database is acting for; the predicate in every read
and a policy behind it; the work that has to reach everybody (retention, reconcilers, erasure) proven to do so.

## Decisions

All are (decision by director under the owner's delegation), in the memlog. The reasons and the discarded alternatives are in ADR
`audit-activity-log` D5.3 and `tenancy-model` D15. No new question of who may see whose data came up beyond D7 (OQ-7).

1. The writer stamps `current_organization()` in the statement. It names no conflict target.
2. The policy has a shape of its own, `held by policy` in G1: an organization reads its rows, nobody reads the rows of none, and only
   work with nobody in context writes one.
3. An erasure reaches the rows that name the person through a second arm of the policy, on its own connection and transaction.
4. The prune, the two reconcilers and the count of correlated entries use the sweep connection.
5. Older rows go to the only organization when an account did them, they describe a change or they are about a member. The
   rest are of nobody.
6. `contains` reads the organization's vocabulary first. The trigram index is dropped.
7. A row about a person takes the organization of their only membership (`RecordIdentityAudit`). A lockout's is written after the response.
8. The index by level is led by the organization and replaces the old one, which the retention prune no longer needs.
9. One export at a time for each organization, under the two of the deployment.
10. An erasure's evidence still counts every organization's rows. mt-14 bounds it, and its mark in G4 keeps mt-11 refusing until then.

## Who writes a row, and whose it is

Traced over the whole acceptance suite with a probe in the writer, and read in the code for what it does not run.

| Producer | Whose row | Right because |
| --- | --- | --- |
| everything a signed-in person does: access log, `AUDIT_TRAIL_READ`/`_EXPORTED`, `ACCESS_DENIED`, searches, IBAN lookup, document reads and previews, avatar, second factor, recovery codes, wrong current password, self-targeted refusals, invitations, roles, status, unlock, second-factor reset, a colleague's erasure | the session's organization | the session was admitted under it |
| change capture (`AuditWriteCaptureListener`) in a request | the session's | it writes in the transaction of the row it describes |
| change capture in a handler or a command | the organization in context, or nobody's | a write to a table held by a policy already needs one |
| `USER_LOCKED`, `PASSWORD_RECOVERY_THROTTLED`, `SECOND_FACTOR_*`, `RECOVERY_SECRET_REDEEMED`, `ACCOUNT_LOCKOUT_NOTIFIED` and the other notices about one account | the organization of the person's only membership | the row is about them, whoever's request or tick it is. With none or several, whoever the unit of work acts for |
| a throttled recovery for an unknown address, anonymous `ACCESS_DENIED` | nobody's | they name nobody |
| an accepted invitation, a password reset | nobody's | routes that answer before anybody is identified act for nobody. What mt-8 puts in context is followed |
| schedules: `STORED_IDENTITY_DRIFT_DETECTED`, the re-sweep's `GDPR_ERASURE_EXECUTED` | nobody's | they act for the installation |
| `iam:invitation:create` | the organization named or the only one | it declares `--organization` |
| the other commands, `audit:gdpr:erase` and `bank-account:gdpr:erase-subject` among them | nobody's | they act for none. Their evidence is exempt from the prune and the reconciler reads it on the sweep connection |

## Who has to reach every row

| Work | Connection | Test |
| --- | --- | --- |
| actor count and anonymisation, subject pass, row lock, from HTTP, console or the re-sweep | application, `reachingRowsNaming()` | `ErasureReachesEveryAuditRowOfAPersonFunctionalTest`, `UserEraseFunctionalTest` (through HTTP) |
| retention prune and the clearing of the exempt rows | sweep | `AuditSweepsReachEveryOrganizationFunctionalTest` |
| erasure evidence reconciler, person references, correlated entries | sweep | the same |
| the export's snapshot | its own, opened as the application and given the organization by the same middleware | `DbalAuditTimelineSnapshotsTest` |
| `make db.load.fixtures`, migrations, dumps | owner | |

Each of those tests plants, as the owner, one row of an organization, one of another and one of nobody. The lock order (ascending id,
`FOR UPDATE`) is unchanged, and so is the closed set of mutations.

## Measured

**The migration**, over 1.5 million rows (361 MB, 588 MB of indexes; one row in ten of nobody): up 14 to 17 s, down 10 to 13 s over three rounds (with the final indexes, over 2 million: 9 s each way),
under `ACCESS EXCLUSIVE` until it commits. A plain `UPDATE` of every row took 54.6 s; a default evaluated once and then clearing the rows of
nobody, 8.0 s, is what it does. The schema after `down()` is identical to the one before. `up()` refuses rows to attribute unless there is
exactly one organization, and `down()` refuses in every state from which `up()` could not run again: both tried with two
organizations, one of which held no row.

**Reads**, as `erpify_app`, an organization of 1.35 million rows beside one of 20000 and 150000 of nobody: the timeline, an action and a
kind of actor in under 1 ms on the indexes led by the organization. Without its own, the kind of actor took 350 ms. The worst actor
took 4.2 ms on the existing index. `contains`, the level and the prune: ADR D5.3.

**Rolling back.** The previous release's own statements, run as `erpify_app` over the new schema: a row with nobody in context is
refused with 42501 (`ON CONFLICT (id)`), and with that statement in the writer five acceptance scenarios lose their audit row while
their requests answer as before. Its prune and its erasure passes reach what a connection with no second arm reaches. So the
guide asks for `down()` first. The production image itself was not rolled back.

## Acceptance criteria and their tests

| Criterion | Test |
| --- | --- |
| the column, nullable, stamped by the single writer | `AuditRowOrganizationFunctionalTest`, `AuditLogSchemaListenerTest` |
| rows before the migration | `AuditTrailAttributionMigrationTest`, down and up over one row of each kind |
| rows about a person | `IdentityAuditOrganizationFunctionalTest`, `RecordIdentityAuditTest` |
| timeline, history, filters, detail and export scoped; G3 owes nothing | `TenantIsolationHarnessTest` (three routes), `AuditTimelineBaseQueryScopeTest`, `timeline.feature` |
| the cursor carries the organization; an old one is refused, not a 500 | `AuditTimelineBaseQueryScopeTest`, the harness's cursor probe |
| a row of nobody is returned to nobody | `timeline.feature` (list, `contains`, detail, export), the harness (`unownedAuditRow`) |
| tenant-led indexes, by plan, under the policy | `AuditTimelinePlanFunctionalTest`, `AuditTimelineRecordPlanFunctionalTest` |
| the gates named in the plan | `make php.quality` |

## Falsified

| Removed | Red |
| --- | --- |
| the predicate of the list and of the detail, policies off | the harness, the three audit routes |
| the same, policies on | the harness stays green, which is the policy doing its work; the plan test reds (4) |
| the policy, predicate in place | the harness stays green, which is the predicate doing its work; G5 reds |
| the reach of an erasure | 9 of 13, the erasure through HTTP among them: the rows of the other organization and of nobody stay |
| the sweep connection, for the application's | 4 of 4 |
| the owner's connection in the Behat privacy hook | it would not see the rows of nobody; a planted leak on one is reported |

## Known limits, and where each is recorded

- What still belongs to nobody, and where one action's history splits: ADR D5.3 and `docs/deployment-guide.md`.
- Exports, foreign actor ids and the counts of an erasure: `PRODUCTION_SECURITY_CHECKLIST.md` §7.
- SQL that sets `app.organization_id` or `app.erased_people` itself: `PRODUCTION_SECURITY_CHECKLIST.md` §7.
- `event_store.tenant_id` has no foreign key and no policy. Its line in G1 is untouched; the count of correlated entries reads it on the
  sweep connection. No other story of this wave owns its policy.
- A removal from one organization (OQ-6) will need the passes bounded to it: mt-14.

## Verification

| Check | Exit | Result |
| --- | --- | --- |
| `make php.unit` (whole) | 0 | 8363 tests, 91610 assertions, 19 skipped |
| `make php.behat` (whole) | 0 | 779 scenarios, 7827 steps |
| `make -k php.quality`, then `make -k php.quality.dry-run` | 2, 2 | one red in each, `composer.check.missing-deps`: this container has no `apcu`. Everything else green, PHPStan, PHPMD, deptrac and the gates included |
| migration up, down, up over 1.5 million rows | 0 | and refused, exit 1, in both directions with two organizations |
| `make db.diff` | 2 | `No changes detected in your mapping information`, no file written |
| `make secrets.scan`, `make secrets.scan.diff` | 0 | no leaks |

Not run: the PWA checks (`pwa/` is untouched) and the production image rolled back.

## Where the review layers ran

Blind, edge case and acceptance layers over 519d6452, outside this branch: no GRAVE; their findings are applied here. The
medium ones: rows about a person hidden from their organization, a session's organization on routes before identification, the migration untested.
