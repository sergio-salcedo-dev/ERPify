---
title: 'ic-4 User avatar'
type: 'feature'
created: '2026-12-01'
status: 'draft'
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
- Write route order: authentication, authorization of the caller for the target, `Uuid::ensure`, owner existence, `ImageRequestThrottle::ensureWithinWriteBudget()`, then `ImageRequestBodyReader::read()`, then `ImageAttachment` over a `UserAvatarHolder` that locks the user row (`UserFinder::findForUpdate` over the existing `findByIdForUpdate`). The route carries `RawBodyRoute::ATTRIBUTE`; the Caddy `@imageWrite` matcher and `UploadRoutePathAgreementGateTest` already admit `users/<uuid>/avatar`, so the path is fixed and `ImageWriteRouteAgreementGateTest` must stay green. Route names do not begin `shared_`.
- The user Resource DTOs (`UserListResource`, `UserDetailResource`, built from `UserRow` by a DQL boolean expression) expose `hasAvatar`, never the id. `ImageConsumerAuthorizationGateTest` registers `User.php::avatarImageId` and `::column:avatar_image_id` under a new ADR anchor `D1:avatar`.
- Each write (set, replace, remove) writes one explicit `AuditLogger` row of the person-denoting resource type `UserAvatar`, in the same transaction as the mutation and the queued release, recording operation, actor and subject and never the image id. The type constant lives in `FulfilIdentityErasure`; `.audit-resource-types` registers it `person :: FulfilIdentityErasure.php :: <witness feature>`; the erasure, `ResweepErasedSubjects` and `ReconcileErasedSubjectReferences` each anonymise it like `User`.
- `EraseIdentitySubject` reads `avatarImageId` under `findByIdForUpdate` before `users->remove`, queues the release in the same transaction through `ImageAttachment::release()`, and `FulfilIdentityErasureResult` gains the category `avatar_release_queued`, worded "queued", never "erased". `ErasureLockOrderTest` keeps its order: user row before image.
- `api/.person-reference-policy`: `User::$avatarImageId => non-person`. Routes are classified `ordinary` in `api/.credential-proof-policy`. Registries and docs owed: `.route-manifest.json` (`make sf.routes.manifest`), `.artifact-gate-placement`, `.behat-step-vocabulary`, read-route ADR `D1:avatar`, `PRODUCTION_SECURITY_CHECKLIST.md` §7 (residuals 5, 6, 12), architecture pages, Postman collection.
- PWA: the shared display and upload preview only read the shared route by id, so `ImageDisplay` and `ImageUploadField` gain an optional `src` (through `safeHref`) used by the avatar consumer; `User` gains `hasAvatar` (optional-tolerant guard in `ApiUserRepository`); `API_ENDPOINTS.BACKOFFICE.USERS` gains the avatar keys and `api-endpoint-contract` its method rows; copy is English; no new route, so no new `metadata.title`.
- The three review layers run on this story (GDPR and audit surface), and the artifact states where each ran. `ub-mode` applies: tests first.

**Never:** No avatar id in any DTO, event, log or audit row. No new domain event. No generic or `shared_` avatar route. No edit to `ImageDeletionRequestedPublisherGateTest` `PUBLISHERS`. No batch avatar endpoint, no variants. No `#[PersonalData]` seal claim (`User` is not an `AuditedEntity`). No bank-account image.

## I/O & Edge-Case Matrix

| Scenario | Input / State | Expected Output / Behavior | Error Handling |
|----------|--------------|---------------------------|----------------|
| Bad owner | Malformed / absent user id | `400 invalid-uuid` / `404`, nothing stored, body not read | N/A |
| Bad body | No or unequal `Content-Length`; over cap; non-image; empty | `411` / `413` / `415` / `422`, no row, no object | Problem Details per `wire-contract.md` |
| Remove, none held | Nothing held | `204`, no row change, no release, no audit row | N/A |
| Replace failure | Failure after the mint | Rollback, new id released in a fresh transaction | Proved over the ORM holder after a real manager reset |
| Erase identity | User holds an avatar | Row removed, one release queued in the same transaction, `avatar_release_queued` reported, bytes 404 once the queue drains, `UserAvatar` audit rows anonymised | A rolled-back erasure queues nothing |
| Erase races replace | Concurrent erasure and replace | The user row lock decides; the loser compensates its new id; one release per replaced id | N/A |
| Image fails to load | Released or unreachable avatar | Placeholder (initials monogram), no broken glyph | N/A |
| Throttled | Budget spent | `429` + `Retry-After` | N/A |

</frozen-after-approval>

## Open Questions

1. **Who may set, replace or remove an avatar?** The existing Caddy matcher only admits `/backoffice/users/{id}/avatar`, so every option uses that path (a `/me/avatar` would need a Caddyfile and gate edit). All `users.*` grants are ADMIN-only today.
   - A) **Self only** (caller's id equals `{id}`; no new permission). Least privilege: nobody puts a face on another person. An admin cannot clear an inappropriate avatar except by erasing the identity.
   - B) **Self, plus an admin on behalf of others** (new permission `users.avatar`, ADMIN-only). Admin moderation works; an admin can now set a face for a person, which is a new authority to classify and audit.
   - C) **Admin only.** Users cannot manage their own face; weakest fit with "a user sets an avatar".
2. **Who may read an avatar through the owner route?** (The voter is session-based, so frontoffice or portal sessions follow whatever rule you pick.)
   - A) **Self, or anyone holding `users.read`.** Covers the profile, the top bar and the admin users list/detail; nothing else reaches it.
   - B) **Self only.** Admin lists show initials, never a face.
   - C) **Any authenticated session.** Simplest, but then the owner route protects nothing the shared route does not already.
3. **Cache window for avatar bytes** (users list fans out N reads; ADR D3: a zero deletion SLA means `no-store`).
   - A) `private, max-age=3600`, as the shared route. Cheap, but a deleted avatar can stay in a browser up to an hour after erasure was confirmed.
   - B) `no-store`. Honours the erasure promise literally; every render refetches, bounded by the read budget.
   - C) `private, no-cache` with a validator (`ETag`/304 through `HttpCacheValidator`). Deletion is immediate and unchanged avatars cost a 304, not a body; the ADR needs a new line since D3 names `no-store`.
4. **Is an avatar read audited?**
   - A) **No**: the write row is the only trace (route excluded from the generic read audit, recorded in `D1:avatar`). No volume.
   - B) **Every read** writes a `UserAvatar` row. Full trail, but one row per avatar on every list render.
   - C) **Sampled.** Cheaper than B, but a sampled trail proves nothing about a specific read.
5. **One story or two?** The projection is about 90-100 files (ic-3 was 98, accepted), above the ~70 cut and at the ~100 split line of `SPEC.md`.
   - A) **One story, one PR** (fewest PRs; the API is unusable without its screen).
   - B) **Split** into ic-4 (API: attach, owner read, audit, erasure) and a PWA story (screens, seam `src` extension); needs a `stories.yaml` entry and two PRs.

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

**Execution** (final scope settles after the open questions; TDD per task):
- [ ] `api/migrations/2026/` via `make db.diff` -- add `identity_user.avatar_image_id UUID NULL`.
- [ ] `User`, `UserFinder`, `UserAvatarHolder`, `UserAvatarSetter`, `UserAvatarRemover` + two controllers + read controller and owner voter -- the write and read slice per the answers.
- [ ] `UserRow`, Resource DTOs, mapper, golden tests -- `hasAvatar`.
- [ ] `FulfilIdentityErasure` family, result, CLI, `UserEraseController` -- release and `avatar_release_queued`; `UserAvatar` anonymisation in the three sweeps.
- [ ] Registries, ADR `D1:avatar`, checklist §7, architecture docs, Postman -- as listed under Always.
- [ ] Behat (`users/avatar.feature`, erase scenario with the audit witness), functional (throttle, audit, through-Caddy over 1 MB, erasure rollback and race), unit (holder, clone tripwire, controller order gate).
- [ ] PWA: `src` on the seam, `User.hasAvatar`, `AvatarControl`, screens, Vitest and a Playwright spec of set, replace, remove.

**Acceptance Criteria:**
- Given a user holding an avatar, when their identity is erased and the queue drains, then the owner route and `GET /api/v1/images/{id}` answer 404, no `UserAvatar` audit row names them, and the result reports `avatar_release_queued`.
- Given any avatar write, then exactly one `UserAvatar` audit row exists whose payload carries no image id.
- Given a user Resource DTO, when serialised, then `hasAvatar` is present and no image id appears anywhere in the response.
- Given `make php.quality`, `make pwa.quality` and the touched `php.lint.*` gates, then all exit 0 from fresh runs.

## Implementation Notes

## Spec Change Log

## Review Triage Log

## Verification

**Commands:**
- `make php.stan` on every changed PHP file, then `make php.quality` -- expected: exit 0
- `make php.unit c='--filter Avatar'` and `make php.behat` for `users/avatar.feature` -- expected: green
- `make pwa.quality` and `make pwa.test.unit` -- expected: exit 0
- `make php.lint.route-manifest php.lint.person-reference php.lint.audit-resource php.lint.documents-ingest` -- expected: exit 0
