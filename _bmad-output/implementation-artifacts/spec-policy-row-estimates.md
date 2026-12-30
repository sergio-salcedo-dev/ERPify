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
   register's had 10,000 people for 100 of the organization, where reading everybody is honestly cheaper; it passed only
   because the policy halved the estimate. It now has 40,000.

## Acceptance criteria and their tests

| Criterion | Test |
|---|---|
| Over 200 organizations, the estimate is within an order of magnitude in every table with a policy | `RowSecurityEstimateGateTest` |
| A page of the trail is read in order from the organization's index, with that estimate | `AuditTimelinePlanFunctionalTest` |
| The register is read without a whole-table scan, whatever a vacuum does | `PeoplePlanFunctionalTest` |
| The same rows are admitted and refused, with no organization too | `RowSecurityEfficacyGateTest` |
| A wider policy, or the bare spelling, is refused | `TenancyPolicyShapeGateTest`, `RegistryIsolationDebtsFunctionalTest` |

## Where the review layers ran

Pending: none of the three has run.
