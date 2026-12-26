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
- **A slow client held a worker thread, and PHP could not free it.** Through the running Caddy with a 10 MB export,
  worker thread held until:

  | Client | Without the edge's pace | With it (120 s + 64 KiB/s) |
  | --- | --- | --- |
  | Reads 1 KiB/s, HTTP/1.1 | 216 s, then a PHP fatal and a worker restart | about 125 s, no fatal |
  | Reads nothing, HTTP/1.1 | 60 to 71 s (the edge's idle limit) | about 125 s |
  | Reads 1 KiB/s, HTTP/2 | about 65 s | about 124 s |
  | Reads nothing, HTTP/2 | 60 to 71 s | about 125 s |
  | Reads 100 KiB/s | whole file | whole file, 78 s |

  A client that reads nothing is therefore held longer than before, because an export's refusal has to be able to leave
  after 90 s of preparation; what is gained is that no client can hold the thread beyond its pace.
- A `write_timeout` with no rate is an idle limit and not a deadline: at 330 s it held a stalled client past 100 s,
  where the default freed it at about 65.
- `request_body { write_timeout }` does not exist in the Caddy in use (2.11.9: "unrecognized request_body
  subdirective"). The handler `timeouts { write_timeout }`, scoped by a matcher, is the control used, with its optional
  minimum rate.

## Decisions

Director under the owner's delegation (2026-12-25): same permission, filters and sort as the timeline; nothing stored or
queued; one consistent snapshot; a literal cap refused before any byte; a budget per identity; the export audited by
filter name and count; the CSV's format; the button, its states and both languages.

Director under the owner's delegation (2026-12-26), after the review layers: the separator is an explicit
`separator=comma|semicolon` (D1); the file drops the entry id and leaves an erased axis empty (D2); the edge ends a
stalled transfer, and one export runs at a time per identity and two in total (D3); `AUDIT_TRAIL_EXPORTED` stays
`ordinary` (D4).

Taken while implementing, each with its reasons and discarded alternatives in ADR `audit-activity-log.md` D5.2:

1. **Two walks of one snapshot** and an exact `Content-Length`. Discarded: a count and one walk; a temporary file; a
   trailing marker row.
2. **A dedicated connection** with a five-minute transaction limit. Discarded: the request's own; a second one
   declared in Doctrine's configuration.
3. **50 000 entries**, 422 `audit-export-too-large` under the existing search marker. Discarded: a new marker, 413.
4. **Ten exports per ten minutes**, literal, spent by every attempt that reaches the search; a `HEAD`, a cross-site
   request and an unmappable query are refused earlier. Discarded: environment-tuned like the IP budgets.
5. **No audit row for a refused export; the row stays for one cut mid-transfer.**
6. **The separator is asked for by name**, comma by default, semicolon from a Spanish page; a DTO of its own, outside
   the search and outside the audit row. Discarded: `sep=,`; inferring it from `Accept-Language`.
7. **`SearchQuery` reused**, its pagination parameters ignored. Discarded: a second DTO with the same filters.
8. **HEAD is refused**: the router would answer it from the GET route and record an export that delivered nothing.
9. **PWA: `FileDownloader`, a port beside `HttpClient`** over the same transport. The gate `wire-type-ownership` types
   every JSON body on the `HttpClient` port from the generated contract; a CSV has no members to type, its response is
   registered as untyped, and the gate's header names the port as outside its universe. Discarded: a method on
   `HttpClient` returning a blob, which that gate would have to exempt.
10. **The client refuses a file whose size is not the declared one**, or that declares none.
11. **The button stays focusable while it works** (`aria-disabled`) and ignores a second press, since each export is
    recorded. An outcome whose filters are no longer on screen says it belongs to the previous ones; leaving the
    screen aborts the request and saves nothing.
12. **The erasure warning is permanent text beside the button**, tied to it as its description. Discarded: a
    confirmation dialog on every export.

13. **The busy refusal is 429 `rate-limited`**, no type of its own: the recovery is the same, and the title says which
    limit was met. A slow database is 503 `audit-export-too-slow`, because narrowing the dates helps.
14. **A cross-site navigation is refused** by `Sec-Fetch-Site`, in a seam of `Shared/Http`. The document read route
    writes a row on a `GET` too, and uses the same seam.
15. **The metadata key is `exported_filters`**, so the liveness gate reads a name nothing else in the tree uses.
16. **The time limit is restored at the start of the next request**, in one listener, for every route that arms it.
    That leak was hiding a fault: Sentry's exception listener reads a refused upload's whole body, so on a thread no
    upload had used, one sent for more than 30 s ended in a fatal and a 500 (seen without the listener too, on fresh
    workers). Both upload routes now arm their own limit as soon as the refusal is thrown.

No persistence strategy or aggregate changed, and no migration was needed.

## Acceptance criteria and their tests

| AC | Test |
| --- | --- |
| Same permission, server side: 403 without `auditTrail.read`, 401 signed out | `access_control.feature` |
| Same filters and order; a filter the timeline refuses is refused alike, with no row | `DbalAuditTimelineSnapshotsTest`; `AuditTimelineExportFunctionalTest`; `export.feature` |
| The columns are the timeline's fields without the entry id; an erased axis is empty | `AuditTimelineCsvTest` |
| Both separators; an unknown one is a 422 that spends nothing | `AuditTimelineCsvTest`; `AuditTimelineExportFunctionalTest`; the real-API spec in Spanish |
| RFC 4180, BOM, instants with offset, absent values empty | `AuditTimelineCsvTest` |
| Every cell is neutralised against formulas | `AuditTimelineCsvTest` "aCellIsQuotedAndNeutralised" |
| A stream in chunks, of the declared size | `ExportAuditTimelineTest`; `AuditTimelineExportFunctionalTest` |
| At the cap it is served, one past it refused before any byte, with no row | `ExportAuditTimelineTest`; `AuditTimelineExportFunctionalTest` |
| A row written, erased or pruned during the export does not reach it | `DbalAuditTimelineSnapshotsTest` "rowsWritten…" |
| No transaction on the shared connection, no session left behind | `DbalAuditTimelineSnapshotsTest` "itHoldsNoTransaction…" |
| One audit row, written before the first byte, with names and never values | `ExportAuditTimelineTest`; `export.feature` |
| An export that cannot be recorded is not served; one that breaks ends short and is reported | `ExportAuditTimelineTest` |
| One export per identity and two in total; a slow database is a refusal | `DbalAuditTimelineSnapshotsTest`; `ExportAuditTimelineTest` |
| The edge asks a minimum pace of every route that streams, in order with the other limits | `SlowTransferDeadlineGateTest` |
| A limit armed for one request does not reach the next | `RestoreTimeLimitListenerFunctionalTest` |
| A cross-site request is refused before the budget | `AuditTimelineExportFunctionalTest` |
| The session is released before the transfer | `AuditTimelineExportFunctionalTest` |
| An outcome over other filters says so; leaving aborts | `AuditExport.test.tsx` |
| Every action the API declares has a label | `useAuditLabels.test.tsx` |
| The eleventh export in ten minutes is a 429 | `AuditTimelineExportFunctionalTest` |
| `nosniff`, `attachment` with the date only, `no-store` | `AuditTimelineExportFunctionalTest` |
| The client accepts only a whole file, and reports refusal, timeout and network as problems | `FetchHttpClient.download.test.ts` |
| The request is the timeline's query without a page; the name is the server's or a fixed one | `ApiAuditTimelineExporter.test.ts` |
| Pending, done and each error are shown and announced; one export at a time; both languages | `AuditExport.test.tsx` |
| A real browser downloads the file by keyboard on a phone-sized screen | `audit-export-real-api.spec.ts` |

## Residuals

`PRODUCTION_SECURITY_CHECKLIST.md` §7: the file is outside every erasure; its trace is pruned before the copy ends; the
instant and the action still join most rows of a file made before an erasure to the trail after it.

## Verification

See the pull request body for each check and its exit code.

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor ran on #1443 at `aa51442c`: no GRAVE, several MAJOR. Every
finding was applied in the same pull request, with one substitution (the Caddy directive above). No layer read the
fixes; the session directing the work, not their author, read those of the API, the Caddyfile and the two registers at
`aef0cb2a`, and had the document read refuse a cross-site request as the export does.

| Finding | Disposition |
| --- | --- |
| One separator opens as one column in Spanish spreadsheets | `separator`, D5.2 |
| The entry id joins a file made before an erasure to the pseudonym | Column dropped, erased axis empty; the rest in §7 |
| A stalled client pins a worker; the docblocks said otherwise | A minimum pace at the edge, locks, docblocks and §7 corrected |
| The time limit's fatal skips `finally` during the measuring | A deadline in PHP and a statement limit; PHP's own limit is last |
| `set_time_limit()` leaks into later requests of the worker | `RestoreTimeLimitListener` |
| Look-alike minus, plus, equals and at signs | Added to the trigger set |
| Tests that could not fail (one buffer, transaction limit, session, budget order, time limit) | One test each, seen red under its mutation |
| A third copy of the time-limit helper | `RequestTimeLimit` reused |
| An outcome over other filters was dropped in silence | Shown and announced as the previous filters' |
| A cross-site navigation spends the budget and writes a row | `SameOriginFetch` |
| No abort on leaving; a client timeout shorter than the server's | `RequestOptions.signal`; 310 s |
| `AUDIT_TRAIL_EXPORTED` had no label | Labelled, with a test over the API's registry of actions |
| `filters` is a homonym for the liveness gate | `exported_filters` |
| Stale claims: authorization ADR, checklist, roadmap, DESIGN, error contract | Corrected |
