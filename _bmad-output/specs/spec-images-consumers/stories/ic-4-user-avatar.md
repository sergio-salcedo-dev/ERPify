---
title: 'ic-4 User avatar'
type: 'feature'
created: '2026-12-01'
status: 'done'
baseline_commit: 'be707638156623c59efaa2b7c113f9670d1c61c6'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/specs/spec-images-consumers/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-images-consumers/wire-contract.md'
  - '{project-root}/_bmad-output/specs/spec-images-consumers/consumer-matrix.md'
  - '{project-root}/_bmad-output/specs/spec-images-consumers/stories/ic-3-bank-logo.md'
  - '{project-root}/docs/adr/image-read-route-contract.md'
  - '{project-root}/api/CLAUDE.md'
  - '{project-root}/pwa/CLAUDE.md'
---

<frozen-after-approval reason="human-owned intent — do not modify unless human renegotiates">

## Intent

**Problem:** A user has no avatar. `Shared/Images` and the ic-1 seam exist and ic-3 wired the bank logo, but `User` holds no image id and nothing uploads, reads, audits or erases a face. An avatar is a natural person's data, so unlike a logo it needs an owner-scoped read, an audit trail and a release inside the identity erasure.

**Approach:** Wire `User` to `ImageAttachment` as ic-3 did for `Bank`: `User::$avatarImageId`, owner-locked `PUT`/`DELETE /api/v1/backoffice/users/{id}/avatar`, an owner-scoped `GET` on the same path, `hasAvatar` (never the id) on the user Resource DTOs, an explicit `UserAvatar` audit row per write, release on replace, remove and inside `FulfilIdentityErasure`, and the avatar on the profile and user screens.

## Boundaries & Constraints

**Always:**
- The aggregate holds only the opaque id: `private ?string $avatarImageId`, `Types::GUID` column `avatar_image_id`, no `ManyToOne`, no foreign key. `User::changeAvatar()` is a no-op on an equal id, bumps `updatedAt`, records no domain event and `UserSnapshot`-style payloads stay untouched.
- **Decisions (owner, 2026-12-01).** (1) Only the user themself sets, replaces or removes their avatar: the caller's id must equal `{id}`, else `403`; no new permission, and an admin cannot set or clear another person's face. (2) The owner-route read is allowed to the user themself or a caller holding `users.read`, else `403`; it resolves the image only through the target user's current `avatarImageId` and answers `404` when none is held. (3) Avatar bytes are served `no-store` (ADR D3, zero deletion SLA) with the shared body-isolation headers. (4) An avatar read is not audited: the owner route writes no `audit_log` row (the exclusion is explicit in `AuditPolicy`, pinned by a test, recorded in `D1:avatar`), and the write rows are the only trace. (5) One story, one PR.
- Write route order: authentication, self check (`ActorContextFactory->current()->isUser($id)`), `Uuid::ensure`, owner existence, `ImageRequestThrottle::ensureWithinWriteBudget()`, then `ImageRequestBodyReader::read()`, then `ImageAttachment` over a `UserAvatarHolder` that locks the user row (`UserFinder::findForUpdate` over the existing `findByIdForUpdate`). The route carries `RawBodyRoute::ATTRIBUTE`; the Caddy `@imageWrite` matcher and `UploadRoutePathAgreementGateTest` already admit `users/<uuid>/avatar`, so the path is fixed and `ImageWriteRouteAgreementGateTest` must stay green. Route names do not begin `shared_`.
- The user Resource DTOs (`UserListResource`, `UserDetailResource`, built from `UserRow` by a DQL boolean expression) expose `hasAvatar`, never the id. `ImageConsumerAuthorizationGateTest` registers `User.php::avatarImageId` and `::column:avatar_image_id` under a new ADR anchor `D1:avatar`.
- Each write (set, replace, remove) writes one explicit `AuditLogger` row of the person-denoting resource type `UserAvatar`, in the same transaction as the mutation and the queued release, recording operation, actor and subject and never the image id. The type constant lives in `FulfilIdentityErasure`; `.audit-resource-types` registers it `person :: FulfilIdentityErasure.php :: <witness feature>`; the erasure, `ResweepErasedSubjects` and `ReconcileErasedSubjectReferences` each anonymise it like `User`.
- `EraseIdentitySubject` reads `avatarImageId` under `findByIdForUpdate` before `users->remove`, queues the release in the same transaction through `ImageAttachment::release()`, and `FulfilIdentityErasureResult` gains the category `avatar_release_queued`, worded "queued", never "erased". `ErasureLockOrderTest` keeps its order: user row before image.
- `api/.person-reference-policy`: `User::$avatarImageId => non-person`. Routes are classified `ordinary` in `api/.credential-proof-policy`. Registries and docs owed: `.route-manifest.json` (`make sf.routes.manifest`), `.artifact-gate-placement`, `.behat-step-vocabulary`, read-route ADR `D1:avatar`, `PRODUCTION_SECURITY_CHECKLIST.md` §7 (residuals 5, 6, 12), architecture pages, Postman collection.
- PWA: the shared display and upload preview only read the shared route by id, so `ImageDisplay` and `ImageUploadField` gain an optional `src` (through `safeHref`) used by the avatar consumer; `User` gains `hasAvatar` (optional-tolerant guard in `ApiUserRepository`); `API_ENDPOINTS.BACKOFFICE.USERS` gains the avatar keys and `api-endpoint-contract` its method rows; copy is English; no new route, so no new `metadata.title`.
- The three review layers run on this story (GDPR and audit surface), and the artifact states where each ran. `ub-mode` applies: tests first.

**Never:** No new permission and no admin write path. No avatar id in any DTO, event, log or audit row. No new domain event. No generic or `shared_` avatar route. No edit to `ImageDeletionRequestedPublisherGateTest` `PUBLISHERS`. No batch avatar endpoint, no variants. No `#[PersonalData]` seal claim (`User` is not an `AuditedEntity`). No bank-account image.

## I/O & Edge-Case Matrix

| Scenario | Input / State | Expected Output / Behavior | Error Handling |
|----------|--------------|---------------------------|----------------|
| Not self | Write by a caller whose id differs from `{id}`, admin included | `403`, nothing stored, body not read | N/A |
| Read allowed | Self or `users.read`; avatar held | `200`, image bytes, `Cache-Control: no-store`, no audit row | N/A |
| Read refused | Other session without `users.read` | `403`, nothing served | N/A |
| Read, none held | Target holds no avatar | `404`, no body | N/A |
| Set | Valid image by the user themself | `200 {imageId}`; held; `updatedAt` bumped; no domain event; one `UserAvatar` audit row | N/A |
| Replace | User holds one; valid image | `200`; new id held; exactly one release queued for the old id | N/A |
| Bad owner | Malformed / absent user id | `400 invalid-uuid` / `404`, nothing stored, body not read | N/A |
| Bad body | No or unequal `Content-Length`; over cap; non-image; empty | `411` / `413` / `415` / `422`, no row, no object | Problem Details per `wire-contract.md` |
| Remove, none held | Nothing held | `204`, no row change, no release, no audit row | N/A |
| Replace failure | Failure after the mint | Rollback, new id released in a fresh transaction | Proved over the ORM holder after a real manager reset |
| Erase identity | User holds an avatar | Row removed, one release queued in the same transaction, `avatar_release_queued` reported, bytes 404 once the queue drains, `UserAvatar` audit rows anonymised | A rolled-back erasure queues nothing |
| Erase races replace | Concurrent erasure and replace | The user row lock decides; the loser compensates its new id; one release per replaced id | N/A |
| Image fails to load | Released or unreachable avatar | Placeholder (initials monogram), no broken glyph | N/A |
| Throttled | Budget spent | `429` + `Retry-After` | N/A |

</frozen-after-approval>

## Code Map

- `api/src/Iam/Identity/Domain/Entity/User.php` -- add `avatarImageId` and `changeAvatar()`; NOT an `AuditedEntity`, keep it so.
- `api/src/Iam/Identity/Domain/Repository/UserRepository.php`, `Infrastructure/.../DoctrineUserRepository.php` -- `findByIdForUpdate` exists; reuse. `Application/UserFinder.php` -- add `findForUpdate` like `BankFinder`.
- `api/src/Iam/Identity/Domain/Projection/UserRow.php`, `DoctrineUserSearchRepository.php` -- add `hasAvatar` via DQL `CASE`; `UserListResource`, `UserDetailResource`, `Infrastructure/Http/UserResourceMapper.php`.
- `api/src/Backoffice/Bank/Application/BankLogoHolder.php`, `BankLogoSetter.php`, `BankLogoRemover.php`; `Infrastructure/Controller/BankLogoPutController.php`, `BankLogoDeleteController.php` -- the template to mirror; `Shared/Images/Application/ImageAttachment.php` -- `replace`, `remove`, public `release`.
- `api/src/Iam/Identity/Application/FulfilIdentityErasure.php`, `EraseIdentitySubject.php`, `FulfilIdentityErasureResult.php` (+ `EraseIdentitySubjectCommand`, `UserEraseController`), `ResweepErasedSubjects.php:130`, `ReconcileErasedSubjectReferences.php:135` -- erasure wiring; explicit audit-row examples at `ChangeUserRoles.php:185`, `UnlockUserAccount.php:94`.
- `api/src/Shared/Images/Infrastructure/Controller/ImageGetController.php` -- cache and isolation headers are private methods, no shared helper: extract or copy. `Shared/Audit/Domain/AuditPolicy.php` -- `shared_` prefix excludes audit; `_audit_resource_type` route default as in `BankGetController`. `PermissionVoter` is attribute-based and ignores the subject: an owner voter is new.
- `api/frankenphp/Caddyfile:184-208`, `api/tests/Unit/Gate/UploadRoutePathAgreementGateTest.php:185`, `rate_limiter.yaml:260-278` -- already admit and budget the avatar; do not edit unless a path changes.
- `api/tests/Unit/Shared/Images/ImageConsumerAuthorizationGateTest.php` REGISTRY, `api/.person-reference-policy:209`, `.audit-resource-types`, `.credential-proof-policy`, `.route-manifest.json`, `.artifact-gate-placement`, `.behat-step-vocabulary`; Behat `HttpRequestContext` raw-body step is reusable, `ImageFixtureContext` holder step is bank-only (add a user twin).
- `pwa/src/components/erpify/ImageDisplay.tsx`, `ImageUploadField.tsx`, `pwa/src/context/shared/images/infrastructure/imageReadUrl.ts`, `ApiEndpoints.ts:103-133` -- add `src`; `pwa/src/context/backoffice/user/domain/User.ts`, `infrastructure/ApiUserRepository.ts` -- `hasAvatar`.
- `pwa/src/app/backoffice/banks/_components/BankLogoControl.tsx`, `banks/[id]/edit/page.tsx` -- template for an `AvatarControl`; targets: `profile/_components/ProfileView.tsx`, `users/_components/UserDetailView.tsx`, `UsersTable|Cards|StackedList`, optionally `BackOfficeLayoutClient.tsx:720` (`MonogramAvatar` fallback).

## Tasks & Acceptance

**Execution** (TDD per task):
- [x] `api/migrations/2026/` via `make db.diff` -- add `identity_user.avatar_image_id UUID NULL`.
- [x] `User`, `UserFinder`, `UserAvatarHolder`, `UserAvatarSetter`, `UserAvatarRemover` + two controllers + read controller and owner voter -- the self-only write slice and the owner read (`self || users.read`, `no-store`, unaudited).
- [x] `UserRow`, Resource DTOs, mapper, golden tests -- `hasAvatar`.
- [x] `FulfilIdentityErasure` family, result, CLI, `UserEraseController` -- release and `avatar_release_queued`; `UserAvatar` anonymisation in the three sweeps.
- [x] Registries, ADR `D1:avatar`, checklist §7, architecture docs, Postman -- as listed under Always.
- [x] Behat (`users/avatar.feature`, erase scenario with the audit witness), functional (throttle, audit, through-Caddy over 1 MB, erasure rollback and race), unit (holder, clone tripwire, controller order gate).
- [x] PWA: `src` on the seam, `User.hasAvatar`, `AvatarControl`, screens, Vitest and a Playwright spec of set, replace, remove.

**Acceptance Criteria:**
- Given a user holding an avatar, when their identity is erased and the queue drains, then the owner route and `GET /api/v1/images/{id}` answer 404, no `UserAvatar` audit row names them, and the result reports `avatar_release_queued`.
- Given any avatar write, then exactly one `UserAvatar` audit row exists whose payload carries no image id.
- Given a user Resource DTO, when serialised, then `hasAvatar` is present and no image id appears anywhere in the response.
- Given `make php.quality`, `make pwa.quality` and the touched `php.lint.*` gates, then all exit 0 from fresh runs.

## Implementation Notes

- **Holder and audit.** `UserAvatarHolder` (`Iam/Identity/Application`, beside the erasure that owns the `UserAvatar` type) implements `ImageHolder` over `UserFinder::findForUpdate` and writes the explicit `security` row from `attach()`, so the row commits with the mutation and the queued release. The operation is the action name (`USER_AVATAR_SET`, `_REPLACED`, `_REMOVED`), the row has no metadata, and removing nothing writes no row. No new `AuditMetadataKey` was needed for the write; `avatar_release_queued` (a count) is a key of the erasure's combined row.
- **Self check before `Uuid::ensure`.** The write order of the spec puts the owner check first, so a malformed or absent id that is not the caller's answers `403 avatar-owner-only`, not `400`/`404`; the I/O matrix row "Bad owner" holds only for the caller's own id. Pinned in `avatar.feature` and recorded in `docs/api-error-contract.md`. `wire-contract.md` still describes the generic order.
- **Read side.** `UserAvatarVoter` (attribute `USER_AVATAR_READ`, not shaped like a permission so `/me` and `PermissionVoter` ignore it) decides before the action; the controller serves `no-store` through the new `ImageBodyIsolationHeaders` extracted from `ImageGetController`. `AuditPolicy` excludes route names ending `_avatar_get`.
- **Erasure.** `EraseIdentitySubject` reads the identity `FOR UPDATE` and queues the release through `ImageAttachment::release()`; the `UserAvatar` audit rows are anonymised beside the `User` ones in the erasure, `ResweepErasedSubjects` and (as a second reader of the same axis) the reconciler. The erasure's Behat query budget went 32 to 33 (the second resource `UPDATE`).
- **PWA.** `ImageDisplay`/`ImageUploadField` take an optional owner-supplied `src`; the client never holds an image id. The profile cannot tell an absent avatar from a failed read (residual (e) in the checklist). The optional top-bar monogram swap was not done.
- **Review layers.** Blind Hunter, Edge Case Hunter and Acceptance Auditor ran as three parallel read-only subagents on this worktree, in one session, before any pull request existed (so no review threads to read). Their triage is below.

## Spec Change Log

- 2026-12-01 (implementation): the I/O matrix row "Bad owner" is narrowed to the caller's own id, because the spec's own write order puts the self check before id validation. No frozen text was edited.

## Review Triage Log

| Finding | Verdict | Evidence / route |
|---|---|---|
| Reconciler's avatar half pinned by no test (Acceptance) | patch | `ReconcileErasedSubjectReferencesAvatarTest::itAsksForTheAvatarRowsOfTheAuditTrailAndReportsAnIdHeldOnlyThere` over a type-keyed double |
| "Bad owner" matrix row contradicts the write order, undocumented (Acceptance, Edge) | patch | Implementation Notes and `docs/api-error-contract.md`; the order is the spec's, the matrix row narrowed |
| Error-contract paragraph says no exception carries a context; the 429 answers missing (Acceptance) | patch | reworded; 429 row added |
| False comments "a write view never carries `hasAvatar`" (Acceptance) | patch | PATCH roles and status return `UserDetailResource`; both comments reworded |
| Checklist 13(b) says suspending clears the avatar (Acceptance) | patch | reworded: erasure or database; suspension leaves it readable |
| Docblocks and ADR say the read budget is the shared route's alone (Acceptance) | patch | `ImageRequestThrottle`, `rate_limiter.yaml`, ADR bullet |
| `consumer-matrix.md` cells still **open** (Acceptance) | patch | decided cells filled in |
| Read-only list rows keep a failed URL and a replaced avatar keeps its URL (Edge) | patch | `UserAvatar` uses `revisionOf(updatedAt)` as the URL revision |
| `UserAvatar` rows are covered by the row lock only through the actor clause (Edge) | patch | stated at `FulfilIdentityErasure::anonymiseResourceRows`; holds while writes are self-only |
| Profile reads a failed avatar GET as "none held" (Edge, Blind) | patch (owner decision, third round) | The owner asked for `hasAvatar` on `/me`: `MeResource`, `SecurityUser::hasAvatar()`, `Identity.hasAvatar`, seeded into `AvatarControl` and kept current through the session's `override`. What stays is a flag stale across devices, Checklist §7 item thirteen (e) |
| A list page spends the read budget a row at a time (Edge) | residual | sized in item thirteen (c); a larger bucket is a number to decide against a measured page size |
| Refused cross-user write leaves no audit row (Blind) | residual | recorded in `D1:avatar` and item thirteen (f) |
| `changeAvatar()` bumps `updatedAt`, visible to `users.read` (Blind) | residual | required by the spec; item thirteen (g) |

**Second round (step-04, four layers on the finished diff: Blind Hunter, Edge Case Hunter, Verification Gap, Acceptance Auditor; each read-only, over the diff file, on this worktree, before any ready PR).** No review thread existed on PR #1334 beyond the Sonar pass on the docs-only head.

| Finding | Verdict | Evidence / route |
|---|---|---|
| Behat set scenario asserts 0 events named `erpify.iam.identity.user.updated` (Acceptance) | medium, patch | the name exists nowhere in `api/src` (real names are `…roles-changed`, `…deactivated`); the line cannot fail |
| `UserAvatarVoterTest::testTheAttributeIsNotAPermissionShape` ends on `class_exists` and never shows the permission voter abstains; `'users.read'` is a literal (Blind, Verification Gap) | low, patch | `PermissionVoter::supports()` is `permissions->contains()`, so a catalog assertion is the real claim and also pins the literal |
| Added comment lines over 120 columns in `rate_limiter.yaml` and `FulfilIdentityErasure` (Blind) | low, patch | measured on the diff: two lines |
| `wire-contract.md` and `SPEC.md` Open Questions still say the avatar audience, audit and cache are open (Acceptance) | medium, patch | the next story reads them as undecided; decisions are in the frozen block and ADR `D1:avatar` |
| Playwright avatar spec and the PHP through-Caddy probe mutate one identity on one stack (Verification Gap) | medium, patch | `ci.test` is `php.test pwa.test`; the spec asserts "no avatar" and exact `?v=1/2`; the spec gets its own seeded administrator |
| Triage log cites `ReconcileErasedSubjectReferencesTest` for a method that lives in `…AvatarTest` (Blind, Acceptance) | low, patch | corrected above |
| "Bad owner" frozen row unreachable on PUT/DELETE: 403 `avatar-owner-only` for any id not the caller's (Edge, Acceptance) | low, not a defect | the frozen Always order (self check first) and Decision 1 allow exactly one reading, so no loopback; the frozen row still reads 400/404 and only the owner can amend it |
| Profile reads a transient avatar failure as "none held"; `AvatarControl` is keyed on the user id so a changed `hasAvatar` is not picked up (Edge, Blind) | low, patch | closed with the row above: the control is seeded from the session and reports its own writes back to it, so a return to the profile does not seed the answer given before the write |
| Order gate reads `strpos` on method text, not tokens (Blind, Acceptance) | low, rejected | each order has a runtime test behind it (Behat 403 for foreign, malformed and absent ids; throttle-before-body 429 with a wrong length; read budget before lookup) |
| `AuditPolicy` excludes the avatar read by route-name suffix; no sampled alternative (Blind) | false | decision 4 of the frozen block, pinned by `AuditPolicyTest`; the docblock states the reason |
| No `ETag`/thumbnail, full image per tile, list fan-out cost (Blind) | false | `no-store` and "no variants" are frozen; the cost is sized in item thirteen (c) |
| `PUT` returns `{imageId}` (Blind) | false | the I/O matrix and `wire-contract.md` require `200 {imageId}` on every image write |
| `User`/`UserAvatar` hand-listed in the three sweeps (Blind) | low, rejected | each site uses the pair differently (`begin` then `complete`); the registry and the Behat witness cover a missing one |
| `avatarReleaseQueued` summed into the result total, thirteenth constructor parameter, PHPMD suppressions (Blind) | low, rejected | the field is a labelled category like its siblings; suppressions carry reasons as the rule asks |
| `revisionOf(updatedAt)` has one-second resolution (Blind) | low, rejected | needs two avatar changes inside a second after a failed load; the control's own counter covers the writer |
| Sentinel `"avatar"` imageId in `AvatarControl` (Blind) | low, rejected | developer-only, no caller will diverge: the value never leaves the component |
| `GET` between a replace and its release answers `image-not-available` (Edge) | low, rejected | the window is the replace commit; the next load reads the new id |
| No test pins that the avatar release never locks the image row (Acceptance) | low, rejected | `ErasureLockOrderTest` runs over the journaling double that records the identity lock; the release inserts an outbox row only |

## Verification

**Commands:**
- `make php.stan` on every changed PHP file, then `make php.quality` -- expected: exit 0
- `make php.unit c='--filter Avatar'` and `make php.behat` for `users/avatar.feature` -- expected: green
- `make pwa.quality` and `make pwa.test.unit` -- expected: exit 0
- `make php.lint.route-manifest php.lint.person-reference php.lint.audit-resource php.lint.documents-ingest` -- expected: exit 0
