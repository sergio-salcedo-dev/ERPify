---
title: Export the audit timeline as CSV
status: in-review
branch: feat/backoffice-audit-csv-export-tk4k
---

# Quick spec — audit CSV export (roadmap 0.7)

## Intent

Whoever may read the audit timeline downloads every entry the filters on screen match, as one CSV file, whole or not
at all.

## What was measured before deciding

- The edge drops `Content-Length` from a response it compresses and keeps it under `Cache-Control: no-transform`.
  Through the running Caddy with `Accept-Encoding` sent, the header arrives and equals the bytes received.
- An export of 49 001 entries (10.7 MB) through the running stack: first byte at 0.87 s, whole at 1.95 s.
- Killing the database session mid-transfer ends the stream with a protocol error in the client; the export's row
  stays and no session is left in a transaction.
- The generic access-log hook would have written a second row for the route; `_audit_canonical` stops it.
- A log at `error` on the default channel flushes the request's buffered records, the signed-in person's email
  among them. The mid-transfer failure therefore reports on `observability`.

## Decisions

Director under the owner's delegation (2026-12-25): same permission, filters and sort as the timeline; nothing stored or
queued; one consistent snapshot; a literal cap refused before any byte; a budget per identity; the export audited by
filter name and count; the CSV's format; the button, its states and both languages.

Taken while implementing, each with its reasons and discarded alternatives in ADR `audit-activity-log.md` D5.2:

1. **Two walks of one snapshot** and an exact `Content-Length`. Discarded: a count and one walk; a temporary file; a
   trailing marker row.
2. **A dedicated connection** with a five-minute transaction limit. Discarded: the request's own; a second one
   declared in Doctrine's configuration.
3. **50 000 entries**, 422 `audit-export-too-large` under the existing search marker. Discarded: a new marker, 413.
4. **Ten exports per ten minutes**, refused ones included, literal. Discarded: environment-tuned like the IP budgets.
5. **No audit row for a refused export; the row stays for one cut mid-transfer.**
6. **Comma-separated, one format.** Discarded: `sep=,`; a separator by language.
7. **`SearchQuery` reused**, its pagination parameters ignored. Discarded: a second DTO with the same filters.
8. **HEAD is refused**: the router would answer it from the GET route and record an export that delivered nothing.
9. **PWA: `FileDownloader`, a port beside `HttpClient`** over the same transport. The gate `wire-type-ownership` types
   every JSON body on the `HttpClient` port from the generated contract; a CSV has no members to type, its response is
   registered as untyped, and the gate's header names the port as outside its universe. Discarded: a method on
   `HttpClient` returning a blob, which that gate would have to exempt.
10. **The client refuses a file whose size is not the declared one**, or that declares none.
11. **The button stays focusable while it works** (`aria-disabled`) and ignores a second press, since each export is
    recorded. An outcome is shown only over the query it answers; leaving the screen saves nothing.
12. **The erasure warning is permanent text beside the button**, tied to it as its description. Discarded: a
    confirmation dialog on every export.

No persistence strategy or aggregate changed, and no migration was needed.

## Acceptance criteria and their tests

| AC | Test |
| --- | --- |
| Same permission, server side: 403 without `auditTrail.read`, 401 signed out | `access_control.feature` |
| Same filters and order; a filter the timeline refuses is refused alike, with no row | `DbalAuditTimelineSnapshotsTest`; `AuditTimelineExportFunctionalTest`; `export.feature` |
| The columns are exactly the timeline's fields | `AuditTimelineCsvTest` "theColumnsAreExactly…" |
| RFC 4180, BOM, instants with offset, absent values empty | `AuditTimelineCsvTest` |
| Every cell is neutralised against formulas | `AuditTimelineCsvTest` "aCellIsQuotedAndNeutralised" |
| A stream in chunks, of the declared size | `ExportAuditTimelineTest`; `AuditTimelineExportFunctionalTest` |
| At the cap it is served, one past it refused before any byte, with no row | `ExportAuditTimelineTest`; `AuditTimelineExportFunctionalTest` |
| A row written, erased or pruned during the export does not reach it | `DbalAuditTimelineSnapshotsTest` "rowsWritten…" |
| No transaction on the shared connection, no session left behind | `DbalAuditTimelineSnapshotsTest` "itHoldsNoTransaction…" |
| One audit row, written before the first byte, with names and never values | `ExportAuditTimelineTest`; `export.feature` |
| An export that cannot be recorded is not served; one that breaks ends short and is reported | `ExportAuditTimelineTest` |
| The eleventh export in ten minutes is a 429 | `AuditTimelineExportFunctionalTest` |
| `nosniff`, `attachment` with the date only, `no-store` | `AuditTimelineExportFunctionalTest` |
| The client accepts only a whole file, and reports refusal, timeout and network as problems | `FetchHttpClient.download.test.ts` |
| The request is the timeline's query without a page; the name is the server's or a fixed one | `ApiAuditTimelineExporter.test.ts` |
| Pending, done and each error are shown and announced; one export at a time; both languages | `AuditExport.test.tsx` |
| A real browser downloads the file by keyboard on a phone-sized screen | `audit-export-real-api.spec.ts` |

## Residuals

`PRODUCTION_SECURITY_CHECKLIST.md` §7: the file is outside every erasure; simultaneous exports are not limited.

## Verification

See the pull request body for each check and its exit code.

## Where the review layers ran

Pending: Blind Hunter, Edge Case Hunter and Acceptance Auditor have not run.
