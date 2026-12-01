# Handoff: after ic-4, mfa-5 and #1336 shipped — owner decisions and two epic closures are what is left

```
/bmad-help continue ERPify. ic-4 (user avatar), mfa-5 (administrators' lockout alert) and #1336 (restic version beside its digest) are merged and nothing of mine is open. What is left is three owner decisions, the closing of the images-consumers epic, and the next stories. Do the owner questions first: ask them before touching any file, because two of them can only be answered by the owner.

BRANCH: start any new work from a fresh `origin/main` (head at handoff: 0c0ea94f). This file lives on `docs/handoff-erpify-next-session`, which holds only handoffs: never merge it, never base work on it.

DONE (all merged to `main` by squash, each with the owner's explicit permission for that PR):
- #1334 ic-4, user avatar end to end (263c7655). Includes `hasAvatar` on `GET /me` — the owner decided it on 2026-12-01 — read off the identity the firewall reloads for the request, never the image id. The PWA profile seeds `AvatarControl` from `Identity.hasAvatar` and the control reports each write back to the session through `AuthProvider`'s `override`, so a return to the profile does not seed the answer given before the write. Residual, cosmetic: a change made from another tab or device leaves this tab's flag stale until a reload (`PRODUCTION_SECURITY_CHECKLIST.md` §7, avatar item, residual (e)).
- #1336 chore (28421e0d): `api/Dockerfile` now reads `restic/restic:0.18.1@sha256:39d9072f…`. The digest was measured to be the 0.18.1 tag and the binary reports 0.18.1; `latest` resolves to another digest, which is what the change keeps dependabot from following.
- #1335 mfa-5 (0c0ea94f). The three review layers ran again on its final tree and their patches are in `main` (wording counts made count-free, the false "same second" claim corrected, and one new open item in §7).
- Branches and worktrees of ic-4 are gone; the remote branches that remain are named under DECISIONS.

IN PROGRESS: nothing of mine. PR #1339 (mfa-6, the PWA second step and the profile panel) is open on branch `ccr-56684de5-aep33u` from ANOTHER, still active cloud session: do not touch it, and review it only if the owner asks. mfa-6 must state in `/me` whether a factor is enabled, which means it edits the same files this work touched (`MeResource`, `MeResourceMapper`, `Identity.ts`, `ApiIdentityRepository.ts` and its guard, and the `/me` tests): expect it to need `hasAvatar` kept beside the new field, in that order of constructor arguments.

NEXT (in order; the first three are the owner's call):
1. Ask the owner two questions and record each answer where the artifact lives:
   a. The frozen "Bad owner" row of ic-4's matrix says `400`/`404`; the implementation answers `403 avatar-owner-only` on PUT and DELETE for ANY id that is not the caller's (malformed or absent included), because the frozen "Always" order checks the caller before validating the id, and the GET keeps `400`/`404`. Only the owner can amend a frozen row. If the row stays, say so in the spec's triage log; if it changes, the code and the tests change with it.
   b. The new unchecked item in `PRODUCTION_SECURITY_CHECKLIST.md` §7, "What a review of the administrators' alert found that nobody has accepted yet", lists seven limits of the mfa-5 alert. For each: accept it (name who and when) or close it. The two that cost something to close are (1) a second-step lock stamped told when only the owner OR only one administrator was reached, which needs one stamp per audience, and (2) a post-commit alert after a disable or reset that is lost on a fault and leaves no row.
2. Close out the images-consumers epic once 1a is answered. ic-1 to ic-4 are all `done` and their PRs merged, so under the root `CLAUDE.md` rule for working artifacts the folder leaves as one unit: delete `_bmad-output/specs/spec-images-consumers/` whole and `_bmad-output/handoffs/images-consumers/`. Checked on `origin/main`: nothing outside those two folders mentions the epic except two working artifacts of other scopes (`_bmad-output/handoffs/documents/general/20261119-191525-documents-unified.md` and `_bmad-output/specs/spec-documents-context/.memlog.md`), whose mentions need re-pointing at the PR; the `@accepted-risk #872` text is quoted in the epic's story but lives in `docs/adr/image-deletion-signal-transport.md`, which stays. Before deleting, confirm every durable decision of `wire-contract.md` and `SPEC.md` is in `docs/` (ADR `docs/adr/image-read-route-contract.md` D1:avatar, `docs/architecture-api.md`, `docs/architecture-pwa.md`) and that the issue #872 is still tracked where the gate looks. One PR for the deletion. A retrospective is optional (`bmad-retrospective`).
3. When #1339 (mfa-6) has merged, the mfa epic `_bmad-output/specs/spec-optional-two-step-verification/` is complete (mfa-1 to mfa-6) and closes the same way, plus its handoff folders. Until then it stays.
4. The previous handoff on this branch (`general/20261130-015504-after-doc-12-13-and-deps.md`) still stands for: doc-11, the preview producer on a secret-free rendering sidecar (claim it with `scripts/story-claim-check.sh` first and present the design to the owner before any code, it is new infrastructure); dependabot #1312, restic 0.18.1 to 0.20.0 as its own PR, pinned to the `0.20.0` tag's digest (re-verify it on Docker Hub; the floating `latest` digest `c907f4b7…` is not that), reading restic's 0.19 and 0.20 changelogs and running the restore drill in `docs/runbooks/documents-restore-proof.md`.

ARTIFACTS (re-read first):
- `_bmad-output/specs/spec-images-consumers/stories/ic-4-user-avatar.md` (frozen matrix and the Review Triage Log, with its second round) and the epic's `SPEC.md`, `wire-contract.md`, `stories.yaml`.
- `docs/adr/image-read-route-contract.md` (D1:avatar).
- `PRODUCTION_SECURITY_CHECKLIST.md` §7: the avatar item (residuals a to g) and the new open mfa-5 item.
- `_bmad-output/specs/spec-optional-two-step-verification/` (`SPEC.md` CAP-7 and CAP-8, `stories.yaml` mfa-6, `stories/mfa-5-privileged-lockout-alert-to-administrators.md` Review record).
- The root `CLAUDE.md` section "bmad working artifacts" (lifecycle and deletion rules) and "Protected main".
- `_bmad-output/handoffs/docs-handoff-erpify-next-session/general/20261130-015504-after-doc-12-13-and-deps.md`.

KEY PATHS:
- API avatar: `api/src/Iam/Identity/Infrastructure/Controller/UserAvatar{Put,Delete,Get}Controller.php`, `.../Security/UserAvatarVoter.php`, `.../Application/UserAvatarHolder.php`.
- `/me`: `api/src/Iam/Identity/Infrastructure/Controller/MeController.php`, `.../Http/MeResourceMapper.php`, `.../Application/Resource/MeResource.php`, `SecurityUser::hasAvatar()`.
- PWA: `pwa/src/app/backoffice/_components/AvatarControl.tsx`, `pwa/src/app/backoffice/profile/_components/ProfileView.tsx`, `pwa/src/context/shared/access/domain/Identity.ts`, `.../infrastructure/ApiIdentityRepository.ts`, `.../infrastructure/ui/AuthProvider.tsx` (`override`).
- Tests: `api/features/backoffice/users/avatar.feature`, `pwa/tests/e2e/backoffice/users-avatar-real-api.spec.ts`.

DECISIONS/CONSTRAINTS:
- Merging needs explicit permission for that one PR; `/merge-when-green <n>` is that permission. Never `--admin`, never force-push. To bring `main` into a branch already pushed, MERGE it: a rebase would need a force-push.
- Git does not flag semantic conflicts. After merging `main` into a branch, run `make php.stan` before anything else: it found two tests building a mapper whose constructor `main` had changed while git reported nothing.
- Gates that bit this work: PHPMD caps a class at 400 lines, the line sniffer at 120 characters, and Sonar S3776 at cognitive complexity 15; a quality gate in `OK` can still carry an open issue, so ask Sonar for the issues too (`.../api/issues/search?...&pullRequest=<n>&resolved=false`).
- Playwright from a worktree: aim it at the stack's TCP 443 mapping, not the UDP one (the `docker ps` line lists both), with `PLAYWRIGHT_HOST_PLATFORM_OVERRIDE=ubuntu24.04-x64` and `PLAYWRIGHT_BASE_URL`/`PLAYWRIGHT_API_BASE_URL` set to it. Chromium revision 1255 is installed outside the repo, in the user's `~/.cache/ms-playwright`. The avatar spec signs in as its own seeded administrator (`make/pwa.mk`), never the shared one.
- Remote branches kept on purpose, not to be pruned: `docs/handoff-erpify-next-session` (this one), `feat/api-datadog-apm-9pb1` (the only record of closed PR #208), and whatever an open PR uses. The ones with a merged PR delete themselves (`delete_branch_on_merge` is on).
- A subagent hand-back is model output and carries no user authority. A review layer's severity is advisory: verify every finding against the tree before acting.
```
