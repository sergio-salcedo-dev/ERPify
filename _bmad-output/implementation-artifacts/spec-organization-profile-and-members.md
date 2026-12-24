---
title: 'Organization profile and member list (read-only back-office surface)'
type: 'feature'
created: '2026-12-24'
status: 'in-review'
route: 'dispatch'
review_loop_iteration: 0
baseline_commit: 'cfcc6f9b94f01e667889791ee4a7d7ffc7e6e04f'
context:
  - '{project-root}/docs/adr/authorization-model-boundaries.md'
  - '{project-root}/docs/adr/bank-bankaccount-modeling.md'
---

<frozen-after-approval reason="human-owned intent — do not modify unless human renegotiates">

## Intent

**Problem:** `Organization` and `Membership` exist only as aggregates and CLI bootstrap. No HTTP route reads them and the PWA shows a "planned module" placeholder at the route its menu names for the organization, so nobody can see which organization the installation is or who belongs to it.

**Approach:** Publish two read routes — the caller's organization profile and its keyset-paginated member list (membership joined to the identity's display data) — and replace the placeholder with a real page: profile card plus member table, each gated by its own permission.

## Boundaries & Constraints

**Always:**
- The organization is resolved from the CALLER's membership, never from "the installation's one organization", so the read stays correct the day tenancy opens.
- Members of another organization never appear in the list.
- The member list exposes person data (email, roles, status), so it is governed by the permission that governs the users register (`users.read`, ADMIN-only).
- The profile returns only what the aggregate holds: `id`, `name`, `createdAt`, `updatedAt`.
- Cross-context read composition is a DQL JOIN into a projection DTO inside `Infrastructure/`, registered as a published seam; `Organization`'s Domain and Application import nothing of `Iam`.
- No person-identifying value in a query string: the member list publishes no filter.
- PWA copy is English; the route declares `metadata.title`; member links go through `safeHref` + `encodeURIComponent`.

**Never:**
- No write route: `Organization` has no editable attribute with behaviour (a name set once by `provision()`), so `PUT /organization` is not built. Legal/fiscal profile fields belong to the convergence roadmap's "company profile / Settings" capability and wait for an owner decision.
- No member management (add/remove/suspend): users are managed in the users register, which the list links to.
- No `organization_id` on business tables, no migration, no new persisted person id.
- No second PWA route: the page replaces the placeholder at `/backoffice/companies`.

## I/O & Edge-Case Matrix

| Scenario | Input / State | Expected Output / Behavior | Error Handling |
|----------|--------------|---------------------------|----------------|
| Profile, member with `organization.read` | `GET /api/v1/organization` as VIEWER/EDITOR/MANAGER/ADMIN | 200 `{data:{id,name,createdAt,updatedAt}}` | N/A |
| Profile, anonymous | no session | 401 `unauthenticated` | pipeline |
| Profile, no tier role | role-less or AUDIT_READER-only | 403 `forbidden` | pipeline |
| Profile, caller without membership | permission held, no membership row | 404 `organization-not-found` | `NotFound` marker |
| Members, ADMIN | `GET /api/v1/organization/members` | 200 keyset page of `{userId,email,status,roles,joinedAt}` + cursor-only envelope | N/A |
| Members, non-ADMIN | VIEWER/EDITOR/MANAGER/AUDIT_READER/role-less | 403 `forbidden` | pipeline |
| Members, second organization seeded | ADMIN of org A | only org A's members | N/A |
| Members, any filter | `filters[0][field]=email…` | 422 `unknown-search-field` | search pipeline |
| Members, unknown sort | `sort=roles` | 400 `unknown-sort-field` | search pipeline |

</frozen-after-approval>

## Code Map

- `api/src/Organization/Organization/Domain/Entity/Organization.php` -- aggregate: `id`, `name`, timestamps; no mutator. Do not add fields.
- `api/src/Organization/Membership/Application/FindUserOrganizationId.php` -- published seam resolving a user's organization id; reuse for the profile read.
- `api/src/Organization/Membership/Domain/Repository/MembershipRepository.php` -- `findByUserId()` raises on a duplicated link; reuse inside the Membership module.
- `api/src/Iam/Identity/Infrastructure/Controller/UserSearchController.php`, `…/Persistence/Doctrine/DoctrineUserSearchRepository.php` -- the keyset list pattern to mirror (`SearchQuery`, `DoctrineSearchEngine`, `SearchResponder`).
- `api/src/Backoffice/BankAccount/Infrastructure/Persistence/Doctrine/DoctrineBankAccountCollectionSearchRepository.php` -- the sanctioned cross-context read: to-one DQL JOIN + `SELECT NEW` projection + allowlist/deptrac seam.
- `api/src/Shared/Audit/Application/ActorContextFactory.php` -- how a controller outside `Iam` learns the acting user id.
- `api/src/Iam/Identity/Infrastructure/Security/PermissionCatalog.php`, `StaticAuthorizationPolicy.php` -- permission vocabulary; `organization.read` needs a catalog line and no policy row (tier verb).
- `api/config/routes.yaml`, `api/.route-manifest.json`, `api/.credential-proof-policy`, `api/.bounded-context-allowlist`, `api/tools/deptrac/deptrac.yaml` -- registries to extend.
- `pwa/src/app/backoffice/companies/page.tsx`, `_lib/plannedModules.ts`, `_lib/backofficeMenu.ts` -- placeholder and the menu entry naming it.
- `pwa/src/context/backoffice/user/**`, `pwa/src/app/backoffice/users/**` -- adapter, guard, navigator, table and badge patterns to reuse.
- `pwa/src/context/shared/access/domain/Permission.ts`, `…/dependency-injection/infrastructure/Container.ts`, `…/http-client/infrastructure/ApiEndpoints.ts` -- vocabulary, bindings, paths.

## Tasks & Acceptance

**Execution:**
- [x] `api/src/Organization/Organization/{Application,Domain/Exception,Infrastructure/Http,Infrastructure/Controller}` -- profile finder, `OrganizationNotFound`, resource + mapper, `GET /organization` controller gated `organization.read`.
- [x] `api/src/Organization/Membership/{Domain/Projection,Domain/Repository,Application,Infrastructure}` -- member row, search port, searcher, Doctrine JOIN repository, resource + mapper, `GET /organization/members` controller gated `users.read`.
- [x] `api/config/routes.yaml` + registries -- mount `src/Organization/` under `/api/v1`; catalog, seams, manifest, credential-proof policy.
- [x] `api/tests`, `api/features/backoffice/organization` -- unit, functional (isolation with a second organization) and Behat per role.
- [x] `pwa/src/context/backoffice/organization/**` -- domain, application ports/use cases, API adapters, Inversify bindings.
- [x] `pwa/src/app/backoffice/companies/**` -- page, profile card, member table; menu entry and permission gating.
- [x] docs -- architecture pages, `api/docs`, bounded contexts, ADR paragraph, `api/CLAUDE.md` line.

**Acceptance Criteria:**
- AC1 Given a member holding `organization.read`, when it reads the profile, then it receives its own organization's `id`, `name`, `createdAt`, `updatedAt` and nothing else.
- AC2 Given a caller without `organization.read`, when it reads the profile, then 401 (anonymous) or 403.
- AC3 Given a caller with the permission and no membership, when it reads the profile, then 404 `organization-not-found`; when it reads the members, then 404 `caller-membership-not-found`.
- AC4 Given an administrator, when it reads the members, then each row carries `userId`, `email`, `status`, `roles`, `joinedAt` under the cursor-only envelope, in one data query.
- AC5 Given any role other than ADMIN, when it reads the members, then 403.
- AC6 Given two organizations, when an administrator of one reads the members, then no member of the other appears.
- AC7 Given a filter or an unknown sort on the members route, then the search pipeline refuses it (422).
- AC8 Given a PWA session without `organization.read`, when it opens the page, then an access-denied state renders and no request is sent; without `users.read` the profile renders and the member request is not sent.
- AC9 Given the page with data, then the profile card and member table render with loading, empty and error states, and each member links to its user detail.
- AC10 Given the menu, then the organization entry is painted only for a session holding `organization.read`.

**AC → test matrix:**

| AC | Tests |
|----|-------|
| AC1 | `OrganizationReadSurfaceFunctionalTest::testTheProfileIsTheCallersOrganizationAndStatesOnlyWhatTheAggregateHolds`, `…FollowsTheMembershipWhenTheCallerBelongsToTheOtherOrganization`, `…AReadTierMemberReadsTheProfile`; `OrganizationProfileFinderTest`; `OrganizationResourceMapperTest`; `features/backoffice/organization/read.feature` (administrator, viewer, editor, manager) |
| AC2 | `read.feature` (anonymous 401, role-less 403); `StaticAuthorizationPolicyOrganizationResourceTest` (AUDIT_READER and no role denied, tier-only grant) |
| AC3 | `OrganizationReadSurfaceFunctionalTest::testACallerWithNoMembershipHasNoProfileToRead`, `…AnAdministratorWithNoMembershipHasNoMembersToList`; `OrganizationProfileFinderTest`, `OrganizationMemberSearcherTest` |
| AC4 | `read.feature` (members envelope, 3 statements on the connection, row shape); `OrganizationReadSurfaceFunctionalTest::testAMemberRowCarriesTheIdentityDisplayDataAndNeverTheMembershipId`; `OrganizationMemberResourceMapperTest`; `OrganizationMemberRowTest` |
| AC5 | `read.feature` (viewer, editor, manager, role-less, default session → 403; anonymous → 401); `OrganizationReadSurfaceFunctionalTest::testAMemberWithoutTheRegisterPermissionIsRefusedTheMembers` |
| AC6 | `OrganizationReadSurfaceFunctionalTest::testTheMembersAreThoseOfTheCallersOrganizationAndNoOther`, `…TheKeysetWalkStaysInsideTheCallersOrganization`, `…TheDefaultOrderWalksEveryMemberOnce`; `OrganizationMemberSearcherTest::testItListsTheOrganizationOfTheCallerAndNoOther` |
| AC7 | `OrganizationReadSurfaceFunctionalTest::testNoFilterIsPublished`, `…AnUnpublishedSortIsRefused`; `read.feature` (filtering refused) |
| AC8 | `pwa/tests/app/backoffice/companies/organizationPage.test.tsx` ("issues no request when…" ×2, "shows the profile and asks for no member…") |
| AC9 | `organizationPage.test.tsx` (profile + members, link encoding, users-register link, skeletons, empty, both error/retry paths, next/prev, page size, empty followed page); `ApiOrganizationRepository.test.ts`; `sameOriginPaginationLink.test.ts` |
| AC10 | `pwa/tests/app/backoffice/backOfficeMenuPermissions.test.tsx` ("offers the organization entry to every session that may read the organization, and to no other") |

## Implementation Notes

- The workflow's implementation and review steps dispatch to subagents; this session has no subagent capability, so it implemented directly from the spec, and the independent review layers of step 4 did not run (see "Where the review layers ran").
- The caller's user id reaches the controllers through `Shared\Audit\Application\ActorContextFactory`, the same seam the Documents controllers use, so `Organization` imports no `Iam` security type.
- `OrganizationProfileFinder` consumes `FindUserOrganizationId` (the seam `Iam` already uses) — one allowlist line; `DoctrineOrganizationMemberSearchRepository` imports `Iam`'s `User` — the second. Both mirrored in deptrac `skip_violations`.
- `organization.read`: one line in `PermissionCatalog`, no row in `StaticAuthorizationPolicy` (tier verb). `/me` therefore publishes it to every tier.
- Fixtures: `trent`, `victor` and `edith` gained a membership (`Membership.yaml`) so the Behat lane can read the profile per tier; `leo` stays without one, which other scenarios depend on.
- The page-level route stays `/backoffice/companies`; its menu leaf is renamed "My organization" and gated on `organization.read`, and its `PlannedModules` line is deleted. `Employees` and `Departments` stay planned.
- `sameOriginPaginationLink` (`pwa/src/context/shared/search/infrastructure`) is a new shared helper used by the organization adapter. Five existing navigators carry a private copy of the same guard; converging them is proposed, not done here (it touches code this change does not otherwise edit).
- Not built, by decision: `PUT /organization` (no editable attribute with behaviour), member management, any legal/fiscal profile field (convergence roadmap, owner decision), `organization_id` on business tables (SaaS roadmap phase H).
- (decision by director under the owner's delegation) A caller with no membership answers two distinct 404 types, one per module (`organization-not-found`, `caller-membership-not-found`), because `FindUserOrganizationId` deliberately hands no exception across the module boundary. `membership-not-found` was not reused: `docs/api-error-contract.md` records that type as retired with a different meaning.

## Spec Change Log

- **Unknown sort is 422, not 400.** The frozen matrix row said `400 unknown-sort-field`; the shared search pipeline maps the whole `InvalidSearchCriteria` family to 422 (`docs/api-error-contract.md`), measured by the functional test. The row misdescribed an existing shared contract rather than this change's behaviour; the tests assert 422 and AC7 says so. The frozen block is left as approved. (decision by director under the owner's delegation)
- **Members without a membership is `caller-membership-not-found`.** AC3 first named `organization-not-found` for both routes; see Implementation Notes.

## Review Triage Log

Self-administered second look by the implementing session — not an independent layer.

| Finding | Verdict | Evidence / outcome |
|---------|---------|--------------------|
| A followed pagination link answering with no rows left the member list in its empty state with no pagination to leave by | medium — patched | `useOrganizationMembers` returns to the first page; `organizationPage.test.tsx` "starts over from the first page…" |
| With no `sort`, the keyset cursor needs `createdAt`/`id` on the projection and nothing exercised that path beyond one page | low — patched (test) | `testTheDefaultOrderWalksEveryMemberOnce` |
| `membership-not-found` would have revived a retired problem type under a new meaning | medium — patched | renamed to `caller-membership-not-found`; documented in `docs/api-error-contract.md` |
| Successful reads of the member list write no `audit_log` row | false | Access-log audit is opt-in per route (`_audit_canonical`); the users register, which exposes the same data, declares none either |
| The same-origin pagination-link guard exists as five private copies beside the new shared helper | low — proposed, not applied | Outside the files this change edits; named in the PR body |

## Design Notes

- **Permission for the profile:** `organization.read`, a tier verb with no policy row — VIEWER and above read their organization's name; a role-less or AUDIT_READER-only identity does not. Discarded: no gate at all (as `/me`) — the organization is a resource, not the caller's own identity, and a gate costs one catalog line. (decision by director under the owner's delegation)
- **Permission for the members:** `users.read`, reused. Discarded: a new `organization.readMembers` — it would be a second name for the same person-data exposure, and two names can be granted apart. (decision by director under the owner's delegation)
- **Cross-context read seam:** the JOIN lives in `Membership`'s Doctrine repository and imports `Iam`'s `User` entity, one allowlist line. The projection takes the status as a `BackedEnum` and keeps its value, so `Organization`'s Domain names no `Iam` type. Discarded: an `Iam` use case returning display data per id (an N+1 or a second paginated read whose order cannot drive the keyset).
- **No filters on the member list:** the users register is where people are searched; publishing none keeps an email out of every query string by construction.

## Role → permission table

| Role | `organization.read` (profile) | `users.read` (member list) |
|------|-------------------------------|----------------------------|
| VIEWER | yes (tier) | no |
| EDITOR | yes (tier) | no |
| MANAGER | yes (tier) | no |
| ADMIN | yes (wildcard tier) | yes (explicit row; `users` opts out of tiering) |
| AUDIT_READER | no | no |
| no role | no | no |

Pinned by `StaticAuthorizationPolicyOrganizationResourceTest::testTheSurfaceGrantsPerRole` (one row per role, and a test that the table covers every `Role` case), `PermissionResolverTest`, `MeResourceMapperTest`, `features/backoffice/identity/session.feature` and `features/backoffice/organization/read.feature`.

## Verification

**Results on the final tree (after merging `origin/main`):**

- `make php.stan` -- exit 0
- `make -k php.quality` -- exit 2, single red `composer.check.missing-deps` (`Extension "apcu" does not exist`, local image only)
- `make -k php.quality.dry-run` -- exit 2, same single red
- `make php.unit` -- 6976 tests; one failure, `ConstantTimeAuthBranchingBenchmarkTest` (a nanosecond timing ratio, measured under a host load average of 13 on 4 CPUs); it passes when re-run alone on a quieter host and touches nothing this change edits. The run before the merge was exit 0 (6954 tests)
- `make php.behat` -- exit 0, 715 scenarios, 7222 steps
- `pwa`: `npx vitest run` exit 0 (346 files, 2984 tests); `npm run lint`, `lint:graph`, `typecheck`, `format` exit 0
- No migration; `make db.diff` not applicable (no mapping changed)
- Not run: Playwright e2e, `make shell.lint` (no shell touched)

## Where the review layers ran

Pending. Blind Hunter, Edge Case Hunter and Acceptance Auditor have not run on this change: the build workflow's own review step needs subagents this session could not launch, and the orchestrator runs the three layers after this report. The only review so far is the self-administered second look in the Review Triage Log.
