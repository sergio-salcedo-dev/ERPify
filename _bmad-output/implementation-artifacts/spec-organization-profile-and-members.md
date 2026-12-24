---
title: 'Organization profile and member list (read-only back-office surface)'
type: 'feature'
created: '2026-12-24'
status: 'in-progress'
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
- [ ] `api/src/Organization/Organization/{Application,Domain/Exception,Infrastructure/Http,Infrastructure/Controller}` -- profile finder, `OrganizationNotFound`, resource + mapper, `GET /organization` controller gated `organization.read`.
- [ ] `api/src/Organization/Membership/{Domain/Projection,Domain/Repository,Application,Infrastructure}` -- member row, search port, searcher, Doctrine JOIN repository, resource + mapper, `GET /organization/members` controller gated `users.read`.
- [ ] `api/config/routes.yaml` + registries -- mount `src/Organization/` under `/api/v1`; catalog, seams, manifest, credential-proof policy.
- [ ] `api/tests`, `api/features/backoffice/organization` -- unit, functional (isolation with a second organization) and Behat per role.
- [ ] `pwa/src/context/backoffice/organization/**` -- domain, application ports/use cases, API adapters, Inversify bindings.
- [ ] `pwa/src/app/backoffice/companies/**` -- page, profile card, member table; menu entry and permission gating.
- [ ] docs -- architecture pages, `api/docs`, bounded contexts, ADR paragraph, `api/CLAUDE.md` line.

**Acceptance Criteria:**
- AC1 Given a member holding `organization.read`, when it reads the profile, then it receives its own organization's `id`, `name`, `createdAt`, `updatedAt` and nothing else.
- AC2 Given a caller without `organization.read`, when it reads the profile, then 401 (anonymous) or 403.
- AC3 Given a caller with the permission and no membership, when it reads the profile or the members, then 404 `organization-not-found`.
- AC4 Given an administrator, when it reads the members, then each row carries `userId`, `email`, `status`, `roles`, `joinedAt` under the cursor-only envelope, in one data query.
- AC5 Given any role other than ADMIN, when it reads the members, then 403.
- AC6 Given two organizations, when an administrator of one reads the members, then no member of the other appears.
- AC7 Given a filter or an unknown sort on the members route, then the search pipeline refuses it.
- AC8 Given a PWA session without `organization.read`, when it opens the page, then an access-denied state renders and no request is sent; without `users.read` the profile renders and the member request is not sent.
- AC9 Given the page with data, then the profile card and member table render with loading, empty and error states, and each member links to its user detail.
- AC10 Given the menu, then the organization entry is painted only for a session holding `organization.read`.

## Implementation Notes

## Spec Change Log

## Review Triage Log

## Design Notes

- **Permission for the profile:** `organization.read`, a tier verb with no policy row — VIEWER and above read their organization's name; a role-less or AUDIT_READER-only identity does not. Discarded: no gate at all (as `/me`) — the organization is a resource, not the caller's own identity, and a gate costs one catalog line. (decision by director under the owner's delegation)
- **Permission for the members:** `users.read`, reused. Discarded: a new `organization.readMembers` — it would be a second name for the same person-data exposure, and two names can be granted apart. (decision by director under the owner's delegation)
- **Cross-context read seam:** the JOIN lives in `Membership`'s Doctrine repository and imports `Iam`'s `User` entity, one allowlist line. The projection takes the status as a `BackedEnum` and keeps its value, so `Organization`'s Domain names no `Iam` type. Discarded: an `Iam` use case returning display data per id (an N+1 or a second paginated read whose order cannot drive the keyset).
- **No filters on the member list:** the users register is where people are searched; publishing none keeps an email out of every query string by construction.

## Verification

**Commands:**
- `make php.stan` -- expected: exit 0
- `make -k php.quality` / `make -k php.quality.dry-run` -- expected: only `composer.check.missing-deps` red (apcu absent locally)
- `make php.unit`, `make php.behat` -- expected: exit 0
- `cd pwa && npx vitest run && npm run lint && npm run lint:graph && npm run typecheck && npm run format` -- expected: exit 0

## Where the review layers ran

Pending: Blind Hunter, Edge Case Hunter and Acceptance Auditor have not run.
