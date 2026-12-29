---
title: 'Documents: what nobody is told'
type: 'fix'
created: '2026-12-29'
status: 'in-review'
---

# Documents: what nobody is told

## Intent

Close, or narrow and record, four silences of the Documents context: a scanner that is down, signatures that go stale, a
new version of a document, and what an expanding archive does to the scanner's disk. How an outage is counted against a
document is the owner's decision (2026-11-04) and does not change.

## Decisions

Reasons and discarded alternatives are in `docs/adr/documents-custody-log.md`: D8 for the scanner's alarms, D12 for the
version notice.

1. **The sweep's own probe is the detector.** Five minutes of failed probes while a document waits is an `error` on the
   `observability` stream, then one an hour, and a `notice` when it ends. The state is three dates in PostgreSQL; a gap of
   more than four minutes between passes, or a date still to come, begins the condition again.
2. **Signatures older than three days, or of an unknown age, are reported once a day. A scan still counts.**
3. **A filed version is mailed to every active administrator of its organization.** The evidence of a bank account does
   list documents by name to the same people, so a mark there would be seen, but only by whoever opens that account, and
   a document that hangs from no account appears on no screen. The mail links to the preview only for a PDF, while the
   deployment serves documents and its address is https; an erased version is not told.
4. **The bank notice and this one share one sender**, `SendAdministratorNotice`, taken out of `SendEmailOnBankChanged`
   unchanged in behaviour, but for the log line, which names the event instead of "a bank".
5. **Every service that consumes messages declares `php`'s `DEFAULT_URI`.** Without it the worker mails links to the
   `http://localhost` of `api/.env`.
6. **The tmpfs is measured and not enlarged**: a larger one needs a larger memory limit with it.

## Acceptance criteria and their tests

| Criterion | Test |
|---|---|
| An outage is reported within a few passes, across a restart, with the count, and its end is said; no document pays | `ScannerWatchFunctionalTest::aScannerThatStaysSilent…`, `WatchScannerTest` |
| One line an hour, none for a single failed probe, none while nobody waits | `WatchScannerTest` |
| The count covers every organization and rows that back off | `ScannerWatchFunctionalTest::everyOrganizations…` |
| Stale or undated signatures are reported once a day; the document is still scanned and `Ready` | `WatchScannerTest`, `ScannerWatchFunctionalTest::aDocumentIsStillScanned…` |
| The date is read from `VERSION`, and from a real clamd | `ClamdScannerTest`, `ClamdScannerIntegrationTest` (opt-in) |
| A filed version puts one message with two document ids and its organization on `async`; a refused one none | `DocumentVersionAnnouncementFunctionalTest` |
| A stop, a restored dump or a clock set back adds no time to a condition | `WatchScannerTest` |
| A store that refuses writes loses no alarm of the process and floods nothing | `CachedStandingConditionsTest` |
| A worker links where the application is, in both stacks as Compose merges them | `MailLinkBaseGateTest` |
| No link where there is no preview, and no mail for a version erased or absent | `AnnounceDocumentVersionHandlerTest` |
| Only that organization's administrators are mailed, once, in the installation's language, linking to a page that exists | `AnnounceDocumentVersionHandlerTest` |
| The bank notice keeps its behaviour | `SendEmailOnBankChangedTest`, `SendAdministratorNoticeTest`, `BankMailInEachLanguageTest` |
| An expanding archive is read to its bottom | `ClamdScannerIntegrationTest` (opt-in) |

## Verification

Local runs of 2026-12-29 on the final tree, `main` at `0f5137bd` merged in:

| Check | Result |
|---|---|
| `make -k php.quality.dry-run` (every PHP gate, PHPStan and PHPMD included) | 2, for `composer.check.missing-deps` alone: this machine's image has no `apcu`. New imports were checked by hand against `api/composer.json`; CI decides |
| `make php.unit` | 0 (9,090 tests, 21 skipped: opt-in groups) |
| `make php.behat` | 0 (787 scenarios) |
| PWA: `vitest run`, `lint`, `lint:graph`, `typecheck`, `format` | 0 each (4,240 tests) |

`make -k php.quality`, which applies, ran before the last edits and left three findings, fixed since. `make
php.scanner.integration` (pinned clamd 1.5.5) answered 0 (6 tests) before the review's fixes and was not run again: they do
not touch the adapter. Playwright was not run.

Falsified one line at a time:

| Mutation | Red |
|---|---|
| The sweep does not tell the watch of a failed probe | `ScannerWatchFunctionalTest::aScannerThatStaysSilent…` |
| The sweep does not tell it of an answer | the same, and `aDocumentIsStillScanned…` |
| The state kept in memory | the same two |
| `VERSION` not asked | `ClamdScannerTest::theDateOfTheSignatures…` |
| The commit does not announce, or the message is unrouted | `DocumentVersionAnnouncementFunctionalTest::aFiledVersion…` |
| A first version announced too | `…::aFirstVersionIsNotAnnounced` |
| The handler not bound to its organization | `TenantEntryPointGateTest` |
| `DEFAULT_URI` taken from either worker, or from the scheduler | `MailLinkBaseGateTest` |
| A base that is not https linked to | `AnnounceDocumentVersionHandlerTest`, `SecurityLinkMailerTest` |
| The gap between passes ignored | `WatchScannerTest::anOutageBeforeAStop…`, `…::twoIsolatedAnswers…` |
| A date still to come believed; signatures dated years ahead taken as fresh | `WatchScannerTest::anInstantStillToCome…`, `…::signaturesDatedFurtherAhead…` |
| The refused write ignored, not said, or never settled | `CachedStandingConditionsTest` |
| An erased version told; a link for any file, or while documents are not served | `AnnounceDocumentVersionHandlerTest` |
| The claim made on another id or for another handler | `AnnounceDocumentVersionHandlerTest`, `SendEmailOnBankChangedTest` |
| The claim not asked for, or not released | `SendAdministratorNoticeTest` |

The figures of the tmpfs measurement are in `docs/deployment-guide.md`, "Document scanner".

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor ran in parallel at `b385d534`. One finding was grave: the worker had
no `DEFAULT_URI`, so every mailed link would have been dead. The others are the last rows of the two tables above, plus
wording in the preview page, the ADR, the checklist and three docblocks. All were applied.

The store's refusal was also measured on PostgreSQL, with the application's role refused writes on `cache_items` and one
document waiting. Passes a minute apart: one line for the refusal, one for the outage at the fifth minute, none repeated,
with an earlier entry stored or without. Two passes five minutes apart: the refusal alone, since nobody watched between.
