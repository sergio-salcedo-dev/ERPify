---
title: A keyset cursor is sealed, so a sort value never travels readable in a URL
status: in-review
branch: fix/shared-keyset-cursor-confidentiality-9tov
---

# Quick spec — keyset cursor confidentiality

## Intent

`CursorCodec` minted `base64url(json{v, dir, values, fp})` + `.` + 32 hex of HMAC-SHA256: signed, readable by
anyone. `values` is the boundary row's sort values and id, and a cursor travels in the `after`/`before` query
parameter of every server-issued `next`/`prev` link. A list sorted by a personal column therefore published that
column to every reader of a URL. The position must be opaque to the client, and a cursor the server mints must
always be one it accepts.

## Measured before the change (`main` at `2d94dfb0`)

| Consumer | Sortable fields | A decoded cursor held | Personal |
|---|---|---|---|
| `DoctrineUserSearchRepository` | `email`, `status`, `createdAt`, `updatedAt` | `{u.email|u.status|…: value, id: user id}` | **email**; the user id is a person id |
| `DoctrineBankAccountCollectionSearchRepository` | `holderName`, `createdAt`, `updatedAt` | `{ba.holderName|…, id}` | **holder name** (`#[PersonalData]`) |
| `DoctrineBankAccountSearchRepository` | `holderName`, `createdAt`, `updatedAt` | same | **holder name** |
| `DoctrineBankRepository` | `name`, `shortName`, `createdAt`, `updatedAt` | `{b.nameNormalized|…, id}` | none (a bank is not a person) |
| `DoctrineDocumentListingRepository` | `createdAt` | `{d.createdAt, id}` | none; the id names a document |
| `DbalAuditTimelineRepository` | `occurredOn` | `{occurred_on, id}` | none; the id names an `audit_log` row |

IBAN is not sortable on any list.

Sinks of the `after`/`before` value:

| Sink | Reached before | Why |
|---|---|---|
| Browser history, pasted links | yes | the link is the server's own `links.next`/`links.prev` |
| Caddy access log | no | the Caddyfile drops the query string whole |
| Per-error log line `request_uri` (422 `invalid-cursor`, any 5xx) | yes | `RequestUriRedaction` matched neither key (`IDENTITY_KEYS`, `SEARCH_VALUE_KEY`, `QUERY_KEYS`, `RedactionDenylist::KEYS`) |
| Router `Matched route` line (flushed by a 5xx) | yes | same vocabulary, through `RequestUriRedactionProcessor` |
| API Sentry `url` / `query_string` / span data | yes | `SentryEventScrubber` and `SpanUriRedaction` use the same vocabulary |
| PWA Sentry (request URLs, breadcrumbs) | yes | `isIdentityAxisKey` and the SDK's query-param list matched neither key |
| `audit_log` access rows | no | `AccessLogAuditListener` stores no URI and no query |
| `keyset_search` / `invalid_cursor` lines | no | cause, route and correlation id only |

Second defect, inherited: `MAX_ENCODED_LENGTH = 512` applied on decode only. Measured: a 255-character email
mints a 547-character token the same codec refuses.

Third, found on the way: `api/.env.test` declared `APP_SECRET="$ecretf0rt3st"`, which dotenv interpolates as a
variable and resolves to the empty string, so every test ran the HMAC under an empty key.

## Decisions (director under the owner's delegation; ADR `docs/adr/keyset-pagination.md` → Cursor confidentiality)

- **Seal the body**: `base64url(nonce ‖ XChaCha20-Poly1305-IETF(json))`, random 192-bit nonce, no separate
  signature, `v: 2`. Discarded: server-side cursor state; carrying the id only and re-reading the sort value;
  redaction of the sinks alone; deterministic encryption; the envelope/DEK keystore.
- **Key**: HKDF-SHA256 of `kernel.secret` under `erpify.keyset-cursor.v2.xchacha20poly1305`; an empty secret is
  refused. No derivation helper existed in the tree (every other use is a raw HMAC under `kernel.secret`), and
  one caller does not earn one. Discarded: a secret of its own in the environment.
- **Padding**: the JSON is padded with trailing spaces to 64-byte blocks, so a token's length names a bucket.
- **Cap**: 2560 characters, on decode and on encode (`LengthException`), sized from a 255-character column at
  JSON's worst expansion (2358 measured).
- **Redaction stays as a second layer**: `CURSOR_KEYS = ['after', 'before']`, matched whole, both deployables,
  parity-gated.
- **Test secret**: single-quoted in `api/.env.test`, so the test environment has the secret the file spells.

## Acceptance criteria and tests

| AC | Test |
|---|---|
| 1. No boundary value is recoverable from a token without the key | `CursorCodecTest::itKeepsThePositionOutOfTheToken`; `KeysetCursorConfidentialityGateTest::noSortableFieldSurvivesInACursor` (six repositories, every sortable field, both directions); `UserSearchCursorFunctionalTest::testTheNextLinkOfAPageSortedByEmailCarriesNeitherTheBoundaryAddressNorItsRow` (over HTTP) |
| 2. Every value type the extractors produce round-trips exactly | `CursorCodecTest::itRoundTripsEveryBoundaryValueTypeExactly` (16 cases) |
| 3. Any tampering, truncation, foreign secret, retired format, wrong version, wrong fingerprint or wrong direction is refused as `InvalidCursor` with an empty context | `CursorCodecRejectionTest`: `itRejectsATokenWithAnySingleBitFlipped`, `itRejectsEveryTruncationOfAToken`, `itRejectsATokenSealedUnderAnotherSecret`, `itNeverReadsATokenOfTheSignedPlaintextFormat`, `itRejectsACursorWithAnUnknownVersion`, `itRejectsACursorWhoseFingerprintDoesNotMatch`, `itRejectsACursorWhoseDirectionBindingDoesNotMatch`, `itRejectsAnEmptyToken`, and the three ordering tests |
| 4. The wire bytes are pinned | `itOpensTheKnownGoldenVector` |
| 5. A minted cursor is always accepted; one too large is refused at mint | `itAcceptsBackTheWidestCursorItMints` (four 255-character shapes), `itRefusesToMintACursorItWouldNotAcceptBack`, `itRejectsAnOverLengthCursorBeforeAnyCryptographicWork`; over HTTP with a 255-character email in the users test above |
| 6. Token length does not track the sort value's | `itMintsTokensOfOneLengthForPositionsOfNearbySizes` |
| 7. Only the pinned classes hold the codec | `KeysetCursorConfidentialityGateTest::theCodecHasExactlyTheHoldersNamedHere` |
| 8. `after`/`before` are redacted in both deployables and the two lists agree | `RequestUriRedactionTest` (three redacted rows, one untouched), `RedactionVocabularyParityTest::theCursorKeysAreTheSameOnBothDeployables`, `pwa/tests/context/shared/observability/domain/redaction.test.ts` |
| 9. Every keyset consumer still walks page 1 → next → page 2 → prev | the existing functional suites of the six repositories and their routes, unchanged in what they assert |

Falsification: with `CursorCodec.php` restored from `origin/main`, `KeysetCursorConfidentialityGateTest` reds all
six repositories ("exposes a boundary value to any reader of the URL").

## Verification

Recorded in the pull request body (#1418) with exit codes.

## Where the review layers ran

Pending — Blind Hunter, Edge Case Hunter and Acceptance Auditor have not run on this change.
