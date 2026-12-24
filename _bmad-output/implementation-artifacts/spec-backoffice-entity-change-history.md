---
title: A record's own change history on its detail page
status: in-progress
branch: feat/backoffice-entity-change-history-tb3j
---

# Quick spec — per-entity change history (roadmap 0.7)

## Intent

From the detail page of an audited record, a person who may read the audit trail sees that record's own history —
who changed what, and when — without going to `/backoffice/audit` and filtering by hand.

## What was measured before deciding

- `GET /api/v1/backoffice/audit/timeline` already filters by `resourceType` (`eq`/`in`), `resourceId` (`eq`, UUID
  checked, 422 otherwise) and `level`. No scenario exercised the resource pair.
- `audit_log_resource_idx (resource_type, resource_id)` exists since the table was created. Whether the planner
  uses it for the keyset shape was not pinned; it does (new plan test, falsified by dropping the index).
- The timeline row is slim on purpose: the diff (`metadata.changes`) is served only by
  `GET /audit/events/{id}`, through `AuditDiffDisclosure`, and each read of either route writes an
  `AUDIT_TRAIL_READ` security row.
- Audited entities with a detail page in the PWA: Bank (`/backoffice/banks/{id}`) and BankAccount
  (`/backoffice/bank-accounts/{id}`). `BankAccountEvidence` is audited but has no page, and its rows are filed
  under its own resource type and id.
- The PWA did not declare `auditTrail.read`, so `/me` dropped it and nothing could gate on it.

## Decisions (director under the owner's delegation)

1. **No new endpoint, no migration.** The section is the timeline narrowed by `resourceType` + `resourceId` +
   `level = change`. Discarded: a route returning entries with their diffs inline (JSONB on the paginated path, a
   second route for the disclosure rules, and one self-audit row standing for many events).
2. **The diff is read when an entry is opened**, one event route call per entry. Discarded: reading all ten on
   load (ten `AUDIT_TRAIL_READ` rows per visit to a business page).
3. **Only `change` rows.** The record's reads (`activity`) share its resource name and would bury the writes; the
   "Open in audit log" link shows every level.
4. **The component gates itself** on `Permission.AUDIT_TRAIL_READ` and on the id being a UUID. Without either it
   renders nothing and resolves no repository. Discarded: gating at each mount site (the next page forgets it).
5. **The section starts closed and reads nothing until opened.** `ADMIN` holds `auditTrail.read`, so loading with
   the page would write one retained `security` row per administrator visit to a bank or an account. Discarded:
   exempting the read from the self-audit.
6. **"Load more" accumulates** through the server's `next` link, followed verbatim by the existing navigator.
   Discarded: prev/next windows (a history is read downwards, and a window loses the entries already opened).
7. **Mounted keyed by `id:updatedAt`**, so a write to the record (own or realtime) starts the history over,
   closed.

Folded in, inside the files touched: `AuditChangesBody` extracted from the drawer so both surfaces render the three
diff states through one component; `problemOf` extracted from `useAuditTimeline`; `useAuditEventDetail` reports
`failed` apart from pending.

## Acceptance criteria and their tests

| AC | Test |
| --- | --- |
| A session without `auditTrail.read` gets no section and no request | `RecordHistory.test.tsx` "renders nothing and resolves no repository…", "…nobody is signed in"; `bankDetailHistory.test.tsx`, `bankAccountDetailHistory.test.tsx` "leaves the section out…" |
| An id that is not a UUID is never requested nor linked | `RecordHistory.test.tsx` "…not a UUID"; `recordHistory.test.ts` |
| A permitted session gets the section closed, and no request until it is opened | `RecordHistory.test.tsx` "starts closed…"; both page tests |
| The request is the record's change rows, newest first | `recordHistory.test.ts`; both page tests (resource type per page) |
| The API returns only that record's rows for the filter | `timeline.feature` "Filtering by resource type, resource id and level…" (other record, other type with the same id, and a read of the record all excluded) |
| A malformed `resourceId` is a 422 | `timeline.feature` "A malformed uuid on the resourceId filter…" |
| The filter is index-served | `AuditTimelineRecordPlanFunctionalTest` |
| Each entry shows action, token, instant, actor | `RecordHistory.test.tsx` "names the section and shows…" |
| An erased actor reads as anonymized | `RecordHistory.test.tsx` "shows an erased actor…" |
| No event is read until its entry is opened; opening reads that one | `RecordHistory.test.tsx` "reads no event until…", "reads that one event on opening…" |
| A sealed value stays sealed; an unreadable diff says so | same file, "…sealed values staying sealed", "says a stored diff is unreadable…" |
| A failed diff read says so and can be retried | same file, "says the changes could not be loaded…" |
| Load more appends, is absent at the end, survives a failure | `useRecordHistory.test.tsx`; `RecordHistory.test.tsx` "load more" block |
| Empty and error states, with retry | `RecordHistory.test.tsx` "says so when the record has no recorded change", "shows the API's problem with a retry…" |
| One live region per section, none per entry | `RecordHistory.test.tsx` "declares one live region…" |
| The link to the audit screen is pre-filtered and encoded | `recordHistory.test.ts` "auditTrailHrefFor"; `RecordHistory.test.tsx` last block |
| `/me` keeps `auditTrail.read` | `ApiIdentityRepository.test.ts` "keeps auditTrail.read…" |

## Verification

See the pull request body for each check and its exit code.

## Where the review layers ran

Pending: Blind Hunter, Edge Case Hunter and Acceptance Auditor have not run on this change.
