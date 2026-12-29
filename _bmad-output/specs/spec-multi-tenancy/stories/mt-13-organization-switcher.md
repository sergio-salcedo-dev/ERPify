---
title: 'mt-13: Organization switcher in the PWA'
type: 'feature'
created: '2026-12-29'
status: 'in-review'
baseline_commit: 'f562cad7'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/story-plan.md'
  - '{project-root}/docs/architecture-pwa.md'
---

## Intent

Somebody who works for several organizations always sees which one they are in, and changes it without ever meeting data
of two of them on one page. Somebody with one sees its name and no control. The copy is in the two catalogues.

What it does and the state of the client it accounts for: `docs/architecture-pwa.md`, "Changing the organization".

## Decisions

By the director under the owner's delegation, 2026-12-29.

1. **A switch is a new document at the start of the back office.** Discarded: refreshing in place, which has to know every
   piece of state that holds something of an organization, now and later; and returning to the page it was on, which may
   name a record the other one does not have.
2. **The name stands in the top bar**, not in the sidebar, which collapses. On a phone it stands in the header, where the
   mark loses its word to make room, and whole in the drawer.
3. **One dialog with a list**, filtered from nine on, names whole. Discarded: a menu, which cannot hold fifty names, a
   question and a wait. No id is shown beside a name: names are unique across the installation (mt-11).
4. **A failure releases the page and asks `/me` again.** The answer may have been lost after the switch happened. Discarded:
   trusting the failure, which leaves the page drawn for a session that is gone.
5. **`revalidate()` never renames in place.** An answer about another organization or person loads the page again.
6. **What is not saved is a list of questions** (`registerUnsavedWork`), and nothing more. Discarded: a `beforeunload`
   warning, whose words are the browser's and which comes after the session has moved.
7. **The owed choice is a page of its own**, and the shell draws nothing before it. It does not say in which organization
   the session is provisionally: nobody can do anything with that except choose.
8. **The page that was asked for keeps its path and loses its query.** The chooser says that a record of another
   organization will not be found.
9. **The other tabs follow the marker that a replaced credential already leaves.** One with something unsaved shows a notice
   and waits. Discarded: a channel of its own for the same news.

## Acceptance to test

| Acceptance | Test |
| --- | --- |
| The name is always seen; a control only with several; one, two and fifty; two alike; 120 characters; phone width | `backOfficeLayoutOrganization.test.tsx`; `organization-switcher.spec.ts` ("fits …", "finds one of fifty") |
| Pending, one at a time, a new document at the start | same two; `useOrganizationSwitch.test.ts` |
| Every stream closes before the switch, and opens again after a gap when the page stays | `useMercureRealtime.test.ts` |
| 404, 409, 401, no network, answer lost, page not loaded | `useOrganizationSwitch.test.ts`; `organization-switcher.spec.ts` |
| Unsaved work is asked about | `unsavedWork.test.tsx`; both suites of the switcher |
| The other tabs follow, and two that switch at once end alike | `credentialReplacedElsewhere.test.ts`; `organization-switcher.spec.ts` ("The other tabs") |
| The choice owed: nothing of an organization is asked for before it, focus, title, way out, nobody held | `chooseOrganization.test.tsx`; `organization-switcher.spec.ts` ("A choice that is owed") |
| Only a path inside the back office is gone on to | `chooseOrganization.test.tsx` |
| Titles, catalogues, language, live regions, boundaries, generated types | the gates of `make pwa.quality` and `tests/*.test.ts` |

## Found on the way

- `<ProblemDisplay>` laid its footer out by the width of the window, so in a narrow card on a wide screen the error id was
  one character wide and the buttons left the card. It wraps by the room it has.

## Owed before `done`

- The browser test plays the server itself. One against the real contract waits for mt-12's seed of a person of two
  organizations and of one whose choice is owed.
- **Two tabs at once: the first wins.** The server refuses the second, whose session is over, and that tab loads the page of
  the first without saying why. For the last to win, the switch has to join the routes `StalePageGuard` leaves out: mt-12's.

## Where the review layers ran

Pending.
