# Security Best Practices

## General Security
- Validate and sanitize all user inputs
- Use parameterized queries/prepared statements
- Implement proper authentication and authorization
- Follow principle of least privilege
- Never trust user input
- Keep dependencies up-to-date
- Use HTTPS in production
- Implement CSRF protection

## Request bodies are closed sets

- **Every request body maps through `#[StrictRequestPayload]`** (`Shared/Http/Infrastructure`), never bare
  `#[MapRequestPayload]`. It bakes `ALLOW_EXTRA_ATTRIBUTES => false`, so a body carrying members the payload
  does not declare is answered `422 validation-failed` naming each surplus member, rather than executing the
  recognised part and reporting `200` for the whole request. Enforced by `StrictRequestPayloadGateTest`.
  The policy reaches exactly as far as the attribute does: a body consumed by a firewall authenticator
  instead of an argument resolver (`json_login` on `POST /login`) never passes through it, and the gate
  cannot see it. Those surfaces stay permissive — treat that as a known edge, not as coverage.
- **`#[MapQueryString]` stays permissive on purpose.** An unknown query parameter is ambient (analytics,
  cache-busting, a pasted campaign URL), not an instruction; failing a read over one would be self-inflicted.
- **Transport credentials travel in headers, not the body.** A body member is application data; anything the
  framework consumes (CSRF tokens) is read from a header — `#[IsCsrfTokenValid(..., tokenKey: 'X-CSRF-Token',
  tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]`. This keeps the request DTO modelling only the application
  contract, and it fails fast: a missing header throws `InvalidCsrfTokenException` before any origin
  reasoning. It is **not** an origin-independent barrier — see the next bullet.
- **Do not overstate what a stateless CSRF token proves.** `SameOriginCsrfTokenManager::isTokenValid()`
  length-checks the value (>= 24), then asks `isValidOrigin()`, which **returns on `Sec-Fetch-Site` alone
  when the browser sent it** (`'same-origin' === $header`) and only falls back to comparing `Origin`/`Referer`
  when it did not. The alternative path is a double-submit cookie. A client that mints a fresh nonce per
  request and sets no cookie never engages the double-submit half, so validity rests entirely on the
  same-origin check — the token is required to be *present*, not verified to be *right*. Call it a stateless
  CSRF token, not a double-submit token, unless the cookie half is actually wired.
- **The header transport does not make the token an independent control.** Requiring `X-CSRF-Token` only
  rejects a *same-origin* request that omits it; a cross-origin one is already refused by the origin check,
  and any caller that can forge `Origin` can set a custom header just as easily. Never remove or relax an
  origin guard on the grounds that the CSRF token covers it — the token alone admits nothing.
- **Two similarly-named headers, unrelated jobs.** `tokenKey` is where `#[IsCsrfTokenValid]` reads the
  submitted token (ours: `X-CSRF-Token`). `framework.csrf_protection.check_header` is a *different* axis: it
  governs the cookie half and reads a header named after `cookie_name` (Symfony default `csrf-token`).
  Enabling `check_header` would make Symfony look for `csrf-token`, not `X-CSRF-Token`.

## A path boundary is evaluated the way the router dispatches

A listener, gate or policy scoped to a path prefix decides with Symfony's `PathRequestMatcher` over the
**decoded** path — never `str_starts_with($request->getPathInfo(), …)`. The firewall and the router both
`rawurldecode()` before matching, so a check on the raw path info disagrees with them exactly on a
percent-encoded prefix: `/%61pi/v1/me` is authenticated by the firewall and served by the router while a
raw check reads it as outside `/api`, which is how a revoked session with a still-valid cookie gets past a
session gate. The `/api` boundary has one definition, `ApiRequestMatcher::PATH_PATTERN` (`^/api`), shared with
`security.yaml`'s catch-all, and `ApiBoundaryAgreementTest` asserts the two agree probe by probe.

## Pre-identity surfaces (login, invitation accept, forgot/reset, recovery-secret redeem)
- **Constant-time floor, on the IDENTITY-KEYED surfaces:** a rejection keyed by something the caller claims
  about an account — an email address at login or at forgot — pays one unit of password-hashing work through
  the shared `PreIdentityTimingFloor` port before answering, so response latency never correlates with whether
  an account exists or what state it is in. The port is reached at login from `UserProvider`, `UserChecker`,
  `LockedIdentityLoginRefusalListener` and `OverlongPasswordTimingListener`, and at forgot from
  `RequestPasswordReset` and its controller. New identity-keyed branches
  (a future magic link, …) must pay the same floor. The proof is always a STRUCTURAL test (the work is
  invoked on every branch) — wall-clock timing assertions are banned as flaky.
- **The second step is not an identity-keyed branch, and it pays no KDF at all.** It is reached only after the
  credential it follows verified (the firewall's one password verification, a live link, a live secret), so it
  has no existence oracle to flatten: every sign-in outcome costs exactly that one verification, and its
  refusals are equalised by doing the same work (spend, open, match, count, one audit row), the locked factor
  included. Pinned by walking the gate's constructor graph for a hasher or a floor
  (`SecondStepKeyDerivationTest`), never by a clock.
- **A counter that bounds guessing commits before the act it guards.** A wrong code counted on a row and then
  refused by a throw would roll the count back with the request, so the second step runs in a unit of work of its
  own that commits before the business transaction opens (`VerifySecondStep`), and the transaction boundary keeps
  its one contract — any throwable rolls back. The cost is stated rather than hidden: an accepted code stays spent
  when the operation it guarded is then refused, and the business transaction re-locks the identity row and
  re-checks what it decides on.
- **Equal cost is only as true as the work each branch reaches, so check what the known branch SKIPS.** A known
  address pays one verification of its stored hash, and a verification can refuse without hashing: Symfony's
  hasher returns false for a password over `PasswordHasherInterface::MAX_PASSWORD_LENGTH` bytes at once, which
  answered a known address in ~18 ms against an unknown one's ~320 ms floor. A refusal of that kind happens
  before the identity is resolved and pays the floor itself. The same reading covers the store: the failed-login
  recorder takes the same transaction and locked read whether or not the address resolves, and seeded hashes are
  minted through the configured hasher, never at a cost chosen by the seed.
- **The token-consuming surfaces do NOT pay it, and that is the next bullet rather than an omission.** Reset
  complete, invitation accept and recovery-secret redeem are keyed by a secret the caller either holds or does
  not, so there is no account-existence oracle for a floor to flatten; paying one would mean hashing for a
  dead token, which is precisely the amplification vector below. Their uniformity comes from the opaque
  refusal instead: every death case answers the same body and the same status.
- **No KDF for dead tokens:** on token-consuming endpoints, hash the submitted password only AFTER the token
  resolves live (a deferred closure built in the HTTP adapter), or a garbage POST becomes an unauthenticated
  argon2id amplification vector.
- **Neutral per-target rate limits:** a per-account/per-selector budget must NEVER change the response shape
  when exhausted — fold saturation into the surface's uniform outcome (forgot keeps its 202 with the work
  silenced; token endpoints keep the opaque `invalid-token`, and the invitation tells a holder of the whole link to wait). A per-target 429 here is an oracle over which
  accounts/selectors exist and are under attack. **The test is who is asking, not how the budget is keyed:**
  a per-target budget may answer 429 once the caller has already proved it holds the target, which is why
  `password_change_per_identity` refuses out loud on every route that spends it
  (`POST /me/password`, `POST /me/recovery-secret`, `POST /me/recovery-secret/revoke`, `POST /me/second-factor/totp`, `POST /me/second-factor/recovery-codes`, `POST /me/second-factor/totp/disable`, the three administrative-authority routes, the second-factor reset and the three erasures — thirteen in all, classified in `api/.credential-proof-policy`), `second_factor_confirm_per_identity` and `second_factor_disable_per_identity` on their own `code-proof` routes, and `second_factor_code_per_identity` likewise wherever a code is evaluated against an enabled factor — every password re-proof, and on this surface too, because a code is evaluated here only behind a correct password, a live link or a live secret, so its 429 answers only a holder of the credential. `invitation_account_proof_per_account` refuses out loud too, to whoever holds a live link to that mailbox: it is the accept route's own, and smaller, so that a link cannot spend what the owner proves their password with. `invitation_resend_per_invitee`, keyed by the organization and the address, refuses out loud for the same reason: only an administrator
  who can already list the invitee reaches it.
- **Token hygiene:** a single-use token travels ONLY in the emailed link and the request body — never in a
  log — Caddy's access log carries no query string at all (it strips everything from the `?`, so a token
  cannot be there whatever it is named), and the application log redacts the `token` parameter alongside the
  identity axes and the positional `filters[N][value]` grammar; Caddy also drops the `Referer` header, which
  would otherwise carry a token-bearing URL into the same entry — never in a Messenger transport (token-bearing emails are
  synchronous best-effort), never left in browser history/`Referer` (token screens send
  `Referrer-Policy: no-referrer` and strip `?token=` on mount).
- **Security sender:** user-facing security emails come from `MAILER_SECURITY_FROM` — a monitored, replyable
  mailbox validated fail-loud outside dev/test (`SecuritySenderAddress`); the operational `MAILER_FROM` may
  stay no-reply.

## A vendor exception message is composed, never copied, at the boundary that raises it

An exception message is a general carrier of caller data, and the sinks that hold it — `php://stderr` under a
driver bounded by size but with no TTL, `messenger_messages` via `ErrorDetailsStamp`, a third-party error tracker with its own
retention — are reached by no erasure path. `SmtpTransport::assertResponseCode()` interpolates the server's
reply verbatim, and the command whose reply fails on a rejected recipient is `RCPT TO:<address>`, so the
message names a person.

**Translate at the boundary that raises it, and compose the replacement.** `RedactingTransport` decorates the
`mailer.transports` collection — the id, not its consumers, so anything wired to the collection inherits the
translation by construction — and answers with a `MailDeliveryFailed` whose message is built from a class name,
an SMTP reply code, an RFC 3463 enhanced status and the origin `file:line`. It chains no `previous` and its
`getDebug()` is empty, because a normalising formatter walks both. Nothing downstream is trusted to redact,
because nothing downstream receives anything to redact.

**A decorator only reaches what its position reaches, so the object is built inside the boundary too.**
`Mime\Address` refuses a non-compliant value with a message quoting it, and that throw happens while the
message is being assembled — before any transport is involved, where the best-effort wrapper around every mail
path logs it raw. `RedactingMailer` is therefore the single place `api/src` holds a MIME message: senders hand
it the strings and it assembles and sends in one call, so an assembly failure becomes the same composed
exception (class, origin and the name of the refused argument, with no reply code and no status, because
nothing has spoken to a server). The argument name is what separates a deployment that can send no mail from
one stored address being bad — one parser refuses `from` and `recipientEmail` at the same line — and it costs
no confidentiality, because it is drawn from a closed enum of parameter names.
`MailAssemblyBoundaryGateTest` pins the set of `api/src` files allowed to name a message namespace or the
mailer component, which makes the property structural rather than a habit a reviewer has to re-check per
sender.

**The scope of that claim is `api/src`, and vendor code assembles too.** `MailerTestCommand` builds its own
message from an operator's argument, upstream of every boundary this repository can place; measured,
`bin/console mailer:test <address>` writes that value five times, across four fields of one
`console.CRITICAL` record, on a channel the production handler does not exclude. It is a recorded residual, not a closed path — a boundary
covers what its position reaches, and saying otherwise is how a residual gets deleted on a claim wider than
the change that earned it.

**A diagnosis is identified by its anchor, not by its shape.** The enhanced status is read only where an SMTP
reply code introduces it: matching the shape alone was measured reporting `5.1.1` out of the local part of
`a-5.1.1@example.test` and `4.2.3` out of `Upgrade to version 4.2.3 first`. A fabricated diagnosis costs an
operator the time the field exists to save, so the pattern refuses one and reports `none`.

**Redaction vocabularies live together.** `EmailAddressRedaction` sits beside `RequestUriRedaction` and
`RedactionDenylist` in `Shared/ErrorContract/Application`, because an axis redacted in one sink must be
redacted in all of them and the denylist alone cannot: it is a rule about KEY names, and an identifier in a
VALUE — Sentry's `Full command` extra, a `Referer`, a raw `query_string` — needs a vocabulary instead.

**A leak whose emitter lives in `vendor/` is closed by a Monolog processor, by CARRIER and not by pattern.**
`Shared/Monitoring/Infrastructure/Monolog` holds the two: `RequestUriRedactionProcessor` for the `request_uri`
any library may write, `PersonDataRedactionProcessor` for the keys the security stack names a person in
(`username`, `impersonator_username`, `token`, `received`). Four properties are the pattern, not the detail.
**Enrol on the logger, never on a handler** — a logger processor runs before the `fingers_crossed` buffer and
before the handler-scoped `PsrLogMessageProcessor` that interpolates the message; a handler-scoped one runs
after both and is invisible to the sweep in `FingersCrossedActivationIntegrityTest`. **Replace the value
whole**, because a value with a `__toString()` is spelled out by the formatter downstream of every processor,
so a rule that inspected strings would cover the plain carriers and let the object through. **Match the key
exactly**: a substring rule reaching for `token` also destroys `token_class`, and over-redaction that costs an
operator a diagnostic is not free just because it errs toward safety. **Leave a null value alone**: a carrier
the emitter had nothing to put in is "none was sent", and stamping the sentinel over it asserts an identifier
that never existed.

Adding a carrier is three edits, not one, because the set fails in three independent directions: the entry in
`CARRIERS` on the class; a case in `PersonDataRedactionProcessorTest` whose context is a shape the emitter
really writes, asserted at the deployed formatter in **both** directions so a case that never carried a person
datum reds instead of passing; and a row in `PersonDataCarrierEmitterGateTest`'s `EMITTERS` naming the
installed class that spells the key, which is what reds when a dependency bump renames it and leaves the rule
guarding a key nobody writes. `PersonDataRedactionArrivalTest` carries the orthogonal half, enrolment — the
rule and its enrolment fail independently — and asserts it three ways: behaviourally (a real session's
records), structurally (every channel logger carries the rule, since a channel that logged nothing is green
for free), and by refusing a `#[When]`/`#[WhenNot]` on the class, which is what lets the test container stand
in for the prod one.

Two things a processor of this shape never proves and must say so. It cannot reach the record's **message**,
which the handler-scoped `PsrLogMessageProcessor` interpolates downstream of it. And it asserts presence on a
logger, never **position**: `Logger::pushProcessor` is an `array_unshift`, so anything enrolled later runs
earlier and sees the record unredacted — dev's `DebugProcessor` does exactly that, into the profiler. Never
touch `context['exception']` in a processor: `HttpCodeActivationStrategy` reads it to decide which statuses may
flush the buffer at all.

## A person's identifier is declared sensitive at the parameter

`#[SensitiveParameter]` renders an argument as `Object(SensitiveParameterValue)` in a stack trace instead of
in clear. Two controls carry that property and they are not interchangeable:

- **`zend.exception_ignore_args = On`** (`api/frankenphp/conf.d/10-app.ini`) strips *every* argument of *every*
  frame, vendor frames included — `SmtpTransport::doRcptToCommand(string $address)` among them, which no
  attribute of ours can reach. It is the control that holds the line today, and it is a property of the
  deployed ini rather than of the code.
- **The attribute** is narrower and survives a change to that ini. It is what makes the code state, rather than
  assume, that a value is not for a trace.

**Declare both, and never only the attribute.** Marking the parameter while leaving the ini unpinned gates the
redundant half of the control; pinning the ini while leaving a signature bare asserts, in the signature, that
the value is ordinary. A signature that marks a token and leaves the address beside it bare is the shape to
look for — it states that one is sensitive and the other is not.

PHP does **not** enforce attribute agreement between an interface and its implementation, so a bare
implementation behind a marked interface compiles and passes every gate. `SensitiveRecipientAddressGateTest`
pins the mail surface against exactly that, as a set rather than a count, and pins the ini beside it. Its blind
spots are stated at the class: it keys on the parameter NAME, so an address carried as `$to` or `$email` is
outside it — 27 declarations, accepted and recorded in `PRODUCTION_SECURITY_CHECKLIST.md` §7, where the
reason it is not closable by marking them is stated: an attribute on a parameter the gate's key does not
cover is one nothing preserves — and it says nothing about `getMessage()`, which is where an address
actually reaches a sink.

## Password policy
- **One constraint object, no options.** Every surface that *creates* a credential — the authenticated change,
  the reset completion, the invitation accept, the bootstrap CLI — carries
  `Shared\Validation\Infrastructure\PasswordPolicy`, and the PWA mirrors it in
  `context/backoffice/user/application/schemas/auth/passwordPolicy.ts`. The limits are constants of the class,
  never attribute arguments: the policy previously lived as six literals across three DTOs and drifted (the
  reset surface accepted 255 characters while the other two accepted 128, in production, with no gate able to
  see it), and a configurable `#[PasswordPolicy(max: …)]` puts those literals straight back with better
  syntax. A caller that needs different numbers is asking for a different policy.
- **Never on a credential that already exists.** `currentPassword` carries `NotBlank` plus a DoS ceiling and
  nothing else. It may have been minted under an older or wider rule, so asserting today's policy on it would
  lock its owner out of the very endpoint that would fix it.
- **Count code points, on both sides of the wire.** The server measures with `mb_strlen`, the client with
  `[...value].length` — never JavaScript's `String.length`, which counts UTF-16 units, so five astral
  characters read as ten on one side and five on the other and the client accepts what the server refuses.
- **Whitespace-only is refused with `mb_trim`, never `trim` and never `\S`.** `NotBlank` admits eight spaces;
  an ASCII `trim()` admits eight U+00A0 or U+3000, and a `\S` regex without the `u` modifier matches the bytes
  those characters are made of. The resulting credential cannot be reliably retyped.
- **Never trim a password anywhere.** Verification runs through `json_login`, framework-owned, which does not
  trim. Storing `hash(trim(x))` while verifying `x` is a permanent, irreversible lockout.
- **A stored hash follows the configured hasher, one login at a time.** `UserProvider` is the firewall's
  `PasswordUpgraderInterface`, so a hash the configured hasher reports `needsRehash()` is re-encoded on the next
  successful login. The write replaces only the hash that login verified — a compare-and-swap the store
  decides (`UserRepository::replacePasswordHashIfUnchanged()`), never `changePassword()` and never a locked
  re-read of the aggregate, which would move the session's copy onto a credential it did not prove — records
  no fact and revokes nothing: re-encoding the same secret is not a credential change. Raising the cost in `security.yaml` is therefore enough to roll it out;
  a credential flow that bypasses the firewall (`Security::login()`) carries no upgrade badge and upgrades
  nothing.

## Build-time secrets
- **A secret reaches an image build only through `RUN --mount=type=secret`, never an `ARG` or an `ENV`.** An
  `ARG` is recorded in the image metadata and printed by `docker history`; an `ENV` is baked into the image
  config and printed by `docker inspect`; either leaks to anyone who can pull the image. A secret mount exists
  for one `RUN` and lands in no layer. Compose feeds it from the environment (top-level
  `secrets: <id>: environment: <VAR>`, listed under the service's `build.secrets`), so an `--env-file` value
  reaches it with no build arg in between. The reference is `SENTRY_AUTH_TOKEN` → `sentry_auth_token` in
  `compose.prod.yaml` and `pwa/Dockerfile`.
- **An absent secret and a broken one are different outcomes.** Compose mounts an EMPTY file when the variable
  is unset or empty, and a plain `docker build` without `--secret` mounts nothing — both mean "not provided"
  and may legitimately switch a feature off, which the build log then says. A path that is a directory, cannot
  be read, or does not hold what the secret should is a misconfiguration and fails the build; `2>/dev/null ||
  true` folds the second case into the first and ships a silently degraded image.
- **The Sentry auth token's cases — this list is the one every other document points to.** Absent, empty or
  whitespace-only → source-map upload is off, the build continues and its log says so. A directory, an
  unreadable file, more than one word (an env file mounted by mistake), an env-line shape (a leading `NAME=`
  where `NAME` is `[A-Za-z_][A-Za-z0-9_]*`) or a quote (`"` or `'`) → the build fails, naming the reason and
  never the value. An `=` elsewhere is not refused: an organisation token is `sntrys_<base64 payload>_<secret>`
  and its payload keeps base64 `=` padding, so a `sntrys_` token is exempt from the env-line check. A blank
  `SENTRY_ORG` is unset rather than passed on as an org slug. Implemented by `pwa/docker/read-sentry-token.sh`,
  the only place the Dockerfile reads the mount; every case above is run by `pwa/tests/read-sentry-token.test.ts`.
- Gate: `pwa/tests/sentry-sourcemap-exposure.test.ts` refuses the token name in any `ARG`, `ENV` or `LABEL` of
  `pwa/Dockerfile` and requires every build step to mount the secret and run through that script. It reads
  that one file; a new image taking a secret needs the same rule pointed at it.

## Security Checklist Maintenance
- The `PRODUCTION_SECURITY_CHECKLIST.md` file MUST be kept up-to-date at all times
- When making changes that affect security-related files, I MUST review and update the checklist accordingly
- If adding new security-sensitive files or configurations, I MUST add corresponding entries to the checklist
- If modifying files referenced in the checklist, I MUST verify the checklist items are still accurate
- The checklist should reflect the current state of the codebase, not just production deployment requirements

## Pre-Commit Security Checks

Before ANY commit, I MUST perform security checks on all changed files:

### General Security Checks
- [ ] No hardcoded passwords, API keys, tokens, or secrets in code
- [ ] No `.env` files or sensitive configuration files are being committed
- [ ] No debug code (var_dump, print_r, console.log) left in production code
- [ ] No commented-out code containing sensitive information
- [ ] No test credentials or mock secrets in committed code

### File-Specific Security Checks

#### Docker/Nginx Configuration Files
- [ ] No default passwords or credentials
- [ ] CORS origins are properly configured (not wildcard `*` unless necessary)
- [ ] Server names are not catch-all (`_`) in production configs
- [ ] SSL/TLS configuration is secure
- [ ] Security headers are properly configured
- [ ] Rate limiting is implemented where appropriate
- [ ] Xdebug is disabled in production configurations

#### PHP Files
- [ ] `make semgrep.scan` is clean — mechanises three of the checks below for input reaching a query, a shell or a redirect from the Symfony `Request`. It is a floor, not a substitute: it covers those three flows only, so every remaining item is still checked by hand
- [ ] All user inputs are validated and sanitized
- [ ] SQL queries use prepared statements (no string concatenation)
- [ ] No eval() or dangerous functions without proper sanitization
- [ ] Error messages don't leak sensitive information
- [ ] File uploads are properly validated
- [ ] Authentication and authorization checks are in place
- [ ] CSRF protection is implemented for forms
- [ ] Every persisted `Types::GUID` entity column is classified in `api/.person-reference-policy`, and one holding a person's id names the file that erases it — nothing in the schema references `identity_user`, so deleting the identity cascades nowhere and leaves the id behind in every table nobody was told to clean. `make php.lint.person-reference` gates it; it verifies that a classification exists and is wired, never what the classification means
- [ ] No domain event whose aggregate is a natural person is routed to a persisted transport — `async` has no TTL and no prune, `failed` only a 30-day retention sweep, and no erasure path reaches either — so the queued id outlives the subject's erasure. Classify the `aggregateType` in `api/.persistent-transport-policy`; `make php.lint.persistent-transport` gates it

#### Environment/Configuration Files
- [ ] No `.env` files are committed (check `.gitignore`)
- [ ] Default values are changed from insecure defaults
- [ ] Production environment variables are not exposed

#### Database Files
- [ ] No test data or development credentials in migration scripts
- [ ] Database initialization scripts use parameterized queries
- [ ] User permissions are properly configured
- [ ] No sensitive data in seed files
- [ ] Deletes are hard deletes — soft delete only under the documented exceptions in [`database.md`](database.md) (GDPR erasure must stay satisfiable)
- [ ] `identity_user` holds a **credential** (`password_hash`) and **PII** (`email`): the `password_hash` is never logged, returned, serialized, or audited — `User` deliberately does **not** implement `AuditedEntity`, so it stays out of the `onFlush` change diff (a credential leak), and the domain VO `HashedPassword` is opaque to the algorithm (hashing lives in Infrastructure). `User` is **hard-deleted** (no soft delete), keeping GDPR erasure of the email satisfiable. See ADR [`../adr/auth-rbac-subsystem.md`](../adr/auth-rbac-subsystem.md)
- [ ] **Auth failures flow through the RFC 9457 pipeline, never a manual `JsonResponse`.** The session firewall's `json_login` failure handler **re-throws** so `ExceptionResponder` builds the 401 `unauthenticated`; the message is **normalised** to one string so unknown-email and wrong-password are indistinguishable (no user enumeration — keep `hide_user_not_found` on). The session cookie is **httpOnly + `SameSite=Lax` + `Secure`**; login CSRF (forced login) is closed by a same-origin `Origin` guard on the login POST (`LoginOriginListener`) — `json_login` fires on the route's `_format: json` default, **not** the `Content-Type`, so a cross-site `text/plain` form carrying a JSON body would otherwise reach it as a CORS simple request, and neither `SameSite=Lax` nor the CORS policy stops forced login (they gate reading the response, not sending the request). `json_login` validates no token; stateless-token CSRF for mutating routes stays wire-on-consumer. CORS / Mercure are not broadened. **`access_control` is default-deny:** every `/api` route needs an authenticated session unless explicitly allowlisted (login, health, dev hot-reload); an unauthenticated hit on a protected route becomes a **401 `unauthenticated`** via `UnauthenticatedAccessListener`, which rewrites the firewall's `AccessDeniedException`→`AuthenticationException` for anonymous callers (401, not 403) while an authenticated-but-forbidden caller still gets 403 — the audit read routes enforce `#[IsGranted('auditTrail.read')]`. See ADR [`../adr/auth-rbac-subsystem.md`](../adr/auth-rbac-subsystem.md)
- [ ] `audit_log` is a **PII table** (`actor_id`, `ip`, `user_agent`); its `ip` / `user_agent` / `metadata` are client-controlled (tainted — escape on render, never trust). The `[REDACTED]` literal is **reserved** for the erasure passes: a captured `ip`/`user_agent` equal to it is rewritten `[client-supplied] <value>` at capture (`AuditRedaction::neutraliseCaptured()`), and the erasure flags — never the literal — attribute a row. GDPR erasure is implemented as an in-place irreversible anonymisation (`audit:gdpr:erase`: `actor_id` → one fresh random UUID per subject, `ip` / `user_agent` → `[REDACTED]`, `correlation_id` → `NULL`, and the materialised non-PII `actor_erased` flag set — all in one `UPDATE`; never row deletion; self-audited as a `security` `GDPR_ERASURE_EXECUTED` entry holding only the pseudonym, written in the same transaction as the `UPDATE` so a failed self-audit undoes the rewrite). **That command is not the sentinel's only writer:** the resource-axis pass writes the same `[REDACTED]` over `ip` / `user_agent` where `actor_type = anonymous` — the one case where the row records no discriminant for whose address it holds, so it may be the erased subject's own and no detective control could ever surface it once `resource_erased` is raised. The accepted cost is that where the requester was a stranger (an attacker locking a victim out), their address goes too. Two mutation paths sharing one normative sentinel, so `ip = '[REDACTED]'` does **not** imply `actor_erased`. Retention-by-level (scheduled prune) is tracked separately — see [`../../PRODUCTION_SECURITY_CHECKLIST.md`](../../PRODUCTION_SECURITY_CHECKLIST.md). ISO 27001:2022 base mapping: **A.5.18** (restricted access rights — the audit reads are permission-gated), **A.8.15** (append-only event log + restricted access + logging of access to logs) and **A.8.17** (clock-synchronised `occurred_on`, sealed from the system clock). The two read routes (`GET /audit/timeline` and `GET /audit/events/{id}`) are **RBAC-restricted** via `#[IsGranted('auditTrail.read')]` (under-privileged → 403 `forbidden`, anonymous → 401 `unauthenticated`) and **self-audited** — each authorized read emits a durable `security` `AUDIT_TRAIL_READ` row (write-before-send). The write-side `change` diff is surfaced read-only via the canonical `GET /audit/events/{id}` resource and rendered as **escaped text** in the investigation UI — never `dangerouslySetInnerHTML`
- [ ] **PII in a write diff is crypto-shredded, never stored in clear** (A.5.12, ADR [`../adr/regulatory-audit-trail.md`](../adr/regulatory-audit-trail.md)). Owning modules classify personal-data fields with a passive `#[PersonalData]` attribute (`BankAccount`: `holderName` and its folded search twin `holderNameNormalized`, `iban`, `alias`; `Bank`: none — a `<field>Normalized` twin is classified like its field, gated by `NormalizedTwinPersonalDataGateTest`); the `onFlush` capture AEAD-encrypts (libsodium) those diff columns under a per-subject DEK (envelope: DEK wrapped by the env-custodied `AUDIT_KEK`, kept in a Postgres keystore keyed by `EncryptionScopeId`), leaving non-PII in clear. The row references its `encryption_scope_id`; the read UI shows a sealed sentinel, never the ciphertext. **Subject erasure** (`bank-account:gdpr:erase-subject`) destroys the DEK — the ciphertext is permanently unreadable, the append-only rows survive — and is **never merged** with actor erasure (`audit:gdpr:erase`): distinct GDPR triggers, distinct loci (ADR D15). The `change` level has a 5-year retention floor (regulatory evidence)

#### Docker Files
- [ ] Base images are from trusted sources
- [ ] No unnecessary packages installed
- [ ] Containers run as non-root users where possible
- [ ] No exposed ports without proper justification

### Security Checklist Update Process
When committing changes that affect security:
1. Review all changed files against the security checks above
2. Check if any changed files are referenced in `PRODUCTION_SECURITY_CHECKLIST.md`
3. If files are referenced, verify checklist items are still accurate
4. If new security concerns are introduced, add them to the checklist
5. If security issues are fixed, update the checklist accordingly
6. Document any security-related changes in commit messages

### Security Issue Detection
If I detect any security issues during pre-commit checks:
- I MUST alert the user immediately
- I MUST NOT proceed with the commit until the issue is addressed
- I MUST suggest specific fixes for the security issue
- I MUST update `PRODUCTION_SECURITY_CHECKLIST.md` if a new issue type is discovered

### Security Checklist Reference
- Always refer to `PRODUCTION_SECURITY_CHECKLIST.md` for comprehensive security requirements
- The checklist contains specific file paths and line numbers for security-critical items
- Use the checklist as a guide when reviewing code changes
- Update the checklist when security configurations change
