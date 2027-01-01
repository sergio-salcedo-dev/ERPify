---
title: 'Policies and the rows the planner expects'
type: 'fix'
created: '2026-12-30'
status: 'in-review'
---

# Policies and the rows the planner expects

## Intent

`AuditTimelinePlanFunctionalTest` failed now and then in CI. Two causes: a vacuum that ends while the test fills the
table scatters its rows, and the row-level policy made the planner expect an organization's rows divided by the number of
organizations. The second is a defect of production, not of the test. Fix both, without loosening an assertion.

## Decisions

Numbers and discarded candidates are in `docs/adr/tenancy-model.md` D15.

1. **What a policy admits beside the organization's rows is written `NULLIF(<condition>, false) IS NOT NULL`**, in
   `audit_log`, `membership`, `iam_session`, `iam_invitation` and `image`. The same rows are admitted.
2. **`event_store` and the tables whose policy is the plain equality keep theirs**: their estimates were right.
3. **The plan tests own their layout** (`OwnerConnection::compact()`) **and a population that decides the plan.** The people
   register's had 10,000 people for 100 of the organization, where reading everybody is cheaper
   by the planner's costs; it passed only because the policy halved the estimate. It now has 40,000.
4. **Several values of one column are read one by one**, when no other filter but dates goes with them, and the type of
   record has an index led by the organization. `docs/adr/audit-activity-log.md` D5.3 has the numbers and what still walks.
5. **The migration gives way to the application**: `audit_log` last, 800 ms for a lock, and it looks for a deadlock before
   the application does.

## Acceptance criteria and their tests

| Criterion | Test |
|---|---|
| Over 200 organizations, the estimate is within an order of magnitude in every table with a policy | `RowSecurityEstimateGateTest` |
| A page of the trail is read in order from the organization's index, with that estimate | `AuditTimelinePlanFunctionalTest` |
| The register is read without a whole-table scan, whatever a vacuum does | `PeoplePlanFunctionalTest` |
| The same rows are admitted and refused, with no organization too | `RowSecurityEfficacyGateTest` |
| A wider policy, or the bare spelling, is refused | `TenancyPolicyShapeGateTest`, `RegistryIsolationDebtsFunctionalTest` |
| Several values are each read from their index, with a custom plan and a generic one | `AuditTimelinePlanFunctionalTest::severalValuesAreEachReadFromTheirIndex` |
| They give the rows and order of `IN`, over shared instants, both ways | `AuditTimelineSeveralValuesTest` |
| The migration locks the audit trail last and gives way leaving nothing | `PolicyEstimatesMigrationFunctionalTest` |
| The estimate gate can fail | `RowSecurityEstimateGateTest::aConditionWrittenBareIsSeen` |

## Where the review layers ran

The three ran on 2026-12-30 over `97782d07`. Isolation held. What they found, all applied:

- a page of several rare actions walked the trail: decision 4;
- the migration locked `audit_log` first, and the application was the victim of the deadlock: decision 5;
- the rollback guide did not name the migration, and an older `down()` undid it for good: `docs/deployment-guide.md`;
- a rare type of record walked the trail: decision 4;
- the ADRs promised a time for every page, and `event_store`'s estimate depends on how many events there are;
- the estimate gate had no proof that it can fail.

One part differs from what was proposed. Every other filter was to go inside each descent: beside a filter that few rows
meet that takes 1,500 ms where it took 0.2, so several values are read one by one only alone or with dates.

What was changed after them had a hostile read of its own on 2027-01-01, over `5e8ab3e8`: 1,200 random searches gave the
rows and order of `IN`, and 360 combinations of table, organization and key the same rows under `up` and `down`. Applied:
the guide says that the workers may stay stopped when the migration gives up, and names it in one more rollback step; an
unfinished index is refused; one case reads as the owner; the ADR states what a hundred frequent values cost.
