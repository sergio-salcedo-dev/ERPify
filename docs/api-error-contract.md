# API Error Contract — RFC 9457 Problem Details

> Authoritative one-pager for the uniform error contract every non-2xx response inside the `^/api` boundary (`ApiRequestMatcher`, evaluated over the decoded path as the router dispatches) is expected to honour. Single mapping site: [`api/src/Shared/ErrorContract/Infrastructure/Http/ProblemDetailsFactory.php`](../api/src/Shared/ErrorContract/Infrastructure/Http/ProblemDetailsFactory.php). Single listener: [`api/src/Shared/ErrorContract/Infrastructure/Http/EventListener/ExceptionResponder.php`](../api/src/Shared/ErrorContract/Infrastructure/Http/EventListener/ExceptionResponder.php).

## Body shape

The wire body is a JSON object owned by [`ProblemDetails`](../api/src/Shared/ErrorContract/Application/ProblemDetails.php) (`toArray()`). Deterministic key order is `type, title, status, detail?, instance, correlation-id, <extensions>`:

```json
{
  "type": "bank-not-found",
  "title": "Bank not found.",
  "status": 404,
  "detail": null,
  "instance": "01926e83-7b5a-7d40-9c8f-2f9b5d3e1a2c",
  "correlation-id": "01926e83-7b5a-7d40-9c8f-2f9b5d3e1a2c",
  "violations": [],
  "debug": { "exception_class": "...", "message": "..." }
}
```

| Field            | Required | Source                                                                          |
|------------------|----------|---------------------------------------------------------------------------------|
| `type`           | yes      | Opaque category identifier (e.g. `not-found`, `validation-failed`)              |
| `title`          | yes      | Short human-readable summary, in the language asked for (see *Localisation*)     |
| `status`         | yes      | Equals the HTTP status line                                                     |
| `detail`         | no       | Optional human-readable detail                                                  |
| `instance`       | yes      | Per-error UUIDv7, minted by `ExceptionResponder`                                |
| `correlation-id` | yes      | Per-request UUIDv7, minted by `CorrelationIdListener` (never caller-supplied)   |
| `<extensions>`   | varies   | Type-specific (e.g. `violations` for `validation-failed`, `debug` outside prod) |

`detail` is the only optional core field — when `null`, it is OMITTED from the wire body (see `ProblemDetails::toArray()`). `extensions` carries per-type members appended after the core fields. Reserved keys (`type, title, status, detail, instance, correlation-id, violations, debug`) are stripped from `DomainException::context()` before serialization so domain code cannot accidentally clobber wire fields.

## Media type and caching headers

- `Content-Type: application/problem+json` (RFC 9457 §3 — no `charset` parameter; the media type mandates UTF-8).
- `Cache-Control: no-store` (NFR — error responses MUST NOT be cached by proxies / CDNs).
- `Content-Language: en|es` — the language the title is actually written in, and `Vary: Accept-Language`, on the English answer too (see *Localisation*).
- `X-Correlation-Id: <uuidv7>` — per-request UUIDv7, mirrors body `correlation-id`. Written on **every** main response (not just errors) by `CorrelationIdListener::onResponse` (`kernel.response`, priority `-1024`), and it overwrites any pre-existing value, so an inbound header is never reflected back.
- `RateLimit-Limit`, `RateLimit-Remaining`, `RateLimit-Reset` (IETF `draft-ietf-httpapi-ratelimit-headers`) and the legacy de-facto `X-RateLimit-*` aliases — written on **every** main response inside the `^/api` boundary (`ApiRequestMatcher`, over the decoded path — so `/api`, `/apiX` and `/%61pi/…` too) by `RateLimitListener::onResponse` (`kernel.response`, priority `-128`). `Retry-After` is ALSO written on the rejected (429) path (RFC 9110 §10.2.3). Values are derived from the per-request snapshot stamped on `kernel.request` and use delta-seconds (not epoch).

Encoding: `\json_encode($problemDetails->toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)`. Symfony `Response` (not `JsonResponse`) is used so `Content-Type` and the encoding pipeline stay under `ProblemDetailsResponder` control.

## Localisation

`title` and every `violations[].message` are worded in the language `Accept-Language` asks for, English or Spanish. This is everything localisation may change:

| Changes with the language | Never changes |
|---|---|
| `title`, `violations[].message`, and the `Content-Language` header | `type`, `status`, `instance`, `correlation-id`, every other extension member (`violations[].field`, `violations[].code` and `debug` included), how many violations there are and their order, key order, `Vary`, the per-error log line, `exception_category`, the Sentry event, audit rows |

- **One answer, one language.** `Content-Language` is true of the title and of every violation message. When any of them cannot be worded in Spanish, the whole problem is answered in English, `Content-Language: en` says so, and one `warning` names the `type` and the language, never the sentence. That is how a reader learns that a message is English: no violation is marked on its own.
- **Route on `type`, never on `title`.** The English title is unchanged, so a client that asks for no language reads the title the code states. A violation message can differ from the constraint's own default in one respect: with the translator on, Symfony's English catalogue rewords some of them (`This is not a valid UUID.` becomes `This value is not a valid UUID.`). Route on `violations[].field` and `violations[].code`.
- **No usable preference is answered in English, whatever language the installation defaults to** (`APP_DEFAULT_LOCALE` decides a person's first page and the language of a mail, never a response): no header, an empty one, `*`, only unsupported languages, a refused language (`es;q=0`), a header over 1 KiB, or something that is not a language list. A client that sends no preference is a machine until it says otherwise.
- **One Spanish title per `type`, with nothing about the occurrence in it.** `api/translations/problems+intl-icu.es.yaml` is keyed by `type`, a vocabulary the code owns, and takes no argument, so no value from a request can become a message id or part of an ICU pattern. The cost: where the English title names a count or an identifier, or tells apart two causes of one type, the Spanish one does not. Counts and identifiers are in the extension members.
- **Uniform answers stay uniform.** Failures that share a type share the Spanish title, so a refusal that must not reveal its cause does not reveal it in Spanish either.
- **A missing or unreadable title is answered in English**, with `Content-Language: en` and one `warning` naming the type and the language, which is the one record that exists in only one language. A log that cannot be written costs that warning and not the answer. It never shows the key and never turns a 4xx into a 500. The last-resort body is always English, and states `Content-Language` and `Vary` like any other.
- **A non-null `detail` keeps the whole problem in English.** No producer mints one; a body in two languages would have no truthful `Content-Language`.
- **The 16 KiB body cap is measured on the English body**, before anything is worded, so truncation is the same in both languages and a Spanish body may exceed the cap by the difference between the two wordings, violation messages included.
- **A violation is worded from the constraint's own sentence, not from the rendered one.** The key is the message template (`The name must not exceed {{ limit }} characters.`), looked up in the `validators` catalogue: the validator ships its Spanish, and `api/translations/validators.es.yaml` adds the application's sentences and rewords the vendor's that read badly. A sentence a framework or a library wrote at runtime can only miss the catalogue, which answers the problem in English.
- **A translation cannot say more than its English.** Only the parameters the English template names are kept, so an entry that asked for `{{ value }}` would print the placeholder and not the refused value; `ConstraintMessageValueGateTest` refuses such an entry before that.

The wording step is [`ProblemLocaliser`](../api/src/Shared/ErrorContract/Application/ProblemLocaliser.php), called by `ProblemDetailsResponder` after the log line is written. The translator's own locale stays `en` in requests, commands and the worker: a caller names the language on each lookup and nothing sets an ambient one. Decision record: [`adr/i18n.md`](adr/i18n.md) (D9).

Gate: `make php.lint.translation-coverage`, two sweeps. The first reads every `type` a `DomainException` or `ProblemDetailsFactory` mints and reds on a type with no Spanish title, a title nothing mints, an empty one, one equal to its key and one taking an argument. A `type:` it cannot read (a concatenation, a `match`, a ternary, an overridden `type()`, a variable other than the ones the factory is known to pass on) is refused, not skipped. The second reads every sentence a violation is written from (the constraints declared under `api/src` on a class, a property or a method, those built with `new` in a body or inside an attribute, their defaults, `buildViolation()`, `addViolation()`, the template of a `ConstraintViolation` built by hand, the refusal a denormalizer of ours raises, and the argument resolver's own) and reds on one with no Spanish of ours or the validator's, an entry of ours that nothing says, an empty one, and one whose placeholders or whose singular and plural differ from the English. A message it cannot read is refused too. A green says nothing about the quality of a translation, nor about whether one sentence is true of every failure that shares the type, and the second sweep does not see a sentence a vendor class builds by hand, a violation or constraint class imported under another name or instantiated from a variable, arguments unpacked into a constraint, or a constraint configured outside PHP. It also holds the PWA to the same Spanish wherever its English catalogue says one of these sentences word for word.

## Marker interface → HTTP status table

The mapping is the constant `ProblemDetailsFactory::MARKER_STATUS_MAP` (see [`api/src/Shared/ErrorContract/Infrastructure/Http/ProblemDetailsFactory.php`](../api/src/Shared/ErrorContract/Infrastructure/Http/ProblemDetailsFactory.php)). The default `type` per marker is `MARKER_DEFAULT_TYPE_MAP`. **Do not duplicate the values here — this table is a navigation aid; the source is the constant** (NFR25).

| Marker (`api/src/Shared/ErrorContract/Domain/Exception/`) | HTTP status | Default `type`            |
|---------------------------------------------|-------------|---------------------------|
| `NotFound`                                  | 404         | `not-found`               |
| `Conflict`                                  | 409         | `conflict`                |
| `Forbidden`                                 | 403         | `forbidden`               |
| `Unauthenticated`                           | 401         | `unauthenticated`         |
| `InvariantViolation`                        | 422         | `invariant-violation`     |
| `InvalidInput`                              | 400         | `invalid-input`           |
| `RateLimited`                               | 429         | `rate-limited`            |
| `InvalidSearchCriteria`                     | 422         | `invalid-search-criteria` |
| `ServiceUnavailable`                        | 503         | `service-unavailable`     |
| `Gone`                                      | 410         | `gone`                    |
| `LengthRequired`                            | 411         | `length-required`         |
| `ContentTooLarge`                           | 413         | `content-too-large`       |
| `UnsupportedMediaType`                      | 415         | `unsupported-media-type`  |
| Plain `DomainException` (no marker)         | 500         | `domain-error`            |

`InvalidSearchCriteria` covers semantically invalid search criteria — invalid filters (unknown/un-filterable field, operator not allowed for the field, value not matching the field's required format or being blank), an un-sortable order field, and out-of-range pagination. Its concrete exceptions live under `api/src/Shared/Search/Domain/Exception/` (`UnknownSearchField` → `unknown-search-field`, `UnsupportedSearchOperator` → `unsupported-search-operator`, `InvalidSearchValue` → `invalid-search-value`, `UnknownSortField` → `unknown-sort-field`, `InvalidPagination` → `invalid-pagination`, `InvalidCursor` → `invalid-cursor`), plus one of a single endpoint: [`Backoffice/Audit/Domain/Exception/AuditExportTooLarge`](../api/src/Backoffice/Audit/Domain/Exception/AuditExportTooLarge.php) → `audit-export-too-large`, when a search matches more entries than one audit export may hold; its `context` is `{maxRows}`. `unknown-search-field`, `unsupported-search-operator` and the format checks of `invalid-search-value` are thrown by the shared filter applier; `unknown-sort-field` is thrown by the shared search repository when `sort` falls outside the repository's `sortFieldMap()` allow-list (before any SQL runs, so the field is never interpolated into DQL) — its `context` carries only `{field}`, never interpolated into the title. `invalid-search-value` fires for any value the field's mapping cannot accept: a malformed UUID against a UUID column (`requiresUuidValues`) or a malformed / lax datetime against a timestamp column (`requiresDateTimeValues`) — each would otherwise reach Postgres as a 22xxx error turned 500 — and is also raised by the domain `Filter` constructor for a blank value (empty after a Unicode-aware trim), so that invariant holds for every adapter (HTTP, CLI, message handlers), and by the filter applier for a non-blank value its field's normalizer folds to blank (a lone Hangul jamo or Indic virama under the ICU rule). Its `context` carries only `{field, position}`, never the offending value. Accepted datetime bounds are byte-canonical ISO-8601 carrying a real-world UTC offset — `Z` or `+00:00` — at exactly second, millisecond (3-digit, the JS `Date.prototype.toISOString()` form) or microsecond (6-digit) precision; any other fractional width or non-canonical digit form (e.g. `2026-6-01T…`) is an `invalid-search-value`, never coerced to the nearest instant (the applier's round-trip gate, `FilterApplier::isCanonicalUnder`). `invalid-pagination` is raised by the `SearchCriteria` constructor when `limit` falls outside its `[1, MAX_LIMIT]` range (cursor-only navigation has no page number since PR3, so there is no `page`/`MAX_PAGE` check) — likewise an all-adapter invariant, with the HTTP boundary DTO (`SearchQuery`) rejecting the same value earlier as a 422 `validation-failed`. Its `context` carries only `{limit, max}` — a bare integer, never client-identifying input. `invalid-cursor` is raised by the keyset engine when a pagination cursor fails validation by any of its four causes — signature, version, payload, fingerprint, in that DAG order. The wire response is deliberately INDISTINGUISHABLE across causes (identical `type`, identical title, empty `context`); only the cause travels — in the structured log line, never the raw cursor (NFR1). A cursor whose payload `dir` contradicts the wire `after`/`before` parameter is the same 422 `invalid-cursor` (integrity binding, AR21), never a silent navigation fallback. The whole family maps to **422** (not 400): the criteria are *well-formed but semantically invalid* query input, so they join the wire DTO `validation-failed` (also 422) under the pragmatic industry convention (Rails, Laravel, GitHub) that 422 covers any well-formed-but-unprocessable input, body or query. 400 is reserved for a malformed request *target* — a path id that is not a well-formed UUID (`InvalidInput` → `invalid-uuid`); the specific search marker travels only on `DomainException` instances and never collides with it.

`ServiceUnavailable` is the sole **5xx** marker and the sole marker that does **not** extend `ClientError`: it maps to **503** for an operational fault where the request cannot be decided because a dependency is unreachable, so it must reach Sentry rather than be suppressed as an expected client outcome. `MarkerStatusMapContractTest::testMarkerIsClientErrorIffStatusIs4xx` pins the `ClientError ⇔ 4xx` equivalence, so a future 5xx marker cannot silently extend `ClientError`. Its concrete exceptions are two, both converting a DBAL failure at the adapter that owns it:

- [`Iam/Session/Domain/Exception/SessionStoreUnavailable`](../api/src/Iam/Session/Domain/Exception/SessionStoreUnavailable.php) — raised by the session repository on a connection failure so the Session Admission Gate fails closed (a store outage is a 503, never a raw 500 nor a silent pass-through).
- [`Backoffice/Audit/Domain/Exception/AuditExportTooSlow`](../api/src/Backoffice/Audit/Domain/Exception/AuditExportTooSlow.php) — `type` **`audit-export-too-slow`**, no `context`. Measuring an audit export took longer than 60 s, so nothing was recorded or sent. It has a type of its own because a person can act on it: narrow the dates.
- [`Shared/Persistence/Domain/Exception/TransientTransactionFailure`](../api/src/Shared/Persistence/Domain/Exception/TransientTransactionFailure.php) — `type` **`transient-transaction-failure`**, overriding the marker default. Raised by [`DoctrineTransactionManager`](../api/src/Shared/Persistence/Infrastructure/DoctrineTransactionManager.php) when the transaction it wraps throws DBAL's `RetryableException` (on PostgreSQL: `40P01` deadlock detected, `40001` serialization failure — both arrive as `DeadlockException`). Untranslated these were a bare 500 `unhandled-exception`, telling a client the server is broken when the identical request retried is expected to succeed. **503 and not 409**: there is no conflicting state for the caller to reconcile, only a lock order two transactions took in opposite directions. The driver exception is kept as `previous`, so the SQLSTATE reaches the `dev`/`test` debug chain and Sentry (which receives this class because `ServiceUnavailable` is the one marker that is not a `ClientError`) — but **not the per-error log line**, which is built from the thrown exception's own class and message and walks no `previous` chain. In prod an operator reading stderr sees `transient-transaction-failure` and cannot separate `40P01` from `40001`; widening the log line to the chain would put the failing statement in it, and the two states share one response and one remedy. **Scope:** the sanctioned transaction seam only — a caller that still holds the EntityManager and calls `wrapInTransaction` itself is not covered, which is the grandfathered debt that seam exists to absorb.
  **What this status does NOT certify:** that the HTTP operation is safe to replay. What was retryable is the *transaction*; a use case that commits one transaction, performs an external effect, and then deadlocks in a second would repeat that effect on a retry. 503 is the honest answer for "the database refused this, try again" and is strictly better than the bare 500 it replaces, but it is not an idempotency guarantee, and no client should read it as one. If a non-idempotent multi-transaction use case ever surfaces this, the fix is at that use case — an idempotency key or a single transaction boundary — not a different status.

  **A degraded health probe is deliberately NOT this marker.** `GET /api/v1/backoffice/health/database` answers `200` with `data.status: error` when its `SELECT 1` fails, because the two are different axes: the status code says the application could admit and decide the request, `data.status` says what the dependency check found. Routing that through `ServiceUnavailable` would replace the success envelope with `application/problem+json` — costing the PWA the `service`/`datetime` it renders, since `FetchHttpClient` throws on `!res.ok` before parsing a body — and, because this marker is the one that is not a `ClientError`, would emit a Sentry event per probe for the whole duration of an outage. The genuine "cannot decide this request" case is already covered on the correct axis: with Postgres unreachable, `SessionAdmissionGate` lets `SessionStoreUnavailable` propagate before any controller runs, so the probe answers `503` without the health module owning a single line of it.
  **What makes the retry advice honest.** `wrapInTransaction` closes the EntityManager on any failure and nothing else reopens it (`DoctrineConnectionResetListener` is `dev`/`test` only), so under worker mode the kernel carries a closed manager into the next request and the invited retry would answer 500 `EntityManagerClosed` — reads survive a closed manager, the first `flush` does not. The adapter therefore resets the manager in a `finally`, keyed on state (`!isOpen()` **and** no transaction still running) and never on the exception type: units of work nest, and a reset while an outer transaction is open would swap the manager out from under work the caller is still inside.


`Conflict` carries four exceptions raised by infrastructure rather than by a use case — counted from the tree, because the number here was wrong before it was ever incremented: [`Shared/Persistence/Domain/Exception/ReferentialIntegrityViolation`](../api/src/Shared/Persistence/Domain/Exception/ReferentialIntegrityViolation.php) — `type` **`referential-integrity-violation`** → **409**, raised by [`DoctrineTransactionManager`](../api/src/Shared/Persistence/Infrastructure/DoctrineTransactionManager.php) when a foreign key is rejected at flush. **409 and not the 503 its sibling translation gets**: a deadlock resolves itself on retry, this does not — the request cannot succeed until the referencing rows are gone. It is deliberately generic; a use case that can name the dependents catches it and answers better (bank deletion → 409 `bank-in-use` with its account count, keeping this one as `previous`). What it exists for is every *other* path, which without it leaves a bare 500.

The second is [`Shared/Persistence/Domain/Exception/ConcurrentUniqueWrite`](../api/src/Shared/Persistence/Domain/Exception/ConcurrentUniqueWrite.php) — `type` **`concurrent-unique-write`** → **409**, raised by the Doctrine ports when a unique index refuses a write. `#[UniqueEntity]` is a SELECT and the write is an INSERT, and nothing makes the pair atomic, so a competing request can commit the same value in between. **409 and not the 422 the check would have produced**, deliberately: naming the field means asking the database which value collided, and a failed commit has already closed the EntityManager (`UnitOfWork::commit()` calls `close()` in its `finally`), so the `UniqueEntity` re-check cannot run. The 409 states what the server knows; a retry gets the precise 422, because by then the competing row is committed and the SELECT sees it. It carries a `resource` extension (`bank` / `bank-account` / `identity-user` / `image`) so an operator can tell which port refused — the sole payload distinguishing the four, which is why `RepositoryUniqueViolationTest` asserts it per port and a port added without a case there can ship the wrong one green.

The driver's own message is **not** carried as `previous`, and that is the one place this type diverges from its two siblings above, which keep it on purpose so the SQLSTATE reaches the dev/test `debug` chain. The reason is the value: `DETAIL: Key (iban)=(…) already exists.` names it, and `bank_account.iban` is `#[PersonalData]`. Once translated the exception is a `Conflict`, an expected outcome Sentry's filter drops on an HTTP request, and the log line never walks the chain — the exposure would be the dev/test `debug` block alone. The cost is real and is paid knowingly: when a **bank** loses the race, nothing records whether `short_name` or `name_normalized` fired.

The remaining two are [`Organization/Membership/.../UserAlreadyMember`](../api/src/Organization/Membership/Domain/Exception/UserAlreadyMember.php) — `type` **`user-already-member`** — and [`Iam/Identity/.../RecoverySecretAlreadyExists`](../api/src/Iam/Identity/Domain/Exception/RecoverySecretAlreadyExists.php) — `type` **`recovery-secret-already-exists`**, raised by `DoctrineRecoverySecretRepository::save()` — each the same unique-index translation with a *specific* answer its module can give. Six ports, three spellings for one database event, and nothing enumerates them. When `identity_user.email` became a port it reused `concurrent-unique-write` rather than inventing another spelling, so the drift this paragraph predicted was one port later than feared, not avoided: nothing would have stopped it going the other way. The `event_store` is not a seventh port: its stream `UNIQUE` is inert (it spans `tenant_id`, always `NULL`, under PostgreSQL's `NULLS DISTINCT`) and `aggregate_version` is informative, so the writer translates nothing. A violation there — reachable only once `tenant_id` is written non-null — aborts the write transaction and the client gets a **500**, not a retryable 409 the schema does not back.

**Two consequences worth stating rather than discovering.** `Conflict extends ClientError`, so this is Sentry-suppressed and logs at `warning` — correct for a delete racing an insert, and a deliberate trade for a foreign key broken by a schema fault, which now stops paging anyone. And the seam is shared: every caller of `TransactionManager::transactional()` inherits this answer, GDPR erasure paths included, not only the use cases migrated with it.

**Why no gate fires, and it is not the reason it looks like.** `ErrorContractGateTest` scans `api/src/Shared/ErrorContract/Domain/Exception/` only, so an exception declared anywhere else is invisible to it whether or not it introduces a marker — the same blind spot `TransientTransactionFailure` already sits in. This paragraph is the control (NFR26), not a formality alongside one.

The Session Admission Gate, and the read of the caller's membership right after it, have two deliberately distinct outcomes for an authenticated `/api` request whose registry session is not admissible: a **missing, revoked or time-expired** session, or one of somebody who is no longer an active member of its organization, throws [`SessionNoLongerActive`](../api/src/Iam/Session/Domain/Exception/SessionNoLongerActive.php) — the existing `Unauthenticated` marker with `type()` overridden to **`session-expired`** → **401** "re-login" (reusing `Unauthenticated`, not a Symfony `AuthenticationException`, lets the PWA route to sign-in preserving `?next=`; it also implements `RoutineOutcome`, so unlike every other domain 401 it is kept out of Sentry — see **Client-error suppression in Sentry**); a **store it cannot reach** surfaces as the `ServiceUnavailable` 503 above, which the PWA sends to `/maintenance` rather than to sign-in (a 502, 503 or 504 from `/me` of any `type` — a gateway's bare one included — since the sign-in form would be refused by the same outage; a client-minted `network-error`/`request-timeout` carries status 0 and keeps the sign-in path). Confusing the two (a 5xx operational fault vs a 4xx identity error) is the exact failure the fail-closed design forbids.

Marker resolution honours implements-clause order, intersected with the canonical marker list (`ProblemDetailsFactory::firstMatchingMarker()`). Subclasses may override `DomainException::type()` to return a more specific opaque identifier. A concrete exception implementing two or more markers must declare an explicit `TYPE` constant / `type()` override — enforced by a CI gate test (`MarkerStatusMapContractTest`) — so its resolution never silently depends on implements-clause order. Markers are framework-free — no HTTP / ORM / transport imports allowed inside `Shared/ErrorContract/Domain/Exception/`.

> **Adding a marker interface or changing its mapping requires updating this page.** `ErrorContractGateTest` enforces the first half: every `.php` at any depth under `api/src/Shared/ErrorContract/Domain/Exception/` must be cited on this page as a backticked token (`` `Forbidden` ``), checked against the directory's current contents — so a marker this page never names fails the gate in any checkout, on any branch. A citation anywhere in the prose satisfies it — the gate reads presence, not placement — but a name appearing only inside a fenced code sample does not count. On top of that, the table above must hold exactly one row per marker in `MARKER_STATUS_MAP`: a marker with no row fails, and so does a row left behind by a marker that no longer exists. Only the **status value** in a row escapes machine checking — the constant is the source, the table a navigation aid — so changing a mapping stays manual discipline.

### Symfony framework exception bridge

| Symfony exception                                        | HTTP status            | `type`                                                                    |
|----------------------------------------------------------|------------------------|---------------------------------------------------------------------------|
| `Validator\Exception\ValidationFailedException` *        | 422                    | `validation-failed` (+ `violations[]`)                                    |
| `Security\Core\Exception\AccessDeniedException`          | 403                    | `forbidden`                                                               |
| `Security\Core\Exception\AuthenticationException`        | 401                    | `unauthenticated`                                                         |
| `Security\Http\Exception\InvalidCsrfTokenException`      | 403                    | `forbidden` — a refused `#[IsCsrfTokenValid]`, never 401                  |
| `HttpKernel\Exception\UnsupportedMediaTypeHttpException` | 415                    | `unsupported-media-type`                                                  |
| `HttpKernel\Exception\HttpExceptionInterface`            | from `getStatusCode()` | `HTTP_STATUS_TYPE_MAP` — the marker default per status, else `http-error` |
| Anything else (`\Throwable`)                             | 500                    | `unhandled-exception`                                                     |

\* The factory walks `getPrevious()` so wrapped `ValidationFailedException` (e.g. inside Symfony's `RequestPayloadValueResolver` 422 wrapper used by `#[MapRequestPayload]` / `#[MapQueryString]`) is unwrapped and re-emitted as a **422** carrying the structured `violations[]` extension in place of Symfony's generic, unstructured 422 body. `violations[]` shape: `[{field, message, code}, ...]`.

**415 has two sources and two wire types: the `UnsupportedMediaType` marker (the image format refusal, `image-unsupported-type`, see "Image writes") and Symfony's argument resolver (`unsupported-media-type`), which no domain code raises.** The resolver source rejects a body whose format the endpoint does not accept, so a form-encoded or multipart request against a route mapping a `#[StrictRequestPayload]` is answered before any handler runs. The format list is the attribute's own default rather than a declaration repeated at each site — `StrictRequestPayloadGateTest` refuses the bare `#[MapRequestPayload]` anywhere in `api/src`, so the subclass is the only spelling and every payload it maps is JSON-only by construction. **Not every write endpoint produces a 415**, and reading it that way is the error worth naming: an endpoint that maps no payload has no resolver to refuse it, so `POST /login` answers a non-JSON body with a **400** from `json_login`, and the three POST routes that take no body at all (`users/{id}/unlock`, `sessions/revoke-current`, `sessions/revoke-others`) answer whatever their own handling decides. Under the generic `http-error` bucket that refusal is indistinguishable on the wire from any other unmapped status, so a client routing on `type` alone cannot tell "resend this as JSON" from a failure it can do nothing about. The map entry is pinned by `ProblemDetailsFactoryTest::testHttpStatusTypeMapHasExactlyTheCanonicalTwelveEntries` and by the concrete producer in `testUnsupportedMediaTypeHttpExceptionCarriesItsOwnTypeRatherThanTheGenericBucket`; every status in the map is marker-backed, and the marker mirror asserts that, so a status added without a marker fails rather than satisfying a subset check in silence.

#### `message` selection for denormalization violations

A denormalization failure reaches the validator as a violation the argument resolver renders from the error's expected types. When there are none — a query parameter naming a backed-enum case that does not exist has the right type, just not an admissible value — the template degrades to `This value was of an unexpected type.` and the actionable sentence is carried separately in the violation's `hint` parameter. `message` is then taken from `hint`, so the wire says `The data must be one of the following values: "detailed", "light"`.

The substitution is deliberately narrow: **`hint` is preferred only over that one uninformative template, never as a general override.** It is not a wire-safe channel — the same denormalizer marks as user-presentable a sibling message naming the target class, and emitting it would place an internal FQCN in a public error body. Wherever the resolver had expected types it also had something to say, so the rendered message already wins.

Narrowing by template is necessary but not sufficient, because the set of producers is open: any denormalizer, vendor or ours, may throw with no expected types and a user-presentable message, and its sentence would reach the wire unread. So a `hint` containing a **backslash** — the marker of a namespaced identifier, which no sentence authored for a caller carries — is dropped in favour of the template. All three branches are pinned end-to-end by `api/features/shared/error_contract/validation_violations.feature`, which also asserts the body carries no `Erpify` namespace token.

**In Spanish, a `hint` is worded when the catalogue has it.** The sentence a backed enum raises has one fixed opening followed by the values, so it is looked up as `The data must be one of the following values: {{ choices }}` and the values, which are wire tokens, are copied as they are. Any other `hint` is looked up by its own words: ours are in the catalogue (`TransportOnlyUploadedFileDenormalizer`, a file described in a body), and the gate reads each `createForUnexpectedDataType()` of `api/src`. The producers are an open set, so one whose sentence the catalogue does not hold, or whose sentence carries a value, sends the whole problem back to English. Answering it with the Spanish of the uninformative template was discarded, because it would drop the one sentence that says what to send. The backslash rule is applied before any of this, in both languages; pinned by `api/features/shared/error_contract/localised_violations.feature`.

**422** is the contract for any *well-formed but semantically invalid* input (RFC 9110 §15.5.21) — request body, query-string DTOs (`validation-failed`), and the `invalid-search-criteria` family alike — distinct from **400 `invalid-input`** for a malformed *request target*. Route ids are guarded by [`Uuid::ensure()`](../api/src/Shared/Uuid/Domain/Uuid.php), which throws [`InvalidUuidException`](../api/src/Shared/Uuid/Domain/InvalidUuidException.php) (`InvalidInput` → 400 `invalid-uuid`) *before* any repository lookup; a well-formed id with no row is 404. So `GET /banks/{id}`: malformed id → **400 `invalid-uuid`**, absent → **404**, body/DTO validation → **422 `validation-failed`**. See ADR [`adr/filters-search-criteria.md`](./adr/filters-search-criteria.md).

### Login admission errors (identity lifecycle)

The login handshake runs `credentials → identity → admission → session`, so "authenticated" never leaks as "admitted" — and admission is weighed **before** the password is verified, so a refusal never confirms a guess. The [`UserChecker`](../api/src/Iam/Identity/Infrastructure/Security/UserChecker.php) and [`LockedIdentityLoginRefusalListener`](../api/src/Iam/Identity/Infrastructure/Security/LockedIdentityLoginRefusalListener.php), with its sibling for a suspended member, raise the refusal, [`ProblemDetailsAuthenticationFailureHandler`](../api/src/Iam/Identity/Infrastructure/Security/ProblemDetailsAuthenticationFailureHandler.php) records the attempt and returns so `LoginFailureEvent` — and the `login_throttling` budget it spends — is dispatched, and [`UniformLoginFailureListener`](../api/src/Iam/Identity/Infrastructure/Security/UniformLoginFailureListener.php), the event's last listener, answers every one with the same neutral 401 through `kernel.exception`:

| Identity state              | Moment   | Wire result                    | Why                                                                                                                                                                                                                                                                                                             |
|-----------------------------|----------|--------------------------------|-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `INVITED` (no credential)   | pre-auth | **401 `unauthenticated`**      | Indistinguishable from an unknown email or a wrong password. `checkPreAuth` throws a plain `AccountStatusException`, which `expose_security_errors: None` re-wraps into a `BadCredentialsException` before the handler runs, collapsing it into the single neutral 401. The password is never verified.            |
| Suspended in their organization | pre-auth | **401 `unauthenticated`** | The suspension is the membership's and the identity stays `ACTIVE`, so `checkPreAuth` admits it. [`SuspendedMemberLoginRefusalListener`](../api/src/Iam/Identity/Infrastructure/Security/SuspendedMemberLoginRefusalListener.php) reads the person's memberships on `CheckPassportEvent`, at the lockout's priority, and refuses when no organization lets them work: before the password is verified, paying the timing floor, for the reason `DEACTIVATED` is. It acts only on unresolved `PasswordCredentials`, so a recovery-secret redemption still answers the specific `account-suspended`. The identity is `ACTIVE`, so each attempt counts towards its lockout, the right password like a wrong one. Memberships that cannot be read are **503 `service-unavailable`**. |
| `DEACTIVATED`               | pre-auth | **401 `unauthenticated`**      | Refused BEFORE the password is verified, so the answer is the same whether the password was right or wrong. `checkPreAuth` pays the pre-identity timing floor and throws `DeactivatedAccountException` — a plain `DisabledException`, which the re-wrap collapses into the neutral 401. A post-verification 403 here would be an oracle on the password: nothing counts a failure against a retired account. The specific `account-deactivated` wall is reserved for flows whose presenter proved identity by a second factor (reset, recovery-secret redemption, below). |
| `ACTIVE + locked`           | pre-auth | **401 `unauthenticated`**      | A timestamp gate orthogonal to the status: after `MAX_FAILED_ATTEMPTS` failures the identity is locked for `LOCK_DURATION`. [`LockedIdentityLoginRefusalListener`](../api/src/Iam/Identity/Infrastructure/Security/LockedIdentityLoginRefusalListener.php) refuses it on `CheckPassportEvent` (priority 128) — after the status arms in `checkPreAuth`, before `CheckCredentialsListener` — so the password is never verified, no failure is counted and the window is not extended; it pays the timing floor and throws `LockedAccountException`, a plain `LockedException` the re-wrap collapses. It acts only on unresolved `PasswordCredentials`, so the post-reset/change/redemption device re-login through `Security::login()` is untouched — the redemption signs in before it clears the lock. There is no `account-locked` type. |

Every refusal before the password therefore aborts authentication before a credential is checked, so **no session cookie or resumable token is minted** — the "no session before admission" guarantee is structural, not cleanup — and none is distinguishable from a wrong password. `account-suspended` and `account-deactivated` answer a login only at the session stage below, when the write lands between verification and the mint. ADR: [`identity-invitation-lifecycle.md`](adr/identity-invitation-lifecycle.md) D4, D12. The `invalid-token` type is documented in the next two sections (invitation accept and password recovery — the two surfaces that realize it); the operational 503-family gate and the `session-expired` 401 are documented under the marker table above.

The last stage, **session**, runs after admission, in [`SessionMintingSuccessListener`](../api/src/Iam/Identity/Infrastructure/Security/SessionMintingSuccessListener.php), and grades by cause rather than collapsing every failure into one. Whatever failed, the native session is dropped first, so no cookie and no `iam_session` row outlive a refused minting:

| Minting failure | Wire result | Why |
|-----------------|-------------|-----|
| The store cannot be reached (a raw DBAL failure, the membership read included) | **503 `service-unavailable`** | `SessionStoreUnavailable`, the gate's own outage answer — a retry may succeed. |
| The identity holds no membership, so no organization scopes its session | **500 `session-admission-unresolvable`** | [`SessionAdmissionUnresolvable`](../api/src/Iam/Session/Domain/Exception/SessionAdmissionUnresolvable.php), marker-less. A permanent data gap: answering 503 would invite a retry every attempt meets identically and page for an outage that is not happening; no 4xx fits, since the credential was right and the client can change nothing. |
| The person was suspended in the organization, or the account deactivated, while the login was in flight | **403 `account-suspended`** / **`account-deactivated`** | The mint holds the identity `FOR SHARE` and reads its status there, and the status of its membership ([`DbalSessionSubjectLock`](../api/src/Iam/Identity/Infrastructure/Persistence/Doctrine/DbalSessionSubjectLock.php)); `FOR SHARE` conflicts with every writer's lock, a bare `UPDATE`'s included, so a status write in flight is waited for and the status read is the committed one. The refusal ([`SessionSubjectNotAdmissible`](../api/src/Iam/Session/Domain/Exception/SessionSubjectNotAdmissible.php), carrying its reason) is answered by the minting listener with `AccountSuspended` / `AccountDeactivated`. The firewall answers either with the uniform 401 when the write lands first, so this window is the one login path where a correct password draws a different answer — a race on an administrator's write, accepted as a residual (`PRODUCTION_SECURITY_CHECKLIST.md` §7) rather than an oracle an anonymous caller can drive. Without the hold a suspension's revoke-everything ran before the new row existed and left the suspended identity a live session for its TTL (`LoginRacingASuspensionFunctionalTest`). The refused mint still revokes the session the device's cookie carried, and commits that. Lock order: `identity_user` before any `iam_session` row, the erasure's own order. |
| The identity was erased while the login was in flight | **401 `unauthenticated`**, title `Invalid credentials.` | `SessionSubjectNotAdmissible` as raised: `Unauthenticated` marker, no context, and the very title the firewall gives a wrong password, so the erasure that won the race is indistinguishable from a credential that never matched. |
| Anything else (the session store's own 503, a programming error) | as raised | Propagates untouched rather than being relabelled an outage. |

Neither 500 carries context: the identity they were raised for is a person, and the response's correlation id is what an operator follows. A person of several organizations is signed in to the one they used last, or to the first they joined when there is none to go by; `GET /me` says then `chooseOrganization: true`, which is a state and not an error.

### Invitation accept (opaque single-use token)

The public invitation-accept write (`POST /api/v1/backoffice/invitations/accept`) raises one opaque failure for the token — [`InvalidToken`](../api/src/Iam/Invitation/Domain/Exception/InvalidToken.php) — whenever it is one that cannot be accepted in ANY of the five cases: already-used, revoked, expired, already-accepted, or non-existent.

| Case                                             | Wire result                | Why                                                                                                                                                                                                                                    |
|--------------------------------------------------|----------------------------|--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| Any of {used, revoked, expired, accepted, absent} | **400 `invalid-token`**    | `InvalidToken` is an `InvalidInput` `DomainException` overriding `type()` to `invalid-token` (the `AccountSuspended` marker-plus-`type()` pattern — no new marker interface, so the drift gate does not fire). All five raise the same exception with the same `title`, so the response is byte-identical and the reason is never revealed. |

A live link says who may accept, so what follows is told plainly. The body carries `password`, for somebody with no account, or `currentPassword` and an optional `code`, for somebody who has one:

| Case | Wire result | Why |
|---|---|---|
| A new password for an address that has an account | **409 `invitation-for-existing-account`** | [`InvitationForExistingAccount`](../api/src/Iam/Invitation/Domain/Exception/InvitationForExistingAccount.php), a `Conflict`. The page asks for the account's password instead. Only the holder of the link, which one mailbox received, is told. |
| A wrong `currentPassword`, or one for an address with no account | **403 `invalid-current-password`** | The same answer for both. Each account has a budget for this route alone (**429 `rate-limited`**), apart from the one its owner proves the password with elsewhere. |
| The account has a second factor and the `code` is missing or refused | **403 `invalid-second-factor-code`** | The proof every credential route asks for. |
| The link ran out of attempts (`token_action_per_selector`) | **429 `rate-limited`** with `Retry-After` | Only to whoever holds the whole link. A selector with a wrong secret is answered `invalid-token`, as before the budget ran out. |
| The person belongs to the organization already | **409 `user-already-member`** | [`UserAlreadyMember`](../api/src/Organization/Membership/Domain/Exception/UserAlreadyMember.php). No act of the application leads here: whoever makes a member holds the address, and `identity:membership:grant` refuses an invited one while `organization:administrator:create` ends its invitation. It answers rows written otherwise. Nothing is written, and the page sends the reader to sign in. |
| Both `password` and `currentPassword`, or neither | **422 `validation-failed`** | |

The re-login that follows a successful accept cannot add a failure type to this table, and that is a decision rather than a happy accident. It runs post-commit through [`ReauthenticateDeviceBestEffort`](../api/src/Iam/Identity/Infrastructure/Security/ReauthenticateDeviceBestEffort.php), so an identity deactivated between the commit and the mint is contained: the failure goes to the log at `critical` and the response stays **204**. One suspended in that window is answered **200** with `reason: access-suspended`, as in the reset below. The invitation is already accepted and its single-use token already spent by then, so a 403 would report a failure that did not happen and invite a retry the token can no longer serve. The walled identity meets the same wall on its next request, where the answer can be truthful.

400 (not 401 or 404): a dead token is a malformed request *target*, like a malformed route UUID (`invalid-uuid`) — 401 would conflate with a credentials failure, and 404 would leak whether the invitation exists. The `InvalidInput` marker keeps the status uniform across the five cases, which is the whole opacity requirement ([`identity-invitation-lifecycle.md`](adr/identity-invitation-lifecycle.md) D11). The invited email is never surfaced, and the raw token never appears in a response, log or event. On success the flow answers **204** with the session cookie (mirroring login) — never a body that could echo identity.

### Invitation resend (`POST /api/v1/backoffice/users/{userId}/invitation/resend`)

The console's resend, gated by `users.resendInvitation` and keyed by the id the register shows for the pending invitation, like the revocation (`DELETE …/users/{userId}/invitation`). It re-tokenises that invitation, invalidating the previous link, and emails the new one after the commit. Success is **204** with no body: the accept token is a credential and leaves only in the email.

| Case | Wire result | Why |
|------|-------------|-----|
| Per-invitee budget spent | **429 `rate-limited`** | [`InvitationResendThrottle`](../api/src/Iam/Invitation/Infrastructure/Security/InvitationResendThrottle.php) spends two budgets after the id is validated and before the use case runs: the caller's own share, `invitation_resend_per_actor_invitee` (2 / day per caller and invitee), then `invitation_resend_per_invitee` (5 / day, shared by every administrator). Both are keyed by HMACs of case-folded ids. A refusal by either rotates nothing and mails nothing, a caller over its share spends nothing of the shared budget, and a malformed id spends nothing. Each resend kills the link the invitee holds, so without a ceiling one administrator session could keep it permanently dead. Visible because the caller is an administrator who can already read the register. |
| Malformed `userId` | **400 `invalid-uuid`** | `Uuid::ensure()` in the controller, before the per-invitee budget and any lookup, so a padded or otherwise malformed id spends nothing. |
| No pending invitation is shown by that id | **404 `resendable-invitation-not-found`** | [`ResendableInvitationNotFound`](../api/src/Iam/Invitation/Domain/Exception/ResendableInvitationNotFound.php) (`NotFound`, `context.userId`). One answer for every one of these cases, so the route never confirms who exists; distinct from `invitation-not-found` because the request names a user, not an invitation. |
| Link re-issued and committed, mailer refused the send | **503 `invitation-email-not-sent`** | [`InvitationEmailNotSent`](../api/src/Iam/Invitation/Domain/Exception/InvitationEmailNotSent.php) (`ServiceUnavailable`, no `context`, reaches Sentry). |

The 503 is answered **after a committed write**, and that is the decision rather than an oversight. The best-effort send swallows the mailer fault so the commit stands; the CLI then prints the token for an out-of-band hand-over, which a response body may never carry. Answering 204 instead would tell the operator the invitee holds a working link when the previous one is already dead and the new one never left. The title names the remedy — resend once mail works — and repeating it is safe, since each call re-tokenises the same row. No new marker interface is introduced (`NotFound` and `ServiceUnavailable` are reused), so the drift gate does not fire and this table is the manual NFR26 record.

### Password recovery errors (forgot / reset)

The forgot-password endpoint answers a **uniform 202** whatever the email (unknown or any identity state), so it produces no error type: enumerating accounts through its response is impossible by construction (only an `ACTIVE` identity does any work, and that work is never observable to the anonymous requester). The reset-password endpoint grades exactly like the login walls, one axis at a time:

| Reset outcome                                   | Wire result                    | Why                                                                                                                                                                                                                                                                       |
|-------------------------------------------------|--------------------------------|-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| Dead token (malformed / unknown / expired / used) | **400 `invalid-token`**        | The four death cases collapse to ONE opaque response — [`InvalidResetToken`](../api/src/Iam/Identity/Domain/Exception/InvalidResetToken.php), an `InvalidInput` `DomainException` overriding `type()` to `invalid-token` (the `InvalidUuidException` marker-plus-`type()` pattern). The reason never travels. The same wire type an invitation-acceptance dead link produces, so a dead reset link is indistinguishable from a dead invitation link (opacity across surfaces); a distinct exception class per context keeps the isolation. |
| Valid token, person suspended in their organization | **200** `{"data":{"reason":"access-suspended"}}` — the reset happened, with no session | A password is the person's and a suspension is one organization's, so the credential is replaced and every session retired as for anybody. The sign-in that follows is refused, and the answer says so and why, because the next password sign-in is a uniform 401 that explains nothing. It is no problem document: what was asked for is done. |
| Valid token, identity `DEACTIVATED` **at the wall** | **403 `account-deactivated`**  | Same graduation, reusing `AccountDeactivated` (its specific `account-deactivated` type); no token consumed, no mutation. |
| Identity walled **after** the commit, during the re-login | **204** — the reset happened | The re-login runs post-commit through [`ReauthenticateDeviceBestEffort`](../api/src/Iam/Identity/Infrastructure/Security/ReauthenticateDeviceBestEffort.php). By the time it runs the token is spent, the credential replaced, every session revoked and the notice mailed, so the refusal is contained at `critical` rather than allowed to decide the status: answering 403 here would deny a mutation that fully committed and invite a retry with a link that no longer exists. Identical treatment on the change and accept surfaces — the three flows share one containment rather than three copies free to disagree. |

No new marker interface is introduced (the dead-token case reuses `InvalidInput`, the walls reuse `Forbidden`), so the drift gate does not fire — this table is the manual NFR26 record. A malformed request body (blank/oversized `token`, malformed forgot `email`, or a `password` outside the [password policy](../api/src/Shared/Validation/Infrastructure/PasswordPolicy.php) — 8–128 **code points**, at least one non-whitespace character) is the standard **422 `validation-failed`** at `#[MapRequestPayload]` mapping, orthogonal to the opaque token check. The ceiling is worth stating because it moved: this endpoint used to accept 255 characters where the change and invitation surfaces accepted 128, so one password answered 204 here and 422 there. All three now carry the same constraint object.

### Recovery secret (mint / revoke / redeem)

The redemption (`POST /api/v1/backoffice/recovery/redeem`) is the pre-identity half and grades like the reset
above, with one difference that matters: its opaque set is **wider**, because a per-selector budget refusal
folds into it too rather than answering 429.

| Recovery outcome | Wire result | Why |
|------------------|-------------|-----|
| Dead presentation (malformed / unknown selector / lapsed / wrong secret / already consumed / **budget exhausted**) | **400 `invalid-token`** | Six death cases, one byte-identical response — [`InvalidRecoverySecret`](../api/src/Iam/Identity/Domain/Exception/InvalidRecoverySecret.php), an `InvalidInput` `DomainException` overriding `type()` to the shared `invalid-token`. Sharing the type with a dead reset link is the point: this endpoint is anonymous and the whole channel rests on a selector buying denial and never knowledge, so a redemption failure must not even be distinguishable from a dead reset. A per-selector 429 would confirm the selector exists, which is why exhaustion joins the set instead of grading. |
| Valid secret, person suspended in the organization they would sign in to / account `DEACTIVATED` | **403 `account-suspended`** / **`account-deactivated`** | The one IDENTIFIED refusal here. The presenter has already proven possession, so naming the wall reveals nothing they could not learn by redeeming a working secret; the row is **not** consumed and stays live for a later attempt. |
| Session cannot be established | **503 `service-unavailable`** on a store outage; **500 `session-admission-unresolvable`** for an identity with no membership; **403 `account-suspended`** / **`account-deactivated`** for one walled while the redemption was in flight, **401 `unauthenticated`** for one erased in that window | Raised by the session-minting listener, graded as the login's session stage above. The re-login runs BEFORE the row is retired, so nothing is consumed and the secret is intact — the opposite ordering to the reset surface above, and deliberately: there the mutation had already committed, here it has not. |
| Session established, the later mutation fails | **5xx**, and the secret stays redeemable | Three state machines and no transaction spanning them. The session is NOT rolled back — the owner has recovered access, which is the objective — but the endpoint does not promise 204 through it. The partial state is retryable: a second redemption completes the persisted cleanup with no fresh mint. The eviction of the identity's other sessions is part of that mutation and not best-effort, so a failure there withholds the consumption too. |
| The redeemed session was revoked before the consuming transaction locked the identity's sessions | **503 `transient-transaction-failure`**, and the secret stays redeemable | [`TransientTransactionFailure`](../api/src/Shared/Persistence/Domain/Exception/TransientTransactionFailure.php), raised by the use case rather than by a database retry — the class's own meaning, "interrupted by a concurrent operation, retry", is exactly this. Another session of the identity signed the fresh one out a moment early; the redemption still evicts every other session (the secret was re-verified under lock) but does not consume, because spending the secret over an owner holding no session is the lockout this edge ends. The endpoint also signs the device out on this cause — it clears the stored token and drops the native session, since a token left in storage is written back into the regenerated session on `kernel.response` — and only on it (a deadlock answering the same 503 leaves the minted session alive), so the retry is not refused by the admission gate and then succeeds; `RedeemInterruptedRetryFunctionalTest` drives that retry through the kernel. On the `revoke-others` side the same race answers **401 `session-expired`**: a caller whose own row was revoked while its request waited on the lock is refused and revokes nothing. |

Minting (`POST /api/v1/me/recovery-secret`) is authenticated and grades per identity:

| Mint outcome | Wire result | Why |
|--------------|-------------|-----|
| Identity not `ACTIVE` | **403 `account-deactivated`** | `User::ensureActive()`, weighed immediately after the row lock and BEFORE the credential proof, so a walled identity pays no KDF — the same wall, the same position and the same vocabulary as the change surface below. Reachable from a live session: the admission gate reads the `iam_session` row and never the identity's status, so a deactivation landing mid-session still meets an authenticated caller. Somebody suspended never gets here: their membership is read on every request, and the answer is the uniform 401. |
| The identity resolves to no row | **404 `user-not-found`** | [`UserNotFound`](../api/src/Iam/Identity/Domain/Exception/UserNotFound.php), reusing the `NotFound` marker. Narrow but real: the id is the caller's own and arrives from an admitted session, so this answers the window in which the identity is hard-deleted — which the GDPR erasure does — between the gate and the locked read. |
| Wrong current password | **403 `invalid-current-password`** | Reuses the change surface's exception and its shared [`ProveCurrentPassword`](../api/src/Iam/Identity/Application/ProveCurrentPassword.php), so an unreadable stored credential answers as a wrong one on both routes rather than as a 500. It fires **before** the existence of a secret is consulted: answering the 409 to somebody who has not re-proved the credential would turn a stolen session into an oracle. |
| A secret already exists | **409 `recovery-secret-already-exists`** | [`RecoverySecretAlreadyExists`](../api/src/Iam/Identity/Domain/Exception/RecoverySecretAlreadyExists.php), a `Conflict` with a `type()` of its own so the client can offer revoke-then-mint instead of reading a generic `conflict`. It answers the checked case and the RACED one alike — the unique index on `user_id` is translated into this same exception, so two concurrent mints produce one 201 and one 409 rather than a 500 for whichever lost. |
| Budget spent | **429 `rate-limited`** | The per-identity credential-proof budget, SHARED with `POST /me/password` and `POST /me/recovery-secret/revoke`. It refuses out loud because all three routes are reachable only through an established session, so there is no existence left to disclose. |

Revocation (`POST /api/v1/me/recovery-secret/revoke`) re-proves the current password and answers **204**
whether or not a row was there. It shares minting's proof and minting's budget, and **diverges on the status
wall**:

| Revoke outcome | Wire result | Why |
|----------------|-------------|-----|
| Wrong current password | **403 `invalid-current-password`** | The same shared [`ProveCurrentPassword`](../api/src/Iam/Identity/Application/ProveCurrentPassword.php), fired **before** the row's existence is consulted: grading on existence would hand a stolen session an oracle, and would make the response shape disclose what the idempotent 204 exists to hide. |
| The identity resolves to no row | **404 `user-not-found`** | The same `UserNotFound` and the same narrow window as minting — the locked read of the identity precedes the proof here too. |
| Budget spent | **429 `rate-limited`** | The same per-identity credential-proof budget as minting and `POST /me/password`. |
| Identity not `ACTIVE` | **204**, and the row is destroyed | **No status wall, unlike minting.** Walling would preserve the secret of a suspended identity who cannot redeem it anyway, which protects nothing while taking away the one act that reliably ends a credential its owner believes is compromised. |

**It is a POST rather than a `DELETE` carrying a body** because the password must travel in a body (every
request header but `Referer` reaches the container access log in clear) and the PWA's `HttpClient` port
declares no body on `delete`; widening a shared port for one caller is the abstraction this repo's Rule of
Three refuses. Why it is gated at all — destroying this credential removes the account's last recovery edge
irreversibly — is [`docs/adr/administrative-recovery-channel.md`](adr/administrative-recovery-channel.md) D8.

A malformed body on any of the three — a blank or oversized `currentPassword` on the mint and revoke
surfaces, a blank or oversized `secret` on the redemption, or **any member the payload does not declare**
(`#[StrictRequestPayload]`) — is the standard **422 `validation-failed`** with `violations[]` naming the
offending field, raised at mapping before the use case runs.

No new marker interface joins the contract — the opaque wall reuses `InvalidInput`, the status walls reuse
`Forbidden`, the duplicate reuses `Conflict`, the absent identity reuses `NotFound` — so the drift gate does
not fire and these three tables are the manual NFR26 record. Exactly **one** new `type` is minted across all
three surfaces, `recovery-secret-already-exists`; every other value here is an existing one reused,
`invalid-token` deliberately so.

### Two-step verification enrolment (`POST /api/v1/me/second-factor/totp`, `POST /api/v1/me/second-factor/totp/confirm`)

Both routes are authenticated and grade per identity; the subject is always the caller. Starting an enrolment
re-proves the current password and answers **201** with the secret (`secret`, base32, and `provisioningUri`, the
`otpauth://` URI) — the one response that ever carries it, marked `Cache-Control: no-store` (as is the 201 of
`POST /api/v1/me/recovery-secret`). Confirming answers **200** with `enabledAt` and the factor's ten `recoveryCodes`
(also `no-store`, the one time they are shown) and never the secret; by then every
session of the identity has been revoked and the asking device signed back in, and the owner is mailed, both after
the commit and best effort, so neither can turn the 200 into an error. `reason` is null, or `access-suspended` when the
organization suspended the person meanwhile: the factor is on, the codes are the only ones they will be shown, and no
session was opened. Null does not promise a session: a re-login that fails for any other cause is logged and answered
null too, as it is answered 204 by the other routes that replace a credential, and the client learns it from
`GET /api/v1/me`. Rationale: ADR
[`two-step-verification.md`](adr/two-step-verification.md).

| Outcome | Wire result | Why |
|---------|-------------|-----|
| Identity not `ACTIVE` (either route) | **403 `account-deactivated`** | `User::ensureActive()` after the identity's row lock and before the password proof, the position minting uses. |
| The identity resolves to no row (either route) | **404 `user-not-found`** | The window in which the GDPR erasure hard-deletes the caller between admission and the locked read. |
| Wrong current password (enrol) | **403 `invalid-current-password`** | The shared `ProveCurrentPassword`, fired **before** the factor is read or locked, the order minting follows: a refused re-proof writes nothing, and the 409 below is only ever given to a caller who proved the password. |
| Budget spent (enrol) | **429 `rate-limited`** | The shared per-identity password-proof budget (`CurrentPasswordProofThrottle`); the route is `credential-affecting`. |
| Factor already enabled, enrol without a valid code | **403 `invalid-second-factor-code`** | The enrolment re-proves the password, and for an identity holding an enabled factor its code is part of that proof (*Second step* below); a missing code answers like a refused one. |
| Factor already enabled (either route; enrol behind a valid code) | **409 `second-factor-already-enabled`** | [`SecondFactorAlreadyEnabled`](../api/src/Iam/Identity/Domain/Exception/SecondFactorAlreadyEnabled.php), a `Conflict` with a `type()` of its own: an enabled factor is never re-issued or replaced, so the secret cannot be read again and the owner's authenticator cannot be swapped without the code they hold. Disabling it first is the remedy. A pending enrolment is restarted instead (201, new secret, same scope). |
| Two first enrolments raced past the locked read | **409 `concurrent-unique-write`** | The unique index on `user_id`, translated to the generic retryable conflict: the loser met a pending row a retry restarts. Unreachable in practice, since both lock the identity row first. |
| No enrolment to confirm, or a pending one that is closed (confirm) | **409 `second-factor-not-enrolled`** | [`SecondFactorNotEnrolled`](../api/src/Iam/Identity/Domain/Exception/SecondFactorNotEnrolled.php), a `Conflict`: the account exists, the remedy is a state change. A pending enrolment closes 10 minutes after it started or at its 5th wrong code (`TotpFactor::PENDING_TTL`, `MAX_FAILED_CONFIRMATIONS`), and answers exactly like none, with no type of its own, because the remedy is the same — enrol again, behind the password — and a distinct answer would only tell a guesser the cap was reached. Even the correct code is refused once it is closed. |
| Wrong, out-of-window, malformed or replayed code (confirm) | **403 `invalid-second-factor-code`** | [`InvalidSecondFactorCode`](../api/src/Iam/Identity/Domain/Exception/InvalidSecondFactorCode.php), a `Forbidden`: one answer for all four. The failure is counted on the factor row and that count COMMITS although the request is refused (the transaction returns, the refusal is thrown after the commit); nothing else mutates. 403 and never 401 for the reason the password change gives. A malformed code is not a 422, so validation never grades how close a guess came. |
| Code budget spent (confirm) | **429 `rate-limited`** | `SecondFactorConfirmThrottle` (`second_factor_confirm_per_identity`, 10 per 15 minutes, its own bucket so the confirmation cannot drain the sign-in's), spent before the use case, so even a correct code is refused; refused out loud because the route is reachable only through a session. An attenuator, not the wall (no lock factory, reset on deploy): the wall is the enrolment's cap above. |
| The sealed secret cannot be opened (confirm) | **500 `second-factor-integrity-failure`** | The marker-less [`SecondFactorIntegrityFailure`](../api/src/Iam/Identity/Domain/Exception/SecondFactorIntegrityFailure.php), Sentry-visible, carrying the crypto cause as `previous` and nothing in the body. |
| Blank or oversized field, or a member the payload does not declare | **422 `validation-failed`** | `#[StrictRequestPayload]`, before the use case runs. |

The second-factor vault is a registered reader of the crypto read boundary: `api/src/Iam/Identity/Application/TotpSecretVault.php` translates `dek-destroyed` and `decryption-failed` alike into the 500 `second-factor-integrity-failure`, because on this path a destroyed key is corruption, never an expected post-erasure outcome — the identity erasure deletes the factor row and destroys its key in one transaction.

No new marker interface joins the contract — the refusals reuse `Conflict`, `Forbidden` and `NotFound`, the budgets `RateLimited` — and four `type`s are minted: `second-factor-already-enabled`, `second-factor-not-enrolled`, `invalid-second-factor-code` and `second-factor-integrity-failure`.

### Second step (sign-in, reset completion, recovery redemption, and every password re-proof)

An identity holding an enabled factor presents its code in the **same request** as the credential the code follows,
as a `code` member of the body; nothing about a half-finished sign-in is stored. The code is evaluated only after
that credential verified, so every answer below is visible only to a holder of it. Rationale: ADR
[`two-step-verification.md`](adr/two-step-verification.md) D5.

| Outcome | Wire result | Why |
|---------|-------------|-----|
| Correct password (`POST /login`), live link (`POST /reset-password`) or live recovery secret (`POST /recovery/redeem`), factor enabled, no `code` | **401 `second-factor-required`** | [`SecondFactorRequired`](../api/src/Iam/Identity/Domain/Exception/SecondFactorRequired.php): the `Unauthenticated` marker with a `type()` of its own, so a client routes to the code step and repeats the request with `code`. Nothing is spent: no session, no link, no secret, no password change, no code budget, no count. The answer is the same whether the factor's second step is locked or not. A `RoutineOutcome`, kept out of Sentry (*Client-error suppression in Sentry*). |
| Same flows, `code` refused — wrong, a repeat of the step already accepted (refused but not counted), outside the window, malformed, longer than any code (not counted), or presented to a locked second step — or the identity erased or no longer `ACTIVE` between its credential and its code, or a factor enabled after the gate decided none was required (refused at the mint) | **401 `unauthenticated`**, title `Invalid credentials.` | [`SecondStepRefused`](../api/src/Iam/Identity/Domain/Exception/SecondStepRefused.php), byte for byte the firewall's wrong-password answer (`LoginSecondStepFunctionalTest` compares the bodies). A domain exception rather than a Symfony authentication exception, because on `/login` it is raised from a login-success listener. The refusal is counted on the factor row and the count commits before it propagates; the tenth consecutive refusal locks the second step. |
| Any route that re-proves a password (`credential-affecting` in `api/.credential-proof-policy`), acting identity holding an enabled factor, `code` missing or refused | **403 `invalid-second-factor-code`** | [`InvalidSecondFactorCode`](../api/src/Iam/Identity/Domain/Exception/InvalidSecondFactorCode.php), raised by the shared password proof after the password verified, so a wrong password still answers `invalid-current-password` first. 403 and never 401, for the reason the password change gives. Nothing the route guards is written; a refusal's count commits. |
| Code budget spent (any of the above) | **429 `rate-limited`** | `second_factor_code_per_identity`, spent once per evaluated code and before it is evaluated, never for a missing code; refused out loud, since only a holder of the credential reaches it. An attenuator; the wall is the factor's lock. |
| The sealed secret cannot be opened | **500 `second-factor-integrity-failure`** | As for the confirmation above. |

A `code` member longer than 32 characters is a **422 `validation-failed`** on the routes whose body is validated, the
one bound validation puts on it; the login's body is not, and there the verifier refuses it uncounted. A `code` that
is not a string is evaluated as a fixed value no code matches, and counted.
One `type` is minted: `second-factor-required`. `SecondStepRefused` mints none (it reuses `unauthenticated`).

A **recovery code** (ADR D7) is presented in the same `code` member and answers exactly as an app code does: accepted,
it passes the step; refused — never issued, already spent, or from an issue a later one replaced — it is counted and
answers the same 401 or 403. It is the one code a locked second step accepts. No `type` is minted for it.

### Recovery codes and disabling the factor (`POST /api/v1/me/second-factor/recovery-codes`, `POST /api/v1/me/second-factor/totp/disable`)

Both re-prove the current password and then a code of the enabled factor, an app code or a recovery code (*Second
step* above). Issuing answers **201** with ten `recoveryCodes`, `Cache-Control: no-store`, and retires every earlier
code. Disabling answers **204**: the factor row, its codes and its key are gone. Rationale: ADR
[`two-step-verification.md`](adr/two-step-verification.md) D7, D8.

| Outcome | Wire result | Why |
|---------|-------------|-----|
| Wrong current password | **403 `invalid-current-password`** | Before the code is evaluated: a wrong password spends no code budget and no count. |
| `code` missing or refused | **403 `invalid-second-factor-code`** | The shared password proof, after the password; a refusal's count commits. |
| No enabled factor (password proven) | **409 `second-factor-not-enrolled`** | [`SecondFactorNotEnrolled`](../api/src/Iam/Identity/Domain/Exception/SecondFactorNotEnrolled.php), told only to a caller who proved the password. |
| Password-proof budget spent (either route) | **429 `rate-limited`** | The shared `CurrentPasswordProofThrottle`. |
| Disable budget spent | **429 `rate-limited`** | `SecondFactorDisableThrottle` (`second_factor_disable_per_identity`, 10 per 15 minutes, its own bucket), spent before the use case: the route is `code-proof`. |
| Identity not `ACTIVE`, or gone | **403 `account-deactivated`**, **404 `user-not-found`** | As for the enrolment. |
| The sealed secret cannot be opened | **500 `second-factor-integrity-failure`** | As for the confirmation. |
| Blank or oversized field, or a member the payload does not declare | **422 `validation-failed`** | `#[StrictRequestPayload]`. |

No marker and no `type` is minted.

### Administrative second-factor reset (`POST /api/v1/backoffice/users/{id}/second-factor/reset`)

`users.resetSecondFactor` (ADMIN only). The body is the CALLER's `currentPassword` and, when the caller holds an
enabled factor, the caller's own `code`; both are proved before the target is read, so every answer below the proof
reaches only a caller who passed it. `confirmLockedFactor: true` is the caller's explicit yes to resetting a factor
whose second step is hard-locked (owner, 2026-11-30); the back-office detail states `secondFactorLocked` so the
back-office can ask for it. **204**: the target's factor row, its recovery codes and its key are gone, and
every session of the target is ended in the same transaction. Rationale: ADR
[`two-step-verification.md`](adr/two-step-verification.md) D6.

| Outcome | Wire result | Why |
|---------|-------------|-----|
| Caller lacks the permission | **403 `forbidden`** | `#[IsGranted]`, before any budget is spent. |
| Wrong caller password / caller's code missing or refused | **403 `invalid-current-password`** / **`invalid-second-factor-code`** | `ProveActorPassword`, before the id is validated. |
| Shared password-proof budget spent | **429 `rate-limited`** | `CurrentPasswordProofThrottle`, shared with every re-proof. |
| Malformed id | **400 `invalid-uuid`** | `Uuid::ensure()` in the use case, after the proof. |
| Target is the caller | **409 `self-second-factor-reset-forbidden`** | Before the transaction; the table above. |
| No identity under the id | **404 `user-not-found`** | Read under the identity's row lock. |
| Target holds no enabled factor (none, or a pending enrolment) | **409 `second-factor-not-enrolled`** | [`SecondFactorNotEnrolled`](../api/src/Iam/Identity/Domain/Exception/SecondFactorNotEnrolled.php), as the disable answers. |
| Target's factor is locked and `confirmLockedFactor` is not `true` | **409 `second-factor-locked-confirmation-required`** | [`LockedFactorResetUnconfirmed`](../api/src/Iam/Identity/Domain/Exception/LockedFactorResetUnconfirmed.php), on the `Conflict` marker. Decided under the factor's row lock, after the caller's proof, so it is no oracle on the lock to anyone who has not proved the password; nothing is written. A lock means somebody entered ten wrong codes behind the right password, so the reset leaves the account to that password and the owner's notice tells them to change it now. |
| Blank or oversized field, or a member the payload does not declare | **422 `validation-failed`** | `#[StrictRequestPayload]`. |

Two `type`s are minted, `self-second-factor-reset-forbidden` and `second-factor-locked-confirmation-required`, both
on the existing `Conflict` marker; no marker is added.

### Organization read surface (`GET /api/v1/organization`, `GET /api/v1/organization/members`)

Neither route takes an id — the organization is the one the session was opened in — so neither can raise a
`NotFound`: a request with no session, or whose session names no organization, is not admitted.

| Cause | Response | Why |
| ----- | -------- | --- |
| The session names an organization that does not exist | **500** (`LogicException`) | Unreachable through the schema (`iam_session.organization_id` is a foreign key); a broken invariant, never "the caller belongs to no organization". |
| Any `filters[]` entry on the members route | **422 `unknown-search-field`** | The list publishes no filter. |
| A `sort` other than `joinedAt` on the members route | **422 `unknown-sort-field`** | The join date is the only published order. |
| A cursor minted on another route, or under another `limit`/`sort` | **422 `invalid-cursor`** | The shared keyset contract. |

### Users administration — refusals aimed at oneself (`/api/v1/backoffice/users/{id}` and below)

Four administrative writes refuse a target that is the acting administrator's own identity, erasure a
fifth and the removal from the organization a sixth. Each is a `Conflict` (**409**) with a `type()` of its own, raised by the use case **before its
transaction opens**, so a refused call takes no lock, touches no row and publishes no event. It does leave one
`audit_log` row: every refusal writes a `SELF_TARGETED_ACT_REFUSED` entry at `security` level, because an
administrator's session turning the users surface on its own identity is what a stolen session looks like, and a
409 otherwise reaches no `audit_log` row (the generic hook records successful reads only). The row is written on the way out by `RefusedAccountActAuditListener`, which
matches the domain interface `SelfTargetedActForbidden` rather than the six classes. It is resource-less
(`actor_id` already seals the target) and its `metadata` holds only the problem `type` and the route. A refused
or failed write is never swallowed, as no `security` write is: the listener hands it to the event through
`RequestBoundarySecurityAudit::recordOnException()`, so the responder answers a **5xx** instead of the 409 rather
than letting the refusal complete unrecorded. That happens when the audit store fails, and when a transaction is
still open on the audit connection at the boundary — a leak the seam refuses to write inside, since its rollback
would take the row with it. The actor is read from the sealed session through `ActorContextFactory`, never from the request, and
compared to the route id **case-insensitively** (`ActorContext::isUser()`), so re-casing one's own id does not
slip past. Only a `user` actor can trip one: the CLI's `system` actor carries no id, and an API key's id names
the key.

| Route | Wire result | Why |
|-------|-------------|-----|
| `PATCH …/{id}/roles` | **409 `self-role-change-forbidden`** | [`SelfRoleChangeForbidden`](../api/src/Iam/Identity/Domain/Exception/SelfRoleChangeForbidden.php). A committed role change revokes every session of its target after the commit without re-checking the caller's own session, so a stolen administrator session admitted before a recovery-secret redemption evicted it could otherwise sign out the session that redemption just established. Refused whatever the set — a widening that keeps `ADMIN`, and a redundant re-send, included. |
| `PATCH …/{id}/status` | **409 `self-status-change-forbidden`** | [`SelfStatusChangeForbidden`](../api/src/Iam/Identity/Domain/Exception/SelfStatusChangeForbidden.php), for `ACTIVE`, `SUSPENDED` and `DEACTIVATED` alike. Same teardown, same race; and nobody suspended can call it, so no legitimate self-transition is lost. |
| `POST …/{id}/unlock` | **409 `self-unlock-forbidden`** | [`SelfUnlockForbidden`](../api/src/Iam/Identity/Domain/Exception/SelfUnlockForbidden.php). Unlocking oneself would be a second, credential-independent way into one's own account. |
| `POST …/{id}/erase` (erasure) | **409 `self-erasure-forbidden`** | [`SelfErasureForbidden`](../api/src/Iam/Identity/Domain/Exception/SelfErasureForbidden.php). The subject cannot also survive as the actor its own erasure evidence names. |
| `POST …/{id}/remove` | **409 `self-removal-forbidden`** | [`SelfRemovalForbidden`](../api/src/Iam/Identity/Domain/Exception/SelfRemovalForbidden.php). The removal takes the id of whoever leaves out of the trail, the row that says who removed them included. |
| `POST …/{id}/second-factor/reset` | **409 `self-second-factor-reset-forbidden`** | [`SelfSecondFactorResetForbidden`](../api/src/Iam/Identity/Domain/Exception/SelfSecondFactorResetForbidden.php). Aimed at oneself the reset would be the disable without a code of the factor it removes; one's own factor is turned off through `POST /me/second-factor/totp/disable`. |

Each refusal precedes the guard its route would otherwise meet next, with one exception that is a rule rather than
an oversight: on the routes that re-prove the caller's password (the next section) the proof comes first, so a
self-targeted, malformed or absent target answers **403 `invalid-current-password`** to a caller who has not proved
it, and only a caller who has reaches the 409, 400 or 404 below. On the role and status routes that is
**403 `administration-no-longer-held`**, and behind it **409 `last-active-administrator-protected`**, which no signed-in
administrator meets (they are one themselves, and never the target): it answers the console. On erasure it is **409
`administrator-erasure-requires-demotion`**, since erasure never raises the last-administrator guard, and on the removal **409
`administrator-removal-requires-demotion`** for the same reason; unlock has
no such guard behind it, and the second-factor reset meets **409 `second-factor-not-enrolled`** for a target holding
no enabled factor. No marker
interface is added (all six reuse `Conflict`; `SelfTargetedActForbidden` classifies the refusal for the audit
trail and maps nothing), so the drift gate does not fire and this table is the manual NFR26 record.

**What a role and a status are of decides more refusals of those routes.** Roles and the suspension belong to the
membership; deactivating, unlocking, resetting the second factor and erasing act on the whole account. None adds a marker.

| Wire result | When |
|-------------|------|
| **403 `administration-no-longer-held`** | A role change, any change of status, or an invitation that hands out `ADMIN`, by somebody who administered the organization when the request was admitted and no longer does when it is decided ([`AdministrationNoLongerHeld`](../api/src/Iam/Identity/Domain/Exception/AdministrationNoLongerHeld.php)). Asked again under the organization's lock, before anything about the target is read. |
| **409 `not-a-member`** | A role change, a suspension or a reinstatement of somebody the organization shows and who holds no membership any more, because they left meanwhile ([`NotAMember`](../api/src/Organization/Membership/Domain/Exception/NotAMember.php)). |
| **409 `invalid-membership-transition`** | Suspending a member already suspended, or reinstating one who is not ([`InvalidMembershipTransition`](../api/src/Organization/Membership/Domain/Exception/InvalidMembershipTransition.php)). |
| **409 `invalid-identity-transition`** | Either act on a person whose account is not `ACTIVE`: not accepted yet, or retired. Deactivating a suspended member is admitted. |
| **409 `account-not-manageable`** | An act on the account of somebody who is also a member of another organization ([`AccountNotManageable`](../api/src/Iam/Identity/Domain/Exception/AccountNotManageable.php)). It names no organization; that it was refused is one bit it cannot hide. The refusal leaves an `ACCOUNT_ACT_REFUSED` row in the trail of the organization that tried, which does not name the person. An unlock is refused only when the account is locked: it needs no password, so refusing it for everybody would tell any administrator's session who works elsewhere. |

### Removing somebody from the organization

`POST /api/v1/backoffice/users/{id}/remove` ends what a person has in the caller's organization, and their account when no
other organization has them. **The answer is 204 with no body in both cases**, because which one it was says whether the
person works elsewhere. No marker is added.

| Wire result | When |
|-------------|------|
| **404 `user-not-found`** | Nobody of this organization: the same answer for an id nobody has and for a person of another one. |
| **409 `administrator-removal-requires-demotion`** | The person administers this organization, suspended or not ([`AdministratorRemovalRequiresDemotion`](../api/src/Iam/Identity/Domain/Exception/AdministratorRemovalRequiresDemotion.php)). Taking the role away is a change of roles, which is refused for the last administrator. That they administer another organization is neither an obstacle nor said. |
| **403 `administration-no-longer-held`** | The caller no longer administers the organization when it is decided. |
| **503 `removal-timed-out`** | It waited 5 s for a lock, one statement took 10 s, or the whole act 20 s ([`RemovalTimedOut`](../api/src/Iam/Identity/Domain/Exception/RemovalTimedOut.php), a `ServiceUnavailable` with no context). **Nothing was changed.** Its title says so and what is left: send it again, or have the operator run `identity:membership:remove`, which has no such limit. |

### Changing organization, and a page of the organization left behind

`POST /api/v1/sessions/switch-organization` takes `{membershipId}`, one of the caller's own as `GET /me` lists them, and
answers **204** with the cookie of a new session. Neither exception adds a marker. Rationale: ADR
[`tenancy-model.md`](adr/tenancy-model.md) D21.

| Outcome | Wire result | Why |
|---------|-------------|-----|
| The membership is suspended, somebody else's, or none | **404 `membership-not-found`** | [`MembershipNotFound`](../api/src/Organization/Membership/Domain/Exception/MembershipNotFound.php), a `NotFound`: one answer for the three, so an id says nothing about whether it exists. The session stays as it was. The same answer when the session ended while the switch waited for it; the next request says `session-expired`. |
| `membershipId` missing or malformed, or any other member in the body | **422 `validation-failed`** | `#[StrictRequestPayload]`. An organization's id is never accepted in its place. |
| Any request under the cookie of the session that a switch, a password change or a second-factor confirmation replaced | **401**, with no session cookie in it | A browser sends requests side by side, and one answered last would put its cookie over the good one. No answer carries the cookie unless its request opened, moved or ended a session on purpose: [`SessionCookieLeavesOnPurpose`](../api/src/Iam/Session/Infrastructure/Security/SessionCookieLeavesOnPurpose.php). |
| Any request whose `X-Session-Tag` is not the tag of the session the cookie names | **409 `active-membership-changed`** | [`ActiveMembershipChanged`](../api/src/Iam/Session/Domain/Exception/ActiveMembershipChanged.php), a `Conflict`: the page was drawn for another session, usually before another tab changed the organization. Decided before the controller, on a read as on a write, so nothing of it was done. The client loads the page again; repeating the request would be refused again. |
| A request that writes with no `X-Session-Tag`, by somebody with more than one active membership | **409 `active-membership-changed`** | The page cannot say which organization it shows. Admitted for everybody else, and for a read. |

Signing out, changing organization and every route the access map opens to anybody (signing in, the links of a mail, the
state of the service) are never refused by the tag: of two tabs that change it, the last one wins. `GET /me` carries it as `sessionTag`, and a response that opens a
session the page may go on with carries it as `X-Session-Tag`. The one thing the 409 cannot tell apart is an ordinary new
sign-in in another tab, and the answer to both is the same.

### Authenticated password change (`POST /api/v1/me/password`)

The self-service credential change is post-identity by construction — the caller already holds a session — so it grades on the two things the recovery flow cannot express: whether the caller still knows the credential it is replacing, and whether the replacement is a replacement at all.

| Change outcome                          | Wire result                          | Why                                                                                                                                                                                                                                                                                                            |
|-----------------------------------------|--------------------------------------|-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `currentPassword` does not match         | **403 `invalid-current-password`**   | [`InvalidCurrentPassword`](../api/src/Iam/Identity/Domain/Exception/InvalidCurrentPassword.php), a `Forbidden` `DomainException` overriding `type()` (the `AccountSuspended` marker-plus-`type()` pattern). **403, never 401:** the PWA's `FetchHttpClient` diverts any non-handshake 401 to `/login?reason=session-expired`, so a 401 would evict from the application someone who merely mistyped. Nothing mutates — no hash, no event, no revocation, no email. |
| `newPassword` equals the stored credential | **422 `new-password-must-differ`**   | [`NewPasswordMustDiffer`](../api/src/Iam/Identity/Domain/Exception/NewPasswordMustDiffer.php), an `InvariantViolation` `DomainException` overriding `type()`. Not a wire-level validation: deciding it needs the stored hash, so it is raised inside the aggregate's transaction. Letting it through would publish a "password changed" fact, revoke every other device and mail a security notice for a change that did not happen. |
| Identity not `ACTIVE`                   | **403 `account-deactivated`** | `User::ensureActive()`, weighed immediately after the row lock and before any comparison, so a walled identity pays no KDF. Same wall, same position and same vocabulary as the reset flow — the PWA already reads these two types on the login and reset surfaces, and the change form renders them through its persistent banner. The aggregate's [`InvalidIdentityTransition`](../api/src/Iam/Identity/Domain/Exception/InvalidIdentityTransition.php) (409) stays underneath as a defensive floor, exactly as it already is for `resetPassword()`: reaching it means the use case failed to wall first, not that a caller found a path. Reachable only in the degraded case where a status change did not revoke the identity's sessions. |
| Per-identity budget spent               | **429 `rate-limited`**               | [`CurrentPasswordProofThrottle`](../api/src/Iam/Identity/Infrastructure/Security/CurrentPasswordProofThrottle.php) consumes the `password_change_per_identity` budget at the controller edge, keyed on the caller's identity id, before the payload is weighed — so a saturated identity pays no KDF. It is SHARED with `POST /me/recovery-secret` and `POST /me/recovery-secret/revoke`, the other two routes that re-prove this credential from a live session: a second bucket would hand a stolen session twice the guesses against the same password, since none of the three feeds the persisted lockout. The class is named for the question the budget answers rather than for whichever controller reached it first; the config key keeps its original name because it is deployment surface, and renaming it would leave an installation's own override silently unread. Reuses `RateLimitExceeded`/`RateLimited`, and the response carries `Retry-After` plus the `RateLimit-*` families describing **that** budget (see *Rate limiting* below). **The refusal is visible, and this endpoint is the only place that is legitimate:** the two recovery budgets stay silent because a per-target 429 there would answer "this account exists" to an anonymous prober, while here the caller already holds the identity the budget is keyed on. |

Neither type introduces a marker interface (403 reuses `Forbidden`, 422 reuses `InvariantViolation`, 429 reuses `RateLimited`), so the drift gate does not fire — this table is the manual NFR26 record. A malformed body — absent/blank `currentPassword`, a `newPassword` outside the [password policy](../api/src/Shared/Validation/Infrastructure/PasswordPolicy.php) (8–128 **code points**, at least one non-whitespace character), or **any member the payload does not declare** (`#[StrictRequestPayload]`) — is the standard **422 `validation-failed`** with `violations[]` naming the offending field, raised at mapping before the use case runs.

The re-login that follows a successful change is [`ReauthenticateDeviceBestEffort`](../api/src/Iam/Identity/Infrastructure/Security/ReauthenticateDeviceBestEffort.php), shared with the reset and invitation-accept flows. It re-reads the aggregate and applies the same `ensureActive()` wall before minting, because `Security::login()` runs only the `checkPreAuth` half of the admission wall while the session-minting listener fires regardless — so without it the window between the revoke and the login (a blocking, unrouted SMTP send wide) could mint an `ACTIVE` session for an identity just deactivated. **All three flows contain that refusal identically:** each reaches the re-login after its own transaction has committed, so none of them may let it decide the status code. The failure goes to the log at `critical` and the response keeps the status its mutation earned; a suspension alone is not logged and is answered **200** with `reason: access-suspended`, the same on the three. The re-login is a minting like any other, so [`StartSession`](../api/src/Iam/Session/Application/StartSession.php) retires the session the device's cookie still correlates — but it reads that row under its row lock and revokes it only if it is still admissible, and the change's teardown has already revoked it in bulk: the device's earlier session therefore ends **once**, under the teardown's single `erpify.iam.session.all-revoked`, with no per-row `erpify.iam.session.revoked` beside it (pinned by `ReloginRevokesPriorSessionFunctionalTest`). Every login of the `main` firewall — this re-login and `POST /login` alike — also **rotates the native session id**, the same-identity case included: the firewall's own `SessionStrategyListener` skips `migrate(true)` when a device re-signs as the identity it already was, so [`RotateSessionIdOnLogin`](../api/src/Iam/Identity/Infrastructure/Security/RotateSessionIdOnLogin.php) applies the configured strategy whenever the login left the id the request brought in place, before the minting listener runs and never twice (pinned for login, accept, reset, redeem and change by the `AssertsSessionIdRotation` functional trait).

**The same proof guards six administrative writes, with no new marker.** `POST /api/v1/backoffice/invitations` (only when the requested roles carry `ADMIN`), `PATCH /api/v1/backoffice/users/{id}/roles`, `PATCH /api/v1/backoffice/users/{id}/status`, `POST /api/v1/backoffice/users/{id}/erase`, `POST /api/v1/backoffice/users/{id}/remove` and `POST /api/v1/backoffice/users/{id}/second-factor/reset` re-prove the CALLER's `currentPassword` through [`ProveActorPassword`](../api/src/Iam/Identity/Application/ProveActorPassword.php) and spend the same per-identity budget. A wrong or unreadable credential answers **403 `invalid-current-password`**, an exhausted budget **429 `rate-limited`**, and a missing `currentPassword` **422 `validation-failed`** on that field (for the invitation, only when `ADMIN` is requested), each before any row is written. The permission checks run first, so an unauthorised caller gets the 403 `forbidden` without spending the budget. Rationale: ADR [`administrative-recovery-channel.md`](adr/administrative-recovery-channel.md) D11.

### Request bodies the server itself refuses

These answers under `/api` never carry a Problem Details body, because FrankenPHP (1.14) replaces whatever the application returns:

| Situation | Answer on the wire | In the application |
|---|---|---|
| Body past its `request_body` bound in `api/frankenphp/Caddyfile` | bare **413** | A declared length over the bound: PHP never runs. Undeclared length: the read raises, classified as [`RequestBodyTooLarge`](../api/src/Shared/Http/Domain/Exception/RequestBodyTooLarge.php) (`ContentTooLarge`) |
| Body that ends before its declared length, or stalls for 25 s (`request_body_timeout` in the same file) | bare **400**, or **408** when it stalled | The read raises the same exception for both, classified as [`RequestBodyIncomplete`](../api/src/Shared/Http/Domain/Exception/RequestBodyIncomplete.php) (`InvalidInput`) |

[`InterruptedRequestBodyListener`](../api/src/Shared/Http/Infrastructure/InterruptedRequestBodyListener.php) does the classifying, so both are logged as `warning` and not sent to Sentry. A stalled body is therefore logged as a 400 while the wire says 408. It adds no marker.

Three kinds of request never reach it. A `POST` with a `Content-Type` (a normal JSON login) has its body read before the application starts, so the server answers and nothing is logged by the application. A form-typed `PUT`, `PATCH` or `DELETE` is parsed while the `Request` is being built, outside the kernel: the exception is reported as an uncaught PHP error, and the worker carries on (`PRODUCTION_SECURITY_CHECKLIST.md` §7). An upload already answered before its body was read to the end (a 401, a 403, a 410) and cut afterwards meets the exception in the listener that drains the body: the application records its own answer while the wire says 400, 408 or 413.

The 25 s is below PHP's 30 s `max_execution_time`, and every reader that takes a body at the client's pace arms its own limit past it (`RequestTimeLimit`), because PHP's limit counts the wait for a silent client: when it runs out first, the read ends in a fatal error and a worker restart rather than the exception.

### Image writes (the consumer routes of `Shared/Images`: `PUT`/`DELETE` on a logo, an avatar)

`ContentTooLarge` (413) and `UnsupportedMediaType` (415) were introduced by the image write, which needs both statuses and has no existing marker for either. Both extend `ClientError` and sit on the Sentry filter's expected-outcome list. `ContentTooLarge` is the endpoint's own declared bound — the byte cap, known before the body is decoded, and the pixel and dimension limits checked once the header is read; a body that is merely malformed stays an `InvariantViolation`. A framework-raised 413 is typed `content-too-large`; the PWA maps 413 by status for an image write (`imageProblemMessage.ts`), since the edge's own 413 has no `type`. `UnsupportedMediaType` is a domain-side refusal raised after the content was recognised; the framework's own 415 for a request payload of the wrong content type keeps `unsupported-media-type` while the image refusal overrides the marker default with `image-unsupported-type` — two `type` values on one status, so a client switching on `type` needs both. The `type` set below is the contract a client maps; it is declared once, in `ImageProblemType`.

| Situation | Answer | Source |
|---|---|---|
| Owner id not a UUID | **400 `invalid-uuid`** (`InvalidInput`), before the body is read | `Uuid::ensure()` in the consumer's controller |
| Not authenticated / not permitted | **401** / **403**, before the body is read | firewall, the consumer's voter |
| Owner absent | **404**, the owner's own not-found `type` | the consumer's `ImageHolder` |
| `Content-Length` missing, malformed, or not equal to the bytes read | **411 `image-length-required`** (`LengthRequired`); nothing stored. A body cut in transit is the server's own 400 or 408 first (above) | `ImageLengthRequired` |
| Body over `erpify.images.max_input_bytes`, or over the decoded pixel and dimension limits | **413 `image-too-large`** (`ContentTooLarge`) for the pixel and dimension limits. **A body over the byte cap is a 413 with no Problem Details body**: the edge refuses it before PHP runs, and the application's own check is the second line | `ImageResourceLimitExceeded` |
| Format outside the allowlist, or a declared media type that contradicts the detected one | **415 `image-unsupported-type`** (`UnsupportedMediaType`) | `UnsupportedImageFormat` |
| Empty body, or bytes that do not decode | **422 `image-invalid`** (`InvariantViolation`) | `EmptyImageInput`, `ImageDecodingFailed` |
| Per-identity-and-route write budget spent | **429 `rate-limited`** with `Retry-After` (`image_write_per_identity_route`) | `ImageRequestThrottle` |
| Per-identity read budget spent on `GET /api/v1/images/{imageId}` | **429 `rate-limited`** with `Retry-After` (`image_read_per_identity_route`) | `ImageRequestThrottle` |
| Storage or processing failure of ours | **5xx**, unchanged: `ImageProcessingFailed` keeps no marker, `ImageStorageException` keeps its own | `ImageProcessingFailed` |
| A derivative whose origin's guard refuses it (absent, not readable yet, or erased — ADR `images-vs-documents-conservation-contract.md` D8); raised by `MaterialiseDerivative`, which no route calls yet | **409 `image-origin-not-live`** (`Conflict`); no row, and the stored bytes are deleted before it propagates | `DerivativeOriginNotLive` |

The avatar adds two answers and no marker (`Forbidden` and `NotFound` are reused), both raised by `Iam/Identity` rather than by this module:

| Situation | Answer | Source |
|---|---|---|
| A write whose `{id}` is not the caller's own identity, an administrator included; checked before the id is validated and before the body is read, so for an avatar write a malformed or absent id that is not the caller's answers this and never `400 invalid-uuid` / `404`. Each one spends the caller's write budget on the route before it is raised and leaves one resource-less `USER_AVATAR_WRITE_REFUSED` row at `security` level (`metadata`: the route name; the target is not recorded), written by `AvatarWriteRefusalAuditListener` through `RequestBoundarySecurityAudit::recordOnException()`, so a failed write answers a 5xx rather than an unrecorded 403 | **403 `avatar-owner-only`** (`Forbidden`) | `AvatarOwnerOnly` |
| `GET …/users/{id}/avatar` by a session that is neither that user nor a holder of `users.read` | **403 `forbidden`**, before the user is looked up | `UserAvatarVoter` |
| `GET …/users/{id}/avatar` for a user who holds no avatar | **404 `user-avatar-not-found`** (`NotFound`); the context carries the user id the caller already named | `UserAvatarNotHeld` |
| Per-identity-and-route write budget spent on an avatar `PUT`/`DELETE` — by the caller's own writes or by refused writes aimed at another id, which spend the same bucket and are then answered this instead of the 403, with no audit row — or read budget spent on `GET …/users/{id}/avatar` | **429 `rate-limited`** with `Retry-After` (`image_write_per_identity_route`, `image_read_per_identity_route`) | `ImageRequestThrottle` |

No image exception above carries a context, so no problem body quotes the bytes, a declared media type or an image id; the avatar's `UserAvatarNotHeld` carries the user id the caller named in the path, and no image id. A decodable polyglot is not an error: it is re-encoded and stored, and what is guaranteed is that the stored bytes carry no trailing payload.

### Documents ingest (`POST /api/v1/documents/uploads`, `PUT /api/v1/documents/uploads/{id}/content`)

`Gone` and `LengthRequired` were introduced by the evidence upload, which needs both statuses and has no existing marker for either. `Gone` (410) tells a client to stop retrying the target and start over, where a 404 invites it to check the address; it is also what an access check answers when "absent" and "forbidden" must be indistinguishable on a target the caller holds an id for. `LengthRequired` (411) is raised before any byte of a body is read, by an endpoint that holds the bytes it receives against the declared length. Both extend `ClientError` and sit on the Sentry filter's expected-outcome list. `DekDestroyed` and `DecryptionFailed` stay marker-less (below): the read side's `dek-destroyed` status is the read route's to assign.

| Situation | Answer | Source |
|---|---|---|
| Declared size zero or above 100 MiB | **422 `validation-failed`** at mapping (`size` violation); `declared-size-out-of-range` (`InvariantViolation`) when the use case is reached another way | `DeclareUploadCommand`, `DeclaredSizeOutOfRange` |
| Idempotency key without `sha256` | **422 `validation-failed`** on `sha256` | `DeclareUploadCommand` |
| Key reused with different parameters (size, digest, retention terms), an erased original included | **409 `idempotency-key-conflict`** (`Conflict`), names neither parameter | `IdempotencyKeyConflict` |
| Key's upload streaming right now, or a PUT on a streaming upload | **409 `upload-in-progress`** (`Conflict`) with `Retry-After` = the remaining lease, rendered by `UploadRetryAfter` rather than carried in the body | `UploadInProgress` |
| Per-actor declare budget spent | **429 `rate-limited`** with `Retry-After` (`document_upload_declare_per_actor`) | `DeclareUploadThrottle` |
| Live declared intents per actor (10) or streaming uploads per actor (2) / globally (4) at their cap | **429 `rate-limited`** **without** `Retry-After`: a cap has no window to wait out | `UploadCapacityExhausted` |
| PUT on an upload id that is not a UUID | **400 `invalid-uuid`** (`InvalidInput`), before any lookup | `Uuid::ensure()` in `UploadEvidenceController` |
| PUT on an upload that does not exist, is another actor's, or has expired | **410 `gone`**, identical in all three cases | `UploadGone` |
| PUT without `Content-Length` | **411 `length-required`**; the upload stays `Declared` | `ContentLengthRequired` |
| `Content-Length` not equal to the declared size | **422 `content-length-mismatch`** (`InvariantViolation`); the upload stays `Declared` | `ContentLengthMismatch` |
| `filename` missing, repeated, or breaking a rule (UTF-8, NFC, 1–255 bytes, not blank, no Cc/Cs/Co/Cn/Zl/Zp, no Cf but ZWJ/ZWNJ) | **422 `invalid-filename`** (`InvariantViolation`), never quoting the value; the upload stays `Declared` | `InvalidOriginalFilename` |
| Body short of or past its declared size, digest mismatch, lease or deadline lost, commit refused | **422 `aborted-upload`** (`InvariantViolation`); the staged object is deleted, the upload expired, the scope tombstoned by the reaper. A body cut in transit is the server's own 400 or 408 (above), with the same clean-up | `UploadAborted` |
| Ingest switched off (`documents.ingest_enabled` false) | **404 `not-found`** on both routes, before authentication | `DocumentsIngestGate` |

No exception above carries a context, so no problem body names an id, a parameter, a filename or a key. A sink fault while sealing (a disk that refuses the write) and a database error — one raised while renewing the lease mid-stream included — are not an aborted upload: they propagate as themselves (5xx), since the caller could not have avoided them, and the upload is expired all the same.

### Documents scan (`POST /api/v1/documents/{id}/rescan`, `Document::assertReadable()`)

Two problem types, both on the existing `Conflict` marker, so no marker is added and the drift gate does not fire; this table is the manual NFR26 record. `document-not-readable` is the **only** readability refusal: `Document::assertReadable()` throws it in every state but `Ready` (`Received`, `Scanning`, `Quarantined`, `ScanFailed`, `Erased`), so a caller learns nothing about the scan from it, and the audited read route (doc-5) reuses it and mints none of its own. Neither carries a context, so no problem body names an id or a state.

| Situation | Answer | Source |
|---|---|---|
| A read of a document that is not `Ready` | **409 `document-not-readable`** (`Conflict`), identical for every state | `DocumentNotReadable`, thrown by `Document::assertReadable()` |
| Re-scan of a document that is not `ScanFailed` (`Ready`, `Quarantined`, `Received`, `Scanning`, `Erased`) | **409 `document-not-rescannable`** (`Conflict`); nothing changes, no custody row | `DocumentNotRescannable`, decided by the compare-and-set and not by a prior read |
| Re-scan of a document that does not exist | **404 `document-not-found`** (`NotFound`) | `DocumentNotFound` |
| Re-scan with an id that is not a UUID | **400 `invalid-uuid`** (`InvalidInput`), before any lookup | `Uuid::ensure()` in `RescanDocumentController` |
| Re-scan with a `reason` outside `scanner_outage_resolved`, `scanner_limits_changed`, `failure_investigated`, no `reason`, or any member the payload does not declare | **422 `validation-failed`** with `violations[]`, at mapping, before the use case | `RescanDocumentRequest`, `#[StrictRequestPayload]` |
| Re-scan without `document.rescan` (only the ADMIN wildcard holds it) | **403 `forbidden`** | `#[IsGranted(DocumentPermission::RESCAN)]` |

The scan is a read of a sealed object that is not a route, and `api/src/Documents/Document/Application/Scanning/ScanDocument.php` is its registered reader (`make php.lint.crypto-read-boundary`): `dek-destroyed` is the expected post-erasure outcome and aborts the claim with no verdict and no count (a lapse on a row that is not `Erased` is counted by the expiry sweep, ADR `documents-custody-log.md` D8), while `decryption-failed` is a deterministic failure that ends in `ScanFailed` with an alarm and no retry; neither shared exception gains a marker.

### Documents erasure (`POST /api/v1/documents/{id}/erase`)

The operator's erasure by key destruction (`document.erase`, ADMIN only). **Two problem types, both on the existing `ServiceUnavailable` marker**, so no marker is added and the drift gate does not fire; this table is the manual NFR26 record. Both are 5xx on purpose: an operator who cannot erase is an operational fault, so both reach Sentry, and neither carries a context, so no problem body names an id or a scope. They differ because the remedy does: `erasure-ledger-unavailable` says nothing was erased and the same request can be sent again, whereas `erasure-outcome-unknown` says the ledger write timed out (or the erasure transaction failed after the entry was durable), this call erased nothing, **and the erasure may still complete** (an entry that landed is finished by the completion sweep), so the caller checks the document before sending it again.

| Situation | Answer | Source |
|---|---|---|
| The ledger entry is certainly not durable: restic exited at once (no repository or password configured, a refused credential, a missing binary) | **503 `erasure-ledger-unavailable`** (`ServiceUnavailable`); the document, its key and its custody are untouched | `ErasureLedgerUnavailable`, from `LedgerWriteFailed` in `EraseDocument` |
| The ledger write ran out of time (10 s), so whether the entry landed is unknown — an **unreachable ledger host is this case**, because restic retries a refused connection with backoff until the deadline — or the erasure transaction failed once the entry was durable (a lock or statement timeout, a keystore or database fault) | **503 `erasure-outcome-unknown`** (`ServiceUnavailable`); this call erased nothing and the completion sweep finishes a landed entry | `ErasureOutcomeUnknown`, from `LedgerWriteTimedOut` or from any failure of `ApplyErasure` in `EraseDocument` |
| The caller's `currentPassword` is wrong | **403 `invalid-current-password`**, after spending the shared per-identity budget and before any ledger write; nothing is written | `ProveActorPassword` in `EraseDocumentController` |
| `currentPassword` is missing or blank | **422 `validation-failed`** | `EraseDocumentRequest` |
| Erasure of a document that is already `Erased` | **200** with the document in `erased`, as the first call answered; no ledger write, no custody row, no second tombstone | `EraseDocument` |
| Erasure of a document that does not exist | **404 `document-not-found`** (`NotFound`), before any ledger write | `DocumentNotFound` |
| Erasure with an id that is not a UUID | **400 `invalid-uuid`** (`InvalidInput`), before any lookup | `Uuid::ensure()` in `EraseDocumentController` |
| Erasure with a `reason` outside `data_subject_request`, `legal_obligation`, `uploaded_in_error`, `retention_expired` (`ledger-replay` and `ledger-completion` included), no `reason`, or any member the payload does not declare | **422 `validation-failed`** with `violations[]`, at mapping, before the use case | `EraseDocumentRequest`, `#[StrictRequestPayload]` |
| Erasure without `document.erase` (only the ADMIN wildcard holds it) | **403 `forbidden`**, nothing written | `#[IsGranted(DocumentPermission::ERASE)]` |

While the erasure-ledger override is set the read routes, the preview included, answer **410 `gone`** (see their sections); erasure is a write and is not gated by it, because it is how an operator finishes what the ledger names.

### Documents read (`GET /api/v1/documents/{id}/content`)

The audited read of a `Ready` document's original (`document.download`, ADMIN only). Every refusal and every integrity failure is decided **before the first byte**, so a client that checks `response.ok` before saving can show the problem. No marker is added: `Gone` and `NotFound`/`Conflict` are reused, and `document-integrity-failure` is deliberately marker-less. The read boundary is `ReadDocument`, which translates the sealed layer's exceptions (neither gains a marker; see the next section).

| Situation | Answer | Source |
|---|---|---|
| `{id}` not a UUID | **400 `invalid-uuid`** (`InvalidInput`), before any lookup | `Uuid::ensure()` in `ReadDocumentController` |
| Caller lacks `document.download` (every role but ADMIN) | **403 `forbidden`**, no audit row | `#[IsGranted(DocumentPermission::DOWNLOAD)]` |
| `Sec-Fetch-Site` present and not `same-origin` (a link on another site) | **403 `forbidden`**, before any lookup; no audit row | `SameOriginFetch` |
| Reads switched off (`documents.read_enabled` false) | **404 `not-found`**, after the firewall and the voter; no audit row | `ReadDocumentController` |
| The erasure ledger's override is set | **410 `gone`**, whatever the switch says | `ErasureLedgerOverride`, `DocumentGone` |
| No row | **404 `document-not-found`** (`NotFound`) | `DocumentNotFound` |
| Row `Erased` | **410 `gone`**, no alarm | `DocumentGone` |
| Any other state but `Ready` | **409 `document-not-readable`** (`Conflict`); this route mints no type for it | `Document::assertReadable()` |
| Key destroyed under a row that is not `Erased` | **410 `gone`** plus an `error` alarm on the `observability` channel (`documentId`, `reason`) | `DocumentGone` via `ReadDocument` |
| An erasure committed between the snapshot and the open (the re-read says `Erased`) | **410 `gone`**, **no** alarm | `ReadDocument::refusal()` |
| Object missing, chunk fails authentication, or digest or size no longer match the row; row not `Erased` | **500 `document-integrity-failure`**, no bytes sent, alarm; **marker-less, so it reaches Sentry** | `DocumentIntegrityFailure` |
| Audit write fails | **5xx**, no byte sent (`security` level propagates) | `AuditLogger` |
| Object differs between verification and transfer | no status: the transfer is aborted and alarmed; the last byte is withheld, so the body ends one byte short of `Content-Length` | `DocumentTransfer::sendTo()` |

The stream holds one PHP thread for the whole transfer and the edge asks the client for the pace an upload is held to (60 s plus 256 KiB/s, a `write_timeout` with a rate on this route), so one that stops reading, or reads a trickle, is cut off. PHP's own time limit is re-armed at every chunk above what the largest original is given (460 s), so its fatal never comes first.

`DocumentGone` (type `gone`) and `UploadGone` share the slug on purpose: both say "stop retrying and start over". It carries no id, scope or cause. `StreamTransferFailed` and a storage fault before the first byte stay untranslated (5xx): they are not a verdict on the document.

### Documents preview (`GET /api/v1/documents/{id}/preview/{page}`)

One of the first ten pages of a `Ready` document as an image (`document.download`, ADMIN only), rendered on its first view by the `renderer` sidecar and kept as a dependent derivative; a later view reads the kept page. The whole page is verified and audited before the response is built, so every refusal below is a Problem Details answer. The first view is a read of the sealed original: `api/src/Documents/Document/Application/Preview/PreviewDocument.php` is a registered reader of the crypto read boundary and translates `dek-destroyed` and `decryption-failed` exactly as the read above does (410 `gone`, and the marker-less 500 `document-integrity-failure`), and neither outcome leaves the renderer anything it renders.

| Situation | Answer | Source |
|---|---|---|
| `{id}` not a UUID | **400 `invalid-uuid`** (`InvalidInput`), before any lookup | `Uuid::ensure()` in `PreviewDocumentController` |
| `{page}` not a whole number from 1 to 10 (a sign, a leading zero, a fraction) | **400 `invalid-preview-page`** (`InvalidInput`), before any lookup | `InvalidPreviewPage` |
| Caller lacks `document.download` | **403 `forbidden`**, no audit row | `#[IsGranted(DocumentPermission::DOWNLOAD)]` |
| The erasure ledger's override is set | **410 `gone`**, whatever the switch says | `ErasureLedgerOverride`, `DocumentGone` |
| Reads switched off (`documents.read_enabled` false) | **404 `not-found`**, after the firewall and the voter | `PreviewDocumentController` |
| No row / row `Erased` (even while its kept page still awaits the release sweep) / any other state but `Ready` | **404 `document-not-found`** / **410 `gone`** / **409 `document-not-readable`** | as the read |
| The original does not start with `%PDF-` (a PDF with bytes before its signature included: PDF only, strictly), cannot be rendered (damaged, encrypted), passed a rendering limit, or the renderer's answer does not decode as an image | **404 `preview-unavailable`** (`NotFound`); the cause is one `notice` line on `observability` (`documentId`, `page`, `reason`) and never in the answer | `PreviewUnavailable` |
| The document has fewer pages than `{page}` | **404 `preview-page-not-found`** (`NotFound`) | `PreviewPageNotFound` |
| The renderer is unreachable, busy or failed mid-exchange; another request is still rendering the document after a two-second wait; two documents are already being rendered; the images pipeline could not process the rendered image; or a kept page's bytes are gone and its release was requested | **503 `preview-renderer-unavailable`** (`ServiceUnavailable`, reaches Sentry) with **`Retry-After: 5`**, the one 503 of this API that names a delay (`PreviewRetryAfter`, scoped to this route); says nothing about the document | `PreviewRendererUnavailable` |
| The transfer of the original fails for a reason of its own (a storage read that breaks or stalls, before the first chunk included) | **500 `stream-transfer-failed`**, untranslated, as on the read | `StreamTransferFailed` |
| The document was erased, or left `Ready`, while the view waited or its page was being rendered | **410 `gone`** / **409 `document-not-readable`**; a page being rendered is discarded and a kept one is not served — the row is read again once the page is in hand | `PreviewDocument` |
| Key destroyed under a live row; object missing, failed authentication, size or digest mismatch | **410 `gone`** with an alarm / **500 `document-integrity-failure`** with an alarm; the renderer is never asked for the page | `PreviewDocument::refusal()` |
| The kept page fails its own digest, or is too large to serve | **500**, as the image read route answers it; never released | `CanonicalImageFinder::findDerivative()` |
| Audit write fails | **5xx**, no byte sent | `AuditLogger` |

A successful answer carries the images pipeline's media type, `X-Content-Type-Options: nosniff`, `Content-Security-Policy: default-src 'none'; sandbox`, `Cross-Origin-Resource-Policy: same-origin` and `Cache-Control: no-store`, and writes one `DOCUMENT_PREVIEW_READ` audit row (level `security`, the page as metadata) per view, first or reused. `HEAD` is refused (405) before anything is rendered.

### Documents listing (`GET /api/v1/documents`, `GET /api/v1/documents/{id}/custody`)

The metadata of documents and one document's ordered custody trail (`document.custody`, ADMIN only). **No marker and no problem type is minted**: `Gone`, `NotFound`, `InvalidInput` and the `validation-failed` of the existing query mapping are reused. An unopenable sealed filename is never an error: the item's `name` is `null` and the page answers 200, so a destroyed key, a failed authentication or a corrupt key row on one document can neither fail the page nor reach another document. The alarm for those is a scheduled report, not a per-request line (below).

| Situation | Answer | Source |
|---|---|---|
| `{id}` of the trail not a UUID | **400 `invalid-uuid`** (`InvalidInput`), before any lookup | `Uuid::ensure()` in `DocumentCustodyController` |
| Caller lacks `document.custody` (every role but ADMIN), or no session | **403 `forbidden`** / **401**, nothing read | `#[IsGranted(DocumentPermission::CUSTODY)]` |
| HEAD on either route | **405**, before anything is opened | both controllers |
| The erasure ledger's override is set | **410 `gone`** on both routes, for any well-formed id and before any lookup (a malformed trail id is still 400 first) (an erased document's key is back after a restore without the ledger, and its name would open). `documents.read_enabled` does **not** gate them: they serve no bytes | `ErasureLedgerOverride`, `DocumentGone` |
| Trail of an unknown document, on any page | **404 `document-not-found`** (`NotFound`) | `DocumentNotFound` |
| Trail of an `Erased` document | **200**, its custody rows kept, `name: null` | `ReadCustodyTrail` |
| `afterSeq` negative, not an integer or past the `seq` column's range; `limit` below 1 or above 100; listing `limit` above 100, a malformed cursor or an unknown filter | **422 `validation-failed`** (or the search family's own types) | `CustodyTrailQuery`, `SearchQuery` |
| A name that does not open (destroyed or never-minted key, failed authentication, corrupt key row) | **200**, that item's `name` is `null`; no log line from the request | `DocumentNameOpener` |
| Keystore or database outage while opening a page | **5xx**, no partial page | untranslated |

Every response carries `Cache-Control: no-store` (it holds names). The trail's `actorId` is `null` for the system and the nil UUID for a person since erased: a marker, never a user. The trail is paged by `afterSeq` (the last `seq` held) and `limit`; its document metadata and `name` ride the first page only, so a later page costs no keystore query. The routes write only the generic access-log row (the trail's names the document as its resource and carries no name, digest or custody actor, and names the ADMIN who read it as every audit row does): no `DOCUMENT_READ`-class row exists for a listing, which `PRODUCTION_SECURITY_CHECKLIST.md` §7 records.

The listing opens sealed names through `api/src/Documents/Document/Application/Listing/DocumentNameOpener.php`, a registered reader of the crypto read boundary (`make php.lint.crypto-read-boundary`): it asks `EnvelopeEncryptor::decryptMany()` for a whole page at once, so `dek-destroyed` and `decryption-failed` come back as per-document values, never thrown; the first is the expected post-erasure outcome and the second an integrity signal, and both list `name: null`. The alarm is `ReportDocumentNamesHandler`, a daily scheduled report that opens the names of non-`Erased` documents through the same opener and writes ONE line on the `observability` channel per run with the count per cause (`key-missing`, `decryption-failed`, `unreadable`), the number examined, whether it finished and the first 20 failing document ids — an `error` when a name failed, a `warning` with zero counts when none did but the run did not finish — never a filename, scope or actor. Neither shared exception gains a marker.

### Documents versioning (`POST /api/v1/documents/{id}/versions`, `GET /api/v1/documents/series/{seriesId}`, `POST /api/v1/documents/series/{seriesId}/erase`)

A new version is the declare and PUT above with a predecessor named in the path; the series page and the series erasure reuse the listing's and the erasure's answers. **Three problem types, all on the existing `Conflict` marker**, so no marker is added and the drift gate does not fire; this table is the manual NFR26 record. None carries a context, so no problem body names a predecessor, a sibling or a state, and an absent predecessor answers exactly like one that is not `Ready` (the declare is gated by `document.write` and `document.version` — MANAGER and ADMIN — and a caller who may not read documents reaches only the ones it uploaded, so that refusal is also what a predecessor outside the caller's reach answers and must not be an existence oracle; `document-version-slot-taken` and `document-series-closed` are told only to a caller who uploaded the predecessor or may read it, ADR `documents-custody-log.md` D12). All three are decided twice — early at the declare, without a lock, and authoritatively under the series lock at the commit (ADR `documents-custody-log.md` D12) — and none is retried by the server. A slot conflict can be a false one, which a concurrent erasure or quarantine frees a moment later and the caller resolves by declaring again; `document-series-closed` is final for the caller, since no caller opens a series its erasure closed: only that erasure does, and only when its first ledger write failed with nothing erased, so a client that retries after the 503 may succeed but one that retries the 409 alone has no reason to.

| Situation | Answer | Source |
|---|---|---|
| New version of a predecessor that does not exist or is not `Ready` (at the declare, or found so under the lock at the commit) | **409 `document-predecessor-not-ready`** (`Conflict`); at the commit the upload is aborted like any refused commit (staged object deleted, intent expired, scope tombstoned by the reaper) | `PredecessorNotReady`, from `DeclareUpload::declareVersion()`, `CommitUpload` or `Document::succeed()` |
| New version of a predecessor that a live version (`Received`, `Scanning`, `Ready`) already succeeds, anywhere below it | **409 `document-version-slot-taken`** (`Conflict`); at the commit, the same abort | `VersionSlotTaken` |
| New version by a caller lacking `document.write` or `document.version` (EDITOR holds only the first; VIEWER neither) | **403 `forbidden`** (`AccessDenied`), before any lookup and before the declare budget | `#[IsGranted]` ×2 on `DeclareVersionController` |
| New version with no session | **401 `unauthenticated`**, before the controller is reached | the firewall's default-deny `access_control`, through `UnauthenticatedAccessListener` |
| New version while `documents.ingest_enabled` is false | **404 `not-found`** for every caller, before authentication, so ahead of the 401 and the 403 | `DocumentsIngestGate` |
| New version of a predecessor the caller neither uploaded nor may read (`document.download`), whatever its state, its series or its slot | **409 `document-predecessor-not-ready`**, the answer and the body of an absent predecessor; no intent is created | `VersionReach`, in `DeclareUpload::declareVersion()` |
| New version with `{id}` not a UUID | **400 `invalid-uuid`** (`InvalidInput`), before any lookup | `Uuid::ensure()` in `DeclareVersionController` |
| Key reused with a different predecessor (or a first-version key replayed as a version) | **409 `idempotency-key-conflict`** (`Conflict`), as for any other differing parameter | `IdempotencyKeyConflict` |
| Re-scan of a failed version whose predecessor is `Erased`, in a series that is not closed | **409 `document-predecessor-not-ready`** (`Conflict`); nothing changes | `PredecessorNotReady`, from `RescanDocument` |
| New version of a predecessor in a series whose erasure has begun, whatever the predecessor's state (at the declare, or under the lock at the commit), or re-scan of any failed version of such a series, a first version included | **409 `document-series-closed`** (`Conflict`); at the commit the upload is aborted like any refused commit, at the re-scan nothing changes | `SeriesClosed`, from `DeclareUpload::declareVersion()` and `TakeVersionSlot` (`CommitUpload`, `RescanDocument`) |
| Re-scan of a failed version whose slot another live version holds | **409 `document-version-slot-taken`** (`Conflict`); nothing changes | `VersionSlotTaken`, from `RescanDocument` |
| Series page or series erasure of a series no document belongs to (the series id is its first version's id) | **404 `document-not-found`** (`NotFound`), before any ledger write | `DocumentNotFound` |
| Series page with `afterId` empty or not a UUID, or `limit` below 1 or above 100 | **422 `validation-failed`** | `DocumentSeriesQuery` |
| Series page while the erasure ledger's override is set | **410 `gone`**, for any well-formed id and before any lookup, as the listing | `ErasureLedgerOverride`, `DocumentGone` |
| Series erasure: every refusal of the single erasure (wrong or missing password, reason outside the list, no `document.erase`) | as the erasure table above, before any ledger write | `EraseDocumentSeriesController` |
| Series erasure: a version's ledger write or transaction fails, or the closing of the series waits past 5 s for a new version or a reopen that holds it | **503 `document-series-erasure-stopped`** (`ServiceUnavailable`), whichever it was and whatever was erased before: the run stopped, versions may remain, and the caller repeats until `remaining` is empty. The single erasure's two types never answer here, because their titles ("nothing was erased", "may still complete") would be false of the other versions. Versions already erased stay erased; the ones after the failure were never started; one whose ledger entry landed is finished by the completion sweep. A closing refused erases nothing. A series this call closed is opened again only when its first version's entry was certainly not durable and nothing was erased | [`SeriesErasureStopped`](../api/src/Documents/Document/Domain/Exception/SeriesErasureStopped.php), by `EraseDocument::eraseSeries()` and `DbalDocumentVersionSlots` |

A series page carries no name and opens no key; its `uploaderId` is `null` for an `Erased` version and the nil UUID for an uploader since erased. Every response carries `Cache-Control: no-store`. A series erasure answers **200** with `erased` (this call, newest first) and `remaining` (still not `Erased` when it finished); a repeat over an erased series answers both empty. **The series is erased only when `remaining` is empty.** A run starts no version after 15 s (`ErasureLimits::SERIES_START_BUDGET_SECONDS`), always starts one, and leaves the series closed, so the caller repeats the request until nothing remains. **Each repeat is a new proof**: the password again and, for an administrator with a second factor, a NEW code — the same one is refused with 403 and still spends an attempt. Each has its own budget of 10 per 15 minutes, shared: the password's with every route that re-proves it, the code's with the sign-in. So at most ten repeats fit in 15 minutes, one per code (30 s), and an administrator who spends them all cannot pass a second step at sign-in until the window moves. A version that fails is met first again by every repeat, since the order is newest first; the older ones are erased meanwhile with `POST /api/v1/documents/{id}/erase`. The budget bounds the start: an answer normally takes under 30 s even when the last ledger write uses its whole 10 s, and 145 s plus the lookups and listings if every wait and statement of the last version and the final closing runs to its own bound, so a client that must read every answer waits 175 s, the limit PHP is given on this route (155 s on the single erasure).

### Bank-account evidence (`POST`/`GET /api/v1/backoffice/bank-accounts/{id}/evidence`, `DELETE /api/v1/backoffice/bank-accounts/{id}`)

Attaching a document already filed through the Documents upload to a bank account, listing an account's evidence (`bankAccount.attachEvidence` / `bankAccount.readEvidence`, ADMIN only), and the refusal the account's deletion and its subject's erasure share. **No marker is minted**: five `type`s ride the existing `Conflict` and `InvariantViolation` markers. The kind of evidence fixes the retention terms (an ownership certificate: `contract-execution` under `legitimate-interests`, no review date), and the server checks the document against them through `DescribeEvidenceDocuments`, the seam Documents publishes.

| Situation | Answer | Source |
|---|---|---|
| `{id}` not a UUID, or a `documentId` not a UUID on the use case | **400 `invalid-uuid`** (`InvalidInput`), before any lookup | `Uuid::ensure()` in `AttachBankAccountEvidence` / `BankAccountFinder` |
| Body without `documentId` or `kind`, `documentId` malformed in the body, or an unknown `kind` | **422 `validation-failed`** | `AttachBankAccountEvidenceCommand` |
| Caller lacks the permission (every role but ADMIN), or no session | **403 `forbidden`** / **401**, nothing read | `#[IsGranted(BankAccountPermission::…)]` |
| Unknown account | **404 `bank-account-not-found`** (`NotFound`), before the document is looked at | `BankAccountNotFoundException` |
| The document does not exist, is `erased` or is `quarantined` | **422 `bank-account-evidence-unavailable`** (`InvariantViolation`), one answer for the three | `EvidenceDocumentUnavailable` |
| The document was filed under other retention terms | **422 `bank-account-evidence-retention-mismatch`** (`InvariantViolation`); `kind`, `retentionReason` and `legalBasis` carry the terms the kind requires, never the document's own | `EvidenceRetentionMismatch` |
| The document is already attached to the account (in any spelling of its id) | **409 `bank-account-evidence-already-attached`** (`Conflict`), from the check under the account's row lock or from the table's `UNIQUE` | `EvidenceAlreadyAttached` |
| The document is already the evidence of **another** account (a document proves one account: `UNIQUE (document_id)`) | **409 `bank-account-evidence-attached-elsewhere`** (`Conflict`), naming no account. Two concurrent attaches of one document to two accounts take different row locks, so the loser may meet the table's `UNIQUE` instead and get `bank-account-evidence-already-attached` | `EvidenceAttachedElsewhere` |
| The erasure ledger's override is set | **410 `gone`** on the attach and on a non-empty listing. A deletion or subject erasure is **not** refused by it: it reads states only (`DescribeEvidenceDocuments::statesOf()`), and a restore without the ledger can only make an erased document look live, so it errs toward the 409 | `DescribeEvidenceDocuments`, `DocumentGone` |
| Deleting an account (or erasing its subject) while a linked document is not `erased` | **409 `bank-account-has-live-evidence`** (`Conflict`); `liveDocuments` counts them and nothing names them; nothing is removed or destroyed. Each document is erased through its own route first (ADMIN, `document.erase`). A MANAGER, who holds `bankAccount.delete` but neither `bankAccount.readEvidence` nor `document.erase`, gets the same count: accepted, since a number of linked documents names nothing, and the refusal is what tells them to ask an administrator | `BankAccountHasLiveEvidence`, `LiveEvidenceGuard` |
| HEAD on the listing | **405**, before anything is opened | `BankAccountEvidenceListController` |

Every response of the two evidence routes carries `Cache-Control: no-store` (they hold names). A name that does not open lists `documentName: null` and never fails the list (`DocumentNameOpener`). `EraseBankAccountSubjectCommand` reports the 409's refusal through its masked console summary, like any other failure of the use case.

### Marker-less domain exceptions (crypto-shredding & integrity guards)

Not every `DomainException` carries a marker. One of them guards the session-minting stage of the login and is graded in its table above — `SessionAdmissionUnresolvable` (`session-admission-unresolvable`); it is HTTP-reachable on every flow that signs a device in, maps to **500** by the mechanism below, and carries no context. The crypto-shredding capability (`api/src/Shared/Crypto/Domain/Exception/`) throws four deliberately **marker-less** exceptions:

| Exception | `type` | Thrown by | HTTP-reachable with real inputs today |
|-----------|--------|-----------|---------------------------------------|
| `DekDestroyed`             | `dek-destroyed`               | `ScopeKeyring` (`decrypt`, `unseal`, and the `mint` tombstone race on `encrypt`/`seal`)                | Not as itself: the Documents read translates it (below) |
| `DecryptionFailed`         | `decryption-failed`           | `ScopeKeyring::unwrap`, `SodiumEnvelopeEncryptor::decrypt`, `SodiumStreamEnvelopeEncryptor::unseal` (truncated, extended or altered stream) & `DbalKeystore::wrappedDekFor` — AEAD open / corrupt bytes | Not as itself: the Documents read translates it (below) |
| `CannotSealEmptyStream`    | `cannot-seal-empty-stream`    | `SodiumStreamEnvelopeEncryptor::seal` — a source that yields no bytes, refused before any key is minted | No             |
| `StreamTransferFailed`     | `stream-transfer-failed`      | `SodiumStreamEnvelopeEncryptor::seal`/`unseal` — a failed read, write or `fflush` on the source or sink, or a source silent for three consecutive reads without reporting end of stream | No             |
| `KeystoreLockRequiresTransaction` | `keystore-lock-requires-transaction` | `DbalKeystore::lockState` called with no transaction active                              | No             |
| `InvalidEncryptionScopeId` | `invalid-encryption-scope-id` | `EncryptionScopeId::of` on a malformed scope built from trusted internal data                          | No             |
| `InvalidKek`               | `invalid-kek`                 | `ScopeKeyring` constructor — `AUDIT_KEK` length check                                       | No (misconfig) |

Declaring no marker, they map through [`ProblemDetailsFactory`](../api/src/Shared/ErrorContract/Infrastructure/Http/ProblemDetailsFactory.php) to **500** (`firstMatchingMarker` → `null`). Each carries an explicit `TYPE`, so the wire `type` is its own identifier — **not** the `domain-error` default of the marker-less row above, which applies only when `type()` is empty (`resolveDomainType`). Being marker-less they are **not** `ClientError`: they are **not** suppressed in Sentry, log at `error` (status ≥ 500), and carry `exception_category=domain_error`. That is correct — one firing signals corrupted or tampered stored state, an integrity fault operators must see, never a client mistake.

None is HTTP-reachable with real inputs today. `InvalidKek` guards a misconfigured `AUDIT_KEK` — a *missing* key fails at boot (env resolution), while a *wrong-length* key trips on first use of the lazily-instantiated encryptor (the first audited PII mutation), surfaced as a 500; never a client input. `InvalidEncryptionScopeId` derives from trusted internal audit-resource data — a wiring fault, not client input (the audit boundary enforces UUID resource ids, so no non-UUID scope reaches this call). `DekDestroyed` / `DecryptionFailed` reach HTTP only through the write/seal path ([`PiiDiffSealer::seal`](../api/src/Shared/Audit/Infrastructure/Persistence/PiiDiffSealer.php) → `encrypt`, during the Doctrine flush of any PII-bearing mutation — the DEK unwrap and keystore read run there), and there only on corrupted stored state or a should-never-happen tombstone race — where a 500 is the right answer. The Documents read is the decrypt/read path that surfaces them as an *expected* outcome, and it translates them (the quote below); the authorized audit-trail read of Epic 3 owes the same translation when it decrypts.

Redaction: `DekDestroyed` / `DecryptionFailed` / `CannotSealEmptyStream` / `StreamTransferFailed` / `KeystoreLockRequiresTransaction` carry only `{encryptionScopeId}` (a `<ResourceType>:<uuid>` label — internal, non-PII); `InvalidKek` / `InvalidEncryptionScopeId` carry no context (the offending value is never included). Nothing here needs the redaction denylist.

The drift gate (`ErrorContractGateTest`) covers only markers under `api/src/Shared/ErrorContract/Domain/Exception/`, so it does **not** enforce this section — documenting a marker-less `DomainException` that can reach HTTP is manual discipline (see the Review checklist).

> **Translated at the read boundary, not at the exception (#418).** A read path gives `dek-destroyed` and `decryption-failed` a deliberate status of its own: `dek-destroyed` is an expected post-erasure outcome (**410 Gone**), while `decryption-failed` stays a **5xx** integrity fault, kept Sentry-visible. The read handler catches the crypto exception and throws a read-specific exception — `DocumentGone` (marker `Gone`) for the first, the marker-less `DocumentIntegrityFailure` for the second. `DekDestroyed` / `DecryptionFailed` themselves gain no marker: they are shared with the write/seal path where 500 is correct, and a 4xx marker (`extends ClientError`) would silence a real integrity fault there in Sentry. The first such boundary is the Documents read (`api/src/Documents/Document/Application/Read/ReadDocument.php`: `dek-destroyed` answers 410 `gone` with an alarm unless the re-read row is `Erased`, `decryption-failed` answers 500 `document-integrity-failure`), graded in *Documents read* above.
>
> The listing is the second reader and translates differently, because it reads a PAGE: the Documents listing (`api/src/Documents/Document/Application/Listing/DocumentNameOpener.php`) turns `dek-destroyed` and `decryption-failed` into a `null` name on that document (see *Documents listing*), never a status.
>
> The second-factor vault reads a secret no erasure leaves behind its key, so it translates both into one marker-less 500 (see *Two-step verification enrolment*).
>
> `make php.lint.crypto-read-boundary` reds the build when a file under `api/src` outside `Shared/Crypto/` calls a read method of `EnvelopeEncryptor` / `StreamEnvelopeEncryptor` (every public method that is not `encrypt`, `seal` or `destroyScope`) until it is registered with a test (a `*Test.php` functional test or a Behat `.feature`) holding both types and a single line on this page that cites the file and names `dek-destroyed`. A green proves that registration exists, not that the status chosen is right nor that the test exercises it; that stays review's to judge.

## How to add a new error

Worked example: `GET /api/backoffice/banks/{id}` with an unknown id throws, so the PWA receives a Symfony HTML error page instead of a 404 problem details body. Reaching the right body takes **no controller edit, no listener edit and no DI config**.

1. Define the domain exception under your bounded context's `Domain/Exception/` directory.
2. Have it `extends Erpify\Shared\ErrorContract\Domain\Exception\DomainException`.
3. Have it `implements` ONE of the canonical marker interfaces from the table above.
4. Throw it from your application service / domain entity.
5. If the exception mints a new `type`, give it a Spanish title in `api/translations/problems+intl-icu.es.yaml` (gate: `make php.lint.translation-coverage`).
6. Done. The listener at `ExceptionResponder` builds the body via the factory; you write zero HTTP code, you register nothing in DI.

```php
<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\NotFound;

final class BankNotFound extends DomainException implements NotFound
{
    public static function withId(string $id): self
    {
        return new self(
            type: 'bank-not-found',
            title: 'Bank not found.',
            context: ['bank_id' => $id],
        );
    }
}
```

Application handler:

```php
$bank = $this->banks->find($id) ?? throw BankNotFound::withId($id);
```

`curl -i /api/backoffice/banks/does-not-exist` returns:

```text
HTTP/1.1 404 Not Found
Content-Type: application/problem+json
Cache-Control: no-store
X-Correlation-Id: 019045c3-7b8a-7c4e-9f30-000000000001

{"type":"bank-not-found","title":"Bank not found.","status":404,
 "instance":"019045c3-7b8a-7c4e-9f31-a2b7d1e4f5c6",
 "correlation-id":"019045c3-7b8a-7c4e-9f30-000000000001",
 "bank_id":"does-not-exist"}
```

The `bank_id` extension is the `context` array, with reserved keys stripped and the redaction denylist applied.

## Who may mint a `type`

Two processes mint `type`, and until #824 nothing said so. The API mints one per domain failure
(the table above, plus `ProblemDetailsFactory`'s marker and status defaults). The **client** mints
four, for failures that never reached a server and therefore have no API problem to carry:

| `type`                        | Minted when                                                       | `status` |
|-------------------------------|--------------------------------------------------------------------|----------|
| `network-error`               | `fetch` rejected — offline, DNS, CORS, server down. Never sent.     | `0`      |
| `request-timeout`             | the client aborted its own request. **May have been received and applied.** | `0`      |
| `session-change-busy`         | a change of session waited too long for another one to end. Never sent. | `0`      |
| `malformed-response-envelope` | a 2xx body failed its `ResponseGuard`                               | the 2xx  |

The rule: **these four names belong to the client, and the API mints none of them.** No prefix and
no registry — a `type` is an opaque category identifier, and prefixing `client:` would read as a URI
scheme that does not exist while showing up in every `data-problem-type` selector and in the UI.

What makes it worth stating is the collision, not the aesthetics. A 408/504 marker claiming
`request-timeout` is a plausible next addition here; the moment it exists, a client-minted and a
server-minted problem are indistinguishable to the `data-problem-type` selectors and to the four
`switch (problem.type)` sites under `pwa/src/app/backoffice/**`, so a caller picks a recovery action
from a name that means two different things. Adding another client-minted type means adding it to
`pwa/src/context/shared/http-client/domain/HttpClient.ts` with its `ProblemDetails.type` doc comment,
to this table, and to the error gallery.

Gate: `pwa/tests/client-minted-problem-types.test.ts` — it derives the names from the constants
(never a hand-kept list), fails when the API names one of them anywhere under `api/src`, when a
constant is declared without the doc marker, and when the gallery has no exemplar. It matches the
**quoted literal**, not the literal in type position: `type: 'x'` is only how a `DomainException`
subclass spells it, while the factory spells its defaults `Marker::class => 'x'`, and a
position-matching check was measured passing over a planted collision in that second family. It runs
in the PWA suite because the namespace is the PWA's; an API developer therefore sees it in CI rather
than in `make php.quality`.

`status: 0` is a client sentinel and never appears on the wire. `ProblemDisplay` prints a pill from
the status, and status 0 is the one case where it reads the `type` as well: `request-timeout` renders
**Timed out**, everything else at status 0 renders **No response** — which is accurate for a transport
failure and the opposite of what a timeout means.

The client words these three itself, from its own catalogue (`pwa/messages/*/errors.json`), when it shows them; a
problem the API minted is shown as received and never translated a second time. The minted object keeps its English
text, which is what "Copy JSON" gives. The language a received problem is declared in is the one its
`Content-Language` states; with no header, or one outside `en` and `es`, and for any problem the client built itself,
it is English.

## PWA consumption example

A form creating bank accounts can hit validation failures, not-found, forbidden and unexpected 500s. The client routes on `body.type` (FR44 — `type` is the contract-level signal; status is the transport-level signal):

```ts
const res = await fetch(`/api/backoffice/banks/${id}`);
if (!res.ok) {
  const problem = await res.json();
  switch (problem.type) {
    case 'validation-failed':
      // render field errors from problem.violations
      return showFieldErrors(problem.violations);
    case 'unauthenticated':
      return redirectToLogin();
    case 'bank-not-found':
      return showNotFoundUi();
    case 'forbidden':
      return showAccessDenied();
    default:
      // 4xx → toast with title + Error ID for support
      // 5xx → generic "something went wrong, Error ID: ..."
      return showToast(problem.title, problem.instance);
  }
}
```

When QA reports an intermittent 500, `problem.instance` pasted into the ticket locates the single log line by `instance=`; its `correlation_id` then yields the full request trail. Client-side error handling changes only when new `type` identifiers appear.

## Extending the redaction denylist

The denylist of context keys stripped before serialization lives at [`api/src/Shared/ErrorContract/Application/RedactionDenylist.php`](../api/src/Shared/ErrorContract/Application/RedactionDenylist.php) — the `RedactionDenylist::KEYS` constant. Match scope is exact-key, case-insensitive ASCII, single-level (no recursion into nested arrays). **Strip semantics, not sentinel** — a denylisted key is removed entirely; its value is NOT replaced with `[redacted]`. The presence of a key labelled `password` is itself a signal.

Procedure to add a key:

1. Append the new (lowercase ASCII) key to `RedactionDenylist::KEYS`.
2. Add four parameterised rows to `RedactionDenylistTest::denylistCasingProvider` (lower / upper / title / mixed casing).
3. Run `make php.unit c='--filter RedactionDenylist'`. The assertion `testDataProviderRowCountMatchesKeysCountTimesFour` fails CI if the rows are missing (NFR8).
4. Update this section if the procedure itself changes.

The denylist is applied AFTER the reserved-key `unset()` layer and BEFORE the whitelist branch, so a denylisted `JsonSerializable` value cannot survive via the whitelist (`ProblemDetailsFactory::redactKeys()`).

## Redacting the logged `request_uri`

`RedactionDenylist` matches KEY names of a map and never looks inside a value, so it cannot protect a log field whose VALUE is built from caller-controlled bytes. Two are: `request_uri`, and `exception_message` when a validation failure is in the throwable chain (see the per-error log line above). `request_uri` goes through [`api/src/Shared/ErrorContract/Application/RequestUriRedaction.php`](../api/src/Shared/ErrorContract/Application/RequestUriRedaction.php) on **both** emission paths — `buildLogContext()` and `emitLastResort()`. What it redacts:

| Key                            | Match                | Why                                                              |
|--------------------------------|----------------------|------------------------------------------------------------------|
| `RedactionDenylist::KEYS`      | substring, ci        | secrets — `?token=<id>.<secret>`, Mercure's `?authorization=`     |
| `actorId`, `resourceId`        | exact, ci            | person ids; the audit screen filters by them                      |
| `correlationId`                | exact, ci            | not a person id — one names a single request                      |
| `filters[N][value]`, `…[value][]` | pattern           | the positional search grammar carries the same ids to the API     |
| `after`, `before` (also `after[]`, `before[0]`) | exact, ci, any array suffix | the keyset cursor — sealed, so it names nobody; withheld as a bearer of a list position and as the control that holds if a format stops being opaque |

**Sentinel (`REDACTED`), not strip** — the opposite of the map denylist, deliberately: a URI's diagnostic value is its shape, so `filters[0][field]=actorId` survives while its value does not, and an operator can still tell a filtered request from an unfiltered one. The access log no longer participates in this vocabulary — it keeps no query string at all — so the sentinel's job here is entirely to keep the per-error line readable.

The sink is what makes this a leak rather than verbosity: in prod Monolog writes to `php://stderr` behind `fingers_crossed`, so one 5xx flushes the buffered WARNING lines of unrelated 4xx into the json-file Docker driver — bounded by size, still no TTL, no owner of erasure. A person id landing there outlives the erasure the application confirmed to the subject.

The identity axes are **not** folded into `RedactionDenylist::KEYS`: that list is substring-matched against problem-details extension keys too, and `actorId`/`resourceId`/`correlationId` are Resource DTO property names, so adding them there would silently start stripping fields out of response bodies. Adding a key here means extending `RequestUriRedaction::IDENTITY_KEYS` plus a row in `RequestUriRedactionTest::provideRedactedCases`. The cursor keys are `RequestUriRedaction::CURSOR_KEYS`, mirrored by the PWA's `CURSOR_KEYS` and held equal by `RedactionVocabularyParityTest`.

### What a key is reduced to before it is matched

An axis is matched **whole**, so the match has to run against what the key names rather than against the bytes the caller chose to spell it with. Two reductions run first, both in the over-matching direction, because over-redacting a log costs a diagnostic while under-redacting it costs an identifier that outlives its own erasure:

- **Padding is stripped** (`RequestUriRedaction::PADDING_BYTES`: whitespace and control bytes). Without it `?actorId%00=`, `?actorId%0A=`, `?actorId%20=` and `?actor+Id=` each miss the whole match. Such a request answers 4xx — no DTO property carries the padded name — and 4xx is precisely what the `fingers_crossed` buffer holds and flushes on the next 5xx, so the value reaches the sink regardless of the status.
- **The key is decoded repeatedly**, up to `MAX_DECODE_PASSES` (five `urldecode` calls, so six candidate forms), because the positional grammar travels percent-encoded and a caller may wrap it further. The reduced form is what the next decoding starts from, not merely what the comparison sees: `%250%0A0actorId` only heals into a decodable escape once the padding is gone. **A nested URI carried in a VALUE is decoded the same way** (`decodeUntilQuerySurfaces`) — an asymmetry where the key was read through six forms and the value through one let `?next=%252F…%253FactorId%253D<id>` through untouched.

**Declared residual — a trailing malformed escape.** `?actorId%=`, `?actorId%zz=` and `?filters%5B0%5D%5Bvalue%5D%=` are not redacted by any of the three sinks: PHP's `urldecode` leaves the invalid bytes and converges, and the PWA's `decodeURIComponent` throws and the catch returns the unreduced candidate. `?token%=` survives only because the denylist is substring-matched, which is not a rule that generalises. This is declared rather than closed because healing arbitrary malformed escapes means guessing what the caller meant, and a wrong guess redacts real parameters; it is listed here so the next reader finds it stated rather than discovering it.

### Two sinks hold this vocabulary; the third stopped needing one

`RequestUriRedaction` (per-error log line) and `pwa/src/context/shared/observability/domain/redaction.ts` (Sentry event) hold it, and neither imports the other.

**The API and the PWA reduce identically** — same padding class, same `MAX_DECODE_PASSES`, same `MAX_NESTED_URI_DEPTH`, and the value decoded until a query surfaces on both. A level or a decoding one side performs and the other does not is not a smaller guarantee; it is the same identifier kept out of one sink and let into the other, and Sentry's retention is reached by no erasure path either.

**Caddy was never able to be held to that, so it stopped trying.** Its `format filter` matches a parameter name literally: no wildcard, no normalisation, no decoding. That was not a smaller version of this rule but a different kind of thing, and it failed in the direction that matters — `?actorId%00=<id>`, `?actor+Id=<id>`, `?filters%255B0%255D%255Bvalue%255D=<id>` and, measured against the running stack, the `in` operator's ordinary `filters[0][value][]=<address>` all reached the access log **in clear** while both other sinks redacted them. The access log now drops the query string whole (`api/frankenphp/Caddyfile`), so it holds no vocabulary that can drift from these two. That closes the enumeration's residuals — the trailing malformed escape above included, on that sink only — and spends the access log's ability to say which field or operator a request used; the decision and its cost are recorded in `PRODUCTION_SECURITY_CHECKLIST.md` §7.

`RedactionVocabularyParityTest` fails when the identity axes diverge between the two deployables. It compares vocabularies only — not the two search-value patterns, the two denylists, or the bounds, all mirrored by hand. The access log is held instead by two gates of its own: `CaddyfileAccessLogRedactionGateTest` reads the file, and `AccessLogQueryContainmentGateTest` sends nine spellings of a value through the running Caddy and asserts none survives into the line it wrote.

## Environment-aware `debug` extension

Behavior is keyed off `%kernel.environment%` (injected via `#[Autowire('%kernel.environment%')]` — never `$_ENV` / `getenv()`). The decision lives in `ProblemDetailsFactory::buildDebugExtension()` and `resolveDebugMode()`.

| Env                                                         | `debug` extension shape                                                                                                                              |
|-------------------------------------------------------------|------------------------------------------------------------------------------------------------------------------------------------------------------|
| `dev`                                                       | full: `exception_class`, `message`, `file`, `line`, `previous_chain` (cycle-safe walk of `getPrevious()`)                                            |
| `test`                                                      | full (same as `dev`)                                                                                                                                 |
| `staging`                                                   | minimal: `exception_class` + `message` only (no `file`, no `line`, no chain)                                                                         |
| `prod`                                                      | omitted entirely; the terminal `unhandled-exception` branch's `title` is replaced by the safe literal `"An unexpected error occurred."` (FR35, NFR7) |
| anything else (`'ci'`, `'production'`, empty, uppercase, …) | falls through to `prod` semantics (default-deny — NFR13)                                                                                             |

Anonymous-class FQCNs are sanitised (`\0/path:line$N` suffix stripped) so the embedded path cannot leak through `exception_class` in staging mode (`ProblemDetailsFactory::sanitiseExceptionClass()`).

## Observability: `instance` vs `correlation-id` (FR49)

Two UUIDv7 identifiers, two different scopes — distinguishing them is the difference between debugging one failure and tracing one request.

- **`instance`** — UUIDv7 minted per **ERROR**. One per failure event. Source: `ExceptionResponder::__invoke` mints it fresh every time it builds a body. Use it to **grep the single log line for that one failure**. End users can cite it from a PWA toast (Journey 3 — Priya's 3am pager) so support can find the exact server-side record.
- **`correlation-id`** — UUIDv7 minted per **REQUEST**. Source: `CorrelationIdListener::__invoke` (`kernel.request`, priority `1024`). **Always minted by the server: an inbound `X-Correlation-Id` is ignored, not validated.** The same value becomes the `correlation_id` column of every `audit_log` row the request writes (except the row recording an erasure, and until an erasure anonymises the row: both hold `NULL`), and the back office renders it per row and pivots the forensic trail on it ("Follow this correlation") — so a caller able to choose it could collapse unrelated rows under one identifier, or file their own rows under another request's, and no check applied to a single request can tell a reused id from a fresh one. Mirrored in the body's `correlation-id` field and written to the `X-Correlation-Id` response header. Every log record carries it as `extra.correlation_id`, written by `CorrelationIdProcessor` on every channel; `ExceptionResponder`'s error line and `SearchObservabilityListener`'s `observability` lines also name it in their own context, and the two cannot differ: both, like the problem body, ask the same `CorrelationContext` the processor asks, and an exception raised in a sub-request reports its main request's id. The one case where the body and the `X-Correlation-Id` header name different values is a main request that never reached `CorrelationIdListener` (a listener above priority `1024` failed first): the body then carries the process's id and the header one minted for the response. That process id is not shared across clients: the kernel resets its services before every main request after the first, so it is minted afresh for each one; only a worker's first request shares it with what the process wrote while starting. It does not stop at the response: a message the request queues carries it across the transport, so the worker's records, the audit rows a handler writes and the `event_store` row of each published event share it — see [`architecture-api.md`](architecture-api.md) → *Async & messaging*. A caller needing distributed tracing needs an identifier of its own rather than authority over this one.

Per-error log line context (one PSR-3 write per error, default `app` channel):

```text
instance, correlation_id, type, status,
exception_class, exception_category, exception_message,
request_uri, request_method
```

`exception_message` is the throwable's own message unless a `ValidationFailedException` is found
anywhere in the `getPrevious()` chain — the chain and not the top-level type, because
`#[MapRequestPayload]` throws an `HttpException(422)` wrapping it whose own message is the violation
list already imploded, and that is the shape every command DTO produces. When one is found the field
becomes `<validated type>: N violation(s) on <path> (<constraint code>), …`, bounded in path length
and violation count.
The reason is that a validation failure's message is its whole violation list rendered, and a
violation message is interpolated with the values it is about — i.e. the request payload. This
application's payloads carry a natural person's IBAN, holder name and alias, and a log file is a
sink no erasure path reaches, so the values are what does not get written. Which fields failed is
shape, not payload: it is what makes the record diagnostic and it survives. `RedactionDenylist`
cannot cover this — it strips by KEY, and the key here is `exception_message` (see *Redaction*).
The client still receives the violation messages through `violations[]` (subject to the body cap
documented above, which pops from the tail); the constraint
messages themselves are what must avoid interpolating a value worth protecting, which is why
`BankAccount`'s `#[Assert\Bic]` and the commands' `BicMatchingIban` both declare an `ibanMessage`
of their own instead of taking the Symfony default that spells the IBAN into the text. The reduction
holds on **both** emission paths, `emitLastResort()` included.

Level tiering (in order, first match wins):

| Match                                                                              | Level      |
|------------------------------------------------------------------------------------|------------|
| `throwable instanceof \LogicException && !$throwable instanceof DomainException`   | `critical` |
| `type === "unhandled-exception"`                                                   | `critical` |
| `status >= 500`                                                                    | `error`    |
| `status` 4xx                                                                       | `warning`  |

Non-domain `\LogicException` is pinned ahead of the marker check so a future custom marker that mistakenly maps a programmer error onto a 4xx still wakes on-call.

**Why the `DomainException` exclusion?** PHP's SPL hierarchy puts `\DomainException` under `\LogicException`, so the project's `Erpify\Shared\ErrorContract\Domain\Exception\DomainException` is *also* a `\LogicException` at the language level. Domain exceptions are expected business outcomes (`bank-not-found`, validation conflicts, …), not platform errors — they must keep their status-based level (`warning` for 4xx, `error` for 5xx). The `!$throwable instanceof DomainException` guard preserves that contract while still pinning genuine programmer errors (e.g. `\LogicException` thrown from a value-object invariant when `ext-intl` is missing).

**The 4xx row is coupled to the prod log sink, and raising it is a PII decision, not a verbosity one.** `main` is a `fingers_crossed` handler at `action_level: error` with a 50-record buffer nested onto `php://stderr` — bounded by size alone, still no TTL, no owner of erasure. The buffer holds a `security.DEBUG` record on every authenticated request whose `username` is the person's email address (Symfony's `ContextListener` logs `getUserIdentifier()`, and `SecurityUser` answers with the email). Because `ExceptionResponder` sets the response and stops propagation, HttpKernel's `ErrorListener` never runs on `/api/*` and `excluded_http_codes: [404, 405]` never applies there — so `warning` sitting strictly below `error` is the only thing keeping an API 404 from flushing that buffer. Move either number and every API client error dumps it. Gate: `ApiClientErrorBufferCouplingGateTest`.

### `exception_category` — SRE-routable taxonomy

`exception_category` is a stable, queryable label derived from the SPL hierarchy and the project's `DomainException` marker. The order of the dispatch is load-bearing: `DomainException` is checked first so a project subclass that ever descended from `LogicException` / `RuntimeException` is still classified as `domain_error`.

| Value              | Source                                                  | What it means                                                                            | On-call action |
|--------------------|---------------------------------------------------------|------------------------------------------------------------------------------------------|----------------|
| `programmer_error` | `\LogicException` and descendants                       | Build / platform / contract is broken (e.g. `ext-intl` missing, invariant violated).     | Page           |
| `runtime_error`    | `\RuntimeException` and descendants                     | Environmental / input failure not preventable at coding time (transient I/O, bad bytes). | Triage         |
| `domain_error`     | `Erpify\Shared\ErrorContract\Domain\Exception\DomainException`        | Expected business outcome (4xx for the most part).                                       | Log only       |
| `engine_error`     | `\Error` and descendants (`TypeError`, `ParseError`, …) | Engine-level failure.                                                                    | Page           |
| `unknown`          | Anything else implementing `Throwable`                  | Not in the SPL split — investigate.                                                      | Investigate    |

`exception_category` is **orthogonal** to `type` (RFC 9457 marker) and `status` (HTTP code) so SRE filters do not depend on framework-specific FQCNs. Routing examples for the existing Monolog stack ([`api/config/packages/monolog.yaml`](../api/config/packages/monolog.yaml)):

```text
exception_category=programmer_error                   → PagerDuty critical
exception_category=engine_error                       → PagerDuty critical
exception_category=runtime_error AND status >= 500    → PagerDuty warning
exception_category=domain_error                       → log only
```

Unhandled exceptions reach Sentry through the **SentryBundle `kernel.exception` listener** (dev + prod, not test — [`sentry.yaml`](../api/config/packages/sentry.yaml)), which captures the raw throwable with full stack trace at priority `128`, ahead of `ExceptionResponder` (priority `16`, which still builds the response since Sentry sets none). `exception_category` is queryable in Sentry too. The `before_send` callback **drops expected client errors before transmission** ([`SentryBeforeSend`](../api/src/Shared/Monitoring/Infrastructure/Sentry/SentryBeforeSend.php) composes the drop-decision [`SentryEventFilter`](../api/src/Shared/Monitoring/Infrastructure/Sentry/SentryEventFilter.php) with the PII [`SentryEventScrubber`](../api/src/Shared/Monitoring/Infrastructure/Sentry/SentryEventScrubber.php)) — see **Client-error suppression in Sentry** below. The Monolog Sentry handler (commented in `monolog.yaml`) is a deliberate non-default: `ExceptionResponder`'s single PSR-3 line carries no throwable, so the listener path yields richer events and avoids double-reporting.

Grep by `instance` for the single failure entry; grep by `correlation_id` for the full request trail; filter by `exception_category` to separate platform-broken from triage-normal.

The nine fields above are the record's `context` and are unchanged. `extra.correlation_id` is not one of them: it is added to every record of every channel by a processor, so a record with no context of its own — a framework line, a worker's retry notice — is found by the same grep. A Sentry error event and a Sentry transaction both carry the same value as the `correlation_id` tag (`SentryBeforeSend`, `SentryBeforeSendTransaction`). The id stays answerable through `kernel.terminate`, after the kernel has popped the request, so a record written there belongs to its request too.

`extra.organization_id` stands beside it on every record written under an organization, and the `organization_id` tag on a Sentry event or transaction: the organization of the admitted session, of the command's option or of the message's stamp. The key is **absent** when none is in context (an anonymous request, a failed login, what runs before session admission, a sign-in a controller performs, a schedule tick), so a search by it never matches work done for nobody. It names an organization, never a person.

### Client-error suppression in Sentry

Expected 4xx outcomes are user / state errors, not actionable faults: a 409 `bank-in-use` (deleting a bank that still has associated accounts), a 422 validation error, a 404. Left unfiltered they reach Sentry as `handled: no`, `level: error` and bury real faults under volume — 50 users mis-clicking "delete" become 50 non-actionable issues. So `before_send` drops them.

The drop keys on the markers, **not** on `exception_category=domain_error`, which would wrongly hide the 500 a **marker-less `DomainException`** maps to. Every 4xx marker `extends` [`ClientError`](../api/src/Shared/ErrorContract/Domain/Exception/ClientError.php), and `SentryEventFilter` splits them into two lists: **expected outcomes** (`NotFound`, `Conflict`, `InvariantViolation`, `InvalidInput`, `InvalidSearchCriteria`) are dropped, and **security signals** (`Unauthenticated`, `Forbidden`, `RateLimited`, plus `ServiceUnavailable`) are reported and win when both sit on one exception — a spike of failed proofs, lockouts or throttling is how an attack shows up. A `ClientError` marker on neither list is reported, and `SentryEventFilterClientErrorTest::testEveryClientErrorMarkerIsClassified` refuses one that is not classified.

**Two routine 401s are dropped although their marker is a signal.** [`RoutineOutcome`](../api/src/Shared/Monitoring/Domain/RoutineOutcome.php) maps no status; a domain exception implementing it beside a status-bearing 4xx marker from either list (and not `ServiceUnavailable` — a bare `ClientError` maps no status either, so the contract answers it 500) is dropped and outranks the signal list. Its members are `SessionNoLongerActive` (`session-expired`) and `SecondFactorRequired` (`second-factor-required`, raised once by every sign-in of a person who enabled a factor and identically by a holder of their password; the refused code beside it stays reported), pinned as a set by `SentryEventFilterDroppedOutcomeTest::testTheRoutineOutcomesAreExactlyTheDecidedOnes`, because a member silences whatever signal sits beside it: every returning user with an expired session raises it, once per call in flight, and a revoked cookie replayed by a thief raises the identical exception, so its issue would grow with traffic and could never alert. A marker rather than the class name, because `Shared/Monitoring` may not import from `Iam`, and rather than the wire `type`, which nothing ties to the exception. It is earned on both counts or not at all — volume that follows normal use, and no way to tell a hostile occurrence from a benign one — so `SessionSubjectNotAdmissible`, a rare 401, is reported, and so is `SessionEvictedBeforeRevocation`: the same `session-expired` wire answer from "sign out my other devices" when the caller's session was evicted between admission and the row lock, which takes a concurrent eviction and is the shape a stolen session firing that route in a loop takes.

**Only a domain exception, and only on an HTTP request.** A marker on a non-domain throwable is honoured by nobody — `ProblemDetailsFactory` answers it 500 — so it is kept. An exception that also implements `ServiceUnavailable` is kept as well, because the factory may answer it 503 depending on marker order. The framework's own 4xx (Security's 401/403, `ValidationFailedException` 422, a 4xx `HttpExceptionInterface`) implement no marker and are **kept on purpose**: a spike of them is how an attack, a misconfigured voter or a client regression shows up. The one exception is an unmatched-route `NotFoundHttpException`, which `ignore_exceptions` in `sentry.yaml` discards before `before_send` runs. The request condition reads the event's request data, which `RequestIntegration` fills before `before_send` runs. Sentry's Messenger listener unwraps a `HandlerFailedException` and captures every nested throwable top-level, so a handler's `NotFound` reaches the filter with the type a client error has; there it is a malformed message, a publisher bug or cross-context drift, and with no request it is kept. That costs volume: `capture_soft_fails` reports every retried attempt, so a handler failing deterministically raises one event per retry, as any other handler failure does. A request whose PSR-7 conversion fails reaches the filter with no request data and is kept — the condition errs toward reporting. When the pipeline itself fails while answering a dropped error, `ExceptionResponder` reports its own failure to the tracker, because Sentry has already discarded the original.

- Decision site: [`SentryEventFilter`](../api/src/Shared/Monitoring/Infrastructure/Sentry/SentryEventFilter.php) (a `DomainException` carrying an expected-outcome marker and no signal marker, or `RoutineOutcome` beside a status-bearing 4xx marker, on an event carrying request data → `return null`), composed with the PII [`SentryEventScrubber`](../api/src/Shared/Monitoring/Infrastructure/Sentry/SentryEventScrubber.php) by [`SentryBeforeSend`](../api/src/Shared/Monitoring/Infrastructure/Sentry/SentryBeforeSend.php) (the `before_send` wired in [`sentry.yaml`](../api/config/packages/sentry.yaml)).
- Invariant (request condition): `SentryClientErrorPipelineTest` runs the real SDK client with `RequestIntegration` over the bundle's `RequestFetcher` and asserts a domain `NotFound` is dropped with a request in flight and sent without one; it also refuses a `sentry.yaml` that disables the default integrations or replaces them, which would silently remove `RequestIntegration`.
- Invariant: `MarkerStatusMapContractTest::testMarkerIsClientErrorIffStatusIs4xx` pins `ClientError ⇔ 4xx` against `MARKER_STATUS_MAP`. Add a 5xx marker and the test fails unless that marker deliberately does **not** extend `ClientError` — so no 5xx can be dropped. Which 4xx reach Sentry is decided by the two lists, and `SentryEventFilterClientErrorTest::testEveryClientErrorMarkerIsClassified` refuses a marker on neither.

## Listener layout

| Listener                            | Event              | Priority | Path scope         |
|-------------------------------------|--------------------|----------|--------------------|
| `CorrelationIdListener::__invoke`   | `kernel.request`   | 1024     | all main requests  |
| `RequestCorrelationScopeListener::onRequest` | `kernel.request` | 1023 | all main requests |
| `RateLimitListener::onRequest`      | `kernel.request`   | 512      | `^/api` (decoded)  |
| `AdmittedTenantListener::onRequest` | `kernel.request`   | 6        | all main requests (right after `SessionAdmissionGate`) |
| `ExceptionResponder::__invoke`      | `kernel.exception` | 16       | `^/api` (decoded)  |
| `RateLimitListener::onResponse`     | `kernel.response`  | -128     | `^/api` (decoded)  |
| `CorrelationIdListener::onResponse` | `kernel.response`  | -1024    | all main responses |
| `AdmittedTenantListener::onTerminate` | `kernel.terminate` | -4095 | every request |
| `RequestCorrelationScopeListener::onTerminateEnd` | `kernel.terminate` | -4096 | every request |
| `SearchExceptionListener` (legacy)  | `kernel.exception` | 32       | search routes      |
| `SentryBundle\…\ErrorListener`      | `kernel.exception` | 128      | dev + prod         |

The Sentry `ErrorListener` (dev + prod, not test) runs first at `128` but only *captures* the throwable — it sets no response, so `ExceptionResponder` (16) still builds the RFC 9457 body unchanged.

**A throwable a lower-priority listener substitutes with `setThrowable()` is never captured by it.** Sentry has already run and seen the original, which for the four request-boundary `security` recorders (`AccessDeniedAuditListener`, `InvalidCurrentPasswordAuditListener`, `RefusedAccountActAuditListener`, `AvatarWriteRefusalAuditListener`, priority 32) is a 4xx that `before_send` drops or reports depending on its marker, and in neither case the 5xx that replaced it. So `RequestBoundarySecurityAudit::recordOnException()` reports the 5xx it hands over itself, through the optional `Sentry\State\HubInterface` it is constructed with (absent in test, where the bundle is not loaded). A failed write is wrapped so the message names the action and the refused throwable's class, with the write failure as `previous`; a leaked-transaction refusal chains the refused throwable instead. Any other listener that substitutes a throwable owes the same report.

`ExceptionResponder` checks `$event->hasResponse()` first — if a higher-priority listener already produced a response, it leaves it alone and does **not** log. Listener priority ordering vs. Nelmio CORS is pinned by (`ExceptionResponderListenerPriorityTest`).

## Rate limiting

`RateLimitListener` enforces the `anonymous_api` policy declared in [`api/config/packages/rate_limiter.yaml`](../api/config/packages/rate_limiter.yaml) on every main request inside the `^/api` boundary (`ApiRequestMatcher`, over the decoded path — so `/api`, `/apiX` and `/%61pi/…` too), keyed by `Request::getClientIp()`. The listener is intentionally **pre-router** (priority 512 > Symfony's `RouterListener` 32) so endpoint enumeration through 404 paths still consumes the budget. On rejection it throws [`RateLimitExceeded`](../api/src/Shared/ErrorContract/Domain/Exception/RateLimitExceeded.php) — a concrete `DomainException` implementing the `RateLimited` marker — so the standard `ExceptionResponder` pipeline emits the conforming RFC 9457 429 envelope (`type=rate-limited`). **No `JsonResponse` shortcut on the rate-limit path** (NFR26).

**Per-target budgets are spent at the controller edge, and some of them answer 429 while others stay silent.** `password_recovery_per_email` and `token_action_per_selector` are silent by contract — their surfaces are pre-identity, so a per-target 429 would be an existence oracle, and exhaustion folds into the endpoint's own uniform outcome (the 202 of forgot, the opaque `invalid-token` wall of a completion). `password_change_per_identity` refuses out loud, because its caller already holds the identity the budget is keyed on; `invitation_resend_per_invitee` and the caller's share of it, `invitation_resend_per_actor_invitee`, do too, because their caller is an administrator who can already list the person they are keyed on. `audit_export_per_identity` refuses out loud for the first reason, and keys on an HMAC of the caller's id. The export has a second 429 of the same `rate-limited` type and no `Retry-After`, `AuditExportBusy`: one export at a time per identity and two across the deployment, held by the running export and not by a window.

**The accepted side of that split is a real cost, not a footnote.** A 204 from `POST /me/password` carries the per-IP numbers (120/min) and a 429 from it carries the per-identity ones (10 / 15 min), and no header names which budget is being described — the IETF draft's `RateLimit-Policy` partition key is not emitted. A client reading `RateLimit-Remaining: 118` can therefore be refused on its very next request. The alternative, stamping the per-target snapshot on the accepted path too, was declined because it makes the family mean a different thing on one endpoint than on every other; the cost of the choice is that clients must treat these headers as advisory and read the 429 body, which carries the numbers of the budget that actually refused.

**One snapshot owns the headers.** Whichever limiter decides, it stamps a [`RateLimitSnapshot`](../api/src/Shared/ErrorContract/Infrastructure/Http/RateLimitSnapshot.php) on the request and `RateLimitListener::onResponse` renders it: `RateLimit-Limit` / `-Remaining` / `-Reset`, their legacy `X-` twins, and `Retry-After` on the rejected path only (RFC 9110 §10.2.3). A per-target limiter stamps **only when it refuses**, so the families keep one meaning across the API and change subject exactly on the response the other budget produced — without that, a per-identity 429 would ship no `Retry-After` and a `RateLimit-Remaining` counted off the per-IP bucket the request had barely touched.

**The key the budget was counted on never leaves the process.** `RateLimitExceeded` carries `limiterKey` as a property, and it is deliberately absent from the exception's `context()` — the map this pipeline promotes to Problem Details extensions, which is also what the per-error log line renders. On `password_change_per_identity` that key is the caller's own identity id, so serialising it would write a person's id into a response body and a log, two sinks no erasure path reaches. `invitation_resend_per_invitee` keys on an HMAC of the invitee's id under `kernel.secret` instead, because the limiter also serialises its key into the bucket it stores in the cache pool, which no erasure reaches either. `RateLimitExceededTest::testTheLimiterKeyIsNeverPromotedToTheSerialisedContext` is what keeps that true: the map is one line away from carrying it, and a comment does not go red.

The limiter keys on `getClientIp()`. FrankenPHP runs PHP inside the Caddy that accepted the connection, so the peer address is already the client and `compose.prod.yaml` trusts no hop (`SYMFONY_TRUSTED_PROXIES` empty). Set it only to the address of a real load balancer in front of the stack: any range wider than that hop hands the limiter key to the client, who writes `X-Forwarded-For` freely — the RFC1918 default `compose.yaml` keeps for development does exactly that for every connection arriving from a private peer (Docker's userland proxy for an IPv6 client, a hairpin, a NAT). Clients behind one NAT share a bucket, which over-limits rather than under-limits. For multi-worker / multi-host deploys, swap the limiter's storage from the default `cache.rate_limiter` pool to a shared Redis pool so the budget is consistent across processes.

## Performance Budgets

pinned listener performance budgets. The benchmark harness lives at `api/tests/Bench/Shared/ErrorContract/Infrastructure/Http/EventListener/ExceptionResponderBenchmarkTest.php` and runs through a real Symfony kernel via `WebTestCase`, so the measurement window captures the full listener path (factory mapping → body cap → `\json_encode` → `Response` write → PSR-3 log emission), exactly as it runs in production.

| Path | Budget                                 | Route                        | Status |
|------|----------------------------------------|------------------------------|--------|
| 4xx  | p99 ≤ **5 ms** (CI hardware baseline)  | `/api/test/_throw-not-found` | 404    |
| 5xx  | p99 ≤ **20 ms** (CI hardware baseline) | `/api/test/_throw-runtime`   | 500    |

Each path runs 100 warm-up iterations to seed opcache / classloader, then 1000 measured iterations whose per-iteration `\hrtime(true)` deltas are sorted to derive the p99. The runtime check applies a +50% shared-CI headroom (7.5 ms / 30 ms) over the raw NFR2 numbers so a real listener regression (a conditional sleep, a sync I/O, a serializer pipeline introduction) trips the gate while sub-percent jitter under shared CPU contention does not.

### Hard contractual invariants

These are pinned by always-on PHPUnit contract tests under `api/tests/Unit/Shared/ErrorContract/Application/` and `api/tests/Unit/Shared/ErrorContract/Infrastructure/Http/` (NOT the opt-in benchmark group):

- **NFR4 — body serialisation:** native `\json_encode` with `JSON_THROW_ON_ERROR` only. No Symfony Serializer component, no normalizer, no reflection-based encoder anywhere under `Shared/ErrorContract/Application/` or `Shared/ErrorContract/Infrastructure/Http/`. Pinned by `NativeJsonEncodeContractTest::testNoSerializerImports` and `NativeJsonEncodeContractTest::testEveryJsonEncodeUsesJsonThrowOnError`.
- **NFR5 — log write path:** the injected `Psr\Log\LoggerInterface` is the only logger contract on the error path. No Symfony Messenger dispatch, no `react/async`, no `amphp`, no `spatie/async`, no Swoole — synchronous PSR-3 writes (Monolog default stderr) are the contract. Pinned by `LoggerInterfaceContractTest::testListenerLoggerDepIsPsr3Only` (reflection on the constructor) and `LoggerInterfaceContractTest::testNoCustomAsyncInfrastructureInListenerOrFactory` (source-text grep).

### Running the benchmark

```bash
make php.bench           # opt-in; default `make php.unit` skips this group
```

The bench is **not** CI-blocking. The contract tests above are CI-blocking (NFR4 / NFR5); the budget numbers themselves (NFR2) are documented and measurable on demand.

## Test surface

| Test class                                                                                        | Pinning                                         |
|---------------------------------------------------------------------------------------------------|-------------------------------------------------|
| `ProblemDetailsFactoryTest`                                                                       | full factory contract                           |
| `MarkerStatusMapContractTest`                                                                     | per-marker status + type pin                    |
| `ExceptionResponderTest`                                                                          | listener happy path + last-resort body          |
| `ExceptionResponderFunctionalTest`                                                                | wire-level integration                          |
| `ProblemDetailsApiSchemaSweepTest`                                                                | every `/api/*` route conforms                   |
| `ExceptionResponderListenerPriorityTest`                                                          | priority + Nelmio CORS                          |
| `BannedDoctrineApisTest`, `NoDatabaseDependenciesContractTest`, `StatelessPropertiesContractTest` | worker-mode safety                              |
| `NativeJsonEncodeContractTest`, `LoggerInterfaceContractTest`                                     | NFR4 / NFR5 contracts                           |
| `ConstantTimeAuthBranchingContractTest`, `ConstantTimeAuthBranchingBenchmarkTest`                 | NFR9                                            |
| `RedactionDenylistTest`                                                                           | denylist semantics + extension procedure (NFR8) |
| `RequestUriRedactionTest`                                                                         | logged `request_uri` carries no secret or person id |
| `ProblemLocaliserTest`, `PreferredLocaleTest`                                                     | what a language may change; how a header is negotiated |
| `LocalisedProblemMachineContractFunctionalTest`                                                   | same per-error record and tracker event in English and Spanish |
| `TranslationCoverageGateTest`                                                                     | every minted `type` has a Spanish title |
| `ErrorContractGateTest`                                                                           | no catch-and-respond; this page documents every marker |
| `ConstraintMessageValueGateTest`                                                                  | no constraint message interpolates the value it rejected |
| `ExceptionResponderValidationRedactionTest`                                                       | `exception_message` carries no violation value, on either emission path and through the mapping wrapper |

Behat features under `api/features/shared/error_contract/` pin the wire contract end-to-end (correlation-id ownership, instance UUIDv7, violations extension, localised titles).

## Review checklist

Use this when reviewing a PR that touches `api/src/Shared/ErrorContract/Domain/Exception/`, `api/src/Shared/ErrorContract/Application/` or `api/src/Shared/ErrorContract/Infrastructure/Http/`, or that adds a `DomainException` anywhere that can reach HTTP:

- [ ] Did the PR add a new marker interface? **Update the marker → HTTP status table above.**
- [ ] Did the PR change a value in `MARKER_STATUS_MAP` or `MARKER_DEFAULT_TYPE_MAP`? **Update the table above** (the table is a navigation aid; the values themselves come from the constant).
- [ ] Did the PR change the body shape (`ProblemDetails::toArray()`)? **Update the "Body shape" section.**
- [ ] Did the PR mint a `type`, or give an existing one a second meaning? **Its Spanish title has to be true of every failure that shares the type.**
- [ ] Did the PR add a key to `RedactionDenylist::KEYS`? **Update the "Extending the redaction denylist" section** if the procedure changed; the new key itself does not need to be listed here (it lives in the constant).
- [ ] Did the PR add or configure a **validation constraint** whose message interpolates the value it rejected (`{{ value }}`, `{{ iban }}`, …)? Violation messages are rendered into `exception_message` and into the Sentry event — **give the constraint a message that names the rule**. Gate: `ConstraintMessageValueGateTest`.
- [ ] Did the PR add a query parameter that carries a secret or a person id? **Extend `RequestUriRedaction`** — a value the logged `request_uri` keeps has no owner of erasure. Nothing to extend at the Caddy edge: the access log keeps no query string at all, and `CaddyfileAccessLogRedactionGateTest` reds a `query` enumeration reappearing there.
- [ ] Did the PR change the env-aware `debug` shape? **Update the "Environment-aware `debug` extension" section.**
- [ ] Did the PR change the listener priority or CORS interaction? **Update the "Listener layout" section.**
- [ ] Did the PR add a **marker-less** `DomainException` outside `api/src/Shared/ErrorContract/Domain/Exception/` that can reach HTTP? It maps to **500** with its declared `type` (or the `domain-error` default if it declares none) and is **not** Sentry-suppressed — **document it in the "Marker-less domain exceptions" section above.** The drift gate does not catch this.

> **Adding a marker interface or changing its mapping requires updating this page**.
