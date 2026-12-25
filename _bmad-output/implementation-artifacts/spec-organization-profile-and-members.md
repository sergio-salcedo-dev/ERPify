---
title: 'Organization profile and member list (read-only back-office surface)'
type: 'feature'
created: '2026-12-24'
status: 'done'
route: 'dispatch'
review_loop_iteration: 1
baseline_commit: 'cfcc6f9b94f01e667889791ee4a7d7ffc7e6e04f'
context:
  - '{project-root}/docs/adr/authorization-model-boundaries.md'
  - '{project-root}/docs/rules/database.md'
---

<frozen-after-approval reason="human-owned intent — do not modify unless human renegotiates">

## Intent

**Problem:** `Organization` and `Membership` exist only as aggregates and CLI bootstrap. No HTTP route reads them and the PWA shows a "planned module" placeholder at the route its menu names for the organization, so nobody can see which organization the installation is or who belongs to it.

**Approach:** Publish two read routes — the caller's organization profile and its keyset-paginated member list — and replace the placeholder with a real page: profile card plus member table, each gated by its own permission.

## Boundaries & Constraints

**Always:**
- The organization is resolved from the CALLER's membership, never from "the installation's one organization", so the read stays correct the day tenancy opens.
- Members of another organization never appear in the list.
- The member list exposes person data (email, roles, status), so it is governed by the permission that governs the users register (`users.read`, ADMIN-only).
- The profile returns only what the aggregate holds: `id`, `name`, `createdAt`, `updatedAt`.
- Organization pages its OWN memberships and reads identity display data through a batch read port `Iam` publishes (an Application interface plus a plain DTO, one statement per page). No JOIN across the two contexts, no `Iam` entity, repository or table reached from `Organization`.
- No filter is published and the only sort is on a non-personal column (the membership's join date), so nothing this route puts in a query string or a cursor names a person.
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
| Either route, caller without membership | permission held, no membership row | 404 `organization-not-found` | `NotFound` marker |
| Members, ADMIN | `GET /api/v1/organization/members` | 200 keyset page of `{userId,email,status,roles,joinedAt}` + cursor-only envelope; two statements for the page | N/A |
| Members, non-ADMIN | VIEWER/EDITOR/MANAGER/AUDIT_READER/role-less | 403 `forbidden` | pipeline |
| Members, second organization seeded | ADMIN of org A | only org A's members | N/A |
| Members, identity in any status | INVITED / SUSPENDED / DEACTIVATED / REVOKED | listed with its status | N/A |
| Members, membership whose identity is gone | unbacked `user_id` | omitted; 200; page may be shorter than `limit` with `hasNext` true | N/A |
| Members, any filter | `filters[0][field]=email…` | 422 `unknown-search-field` | search pipeline |
| Members, sort other than `joinedAt` | `sort=email` | 422 `unknown-sort-field` | search pipeline |
| Members, foreign or mismatched cursor | cursor of another route or limit | 422 `invalid-cursor` | search pipeline |

</frozen-after-approval>

The frozen block above was renegotiated on 2026-12-24 by the director under the owner's delegation, after the three review layers: the cross-context JOIN became a published port, `email` left the sort map, the two 404 types became one, and the unknown-sort row was corrected from 400 to 422 (the shared pipeline's status).

## Code Map

- `api/src/Organization/Organization/Application/OrganizationProfileFinder.php` -- profile read; resolves through `ResolveCallerOrganizationId`.
- `api/src/Organization/Membership/Application/ResolveCallerOrganizationId.php` -- the one place a caller without a membership becomes a 404 (`CallerOrganizationNotFound`, type `organization-not-found`), over `FindUserOrganizationId`.
- `api/src/Organization/Membership/Application/OrganizationMemberSearcher.php` -- pages memberships, asks the identity port once per page, omits memberships whose identity is gone.
- `api/src/Organization/Membership/Infrastructure/Persistence/Doctrine/DoctrineOrganizationMemberSearchRepository.php` -- keyset over `membership` only; sort `joinedAt`; no filter.
- `api/src/Iam/Identity/Application/Directory/{IdentitySummaries,IdentitySummary}.php` -- the published batch read port and its DTO; `Infrastructure/Persistence/Doctrine/DbalIdentitySummaries.php` implements it.
- `api/src/Organization/*/Infrastructure/{Controller,Http}` -- two controllers (`#[IsGranted]`), resources, mappers.
- `api/config/routes.yaml`, `.route-manifest.json`, `openapi.json`, `.credential-proof-policy`, `.bounded-context-allowlist`, `tools/deptrac/deptrac.yaml`, `PermissionCatalog` -- registries.
- `pwa/src/context/backoffice/organization/**` -- domain, hooks, API adapter typed from the generated contract.
- `pwa/src/app/backoffice/companies/**` -- page, profile card, member table.
- `pwa/src/context/shared/search/infrastructure/sameOriginPaginationLink.ts` -- the pagination-link guard every keyset navigator now uses.

## Tasks & Acceptance

**Execution:**
- [x] `api/src/Organization/Organization/**` -- profile finder, resource + mapper, `GET /organization` gated `organization.read`.
- [x] `api/src/Organization/Membership/**` -- resolver, searcher, search port + Doctrine repository, read model, resource + mapper, `GET /organization/members` gated `users.read`.
- [x] `api/src/Iam/Identity/Application/Directory`, `…/DbalIdentitySummaries.php` -- published batch read port.
- [x] `api/config/routes.yaml` + registries -- one resource per module's Controller dir; catalog, seams, manifest, OpenAPI, credential-proof policy.
- [x] `api/tests`, `api/features/backoffice/organization` -- unit, functional (two organizations, statuses, orphan membership, keyset walks, cursor contents) and Behat per role.
- [x] `pwa/src/context/backoffice/organization/**`, `pwa/src/app/backoffice/companies/**` -- context, page, menu entry and gating.
- [x] docs -- architecture pages, error contract, `api/docs`, bounded contexts, `docs/rules/database.md`, ADR D5, security checklist, `api/CLAUDE.md`.

**Acceptance Criteria:**
- AC1 Given a member holding `organization.read`, when it reads the profile, then it receives its own organization's `id`, `name`, `createdAt`, `updatedAt` and nothing else.
- AC2 Given a caller without `organization.read`, when it reads the profile, then 401 (anonymous) or 403.
- AC3 Given a caller with the permission and no membership, when it reads either route, then 404 `organization-not-found`.
- AC4 Given an administrator, when it reads the members, then each row carries `userId`, `email`, `status`, `roles`, `joinedAt` under the cursor-only envelope, in two statements for the page.
- AC5 Given any role other than ADMIN, when it reads the members, then 403.
- AC6 Given two organizations, when an administrator of one reads the members, then no member of the other appears.
- AC7 Given a filter, a sort other than `joinedAt`, or a foreign cursor on the members route, then 422.
- AC8 Given a PWA session without `organization.read`, when it opens the page, then an access-denied state renders and no request is sent; without `users.read` the profile renders and the member request is not sent.
- AC9 Given the page with data, then the profile card and member table render with loading, empty and error states, and each member links to its user detail.
- AC10 Given the menu, then the organization entry is painted only for a session holding `organization.read`.
- AC11 Given a membership whose identity is gone, then it is not listed and the request succeeds; given identities in any lifecycle state, then they are listed with it.
- AC12 Given a `next` link of the members route, then its cursor is sealed: no sort value or row id is readable in it.
- AC13 Given an account with no membership in the PWA, then one explanation renders, nothing offers a retry and no member request is sent.

**AC → test matrix:**

| AC | Tests |
|----|-------|
| AC1 | `OrganizationProfileReadFunctionalTest` (profile ×3); `OrganizationProfileFinderTest`; `OrganizationResourceMapperTest`; `organization/read.feature` (administrator, viewer, editor, manager) |
| AC2 | `read.feature` (anonymous 401, role-less 403); `OrganizationProfileReadFunctionalTest::testAnAuditReaderAloneIsRefusedTheProfile`; `StaticAuthorizationPolicyOrganizationResourceTest` |
| AC3 | `OrganizationProfileReadFunctionalTest::testACallerWithNoMembershipHasNoOrganizationOnEitherRoute`; `ResolveCallerOrganizationIdTest`; `OrganizationProfileFinderTest` (dangling organization is a `LogicException`) |
| AC4 | `read.feature` (envelope, both statements named, 4 on the connection); `OrganizationMemberSearchFunctionalTest::testAMemberRowCarriesTheIdentityDisplayDataAndNothingElse`; `OrganizationMemberSearcherTest` (one batch); `DbalIdentitySummariesTest`; `OrganizationMemberResourceMapperTest` |
| AC5 | `read.feature` (viewer, editor, manager, role-less, default session → 403; anonymous → 401); `OrganizationMemberSearchFunctionalTest::testAMemberWithoutTheRegisterPermissionIsRefusedTheMembers` |
| AC6 | `OrganizationMemberSearchFunctionalTest::testTheMembersAreThoseOfTheCallersOrganizationWhateverTheirStatus`, `OrganizationMemberSearchFunctionalTest::testTheKeysetWalkVisitsEveryMemberOnce` (default, ASC, DESC; forward and back); `OrganizationMemberSearcherTest`; `KeysetBaseQueryRequestInvarianceGateTest` |
| AC7 | `OrganizationMemberSearchFunctionalTest::testWhatTheRouteDoesNotPublishIsRefused` (4 rows), `OrganizationMemberSearchFunctionalTest::testACursorMintedUnderAnotherLimitOrOnAnotherRouteIsRefused`; `read.feature` |
| AC8 | `pwa/tests/app/backoffice/companies/organizationPage.test.tsx` ("issues no request when…" ×2, "shows the profile and asks for no member…") |
| AC9 | `organizationPage.test.tsx`; `ApiOrganizationRepository.test.ts`; `sameOriginPaginationLink.test.ts` |
| AC10 | `backOfficeMenuPermissions.test.tsx` |
| AC11 | `OrganizationMemberSearchFunctionalTest::testAMembershipWhoseIdentityIsGoneIsNotListed`, `…WhateverTheirStatus`; `OrganizationMemberSearcherTest::testAMembershipWhoseIdentityIsGoneIsLeftOutAndTheNavigationIsKept` |
| AC12 | `KeysetCursorConfidentialityGateTest::noSortableFieldSurvivesInACursor` (this repository is one of its cases) |
| AC13 | `organizationPage.test.tsx` ("explains once that the account belongs to no organization…") |

## Role → permission table

| Role | `organization.read` (profile) | `users.read` (member list) |
|------|-------------------------------|----------------------------|
| VIEWER | yes (tier) | no |
| EDITOR | yes (tier) | no |
| MANAGER | yes (tier) | no |
| ADMIN | yes (wildcard tier) | yes (explicit row; `users` opts out of tiering) |
| AUDIT_READER | no | no |
| no role | no | no |

Pinned by `StaticAuthorizationPolicyOrganizationResourceTest`, `PermissionResolverTest`, `MeResourceMapperTest`, `identity/session.feature` and `organization/read.feature`.

## Implementation Notes

- The build workflow's implementation and review steps dispatch to subagents; this session has no subagent capability, so it implemented directly from the spec and the workflow's own review step did not run. The three orchestrator layers did (below).
- The caller's user id reaches the controllers through `Shared\Audit\Application\ActorContextFactory`, so `Organization` imports no `Iam` security type.
- Seams (`api/.bounded-context-allowlist`, mirrored in deptrac): `OrganizationProfileFinder → Membership\Application\ResolveCallerOrganizationId` (intra-context), `OrganizationMemberSearcher → Iam\Identity\Application\Directory\IdentitySummaries` and `→ …\IdentitySummary`.
- `pagination.count` (detailed mode) counts memberships, an unbacked one included: it is the membership page's navigation, not a head count.
- A `REVOKED` invitee keeps its membership row (nothing removes it on revocation), so it is listed with that status; membership cleanup on revocation is not built and no lifecycle logic was added here.
- Fixtures: `trent`, `victor` and `edith` gained a membership so the Behat lane can read the profile per tier; `leo` stays without one.
- The page stays at `/backoffice/companies` under the label "My organization" — a cosmetic mismatch, accepted.
- `RolesBadges` and `UserStatusBadge` are the users register's components: both now render an unknown token as text, and `RolesBadges` orders by privilege so `ADMIN` is never folded into "+N". The users register had the same flaw and gets the same fix.
- Not built, by decision: `PUT /organization`, member management, legal/fiscal profile fields, `organization_id` on business tables.

## Decisions

Every decision below was taken by the director under the owner's delegation (2026-12-24).

- **Profile under `organization.read`, a tier verb with no policy row.** Discarded: no gate; a tier opt-out. (decision by director under the owner's delegation)
- **Member list under `users.read`.** Discarded: a new `organization.readMembers`. (decision by director under the owner's delegation)
- **Published batch read port instead of a JOIN.** Discarded: the DQL JOIN onto `Iam`'s `User` (Level 1 of `docs/rules/database.md`, and a dependency cycle with `Iam`); amending the rule. (decision by director under the owner's delegation)
- **One sort, `joinedAt`; no filter.** Discarded: `sort=email` — the email is `Iam`'s column, so ordering by it needs the JOIN discarded above. (decision by director under the owner's delegation)
- **One 404 (`organization-not-found`) through one resolver; a dangling organization is a 500.** Discarded: a type per route. (decision by director under the owner's delegation)
- **Every identity status is listed; an unbacked membership is omitted.** (decision by director under the owner's delegation)

## Spec Change Log

- **Review loop 1 (2026-12-24).** Findings D-1 to D-4 of the three layers changed the design of the member read. Amended: frozen constraints and matrix (published port, one sort, one 404, 422 for an unknown sort), code map, ACs 3, 4, 7 and new ACs 11–13. Known-bad state avoided: an Organization → Iam entity import closing a dependency cycle; an email inside a pagination cursor. KEEP: the organization resolved from the caller's membership; the two permissions; the page-level and section-level gates; the two-organization functional seed.

## Review Triage Log

Self-administered second look before the layers ran (not an independent layer): empty followed page stranded the reader — patched; default-order keyset walk untested — patched; a retired problem type nearly revived — patched.

## Where the review layers ran

The three layers ran on PR #1417 at `9b03f74`, 2026-12-24, as parallel read-only subagents of the orchestrating session: Blind Hunter (the recorded hostile pass), Edge Case Hunter, Acceptance Auditor. No GRAVE; two MAJOR. The build workflow's own review step did not run.

| Finding | Severity | Outcome |
|---------|----------|---------|
| D-1 Cross-context JOIN onto `Iam`'s `User` (rule conflict, mutual dependency) | MAJOR | Replaced by the published `IdentitySummaries` port; entity seams removed |
| D-2 `sort=email` put the boundary member's email in every cursor | MAJOR | `email` removed from the sort map; cursor content pinned by a test, since replaced by the sealed-cursor gate of #1418; the "by construction" claims deleted |
| D-3 Which identities are listed was undecided | — | Every status listed, orphan omitted; pinned and documented |
| D-4 Two 404 types, two resolution paths | — | One type, one resolver; dangling organization is a 500 |
| A1 Router mounted over the whole context | patch | One resource per Controller dir; manifest paths unchanged |
| A2 Missing keyset, cursor and 403 pins | patch | Walks ASC/DESC/default with ties and a distinct instant, `prev`, foreign cursor, AUDIT_READER 403, detailed count |
| A3 Seed cleanup not robust to a fatal | patch | `setUp` deletes by known ids before seeding |
| A4 Policy file order, feature table alignment | patch | Applied |
| A5 ADR D5 and where the read-composition rule lives | patch | D5 rewritten and dated; rule paragraph in `docs/rules/database.md`; security checklist sentence |
| P1 Five private copies of the pagination-link guard | patch | All five navigators use `sameOriginPaginationLink`; helper tests extended |
| P2 Failed followed link stranded the reader; page turn unmounted the table | patch | Retry returns to the first page; rows and focus kept during a turn |
| P3 `title=` on a truncated cell | patch | Removed |
| P4 Two stacked error blocks for an account with no membership | patch | One explanation, no retry, no member request |
| P5 Blank badges for unknown tokens; `ADMIN` hidden behind "+N" | patch | Fixed in the shared components |
| P6 Unexercised guards | patch | Sequence guard, stale-permission 403, profile 404 by what the user sees, short page keeps Next |
| P7 Comment nits, endpoint block placement | patch | Applied |
| R1 Acting-user guard copied in eight controllers | defer | `deferred-work.md` DW-79 (the credential-proof gate reads token order in controllers) |
| `MAX_ENCODED_LENGTH` on encode; HEAD/405 pins; URL vs label | dismissed | Shared codec is a separate PR; cosmetic |

**Second pass over the redesign** (2026-12-25, one hostile read-only subagent of the orchestrating session, at local head `3b6f9be5`). No GRAVE; no authorization or tenancy defect. All applied: a role that is not a token is dropped as the aggregate drops it, instead of failing the page (decision by director under the owner's delegation); retrying the profile keeps the member list mounted, pinned; a test that could not fail and the mounted guards it claimed to pin are removed; the no-membership copy names somebody who can act; the roadmap note, the focus wording and this file's test names are corrected.

## Verification

Results on the final tree (after merging `origin/main`, 2026-12-24):

- `make php.stan` -- exit 0
- `make -k php.quality` -- exit 2, single red `composer.check.missing-deps` (`Extension "apcu" does not exist`, local image only; CI is the arbiter — the new `use` lines under `api/src` name only `doctrine/dbal`, `symfony/dependency-injection` and PHP core)
- `make -k php.quality.dry-run` -- exit 2, same single red (`php.lint.bounded-context`, `php.deptrac`, `php.lint.route-manifest`, `php.lint.openapi` green inside it)
- `make php.unit` -- 7080 tests, exit 2 with one failure: `ConstantTimeAuthBranchingBenchmarkTest`, a nanosecond timing ratio measured under a host load average of 15 on 4 CPUs. Re-run alone twice: one pass, one fail. It touches nothing this change edits
- `make php.behat` -- exit 0, 720 scenarios, 7267 steps
- `pwa`: `npx vitest run` -- 358 files, 3103 tests, one failure: `tests/eslint/hardNavigationGate.test.ts` timed out at its 5 s default under the same load; re-run alone it passes (51 tests). `npm run lint`, `lint:graph`, `typecheck`, `format` and `make pwa.contract.dry-run` exit 0
- No migration; no mapping changed
- Not run: Playwright e2e, `make shell.lint` (no shell touched)
- After merging #1418 (sealed cursor): the member list restarts once when the API refuses a followed cursor, as the other lists do
