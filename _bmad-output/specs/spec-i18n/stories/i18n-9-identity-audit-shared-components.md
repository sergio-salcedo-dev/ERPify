---
title: 'i18n-9: identity, audit and the shared components in English and Spanish'
type: 'feature'
created: '2026-12-25'
status: 'in-review'
baseline_commit: '3b9cc531'
route: 'dispatch'
review_loop_iteration: 0
context:
  - '{project-root}/_bmad-output/specs/spec-i18n/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/catalogues-and-gates.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/glossary.md'
  - '{project-root}/_bmad-output/specs/spec-i18n/story-plan.md'
---

## Intent

**Problem:** A Spanish reader meets English on the credential screens, the profile, the users and the audit trail, and in
the shared components, which also sit inside pages that are still English.

**Approach:** The surfaces read their catalogue. A shared component reads the language of the surface that mounts it, so
it is right on both kinds of page while other stories are unmerged (ADR D15).

## Boundaries & Constraints

**Always:** the English a person reads stays as it was, bar the two toasts named below; a security sentence says in
Spanish what it says in English; a problem's text stays as the API sent it and declares its language.

**Never:** `api/`; preferences, the switcher or sign-in's language flow (i18n-3); the banks pages (i18n-8).

## Acceptance → evidence

| # | Acceptance | Evidence |
|---|---|---|
| 1 | Every named surface renders from catalogues; the ceiling drops | `CEILING` 739 → 170; `backoffice-language-of-parts.test.ts`, which now also refuses a declaration no English page is left under; `useAuditLabels`, `useFieldError`, `usersInSpanish` tests |
| 1 | The shell's Spanish notice quotes the panel's label | the tie test reads the panel's own title and button in each locale |
| 2 | Accessible names of the shared primitives | `sharedPieces.test.tsx`: the same component in an English surface and a Spanish one, popups included; `live-region-surfaces` and `password-input-adoption` green |
| 3 | Copy that names a step is reachable, per locale | `namedStepsReachable.test.tsx`: the link found by its translated name, its `href` read; `namedControlsReachable.test.tsx`: each state of the second-factor and recovery panels, and the button its sentence names; `identity-in-spanish.spec.ts` follows them in a browser |

## Changed beyond the words

- The toast after changing a user's status or roles names them as the page does ("Suspended", "Admin, Manager"), not
  by their raw tokens.
- `AppShell` is deleted: nothing mounted it.
- `AuthContext.ts` is split from `AuthProvider.tsx`: the hooks in `application/` import the context, and through the
  provider they reached the translation library the expiry curtain now uses.
- The profile names the roles as the users pages do; permission ids stay raw.
- Layout, in both languages: a long address without a hyphen pushed the erase, proof, invitation and delete dialogs
  past a phone's edge; the audit table's columns ran into each other at every width, so it has a minimum width and
  scrolls inside its frame; the users table scrolled the page sideways on a tablet; a long dialog title ran under
  the close button.

## Merged with i18n-8 (#1433)

- The shared components keep this story's version; the English declarations #1433 put in them, `EnglishRecordHistory`,
  `ownerLang` and the wrappers around both bulk bars and the logo field are gone, and the banks files pass their own
  nouns.
- `useResourceList` has no English arm: `copy` is required and the users list passes its own.
- From #1433: `detailLang` and the focus rule of `MutationError`, and violations always declared English.
- The banks and bank-accounts tables gained the `relative` the users table needed.

## Merged with i18n-4 (#1432)

- One mechanism for a problem's language: `useProblemText` with `writtenIn`, and `serverFieldError` /
  `serverViolationError` for a form. `useFieldError()` takes the form's error and returns the one the field shows; an
  error that states its language passes through as it came.
- One minter: the audit views, the organization, the sessions, the recovery secret and the logo field had their own and
  put the raw error message on screen or dropped the cause. They use the shared `problemOf()`, and `useProblemText`
  words every failure of the page, with no exception for a detail of its own.
- One Spanish term for evidence, "documento justificativo", in the PWA and in the API's titles.
- The table of a bank's accounts scrolls inside its frame, with a minimum width: it was 437 px wide on a 390 px phone.
  Its status and actions columns are wider, because the actions ran past their cell on a desktop too.

## Verification

Node 24, on the branch with main at bf8f3dae:

- `npm run lint`, `lint:graph`, `typecheck`, `format`, `contract:check`, `build` -- exit 0 each.
- `npx vitest run` -- exit 0, 400 files, 3892 passed | 1 skipped (3893).
- `bin/phpunit tests/Unit`, in a throwaway container -- exit 0, 5819 tests, 1 skipped. No PHP file changed, only a Spanish
  API catalogue, but the gates under
  `tests/Unit/Gate` read `pwa/` and `docs/`: the first push was red on `AuditRedactionSentinelParityTest`.
- `identity-in-spanish`, `banks-spanish` and `language-switcher` against the production build with a mocked API -- all
  passed. With the previous
  layout the users, audit and both dialog cases fail.
- Not run here: the end-to-end suite against the real API and `php.quality.dry-run` (CI); a screen reader; Firefox
  and Safari.

## Where the review layers ran

All three on #1434 at c1eb0647. No GRAVE, five MAJOR, every patch applied on the branch.

- Blind Hunter: roles raw on the profile, unknown roles undeclared, an end-to-end count of zero over a skeleton.
- Edge Case Hunter: a long address in the dialogs, the audit columns, the users table on a tablet, a refusal kept in
  the language it was raised in, a tooltip without its text's language.
- Acceptance Auditor: an English toast after a redemption, "anonimiza" for an act that leaves one shared pseudonym,
  panel copy that named controls no test looked for.
