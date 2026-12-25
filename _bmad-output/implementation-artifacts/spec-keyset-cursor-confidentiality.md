---
title: A keyset cursor is sealed, so a sort value never travels readable in a URL
status: done
branch: fix/shared-keyset-cursor-confidentiality-9tov
---

# Quick spec — keyset cursor confidentiality

## Intent

`CursorCodec` minted `base64url(json{v, dir, values, fp})` + `.` + 32 hex of HMAC-SHA256: signed, readable by
anyone. `values` is the boundary row's sort values and id, and a cursor travels in the `after`/`before` query
parameter of every server-issued `next`/`prev` link. A list sorted by a personal column therefore carried that
column in a query string. The position must be opaque to the client, and a cursor the server mints must always
be one it accepts.

## Measured before the change (`main` at `2d94dfb0`)

| Consumer | Sortable fields | A decoded cursor held | Personal |
|---|---|---|---|
| `DoctrineUserSearchRepository` | `email`, `status`, `createdAt`, `updatedAt` | the sort value, the user id | **email**; the id is a person id |
| `DoctrineBankAccountCollectionSearchRepository`, `DoctrineBankAccountSearchRepository` | `holderName`, `createdAt`, `updatedAt` | the sort value, the account id | **holder name** (`#[PersonalData]`) |
| `DoctrineBankRepository` | `name`, `shortName`, `createdAt`, `updatedAt` | the sort value, the bank id | none |
| `DoctrineDocumentListingRepository` | `createdAt` | a timestamp, the document id | none |
| `DbalAuditTimelineRepository` | `occurredOn` | a timestamp, the `audit_log` row id | none |

IBAN is not sortable on any list.

| Sink of the `after`/`before` value | Reached | Why |
|---|---|---|
| Per-error log line `request_uri` (422 `invalid-cursor`, any 5xx) | yes | no rule of `RequestUriRedaction` matched either key |
| Router `Matched route` line (flushed by a 5xx) | yes | same vocabulary, through `RequestUriRedactionProcessor` |
| API Sentry `url` / `query_string` / span data | yes | same vocabulary |
| PWA Sentry (request URLs, breadcrumbs) | yes | `isIdentityAxisKey` and the SDK's query-param list matched neither key |
| A direct API consumer's history, HAR or proxy | yes | the link is the server's own; the PWA follows it by fetch and never puts it in the address bar |
| Caddy access log | no | the Caddyfile drops the query string whole |
| `audit_log` access rows | no | `AccessLogAuditListener` stores no URI |
| `keyset_search` / `invalid_cursor` lines | no | cause, route and correlation id only |

Also measured: the 512 cap applied on decode only (a 255-character email minted a 547-character token the same
codec refused), and `api/.env.test` declared `APP_SECRET="$ecretf0rt3st"`, which dotenv interpolates to the empty
string, so every test ran its `kernel.secret` HMACs under an empty key.

## Decisions

Recorded in `docs/adr/keyset-pagination.md` → Cursor confidentiality.

Taken while implementing (director under the owner's delegation):

- **C1** seal the body (XChaCha20-Poly1305-IETF, random nonce, `v: 2`, padded to 64-byte blocks). Discarded:
  server-side cursor state; id-only cursor with a re-read; redaction of the sinks alone; deterministic
  encryption; the envelope/DEK keystore.
- **C2** HKDF-derived key, never the raw secret; an empty secret is refused. Discarded: a secret of its own.
- **C3** the cap applies on encode as well. **C4** `after`/`before` redacted on both deployables.

Taken by the director under the owner's delegation after the review (2026-12-24):

- **D1** the HKDF label carries no format version, so a `v` bump keeps the key and an older token reports
  `cause=version`.
- **D2** one cap, 2560, owned by `SearchQuery::MAX_CURSOR_LENGTH` and read by the codec; over it is a 422
  `validation-failed` at mapping.
- **D3** production refuses to start under a weak `APP_SECRET` (container entrypoint; same floor in
  `make prod.env.check`).
- **D4** every PWA list restarts from its first page, once, on a 422 `invalid-cursor`.
- **D5** a sortable character column must declare a length whose widest value fits the cursor.

## Acceptance criteria and tests

| AC | Test |
|---|---|
| 1. No boundary value is recoverable from a token without the key | `CursorCodecTest::itKeepsThePositionOutOfTheToken`; `KeysetCursorConfidentialityGateTest::noSortableFieldSurvivesInACursor`; `UserSearchCursorFunctionalTest::testTheNextLinkOfAPageSortedByEmailCarriesNeitherTheBoundaryAddressNorItsRow` (over HTTP, 255-character email) |
| 2. Every value type the extractors produce round-trips exactly, trailing spaces and NUL included | `CursorCodecTest::itRoundTripsEveryBoundaryValueTypeExactly` |
| 3. Tampering, truncation, a foreign secret, the signed format, a wrong version, fingerprint or direction are refused with an empty context, each under its cause | `CursorCodecRejectionTest` |
| 4. The wire bytes are pinned, from a padded body | `CursorCodecTest::itOpensTheKnownGoldenVector` |
| 5. A token of exactly the cap opens and the next size up is `payload`; a position too wide is refused at mint and is not an invalid cursor | `CursorCodecRejectionTest::itAcceptsATokenOfExactlyTheCapAndRejectsTheNextSizeUp`, `CursorCodecTest::itAcceptsBackTheWidestCursorItMints`, `::itRefusesToMintACursorItWouldNotAcceptBack`, `KeysetPaginatorTest::aPositionTooWideToCarryIsNotReportedAsAnInvalidCursor` |
| 6. Over the cap is `validation-failed` at mapping | `BankSearchCursorFunctionalTest::testACursorPastTheCapIsAValidationFailureAtMapping` |
| 7. The body is padded to 64-byte blocks | `CursorCodecTest::itPadsTheBodyToBlocksOfSixtyFourBytes` (both sides of two block edges) |
| 8. The codec's holders and the keyset repositories are pinned; the container's secret is not empty; an empty secret is refused; the key stays out of a dump | `KeysetCursorConfidentialityGateTest::theCodecHasExactlyTheHoldersNamedHere`, `::theUniverseIsTheRepositoriesNamedHere`, `::theContainerHandsTheCodecASecret`; `CursorCodecRejectionTest::itRefusesAnEmptySecret`; `CursorCodecTest::itKeepsItsKeyOutOfADump` |
| 9. Every sortable character column declares a length that fits the cursor | `KeysetCursorConfidentialityGateTest::everySortableColumnFitsTheCursor` |
| 10. `after`/`before`, bracket spellings included, are redacted in both deployables and the lists agree | `RequestUriRedactionTest`, `RedactionVocabularyParityTest`, `pwa/tests/context/shared/observability/**` |
| 11. Production refuses a weak `APP_SECRET` | `ApplicationSecretGuardGateTest`, `ProdEnvCheckGateTest::aRequiredApplicationSecretMustReachTheFloor` |
| 12. A list restarts once on a dead cursor and shows the problem on a second refusal | `banksCursorReset.test.tsx`, `bankAccountsPage.test.tsx`, `useAuditTimeline.test.tsx`, `useRecordHistory.test.tsx` |

Falsified, each restored afterwards: the signed codec restored from `main` reds the gate on all six repositories;
the decode cap deleted reds the cap test; a 32-byte block reds two padding rows; `__debugInfo()` removed reds the
dump test; `identity_user.email` altered to `text`, then to `varchar(600)`, in the test database reds the column
test with each of its two messages.

## Verification

Recorded in the pull request body (#1418) with exit codes, for the head it describes.

## Where the review layers ran

On pull request #1418 at head `02ba32fd`, 2026-12-24: Blind Hunter, Edge Case Hunter and Acceptance Auditor,
run by the coordinating session. No GRAVE and no MAJOR: the seal, the derivation and the redaction held. The
findings reached this branch as one consolidated list, without the layer each came from, so they are recorded
by outcome:

- **Applied — decisions:** D1–D5 above.
- **Applied — tests that could not fail:** the over-length test (an illegal base64 length made libsodium refuse
  it with the cap deleted), the universe check that compared a derivation with itself, the padding test that
  passed at a 32-byte block, the missing tests for an empty secret and for the container's secret, the
  truncation sweep's missing empty-context assertion, the mint-time `LengthException` that nothing pinned.
- **Applied — scope honesty:** the gate header's list of what a green cannot see (synthetic row, the audit
  timeline's own extractor, ascending only, a token built without the codec), "any reversible spelling"
  reworded to the spellings actually tried, bracket spellings of the cursor keys redacted, `__debugInfo()` on
  the codec, the mock-only note on the PWA's `cursorLink.ts`.
- **Applied — record:** stale "HMAC"/"signs" prose in source and docs, "browser history" corrected as a sink,
  each residual's acceptance and reopen trigger, the `.env.test` finding in `docs/rules/testing.md`, the ADR
  section shortened.
- **Dismissed by the director:** fingerprint and direction as AEAD associated data; a salt for HKDF; trimming
  the ADR beyond the new section.

The fixes were applied on the same branch after that review and have not themselves been through a second
three-layer pass.
