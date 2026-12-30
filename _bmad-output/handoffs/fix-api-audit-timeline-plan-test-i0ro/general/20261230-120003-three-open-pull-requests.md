# Handoff: the three pull requests left open on 2026-12-30

It covers all three, and lives on the branch that merges last. Delete its folder before that one merges.

```
/bmad-agent-dev finish and merge the three open pull requests: #1490, then #1496, then the policy-estimates one. Answer the owner in Spanish; commits, PRs and docs in English.

STANDING ORDERS OF THE OWNER
- "Continúa con el resto de pendientes y diferidos"; newest task: "arregla los avisos de seguridad y el de nuevas versiones".
- 2026-12-24: do not wait for the owner's review; own plan, code, three-layer review and merge on green CI. The owner's: persistence strategy, aggregate boundaries, who may see whose data, accepting a security or GDPR residual (write "Accepted by: nobody yet"), CLAUDE.md edits. Director decisions are tagged "(decision by director under the owner's delegation)".
- Before merging: CI green at the exact head, Sonar 0 open issues, comments answered, fixes read in code. Never force-push main, never skip a test, one re-run per job at most.

DONE (on main, 4d236720)
- #1492 (mt-20), #1491 (mt-21), #1493 (CI shards), #1494 (security advisories, `make deps.audit`, daily `Dependency audit`), #1495.
- CI of main at 4d236720 was still running at handoff: check it.

IN PROGRESS
1. #1490, branch feat/organization-mt-15-closure-ozih, head eb2f1413. Last isolation story (mt-15); three layers done, main merged. CI was red on one PWA test, secondFactorPanel "puts the codes out of sight once the session is gone". Cause: the test asserted before the component had subscribed. Looking at it showed a real gap: useUnsavedWork registered after paint, so a page holding recovery codes could reload in between; now it registers in the commit (useLayoutEffect). Code read by the director; no gate was run on the final head.
2. #1496, branch chore/deps-typescript-7-juge, head 2122b707. TypeScript 7 beside 6, versions past the cooldown. Pushed after the hostile review: Sentry gets the command name only (CommandLineRedaction), a handler failure is reported before the failure transport, every FROM keeps its tag (Dependabot failed on node: "No files changed!"), dependabot-lanes.sh reports a failed lane. php.unit and php.behat exited 0 on a tree near the final one.
3. Branch fix/api-audit-timeline-plan-test-i0ro, head = this commit's parent, "wip(shared)". Draft PR. Row-security policies made the planner divide an organization's rows by the number of organizations; the migration Version20261230120000 repairs it. Three layers ran over 97782d07: isolation held, three MAJOR elsewhere; their fixes are in the wip commit, UNCHECKED: no gate, no review.

NEXT
1. #1490: `make pwa.quality`, `make pwa.test.unit`, CI green, merge. mt-16 and mt-17 stay open, so the epic folder stays.
2. #1496: replace the literal @@ROWS@@ in spec-deps-typescript-7.md with the results of a fresh run; rewrite the body: its sentence "The Sentry bundle also stops some sensitive console arguments" is FALSE here, and it must name the review and its fixes and supersede #1462, #1497 to #1502 (read versions back from the locks; #1500 is symfony/clock 8.2.3, check it is in). Tidy the broken comment line in .github/dependabot.yaml (npm lane). Check nothing past the 7-day cooldown is left out without a reason. The layers over the final diff are pending. Merge; do not close Dependabot's PRs by hand.
3. Policy estimates: merge main once #1490 is in (conflicts expected in the epic's .memlog.md, docs/adr/tenancy-model.md, docs/rules/database.md and the tenancy registries). Verify in code: several values read one by one (SeveralValues.php) give the rows and order of IN; the migration locks audit_log last with an 800 ms lock wait, and what deploy.sh does when it gives up; the rollback guide names it; the type-of-record index and its cost. `make php.quality`, `make php.unit`, `make php.behat`, `make db.diff`, then a short review of what changed after 97782d07. Mark the PR ready, delete this folder, merge.
4. Then give the owner, in plain Spanish, the definitive list of what the companies sharing one installation still share (PRODUCTION_SECURITY_CHECKLIST.md §7, "What the companies that share one installation still share"), promised before a second real organization exists.

QUESTIONS TO THE OWNER, UNANSWERED (record nothing as accepted until answered)
a. After a restore, keep the application stopped until somebody has gone through the list of who is back? Recommended: yes. Today it starts by itself.
b. An operator command that blocks a compromised account in every organization at once (ends its sessions, forces a new password)? Recommended: yes. Do not build before the answer.
c. Postpone the platform screen (mt-16, mt-17) and close the epic without it? Recommended: yes.
d. Accept the minor residuals listed as 4 to 11 and 14 to 17, and the later ones of §7, while there are no real customers? Those about an erased person's data should be seen by their legal adviser.
e. Update the root CLAUDE.md paragraph "Touching the Documents scan", whose residuals (signature freshness, outage-detection latency) #1485 closed? Also name RowSecurityEstimateGateTest there?
f. pwa/CLAUDE.md says the unmasked one-time code field "is accepted": true only if d is.
g. The reworded reopening condition of the acceptance of 2026-11-05 (duplicated scheduler, §7): is it right?
h. May somebody remove themselves from an organization (409 today)? Is it acceptable that its trail lets one deduce whether the account was erased too?
i. i18n: language in the URL, language of mails, glossary, long pages (docs/adr/i18n.md).

RECOMMENDED AFTERWARDS, NOT APPROVED BY THE OWNER
- Vertical slices of the business flow: client and opportunity, quote, project or order, delivery note, invoice, payment. The owner wanted Codex's opinion on it; that prompt was given to them as a file. When they paste the answer, criticise it against the code and this repository's rules. Codex has reviewed nothing yet.

ARTIFACTS (re-read)
- _bmad-output/specs/spec-multi-tenancy/ (SPEC.md, .memlog.md, stories/mt-15-closure.md)
- _bmad-output/implementation-artifacts/spec-policy-row-estimates.md, and spec-deps-typescript-7.md on its branch
- docs/adr/tenancy-model.md (D15), docs/adr/audit-activity-log.md (D5.3), PRODUCTION_SECURITY_CHECKLIST.md §7
- _bmad-output/implementation-artifacts/deferred-work.md: DW-7, DW-14 and DW-49 wait for their trigger; DW-80 (e2e on a production build) is the owner's call. Open issues: #1366, #268.

KEY PATHS
- api/migrations/2026/Version20261230120000.php; api/src/Backoffice/Audit/Infrastructure/Persistence/Dbal/
- api/tests/Functional/Gate/RowSecurityEstimateGateTest.php; api/tests/Functional/Backoffice/Audit/AuditTimelinePlanFunctionalTest.php
- pwa/src/context/shared/navigation/application/useUnsavedWork.ts

NOT CHECKED ANYWHERE
- A real server deployment or restore, the production API image, the previous image over the migrated schema, a real mail server, a screen reader, Firefox or Safari.
```
