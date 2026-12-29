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
   `observability` stream, then one an hour, and a `notice` when it ends. The state is two dates in PostgreSQL.
2. **Signatures older than three days, or of an unknown age, are reported once a day. A scan still counts.**
3. **A filed version is mailed to every active administrator of its organization.** No screen shows a series, so a mark
   would be seen by nobody.
4. **The bank notice and this one share one sender**, `SendAdministratorNotice`, taken out of `SendEmailOnBankChanged`
   unchanged in behaviour, but for the log line, which names the event instead of "a bank".
5. **The tmpfs is measured and not enlarged**: a larger one needs a larger memory limit with it.

## Acceptance criteria and their tests

| Criterion | Test |
|---|---|
| An outage is reported within a few passes, across a restart, with the count, and its end is said; no document pays | `ScannerWatchFunctionalTest::aScannerThatStaysSilent…`, `WatchScannerTest` |
| One line an hour, none for a single failed probe, none while nobody waits | `WatchScannerTest` |
| The count covers every organization and rows that back off | `ScannerWatchFunctionalTest::everyOrganizations…` |
| Stale or undated signatures are reported once a day; the document is still scanned and `Ready` | `WatchScannerTest`, `ScannerWatchFunctionalTest::aDocumentIsStillScanned…` |
| The date is read from `VERSION`, and from a real clamd | `ClamdScannerTest`, `ClamdScannerIntegrationTest` (opt-in) |
| A filed version puts one message with two document ids and its organization on `async`; a refused one none | `DocumentVersionAnnouncementFunctionalTest` |
| Only that organization's administrators are mailed, once, in the installation's language, linking to a page that exists | `AnnounceDocumentVersionHandlerTest` |
| The bank notice keeps its behaviour | `SendEmailOnBankChangedTest`, `BankNoticeRecipientsTest`, `BankMailInEachLanguageTest` |
| An expanding archive is read to its bottom | `ClamdScannerIntegrationTest` (opt-in) |

## Verification

Local runs of 2026-12-29:

| Check | Result |
|---|---|
| `make php.stan` | 0 |
| `make -k php.quality`, `make -k php.quality.dry-run` | 2, for `composer.check.missing-deps` alone: this machine's image has no `apcu`. Every new import under `api/src` was checked by hand against `api/composer.json`; CI decides |
| `make php.unit` | 0 (8,854 tests, 21 skipped: opt-in groups) |
| `make php.behat` | 0 (786 scenarios) |
| `make php.scanner.integration`, pinned clamd 1.5.5 | 0 (6 tests) |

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

The figures of the tmpfs measurement are in `docs/deployment-guide.md`, "Document scanner".

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor: pending.
