---
title: 'mt-21: A restore says what it undoes, in every organization'
type: 'bugfix'
created: '2026-12-30'
status: 'in-review'
baseline_commit: 'c03f5b58'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/docs/vps-deployment.md'
  - '{project-root}/docs/adr/tenancy-model.md'
---

## Intent

A dump holds every organization. A restore wanted by one brings back, in all of them, people erased, removed or suspended since,
ADMIN roles taken away and withdrawn invitations, and deletes the organizations created since. Most of those acts were done
from the screen, nobody writes them down, and the audit rows that did go with the rest. The script spoke of erasures,
removals and avatars only.

## What it does

- `restore-prod.sh` reads who may enter from the live database once the writers are stopped, reads it again from the
  restored one after its migration, and prints and keeps the difference (`scripts/deploy/lib/access.sh`).
- Script, runbook and checklist say what is undone and for whom.
- `identity:membership:remove` tells the operator which of its two ends it was.
- `audit:gdpr:erase` says that it reaches every organization, how many, and what to run for a request made to one.

## Acceptance criteria and tests

| # | Criterion | Test |
| --- | --- | --- |
| 1 | Accounts, memberships, roles, states, invitations and organizations that differ are listed, with the command | `RestoreProdComparisonGateTest` |
| 2 | The statement answers over the current schema and over an older dump once migrated, and refuses another shape | `RestoreOverNewerSchemaGateTest` |
| 3 | An unreadable live database stops the run before anything is destroyed, or is accepted by name | `RestoreProdLiveStateGateTest` |
| 4 | An empty or foreign database is not compared, and the run says so | `RestoreProdLiveStateGateTest` |
| 5 | A second run after recovery mode compares with what was live before both | `RestoreProdLiveStateGateTest` |
| 6 | The files are 0600, and expire with the dumps | both restore gates above |
| 7 | The operator reads whether the account stayed or was erased | `RemoveMembershipCommandFunctionalTest` |
| 8 | `audit:gdpr:erase` says how many organizations its rows are of | `EraseActorAuditTrailCommandTest`, `ErasureReachesEveryAuditRowOfAPersonFunctionalTest` |

## Not decided here

Whether the writers stay stopped until the list is dealt with, and keeping ids of erased people in the list: the owner's,
in `PRODUCTION_SECURITY_CHECKLIST.md` §7.

## Verification

In the pull request, with exit codes. A real backup, three restores and one refused were run on a development stack with two organizations.

## Where the review layers ran

Pending.
