# Handoff — Symfony 8.2 close-out and the doc-9 version-authorization decision

```
/bmad-agent-architect continue the doc-9 document-versioning authorization decision (who may declare a new version), then close out PR #1333. Everything else of the Symfony 8.2 move is merged.

BRANCH: docs/claude-md-symfony-82-follow-up-upsy (PR #1333, open; this file rides it)

DONE:
- #1332 merged as 46abcbaa: Symfony 8.1 -> 8.2 (extra.symfony.require 8.2.*, 52 lock entries incl. symfony/intl moved to ^8.2.0, monolog 3.13.0, polyfill-uuid dropped). The three review layers ran on it and every patch is applied. What it forced, all gated:
  RedactingTransport::close() (mailer.transports is reset by close() on shutdown and the decorator inherits the tag);
  a MAILER_DSN `timeout` guard in `make prod.env.check` (upstream now throws on the FIRST email for a non-positive-number);
  a refused #[IsCsrfTokenValid] is a 403 `forbidden`, no longer a 401 (three pre-identity endpoints, one Behat scenario each);
  Bank uses setParameters(); two tests use a ScopedEventDispatcher / a container-declared spy; TestDebugDataHolder counts under TraceableEventDispatcher;
  seven more messenger producers classified in BufferedChannelAmplificationGateTest, every logger call pinned whole in MessengerRecordPayloadGateTest, which also refuses a declared bus running LoggingMiddleware/InboxMiddleware.
- #1319 (dependabot symfony/runtime) is CLOSED. Earlier in the session doc-9 PRs #1276 and #1327 were merged (series mutex, series erasure, closed-series-first at the declare). All old worktrees and local branches are pruned; the primary checkout holds only `main`.
- #1333 (this branch): the two CLAUDE.md passages that #1332 made false (root: five activating messenger records; api: security-csrf joins the declined Flex recipes).

IN PROGRESS:
- #1333 is open and was waiting for CI (3 checks green, the rest pending when this was written). It needs the maintainer's own `/merge-when-green 1333 --remove-worktree`; an agent may not merge on its own or on another agent's say-so.

NEXT (in order):
1. Re-read `gh pr view 1333`; if the maintainer has not merged it, wait for their `/merge-when-green 1333`. Then delete the `_bmad-output/handoffs/docs-claude-md-symfony-82-follow-up-upsy/` folder in the PR that finishes the last item below.
2. DECIDE who may declare a new version of a document. The maintainer's decision: MANAGER and ADMIN yes, EDITOR and VIEWER no. Today only ADMIN can: DeclareVersionController asks `document.write` AND `document.download`, and `document.download` is ADMIN-only in StaticAuthorizationPolicy::EXPLICIT_GRANTS (EDITOR, MANAGER and ADMIN all hold `document.write` through the tier ladder). Options in the consult prompt: (1) grant `document.download` to MANAGER (also opens every original); (2) a dedicated verb `document.version` granted explicitly to MANAGER+ADMIN, route asks write + version, download stays ADMIN-only; (3) drop the second permission (admits EDITOR, which the decision excludes). Working recommendation, NOT decided: option 2. Open question it leaves: ADR D12 accepts that `document-version-slot-taken` and `document-series-closed` reveal the predecessor exists because the gate guaranteed an ADMIN who can read it; a MANAGER who cannot download would learn existence of documents it cannot read, so either answer all three refusals uniformly or accept it explicitly in the ADR. Whatever is chosen is a security-surface change: three review layers, a role x route matrix test, `api/.route-manifest.json`/`api/.credential-proof-policy` classification, `docs/api-error-contract.md` rows, ADR D12.
3. Optionally send `/home/dev/Projects/ERPify/tmp/bmad-md/consult-doc9-version-authorization-20261130-220817.md` (PART 1) to an external AI and bring the answer back with its PART 2 wrapper. It is a gitignored local file on one machine; if it is gone, rebuild it from step 2.
4. #1312 (dependabot restic/restic 0.18.1 -> 0.20.0 on the erasure ledger's client) is a maintainer decision and stays open. It crosses two minors; the ADR D11 spike was measured on 0.18.1 (`restic forget` refused 403 but exits 0; `check --read-data` exits 1 on a corrupt snapshot while `snapshots` skips it and prints `Ignoring "<id>"`). Taking it means redoing that spike (`docs/runbooks/documents-erasure-ledger.md`) and correcting the comment "restic 0.18.1" in `api/Dockerfile`, ADR D11 and §7 of the production checklist.
5. doc-9 owner bookkeeping: the memlog entries, `stories.yaml` and `SPEC.md` text in the story's "To apply locally with memlog.py" (the doc-12 session marked it applied on 2026-11-28; verify before redoing). Open design question (B): a `ScanFailed` successor whose predecessor was erased can be neither reopened nor succeeded; document it as design or allow reopening without a Ready predecessor.
6. Local leftovers in `/home/dev/Projects/ERPify/tmp/` that this session did not create (except the consult prompt): `bmad-md/`, `doc7-refactor.patch`, `pr1273-src.patch`, `spec-gh-718-evidence-request-metadata-minimisation.md`. Delete them only when the maintainer confirms their content is in main.

ARTIFACTS (re-read):
- `_bmad-output/specs/spec-documents-context/stories/doc-9-document-versioning.md` (triage of the review of a3c89be1 is its last section)
- `docs/adr/documents-custody-log.md` (D11 ledger, D12 versions)
- `docs/api-error-contract.md` (new-version table; the framework-exception table row for a refused CSRF token)
- `PRODUCTION_SECURITY_CHECKLIST.md` section 7 (messenger channel record; the Documents residuals)
- `docs/adr/authorization-model-boundaries.md`

KEY PATHS:
- `api/src/Documents/Document/Infrastructure/Controller/DeclareVersionController.php`
- `api/src/Documents/Document/Infrastructure/Security/DocumentPermission.php`
- `api/src/Iam/Identity/Infrastructure/Security/StaticAuthorizationPolicy.php` (`TIER_VERBS`, `EXPLICIT_GRANTS`, `TIER_OPT_OUT`) and `PermissionCatalog.php`
- `api/src/Documents/Document/Application/Upload/DeclareUpload.php` (`ensureSlotLooksFree`), `api/src/Documents/Document/Application/Erasure/EraseDocument.php`
- `api/tests/Functional/Documents/Document/DocumentVersionRoutesFunctionalTest.php`, `DocumentVersioningFunctionalTest.php`
- `scripts/deploy/lib/prod-env.sh` and `api/tests/Unit/Gate/ProdEnvCheckGateTest.php` (the DSN timeout guard)

DECISIONS/CONSTRAINTS:
- Tier ladder: VIEWER read; EDITOR read+write; MANAGER read+write+delete; ADMIN `*`. A permission no tier carries and no explicit row grants is ADMIN-only.
- Merging needs the maintainer's own `/merge-when-green <pr>` per PR. Never force-push, never `git add -A`, findings are commits on the open PR, `tmp/` is scratch, never `// NOSONAR`. Reply to the maintainer in Spanish; commits, PRs and docs in English.
- Before a deploy of 8.2: the production MAILER_DSN must not carry an empty, zero or non-numeric `timeout` (`make prod.env.check` refuses it); a missing/invalid CSRF token on the three pre-identity endpoints now answers 403 `forbidden`.
- Other sessions own: PRs #1329 and #1330 and their `ccr-*` branches; the remote branches `claude/practical-volta-j02egi` and `docs/handoff-erpify-next-session` (no PR, unmerged work); `feat/api-datadog-apm-9pb1` is parked on purpose (keep the remote).
- Running the gates, measured the hard way: read `make` exit codes from a file the background command writes, never from a pipeline into `tee`; `php.lint.config-reference` compares the COMMITTED `api/config/reference.php`, so commit before it; the PHPUnit and Behat lanes use separate databases and can run in parallel; after a crashed PHPUnit run an orphan row in `upload_intent` of `<db>_test` fails `DocumentVersionRoutesFunctionalTest` (delete it); the PHPMD limits are 400 lines of code per class and 10 public methods.
```
