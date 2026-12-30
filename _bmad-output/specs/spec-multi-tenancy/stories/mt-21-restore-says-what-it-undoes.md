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
  restored one after its migration, and prints and keeps the difference (`scripts/deploy/lib/access.sh`): facts, and no command.
- What to do about each, in the order that erases last, is one procedure, `docs/vps-deployment.md` § After a restore.
- Script, runbook and checklist say what is undone and for whom.
- `identity:membership:remove` tells the operator which of its two ends it was.
- `audit:gdpr:erase` says that it reaches every organization, how many, and what to run for a request made to one.

## Acceptance criteria and tests

| # | Criterion | Test |
| --- | --- | --- |
| 1 | Accounts, memberships, roles, states, invitations and organizations that differ are listed with both values, and with no command | `RestoreProdComparisonGateTest` |
| 2 | The statement answers over the current schema and over an older dump once migrated, and refuses another shape | `RestoreOverNewerSchemaGateTest` |
| 3 | An unreadable live database stops the run before anything is destroyed, or is accepted by name | `RestoreProdLiveStateGateTest` |
| 4 | An empty or foreign database is not compared, and the run says so | `RestoreProdLiveStateGateTest` |
| 5 | A second run after recovery mode compares with what was live before both, unless a writer has started since; a run accepted with no state, or cut before its list, is never read as "nobody" | `RestoreProdLiveStateGateTest` |
| 5b | A backup newer than what it replaced says so before anything else | `RestoreProdComparisonGateTest`, `RestoreOverNewerSchemaGateTest` |
| 5c | The list and the reminder are printed before the writers start, and when the file cannot be written; the reminder names every command of the log | `RestoreProdComparisonGateTest` |
| 6 | The files are 0600, and expire with the dumps | both restore gates above |
| 7 | The operator reads whether the account stayed or was erased | `RemoveMembershipCommandFunctionalTest` |
| 8 (R1a) | `audit:gdpr:erase` says how many organizations its rows are of | `EraseActorAuditTrailCommandTest`, `ErasureReachesEveryAuditRowOfAPersonFunctionalTest` |

## Not decided here

Whether the writers stay stopped until the list is dealt with, and keeping ids of erased people in the list: the owner's,
in `PRODUCTION_SECURITY_CHECKLIST.md` §7.

## Verification

The checks are in the pull request, with exit codes. On a development stack, with real backups, restores and commands on 2026-12-30:

- **Three organizations restored to a backup, after eleven acts** (joined another and removed from the first; demoted and erased; an invitation
  withdrawn, one sent again, one accepted and then suspended; an administrator replaced; an organization created): exit 0, every act in the list.
- **The procedure of `docs/vps-deployment.md` § After a restore**, every step of it but the one that has no command, over that list:

  | Step | Command | Exit |
  | --- | --- | --- |
  | 2 | `organization:administrator:create` for the organization whose administrator had been replaced; that person then changes a role over HTTP | 0; 200 |
  | 3 | `iam:invitation:create` with `--role` twice | 0 |
  | 3 | the same again with one pending, then `iam:invitation:resend` | 1 (refused, as the runbook says), 0 |
  | 3 | acceptance with the password of the backup; the account is in both organizations | 204 |
  | 4 | suspension by the administrator of the first one, over HTTP | 200 |
  | 5 | `iam:invitation:revoke` twice, `iam:invitation:resend` once | 0, 0, 0 |
  | 6 | `identity:gdpr:erase-subject` of an `ADMIN`, before the demotion | 1 (refused, as the runbook says) |
  | 6 | `identity:membership:demote`, `identity:gdpr:erase-subject` | 0, 0 |
  | 6 | `identity:membership:remove` of whoever accepted in step 3: the account stays | 0 |
  | 6 | `identity:membership:demote` of an only administrator | 2 (refused) |
  | 7 | `audit:gdpr:erase` | 0 |
  | 7 | `bank-account:gdpr:erase-subject` with an id that is of no account there | 2 |

- **Forward**, the older backup and then the newer one: exit 0, and the list begins with `THIS RESTORE GOES FORWARD`.
- **Accepted with an unreadable database and a replay that fails**, exit 1 in recovery mode; **the next run**, plain: exit 0, "could not be compared".
- `LIVE_STATE_OVERRIDE=nope`: refused before anything stops.

## Where the review layers ran

Over `af14fe79`, the head of #1491 on 2026-12-30: the Blind Hunter, the Edge Case Hunter and the Acceptance Auditor, run by the director outside
this branch. No GRAVE. They found, and the same pull request applies:

- The list printed commands that erase on the word of two databases that differ, in no safe order. It has facts now, and one procedure has the order.
- "Nobody came back" was said when people had: after a run accepted with no state, whose successor compared the dump with itself; and with changes the
  list did not have (what the replaced database had and the backup has not, both directions of a role or a state, an accepted invitation).
- A backup newer than what it replaced read like an older one, and would have erased people who had just joined.
- What a run had saved was reused after the application had run, and promised a replacement that did not come.
- `identity:gdpr:erase-subject` and `audit:gdpr:erase` had gone from the closing reminder; the list was printed after the start of the writers, so a start that
  failed hid it; a full disk was called a dead database; an unknown override was taken for none.
- The help of `audit:gdpr:erase` and the residual (d) of `PRODUCTION_SECURITY_CHECKLIST.md` did not say all they should.
