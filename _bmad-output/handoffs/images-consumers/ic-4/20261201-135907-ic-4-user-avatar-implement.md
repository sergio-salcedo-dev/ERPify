# Handoff: ic-4 user avatar, spec approved, implementation not started

```
/bmad-build _bmad-output/specs/spec-images-consumers/stories/ic-4-user-avatar.md — the spec is approved (`status: ready-for-dev`); implement it tests-first with `ub-mode`, in this worktree/branch. No implementation code exists yet.

BRANCH: feat/iam-user-avatar-jdrd (draft PR #1334 "feat(iam): user avatar end to end (ic-4)", the story claim). Based on origin/main b1554ccb.
DONE:
- Spec drafted and the six owner decisions recorded in its frozen block (commits 51f0d59d, e09294d1, both pushed).
- Spec approved by Sergio on 2026-12-01: `status` set to `ready-for-dev` (committed and pushed with this handoff). Route is `dispatch`, so step-03 of bmad-build runs next (step-01/02 are done).
- Code Map in the spec was built from subagent reports on API and PWA (see the spec; do not redo the exploration, but verify each cited path exists before editing).
IN PROGRESS: nothing. No code, no migration, no tests written.
NEXT:
1. Open a clean session in this worktree, run `/bmad-build` on the spec path above (it resumes at step-03-implement), invoke `ub-mode`. Run `scripts/worktree-collision-check.sh` first; the stack needs `make app.dev` once in this worktree before any `--no-build` target.
2. Tests first, per the spec's Tasks & Acceptance (TDD per task), in this order: API (migration via `make db.diff`; `User::$avatarImageId`; `UserFinder::findForUpdate`; `UserAvatarHolder`/setter/remover on the ic-3 template; PUT/DELETE/GET owner-scoped controllers + owner voter; `hasAvatar` on the DTOs; erasure changes incl. `avatar_release_queued` and the `UserAvatar` audit anonymisation in three places; registries, ADR `D1:avatar`, checklist §7, architecture docs, Postman) then PWA (`src` prop on `ImageDisplay`/`ImageUploadField` through `safeHref`, `User.hasAvatar`, `AvatarControl`, ProfileView/UserDetailView/users list, Vitest + Playwright).
3. Gates: `make php.stan` on every changed PHP file, `make php.quality`, `make pwa.quality`, the `php.lint.*` gates the registries touch, and `make php.prepush` before the push.
4. Review: the three layers (Blind Hunter, Edge Case Hunter, Acceptance Auditor) as parallel subagents with the worktree's ABSOLUTE path, read-only; read the PR threads first; apply every patch; state in the PR where each layer ran. Then commit, push, mark PR #1334 ready. Merging needs explicit per-PR permission from Sergio.
ARTIFACTS (re-read):
- `_bmad-output/specs/spec-images-consumers/stories/ic-4-user-avatar.md` (the story: frozen block, I/O matrix, Code Map, Tasks)
- `_bmad-output/specs/spec-images-consumers/SPEC.md`, `wire-contract.md`, `consumer-matrix.md`
- `_bmad-output/specs/spec-images-consumers/stories/ic-3-bank-logo.md` (template, merged as PR #1266, commit 1763b0df)
- `docs/adr/image-read-route-contract.md` (D1-D3), `docs/adr/images-vs-documents-conservation-contract.md`, `docs/adr/image-deletion-signal-transport.md`
- `PRODUCTION_SECURITY_CHECKLIST.md` §7
KEY PATHS:
- API: `api/src/Iam/Identity/Domain/Entity/User.php`, `FulfilIdentityErasure`, `EraseIdentitySubject`, `FulfilIdentityErasureResult` (property-to-label map must match constructor order), `ResweepErasedSubjects.php:130`, `ReconcileErasedSubjectReferences.php:135`, `api/src/Shared/Images/` (`ImageAttachment`, `RawBodyRoute`, `ImageRequestBodyReader`, `ImageRequestThrottle`, `ImageGetController`), ic-3 templates `BankLogoPutController`, `BankLogoDeleteController`, `BankLogoHolder`, `BankLogoSetter`, `BankLogoRemover`.
- Registries/gates: `api/.route-manifest.json` (`make sf.routes.manifest`), `api/.credential-proof-policy`, `api/.person-reference-policy`, `api/.audit-resource-types`, `api/.artifact-gate-placement`, `api/.behat-step-vocabulary`, `ImageConsumerAuthorizationGateTest`, `ImageWriteRouteAgreementGateTest`, `ImageDeletionRequestedPublisherGateTest`, `ErasureLockOrderTest`.
- Edge: Caddyfile lines 184-208 (`@imageWrite`), `UploadRoutePathAgreementGateTest:185`, `api/config/packages/rate_limiter.yaml:260-278` already admit and budget `users/<uuid>/avatar`.
- PWA: `ImageDisplay.tsx`, `ImageUploadField.tsx`, `imageReadUrl.ts`, `ApiEndpoints.ts`, `User.ts`, `ApiUserRepository.ts`, `BankLogoControl.tsx`, `ProfileView.tsx`, `UserDetailView.tsx`, `UsersTable/Cards/StackedList`, `BackOfficeLayoutClient.tsx:720` (`MonogramAvatar`).
DECISIONS/CONSTRAINTS (owner, 2026-12-01, also in the spec's frozen block):
- Only the user themself sets, replaces or removes their avatar (caller id must equal `{id}`, else 403); NO new permission, NO admin write path.
- Owner-route read allowed to the user themself or a caller holding `users.read`; a new owner voter (PermissionVoter is attribute-based, so this is new). Read refused otherwise.
- Avatar bytes served `no-store`; an avatar read is NOT audited (needs an `AuditPolicy` exclusion).
- One story, one PR (#1334).
- Design: `avatarImageId` is `Types::GUID` column `avatar_image_id`, `non-person` in `.person-reference-policy`; DTOs expose `hasAvatar`, never the id; each write leaves an explicit `UserAvatar` audit row (person-denoting, erasure owner `FulfilIdentityErasure`, never the image id) in the same transaction; the identity erasure reads the id under `findByIdForUpdate` before `users->remove`, queues the release in the same transaction, result category `avatar_release_queued`.
- Persistence: state-oriented, id only, no ManyToOne, no FK into `image`.
- Spec language is English (repo convention); conversation with Sergio is Spanish; commits/PR/docs in English.
- ub-mode applies; CLAUDE.md wins on branches/pushes/merges. Never `git add -A`; never force-push; merge only on explicit per-PR permission.
- An earlier `/bmad-code-review` was invoked with no target: it found nothing to review (branch was docs-only); review belongs after implementation.
```
