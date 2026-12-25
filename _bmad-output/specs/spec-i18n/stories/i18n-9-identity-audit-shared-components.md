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
| 1 | Every named surface renders from catalogues; the ceiling drops | `CEILING` 1109 → 541; `backoffice-language-of-parts.test.ts`, which now also refuses a declaration no English page is left under; `useAuditLabels`, `useFieldError`, `usersInSpanish` tests |
| 1 | The shell's Spanish notice quotes the panel's label | the tie test reads the panel's own title and button in each locale |
| 2 | Accessible names of the shared primitives | `sharedPieces.test.tsx`: the same component in an English surface and a Spanish one, popups included; `live-region-surfaces` and `password-input-adoption` green |
| 3 | Copy that names a step is reachable, per locale | `namedStepsReachable.test.tsx`: the link found by its translated name, its `href` read; `identity-in-spanish.spec.ts` follows them in a browser |

## Changed beyond the words

- The toast after changing a user's status or roles names them as the page does ("Suspended", "Admin, Manager"), not
  by their raw tokens.
- `AppShell` is deleted: nothing mounted it.
- `AuthContext.ts` is split from `AuthProvider.tsx`: the hooks in `application/` import the context, and through the
  provider they reached the translation library the expiry curtain now uses.
- Two layout defects the phone screenshots showed. The audit table's columns overlapped below about 900 px, in
  English too: it now keeps its width and scrolls inside its frame. A long dialog title ran under the close button.

## Verification

Node 24, on the branch with main at cf30bf92:

- `npm run lint`, `lint:graph`, `typecheck`, `format`, `contract:check` -- exit 0 each.
- `npx vitest run` -- exit 0, 386 files, 3704 passed | 1 skipped (3705).
- `npm run build` -- exit 0.
- `identity-in-spanish.spec.ts` against the production build with a mocked API -- the audit case failed once on
  sideways scroll, was fixed, and all six pass. The mocked specs of the shell, theme, language, banks and accounts ran
  there too; what failed needs a real API, a signed-out visitor or a development-only page.
- Screens looked at in Spanish at 1280 and 390 px: users, detail, invitation, erasure, profile, two-step setup,
  sessions, audit with its detail, filters and menu, and the five credential screens.
- Not run here: the end-to-end suite against the real API (CI); the PHP suites (no PHP file changed); a screen
  reader; Firefox and Safari.

## Where the review layers ran

Not run yet.
