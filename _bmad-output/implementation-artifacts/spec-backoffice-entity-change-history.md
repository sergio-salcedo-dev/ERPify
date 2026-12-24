---
title: A record's own change history on its detail page
status: done
branch: fix/backoffice-entity-change-history-review
---

# Quick spec — per-entity change history (roadmap 0.7)

## Intent

From the detail page of an audited record, a person who may read the audit trail sees that record's own history —
who changed what, and when — without going to `/backoffice/audit` and filtering by hand.

## What was measured before deciding

- `GET /api/v1/backoffice/audit/timeline` already filters by `resourceType` (`eq`/`in`), `resourceId` (`eq`, UUID
  checked, 422 otherwise) and `level`. No scenario exercised the resource pair.
- `audit_log_resource_idx (resource_type, resource_id)` exists since the table was created. Whether the planner
  uses it for the keyset shape was not pinned. It does, on the first page and on the continuation: the plan test
  puts the repository's own statements to the planner and goes red when the index is dropped.
- The timeline row is slim on purpose: the diff (`metadata.changes`) is served only by
  `GET /audit/events/{id}`, through `AuditDiffDisclosure`, and each read of either route writes an
  `AUDIT_TRAIL_READ` security row.
- A visit to a bank or an account page already writes one `activity` row for the record (the access-log hook,
  `features/shared/audit/access_log.feature`). Opening the history adds a second row, at the `security` level.
- Audited entities with a detail page in the PWA: Bank and BankAccount. `BankAccountEvidence` is audited but has
  no page, and its rows are filed under its own resource type and id.
- The PWA did not declare `auditTrail.read`, so `/me` dropped it and nothing could gate on it — not the section,
  not the audit page, not its menu entry.

## Decisions

Director under the owner's delegation (2026-12-24) unless marked otherwise.

1. **No new endpoint, no migration.** The section is the timeline narrowed by `resourceType` + `resourceId` +
   `level = change`. Discarded: a route returning entries with their diffs inline.
2. **The diff is read when an entry is opened.** Discarded: reading all ten on load.
3. **Only `change` rows.** The "Open in audit log" link shows every level.
4. **The component gates itself** on `Permission.AUDIT_TRAIL_READ` and on the id being a UUID.
5. **D-a — the section starts closed, and each thing is read once.** The list and each entry's diff stay loaded
   while hidden; Hide → Show reads nothing. A re-read is an explicit press (Retry, Reload history, Load more).
6. **D-b — a write to the record raises a notice, not a re-read.** The entries stay; "Reload history" is the one
   re-read. `updatedAt` has second precision, so a second write within the same second raises nothing.
7. **D-c — `hasNext` with no `next` link is malformed, never the end.** The section never says "all" then.
8. **"Load more" accumulates** through the server's `next` link, followed verbatim by the existing navigator,
   which now follows only links whose path is the timeline route.
9. **The audit page and its menu entry ask for the same permission.** MANAGER and EDITOR stop being offered an
   entry that led to a 403; the page shows "Access denied" and sends no read for a session without it.

Folded in, inside the files touched: `AuditChangesBody`/`AuditChangesFailure` shared by the drawer and the
section (the drawer showed "Available in the detail view" for ever on a failed read); `problemOf` extracted from
`useAuditTimeline`; `useAuditEventDetail` reports its `problem` and offers `retry`.

## Acceptance criteria and their tests

| AC | Test |
| --- | --- |
| No section and no request without `auditTrail.read`, signed out, or for an id that is not a UUID | `RecordHistory.test.tsx` "who gets it"; both page tests "leaves the section out…" |
| A permitted session gets the section closed and unread (D-a) | `RecordHistory.test.tsx` "starts closed…"; both page tests |
| Hide → Show reads nothing, for the section and for an entry (D-a) | `RecordHistory.test.tsx` "hides the list on a second press…", "hides and shows an entry's changes…" |
| A different record starts over, closed and unread | `RecordHistory.test.tsx` "starts a different record over…"; `useRecordHistory.test.tsx` "shows nothing of the previous record…" |
| A new `updatedAt` keeps the entries, shows the notice, reads nothing; Reload reads once; same `updatedAt` changes nothing (D-b) | `useRecordHistory.test.tsx` "a record written after…"; `RecordHistory.test.tsx` "a record written while…"; `bankDetailHistory.test.tsx`, `bankAccountDetailHistory.test.tsx` "keeps an open history through a remote write…" |
| `hasNext` with no link never reads "Showing all" (D-c) | `useRecordHistory.test.tsx` "reports truncated…"; `RecordHistory.test.tsx` "never claims the list is complete…" |
| A refused `next` link ends the continuation without internal wording | `useRecordHistory.test.tsx` "stops offering a continuation…"; `RecordHistory.test.tsx` "stops offering a continuation whose link was refused…" |
| The navigator follows only timeline links | `ApiAuditTimelineNavigator.test.ts` "refuses a same-origin link that leaves the timeline route…" |
| The request is the record's change rows, newest first; the type is trimmed once | `recordHistory.test.ts` |
| The API returns only that record's change rows | `timeline.feature` "Filtering by resource type, resource id and level…" |
| The `next` link stays within the record | `timeline.feature` "The next link of one record's changes stays within that record" |
| The resource type filter is case-sensitive | `timeline.feature` "The resource type filter is case-sensitive" |
| A malformed `resourceId` is a 422 | `timeline.feature` "A malformed uuid on the resourceId filter…" |
| Both pages are index-served | `AuditTimelineRecordPlanFunctionalTest` |
| The PWA's resource types are the entities' | `pwa/tests/audit-resource-type-agreement.test.ts`; `BankAuditResourceTest`, `BankAccountAuditTest` |
| Each entry shows action, token, instant, actor; erased, system and unparseable cases | `RecordHistory.test.tsx` "the list" |
| No event is read until its entry is opened; sealed stays sealed; absent and unreadable diffs say so | `RecordHistory.test.tsx` "an entry's changes"; `AuditChangesBody.test.tsx` |
| A failed diff read shows the problem with Retry; 404 says the change is gone; 403 offers no retry | `RecordHistory.test.tsx`; `AuditChangesBody.test.tsx`; `useAuditEventDetail.test.tsx` |
| The drawer shows a failed detail read | `AuditEntryDrawer.test.tsx` "shows why the detail could not be read…", "…under Metadata…" |
| First page: loading, empty, error with Retry, 403 without Retry, one in-flight reload | `RecordHistory.test.tsx`; `useRecordHistory.test.tsx` "sends one read when a reload is asked for twice…" |
| Load more: summary, disabled control, append, focus on the first new entry, focus kept on failure | `RecordHistory.test.tsx` "load more" |
| Retry and Reload move the focus to the section's control | `RecordHistory.test.tsx` "moves the focus…", "keeps the entries, says the record changed…" |
| One live region per section, none per entry | `RecordHistory.test.tsx` "declares one live region…"; `live-region-surfaces.test.ts` |
| The audit link is encoded, read correctly by the audit screen, and not prefetched | `recordHistory.test.ts`; `auditTrailLinkRoundTrip.test.tsx`; `RecordHistory.test.tsx` last block |
| The menu offers "Audit Logs" only with the permission | `backOfficeMenuPermissions.test.tsx`; `dashboardQuickAccess.test.tsx` |
| The audit page denies without the permission and reads nothing | `auditPageGate.test.tsx` |
| `/me` keeps `auditTrail.read` | `ApiIdentityRepository.test.ts` |

## Verification

See the pull request body for each check and its exit code.

## Where the review layers ran

On head `b925da8`, 2026-12-24, as three parallel read-only subagents launched by the coordinator session: Blind
Hunter (the recorded hostile pass), Edge Case Hunter and Acceptance Auditor. No GRAVE; every requirement met.

The feature merged in #1414 at that head, before its review patches, by the owner's decision of 2026-12-24. The
patches below are the follow-up pull request on `fix/backoffice-entity-change-history-review`.

| Finding | Outcome |
| --- | --- |
| Hide → Show re-read the trail and wrote another self-audit row | Applied (D-a) |
| A remote write silently collapsed an open history | Applied (D-b) |
| `hasNext` without a link read as "Showing all" | Applied (D-c) |
| "Audit Logs" offered to roles the API refuses; the page unguarded | Applied (menu entry and page gate) |
| The `next` link's filters and the type's case sensitivity unpinned | Applied (two scenarios) |
| The plan test restated its SQL and skipped the continuation | Applied (repository's own statements, both pages) |
| PWA resource-type strings tied to nothing | Applied (agreement test, constants in one place) |
| The audit link's parameter names pinned only as a literal | Applied (round trip through the screen's reader) |
| The audit link prefetched the audit screen | Applied (`prefetch={false}`) |
| Focus lost after Load more and Retry | Applied |
| Diff read failures: no problem shown, "hide and show" copy, drawer silent | Applied |
| Retry offered on a 403 | Applied |
| Entries of a previous record not cleared; double Retry sent two reads | Applied |
| Internal message shown for a refused link; navigator followed any same-origin path | Applied |
| `isUuid` imported into `application/`; type checked trimmed and sent untrimmed | Applied |
| Unpinned UI branches | Applied |
| Stale docblock; `null as never` in a test | Applied |
| Id-only and type-only filter scenarios; upper-case UUID scenario; strict-mode double reads in dev | Dismissed by the coordinator |
