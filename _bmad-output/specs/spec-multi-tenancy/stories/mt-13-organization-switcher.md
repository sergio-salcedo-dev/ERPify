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
   question and a wait. No id is shown beside a name: names are unique across the installation. That rests on
   mt-11, which is not on `main` yet: until it is, two organizations may be called the same and would be told apart by nothing.
4. **A failure releases the page and asks `/me` again.** When the switch happened and its answer was lost, the cookie of the
   new session was lost with it: `/me` is 401 and the person signs in again, on a page that says why. Discarded: trusting
   the failure, which leaves the page drawn for a session that is gone; and a budget shorter than the transport's, because
   giving up early costs the session.
5. **`revalidate()` never renames in place.** An answer about another organization or person loads the page again.
6. **What is not saved is a list of questions** (`registerUnsavedWork`), and nothing more. Discarded: a `beforeunload`
   warning, whose words are the browser's and which comes after the session has moved.
7. **The owed choice is a page of its own**, and the shell draws nothing before it. It does not say in which organization
   the session is provisionally: nobody can do anything with that except choose.
8. **The page that was asked for keeps its path and loses its query** when the session moved to another one, or may have.
   After an ordinary expiry or an outage it keeps both, as before. The chooser says that a record of another
   organization will not be found.
9. **The other tabs follow the marker that a replaced credential already leaves**, and what a tab learns from a refusal ends
   in the same function. Discarded: a channel of its own for the same news.
10. **With something unsaved the page stays whatever is asked from it**, until the person loads it. Discarded: letting the
    next refused request load it, which loses the draft the notice promised to keep.
11. **The switch is announced before its request leaves.** The server ends the old session before the browser reads the
    answer, so another tab can be answered 401 in between. The announcement is apart from the marker, so a refused switch
    makes no tab load anything.
12. **The streams close after the request leaves and before its answer**: they read the departure through React, and holding
    the request for a render would protect nothing. What arrives in between belongs to the organization still on screen.
13. **One rule says whether a page stays** (`isPageKept()`), for an expired session, a moved one and a replaced credential.
    Discarded: one per way of learning it, which had already come to disagree.
14. **A credential shown once leaves the screen when the session is known to be gone**, and comes back when somebody asks:
    the recovery secret, the secret of an authenticator, the recovery codes. Discarded: leaving them in sight with no limit.
15. **A form that holds only a password keeps no page**, and declares it itself (`losesNothing`). Discarded: a list of the
    forms.

## Acceptance to test

| Acceptance | Test |
| --- | --- |
| The name is always seen; a control only with several; one, two and fifty; two alike; 120 characters; phone width | `backOfficeLayoutOrganization.test.tsx`; `organization-switcher.spec.ts` ("fits …", "finds one of fifty") |
| Pending, one at a time, a new document at the start | same two; `useOrganizationSwitch.test.ts` |
| Every stream closes once the switch is asked for and before it is answered, stays closed on a page that waits, and opens again after a gap when the page stays | `useMercureRealtime.test.ts` |
| 404, 401, no network, answer lost with the session, page not loaded | `useOrganizationSwitch.test.ts`; `organization-switcher.spec.ts`; the lost answer in `organization-switcher-real-api.spec.ts` |
| A 401 around the switch, in both orders, takes no tab to sign in | `FetchHttpClient.sessionTag.test.ts`; `AuthProvider.test.tsx`; `organization-switcher.spec.ts` ("401 before") |
| A sign-out or a second switch, from any tab, waits for the switch; the chooser says signed out only when it is so, and why not; a switch that never got its turn was not sent | `sessionChange.test.ts`; `ApiSessionsRepository.test.ts`; `chooseOrganization.test.tsx`; `organizationSwitchOutcome.test.ts`; `organization-switcher.spec.ts` ("two of them switch at once") |
| Unsaved work is asked about; each surface registers and lets go | `unsavedWork.test.tsx`; both suites of the switcher; the suite of each surface |
| A draft survives a refused save, a 409 nobody clicked for, an open dialog and the end of the session, however it ended; it is saved for nobody who signs in after; signing out on that page still leaves it | `endedSession.test.tsx`; `FetchHttpClient.sessionTag.test.ts`; `organization-switcher.spec.ts` ("The other tabs"); `organization-switcher-real-api.spec.ts`; the one rule in `movedSession.test.ts` |
| Signing in without another document ends the hold: no notice, streams open, other tabs followed again | `endedSession.test.tsx`; the curtain's link in `SessionExpiryCurtain.test.tsx` |
| "Discard and switch" on a page whose session ended loads the page | `useOrganizationSwitch.test.ts` |
| Why somebody has to sign in after a lost switch does not expire, and only a session that moved, or may have, leaves the query behind | `endedSession.test.tsx`; `FetchHttpClient.sessionTag.test.ts`; `RequireAuth.test.tsx` |
| The three credentials leave the screen and come back whole; a password alone keeps no page | `recoverySecretPanel.test.tsx`; `secondFactorPanel.test.tsx`; `changePasswordForm.test.tsx`; `endedSession.test.tsx` |
| The other tabs follow, and two that switch at once end alike | `credentialReplacedElsewhere.test.ts`; `AuthProvider.test.tsx`; `organization-switcher-real-api.spec.ts`; two at once in `organization-switcher.spec.ts` |
| The choice owed: nothing of an organization is asked for before it, focus, title, way out, nobody held | `chooseOrganization.test.tsx`; `organization-switcher-real-api.spec.ts`, with the exact set of requests; `organization-switcher.spec.ts` ("A choice that is owed") |
| Only a path inside the back office is gone on to | `chooseOrganization.test.tsx` |
| Titles, catalogues, language, live regions, boundaries, generated types | the gates of `make pwa.quality` and `tests/*.test.ts` |

`organization-switcher.spec.ts` plays the server, for what the live one cannot be made to do: no network, an organization
gone, a late 401, fifty names. The other browser suite uses the people `make pwa.test.e2e` seeds.

## Found on the way

- `<ProblemDisplay>` laid its footer out by the width of the window, so in a narrow card on a wide screen the error id was
  one character wide and the buttons left the card. It wraps by the room it has.

## Where the review layers ran

Each read the diff for correctness, for its edges and against the acceptance above; none was the author's.

1. Four reviews, the director's, read `10ad249b` on 2026-12-29. Fourteen findings, applied.
2. Another read `323c49ad`, with mt-12 merged. Six findings, applied, together with the page kept when its session expires
   and the one rule for keeping a page.
3. Two more read what followed, up to `070bbf74`. Nothing grave. One major, reproduced: the hold outlived its session, so
   somebody who signed in again in the same document was told that nothing could be saved. The rest: "Discard and switch"
   that did nothing over an ended session, a reason that expired before the network returned, credentials and passwords in
   sight on a kept page, a chooser that did not say it was waiting, tests that could not fail, and a residual that stood
   under an acceptance the owner gave for something else. Eleven items, applied in `af6166e7`,
   which the director read whole. One correction, applied after it: an ordinary expiry or an outage keeps the filters.

The tests of items of the third round, of the chooser, of the switch that never got its turn and of `isPageKept()` were each
seen to fail with their code taken out.
