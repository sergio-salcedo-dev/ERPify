---
title: A person's theme preference is stored server-side
status: in-review
branch: feat/iam-user-preferences-u5uy
pr: 1416
---

# Quick spec — user preferences, first slice (theme)

## Intent

The theme lived only in the browser (`erpify:theme` in `localStorage` through `next-themes`) and
`/backoffice/profile/settings` was a title-only placeholder. A signed-in person's appearance preference
(light / dark / system) is stored by the API, follows the person across devices and sessions, and is edited
from `/backoffice/profile/settings`. Closes the delivered slice of DW-45.

## Decisions and their source

Durable record: `docs/adr/user-preferences.md`.

- (direction, 2026-12-24) The owner delegated persistence strategy, aggregate boundary and scope for this
  slice to the director; the owner may override.
- D1 (decision by director under the owner's delegation): state-oriented, no domain event.
- D2 (decision by director under the owner's delegation): own aggregate `UserPreferences` in `Iam/Preferences`,
  person held by id, one row per person created on first write.
- D3 (decision by director under the owner's delegation): theme only; no language, no notification field.
- D4 (implementer): surrogate primary key plus unique `user_id`; `user_id` is a declared person reference.
- D5 (implementer): no foreign key to `identity_user`.
- D6 (implementer): erasure through `Shared\Privacy\PersonReferenceErasure`, now a tagged collection run by
  `ChainedPersonReferenceErasure`; the summed count is renamed `context_references_erased`.
- D7 (implementer): `GET`/`PUT /api/v1/me/preferences`, own-user only, not a member of `GET /me`.
- D8 (implementer): in the PWA the server value wins; `localStorage` stays as `next-themes`' paint cache.

## Acceptance criteria

- AC1. `GET /api/v1/me/preferences` answers 401 without a session; with one, `{data:{theme}}`, `system` for a
  person with no row, and creates no row.
- AC2. `PUT /api/v1/me/preferences` answers 401 without a session and stores nothing; with one it stores the
  theme, answers 200 with it, and a later `GET` reads it back.
- AC3. The `PUT` is idempotent (an identical write leaves the one row unchanged) and a later write replaces the
  choice in the same row; two first writes of one person end in one row.
- AC4. A theme outside `light`/`dark`/`system`, a wrong case, an empty or missing or non-string theme, and an
  unknown member (a `userId` included) are 422 problem details and store nothing.
- AC5. One person's choice is not another's; no id is accepted in path or body.
- AC6. Both answers carry `private` and `max-age=0`.
- AC7. The write records no event and no audit row.
- AC8. Erasing a person deletes their row and nobody else's, through the wired `PersonReferenceErasure`; a
  second pass finds nothing; the reconciler reports nothing afterwards; the detective source lists a person
  until then.
- AC9. The aggregate: defaults, lower-cased person id, UUID guards, `chooseTheme()` stamps a change and leaves
  an unchanged choice untouched.
- AC10. Registries and gates: person-reference policy and source, bounded-context, deptrac, route manifest,
  credential-proof policy (`ordinary`), paging of the new source.
- AC11. PWA: `/backoffice/profile/settings` is a titled page with one named radio group of three themes, the
  current one checked, a plain (non-live) line saying how the last change ended.
- AC12. PWA: on sign-in the stored theme is applied over the cached one; a choice applies at once and is
  stored; a refused write restores the last acknowledged theme and shows an error; nobody signed in means no
  request; several quick choices send only the last; a theme change does not re-read the server.
- AC13. PWA: the repository refuses an unknown theme as a malformed answer; the endpoint registry agrees with
  the route manifest in path and verb.

## AC → test matrix

| AC | Test |
|----|------|
| AC1 | `MyPreferencesFunctionalTest::testAnAnonymousCallerIsRefused`, `…ReadsTheDefaultAndNoRowIsCreated`; `preferences.feature` scenarios 1, 3 |
| AC2 | `MyPreferencesFunctionalTest::testAWriteIsReadBackAndRepeatingItChangesNothing`; `preferences.feature` scenarios 2, 4 |
| AC3 | same test (row compared whole); `testALaterWriteReplacesTheChoiceInTheSameRow`; `UserPreferencesErasureFunctionalTest::testTwoFirstWritesOfOnePersonEndInOneRow`; `UpdateUserPreferencesTest` |
| AC4 | `MyPreferencesFunctionalTest::testAPayloadOutsideTheContractIsRefusedAndNothingIsStored` (7 cases); `preferences.feature` scenarios 6, 7 |
| AC5 | `MyPreferencesFunctionalTest::testOnePersonsChoiceIsNotAnothers`; `CallerTest` |
| AC6 | `MyPreferencesFunctionalTest::testThePerPersonAnswerIsNeverSharedByACache` |
| AC7 | `preferences.feature` scenario 5 |
| AC8 | `UserPreferencesErasureFunctionalTest` (2 tests); `PurgeUserPreferencesTest`; `ChainedPersonReferenceErasureTest`; `preferences.feature` scenario 8; `erase.feature` (statement count 34 → 35) |
| AC9 | `UserPreferencesTest`, `ThemeTest`, `ReadUserPreferencesTest` |
| AC10 | `make php.lint.person-reference`, `php.lint.bounded-context`, `php.deptrac`, `php.lint.route-manifest`, `php.lint.credential-proof`; `PersonReferenceSourcesPageTheirReadTest`, `DeptracBlessedLayerGateTest` |
| AC11 | `tests/app/backoffice/profile/settings/page.test.tsx`; `backoffice-route-titles.test.ts`, `live-region-surfaces.test.ts`, `ui-copy-language.test.ts` |
| AC12 | `ThemePreferenceSync.test.ts` (14), `ThemePreferenceProvider.test.tsx` (6), `ThemeToggle.test.tsx` |
| AC13 | `ApiUserPreferencesRepository.test.ts`, `api-endpoint-contract.test.ts` |

## Verification

Recorded in the pull request body (#1416) with the exit code of each check.

## Where the review layers ran

Pending: Blind Hunter, Edge Case Hunter and Acceptance Auditor have not run on this change.
