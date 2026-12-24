---
title: A person's theme preference is stored server-side
status: done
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

Durable record: `docs/adr/user-preferences.md` (D1 to D12).

- (direction, 2026-12-24) The owner delegated persistence strategy, aggregate boundary and scope for this
  slice, and the decisions the review raised, to the director; the owner may override.
- (decision by director under the owner's delegation) state-oriented (D1); own aggregate in `Iam/Preferences`,
  person by id (D2); theme only (D3); "never chose" is not "chose system" (D9); the seam answers a per-holder
  breakdown (D10); the erase/write race is accepted (D11); the write uses `keepalive` (D12).
- (implementer) no domain event (D4); surrogate key plus unique `user_id` (D5); no foreign key, a `CHECK` on
  `theme` (D6); two own-user routes, not a member of `GET /me`, framework cache directives (D7); one upsert
  that decides the stamp, not sealed, not audited (D8).

## Acceptance criteria

- AC1. `GET /api/v1/me/preferences`: 401 without a session; `{data:{theme:null}}` for a person with no row, and
  no row is created; a stored `system` reads `system`.
- AC2. `PUT`: 401 without a session and nothing stored; with one it stores the theme, answers 200 with it, and
  a later `GET` reads it back. `POST`, `PATCH`, `DELETE` are 405.
- AC3. The `PUT` is idempotent — an identical write at a later instant leaves the row byte for byte — a changed
  write stamps the instant of the change, a write with an older clock cannot move the stamp back, two first
  writes of one person end in one row keeping the first insert's `id` and `created_at`, and an update leaves
  nothing for a later flush to write.
- AC4. A theme outside the set, a wrong case, an empty, missing, non-string, `null`, list or object theme and an
  unknown member (a `userId` included) are 422 and store nothing; a body that is not JSON is 400. The table
  itself refuses a theme outside the set and admits every theme of the enum.
- AC5. One person's choice is not another's; no id is accepted in path or body.
- AC6. Both answers carry `private` and `max-age=0`.
- AC7. The write records no event and no audit row.
- AC8. Erasing a person deletes their row and nobody else's through the wired `PersonReferenceErasure`; each
  holder is counted apart (`documents`, `preferences`) and the Documents count is asserted on its own; a failing
  holder stops the chain with its own exception; the reconciler reports nothing after an erasure and reports a
  row that outlived its person; the re-sweep deletes a row written after the erasure.
- AC9. The aggregate: defaults, lower-cased person id, UUID guards, `chooseTheme()` stamps a change and leaves
  an unchanged choice untouched.
- AC10. Registries and gates: person-reference policy and source, bounded-context, deptrac, route manifest,
  credential-proof policy (`ordinary`), paging of the new source.
- AC11. PWA page: titled, one named radio group of three themes, the current one checked; the plain (non-live)
  line reports a change made on this page and says nothing about one made elsewhere before it was opened.
- AC12. PWA sync: a stored theme is applied over the cached one; nothing stored keeps the device theme and
  stores an explicit one once (nothing for `system`; quiet on failure); a choice applies at once and is stored;
  a choice made before the session arrives is stored when it does; a refused write restores the last
  acknowledged theme, or the one shown before the first unacknowledged choice, and shows an error; a slow read
  neither undoes a newer choice nor replaces what a newer write was acknowledged with; nobody signed in means
  no request; several quick choices send only the last; two choices in one tick move two steps; a theme change
  does not re-read the server.
- AC13. PWA transport: an unknown theme is a malformed answer, `null` is accepted on a read only; the write is
  sent with `keepalive`; the endpoint registry agrees with the route manifest in path and verb.

## AC → test matrix

| AC | Test |
|----|------|
| AC1 | `MyPreferencesFunctionalTest` (`…AnAnonymousCallerIsRefused`, `…ReadsNothingStoredAndNoRowIsCreated`, `…ChoseSystemReadsSystemNotNothing`); `UserPreferencesResourceMapperTest`; `ReadUserPreferencesTest`; `preferences.feature` 1, 3 |
| AC2 | `MyPreferencesFunctionalTest` (`…AWriteIsReadBack…`, `…NoVerbButReadAndReplaceIsServed`); `preferences.feature` 2, 4 |
| AC3 | `MyPreferencesFunctionalTest` (`…RepeatingItLaterChangesNothing`, `…AChangedWriteStampsTheRow…`, `…ALaterWriteReplaces…`); `UserPreferencesErasureFunctionalTest` (`…TwoFirstWrites…`, `…OlderStampCannotMoveTheRowBack…`, `…LeavesNothingForALaterFlush…`); `UpdateUserPreferencesTest` |
| AC4 | `MyPreferencesFunctionalTest` (`…APayloadOutsideTheContract…` 10 rows, `…ABodyThatIsNotJson…`); `UserPreferencesErasureFunctionalTest::testTheTableRefusesAThemeOutsideTheSet…`; `preferences.feature` 6, 7 |
| AC5 | `MyPreferencesFunctionalTest::testOnePersonsChoiceIsNotAnothers`; `CallerTest` |
| AC6 | `MyPreferencesFunctionalTest::testThePerPersonAnswerIsNeverSharedByACache` |
| AC7 | `preferences.feature` 5 |
| AC8 | `UserPreferencesErasureFunctionalTest` (wired chain, detective source); `PurgeUserPreferencesTest`; `ErasedPersonReferencesTest`; `ChainedPersonReferenceErasureTest`; `IdentityErasureReachesDocumentsFunctionalTest`; `EraseIdentitySubjectCommandCategoriesTest`; `ResweepErasedSubjectsFunctionalTest`; `preferences.feature` 8, 9; `erase.feature` (statement count 35) |
| AC9 | `UserPreferencesTest`, `ThemeTest` |
| AC10 | `make php.lint.person-reference`, `php.lint.bounded-context`, `php.deptrac`, `php.lint.route-manifest`, `php.lint.credential-proof`; `PersonReferenceSourcesPageTheirReadTest`, `DeptracBlessedLayerGateTest` |
| AC11 | `tests/app/backoffice/profile/settings/page.test.tsx`; `backoffice-route-titles.test.ts`, `live-region-surfaces.test.ts`, `ui-copy-language.test.ts` |
| AC12 | `ThemePreferenceSync.test.ts`, `ThemePreferenceProvider.test.tsx`, `ThemeToggle.test.tsx`; e2e `tests/e2e/backoffice/theme.spec.ts` (CI only) |
| AC13 | `ApiUserPreferencesRepository.test.ts`, `FetchHttpClient.keepalive.test.ts`, `api-endpoint-contract.test.ts` |

## Verification

Recorded in the pull request body (#1416) with the exit code of each check on the final head.

**How the tests were written.** The first round's tests were written alongside the code, not red-first. Its
three critical behaviours were then verified by reading to fail without their production line: the erasure
deletes the row (`PurgeUserPreferences::eraseReferencesTo` → `deleteForUser`), signed out makes no request (the
`signedIn` guard in `ThemePreferenceSync::choose`), and a slow `GET` does not undo a choice (the `choice`
comparison in `start`). The review round was written red-first: each new test was run and seen failing before
its production change, except four that were already true and pin existing behaviour (an identical later write
changes nothing; a changed write stamps its instant; 405 and malformed-JSON answers; the re-sweep deleting a
late row).

## Where the review layers ran

Three layers on `465ab8a`, 2026-12-24, as parallel read-only subagents run by the coordinator: Blind Hunter
(the recorded hostile pass), Edge Case Hunter, Acceptance Auditor. No GRAVE. No review thread beyond
SonarCloud's passed gate.

| Finding | Severity | Outcome |
|---|---|---|
| "Never chose" read as `system` and overwrote the device theme at first sign-in (two layers) | MAJOR | Fixed — D9: `theme: null`, the client keeps and stores the device theme |
| A `PUT` admitted before an erasure can write a row afterwards | decision | Accepted — D11, §7, pinned by the re-sweep test |
| The summed erasure count hid the Documents part | decision | Fixed — D10: per-holder breakdown in the report; the evidence row keeps the sum |
| A toggle followed by a quick reload lost the choice | decision | Fixed — D12: `keepalive` |
| A slow read overwrote `confirmed` after a newer acknowledged write | patch | Fixed |
| A choice made while the session hydrated was neither kept nor stored | patch | Fixed |
| Rollback could restore a refused theme | patch | Fixed |
| Two clicks in one render picked the same theme | patch | Fixed (provider and device-only path) |
| The settings line showed a stale outcome from another control | patch | Fixed |
| `updated_at` could move backwards | patch | Fixed — the statement decides the stamp |
| `id`/`created_at` of the first insert not asserted | patch | Fixed |
| A managed instance left a pending ORM change | patch | Fixed — detached after the write |
| Chain: failing implementer untested; lock claim stated as fact | patch | Fixed |
| Reconciler direction untested | patch | Fixed — Behat scenario |
| 422 rows, malformed JSON, 405 | patch | Fixed |
| No `CHECK` on `theme` | patch | Fixed — in the migration |
| e2e: in-flight write, shared user left on a theme, comment, `Origin`, bare timeout | patch | Fixed |
| Docblock, `CLAUDE.md`, ADR records out of date | patch | Fixed |
| Multi-tab stale `confirmed`; retrying a failed read; an e2e for the radio group; a `PUT` answering another theme | — | Dismissed by the coordinator |
