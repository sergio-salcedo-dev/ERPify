# Source Tree Analysis

Annotated layout of the ERPify monorepo. Only critical directories are shown; generated output (`node_modules`, `vendor`, `var`, `.next`) is omitted.

```text
ERPify/
├── api/                            # Symfony API (Part: api)
│   ├── src/
│   │   ├── Kernel.php              # Symfony kernel (entry)
│   │   ├── Backoffice/
│   │   │   ├── Bank/               # Bank bounded context
│   │   │   │   ├── Application/    # Use cases, DTOs (Application/Http/); the logo: BankLogoHolder (ImageHolder over Shared/Images), BankLogoSetter/Remover
│   │   │   │   ├── Domain/         # Entity, Event, Exception, Repository (framework-free); BankLogoReader read port
│   │   │   │   └── Infrastructure/ # Controller, Http, Messenger (event subscribers `<Effect>On<Event>`, see docs/rules/cqrs-naming.md), Persistence, Projection, Security
│   │   │   ├── BankAccount/        # BankAccount context — references Bank by id only (no object graph crosses the boundary; see docs/adr/bank-bankaccount-modeling.md)
│   │   │   │   ├── Application/    # Use cases, DTOs
│   │   │   │   ├── Domain/         # Entity, Event, Exception, Repository (framework-free)
│   │   │   │   └── Infrastructure/ # Audit, Controller, Persistence
│   │   │   └── Health/
│   │   │       └── Infrastructure/Controller
│   │   ├── Documents/
│   │   │   └── Document/           # evidence-class binaries — Document snapshot + append-only document_custody log, upload intent + UploadEvidence ingest (declare + raw-body PUT), DocumentStorage port + filesystem adapter, maintenance schedule, erasure owner behind Shared/Privacy — adr/documents-custody-log.md (`Domain/Scanning`, `Application/Scanning`, `Infrastructure/Scanning`: the scan sweep over leased compare-and-sets, the `MalwareScanner` port and its clamd adapter; D8 of docs/adr/documents-custody-log.md; `Application/Erasure`, `Domain/Erasure`, `Infrastructure/Erasure`: the operator erasure (`EraseDocument`, `ApplyErasure`), the `ErasureLedger` port and its restic adapter, `ReplayErasure` (restore and completion only), the erased-object sweep, the ledger override and the erasure commands under `Infrastructure/Cli`; D11; `Application/Listing`, `Application/Query`, `Domain/Projection`: the metadata listing and the custody trail — `DocumentNameOpener` batch-opens sealed names, `ListDocuments`, `ReadCustodyTrail`, the `afterSeq` query and the read-model rows; D10; `Domain/Preview`, `Application/Preview`, `Infrastructure/Preview`: the page preview — `PreviewDocument` unseals the original into the `PageRenderer` port, whose adapter speaks to the `renderer` sidecar over TCP, under `PreviewRenderLock`, and keeps the page as a derivative; ADR images-vs-documents-conservation-contract.md D9; `Application/Derivative`: `MaterialiseDocumentDerivative`, the one way a rendering of a document is kept as an image carrying the document's origin, admitted under `DbalDocumentOriginGuard` — the release after erasure is `Application/Erasure/ReleaseErasedDerivatives`; adr/images-vs-documents-conservation-contract.md D8; `Domain/Versioning`: the `DocumentVersionSlots` port — the `document_series` mutex the two slot takes lock through `Application/Versioning/TakeVersionSlot` (new version in `CommitUpload`, reopen in `RescanDocument`) and the lock-free recursive slot read, `DbalDocumentVersionSlots`; the series page is `Application/Listing/ReadDocumentSeries` over `DbalDocumentSeriesRepository`, the series erasure `EraseDocument::eraseSeries()`; adr/documents-custody-log.md D12)
│   │   ├── Frontoffice/
│   │   │   ├── Dev/Infrastructure/Controller
│   │   │   ├── Health/Infrastructure/Controller
│   │   │   └── Mercure/            # Mercure publishing & JWT (Domain + Infrastructure/Controller)
│   │   ├── Iam/                    # identity & access — promoted from Backoffice/Identity (adr/auth-rbac-subsystem.md D2 trigger)
│   │   │   ├── Identity/           # User aggregate + session firewall + parked RBAC core (Permission/AuthorizationPolicy/PermissionVoter) — adr/auth-rbac-subsystem.md, adr/rbac-authorization-model.md; the avatar: UserAvatarHolder/Setter/Remover (ImageHolder over Shared/Images), UserAvatarVoter, the owner-scoped read controller
│   │   │   ├── Invitation/         # reserved skeleton — identity/invitation epic
│   │   │   ├── Session/            # reserved skeleton — identity/invitation epic
│   │   │   └── Preferences/        # UserPreferences aggregate (theme, language) + own-user /me/preferences routes — adr/user-preferences.md
│   │   ├── Organization/           # tenancy — multi-tenant-ready, operation deferred (adr/identity-invitation-lifecycle.md D2)
│   │   │   ├── Organization/       # tenant aggregate — several per installation, created from the CLI (organization:provision / :administrator:create); profile read route
│   │   │   └── Membership/         # authoritative user↔org link (belonging, the roles held in the organization and whether the person may work there); references User/Organization by id; member-list read route
│   │   └── Shared/                 # minimal Kernel + capability modules — see docs/adr/shared-module-organization.md
│   │       ├── Kernel/             # DDD building blocks — [Domain] Aggregate, Entity (Identifiable/Timestamped), Enum (Currency), ValueObject (NormalizedText); [Application] Result
│   │       ├── ErrorContract/      # RFC 9457 pipeline — [Domain] Exception taxonomy; [Application] ProblemDetails/RedactionDenylist; [Infrastructure] ProblemDetailsFactory + ProblemDetailsResponder + ExceptionResponder/RateLimitListener
│   │       ├── I18n/               # languages the API speaks — [Domain] Locale; [Application] MessageCatalogue port; [Infrastructure] translator adapter + Accept-Language negotiation (adr/i18n.md)
│   │       ├── Uuid/               # identity VO — [Domain] Uuid + InvalidUuidException
│   │       ├── Http/               # HTTP adapters — [Infrastructure] CorrelationIdListener, content-addressed cache, JSON/Resource responders
│   │       ├── Serialization/      # serialization adapters — [Infrastructure] JsonDecoder + ResourceNormalizer
│   │       ├── Persistence/        # persistence adapters — [Infrastructure] DoctrineConnectionResetListener + QueryParam
│   │       ├── Clock/              # time: Clock port (Domain) + Symfony/native adapters (Infrastructure)
│   │       ├── Correlation/        # the correlation id of the unit of work: CorrelationContext port (Application) + request/delivery/process adapter, Messenger stamp and Monolog processor (Infrastructure)
│   │       ├── Tenancy/            # the organization of the unit of work: TenantContext port (Application) + one-slot adapter, console option, Messenger stamp/refusal and Monolog processor (Infrastructure)
│   │       ├── Event/              # event backbone (Domain/Application/Infrastructure): DomainEvent + EventBus, raw-DBAL event_store, mapper/serializer/upcaster, projection runner; see docs/adr/event-store-and-projections.md
│   │       ├── Audit/              # operational/actor audit axis (Domain/Application/Infrastructure): AuditLogger seam + AuditPolicy, raw-DBAL audit_log, hybrid capture (Infrastructure/Http: kernel.terminate access-log → activity, AccessDenied → security); see docs/adr/audit-activity-log.md
│   │       ├── Mailer/             # notification mail: port (Application) + plain-text adapter (Infrastructure)
│   │       ├── Monitoring/         # Sentry before_send adapters, event scrubbing/filtering (Domain/Infrastructure) + the resource the health probes answer (Application)
│   │       ├── Search/             # filters + keyset engine + cursor envelope (Domain/Application/Infrastructure)
│   │       └── Validation/         # Validator helper (Application) + EnumType constraint (Infrastructure)
│   ├── config/
│   │   ├── bundles.php
│   │   ├── services.yaml           # DI autoconfigure defaults
│   │   ├── services_test.yaml      # Test-only service overrides (YAML, not PHP)
│   │   ├── routes.yaml             # Attribute routing entry
│   │   └── packages/               # Doctrine, Doctrine migrations, Messenger, Mercure, Mailer, Nelmio CORS (PHP), Validator, Property Info, Cache, Framework, Routing, Monolog, Hautelook Alice
│   ├── migrations/
│   │   └── 2026/                   # Doctrine migrations (timestamped per year)
│   ├── tests/                      # PHPUnit (mirrors src/) + Functional + Behat context
│   ├── features/                   # Behat .feature files (BDD)
│   ├── behat.dist.php              # Behat 4 config (suites, contexts, gherkin mode)
│   ├── tools/                      # Per-tool configs + isolated Composer trees (phpstan, phpunit, phpmd, …)
│   ├── public/                     # FrankenPHP doc-root
│   ├── frankenphp/                 # Caddyfile + worker entry
│   ├── docs/                       # API-specific docs (upstream symfony-docker + local additions)
│   ├── composer.json
│   ├── openapi.json                # GENERATED OpenAPI document of the prod routes (make sf.openapi); the PWA types come from it
│   ├── tools/openapi/              # The document's dump script; the generator itself is tests/Support/OpenApi/
│   ├── tools/phpunit/phpunit.dist.xml  # PHPUnit 13 config + bootstrap
│   ├── tools/phpstan/phpstan.neon  # PHPStan (level: max) — sole type-checking gate
│   ├── rector.php
│   ├── .php-cs-fixer.php
│   └── Dockerfile                  # FrankenPHP-based image (digest-pinned base)
│
├── renderer/                       # Documents page renderer sidecar: Dockerfile + render_server.py (poppler behind a TCP server, no secret)
├── pwa/                            # Next.js PWA (Part: pwa)
│   ├── src/
│   │   ├── proxy.ts                # Next request-forwarding proxy entry
│   │   ├── app/                    # App Router (entry: layout.tsx + page.tsx)
│   │   │   ├── layout.tsx
│   │   │   ├── page.tsx
│   │   │   ├── globals.css         # Tailwind 4 CSS-first config (@theme / @config)
│   │   │   ├── error.tsx / global-error.tsx / not-found.tsx / forbidden.tsx / unauthorized.tsx  # route error boundaries
│   │   │   ├── _components/        # App-shell components (route-private)
│   │   │   ├── (auth)/             # Auth route group (login, accept-invitation, forgot/reset-password, recovery)
│   │   │   ├── (errors)/           # Error/maintenance route group (offline, rate-limited, unauthenticated, …)
│   │   │   ├── backoffice/         # Backoffice shell + 32 feature route segments (banks, users, invoices, … — many scaffolded shells); the bank logo control is `banks/_components/BankLogoControl.tsx`, the user avatar's `_components/AvatarControl.tsx` (own profile and own detail only)
│   │   │   └── status/             # Public status page (reuses FrontOffice health use case)
│   │   ├── components/
│   │   │   ├── ui/                 # Base UI primitives (@base-ui/react) + shared UI
│   │   │   └── erpify/             # Project-specific components
│   │   └── context/                # Business logic by bounded context — each capability is a vertical slice carrying only the DDD layers it needs
│   │       ├── backoffice/         # bank, bankaccount, health, user  — {application,domain,infrastructure}
│   │       ├── frontoffice/        # health  — {application,domain,infrastructure}
│   │       └── shared/             # capability modules (the dissolved shared kernel): access · date-time-provider · debug-token ·
│   │                               #   dependency-injection (Inversify) · dev-tools · environment · error (ProblemDetails) ·
│   │                               #   http-client · images (upload port, pre-upload check) · keyboard · navigation (safeHref) · notification · observability · preferences (stored theme and language) · rate-limit ·
│   │                               #   real-time (Mercure) · resource · routing · search · storage · styling · system-status ·
│   │                               #   theme · uuid · validation (Zod) · view-state · i18n (locale, catalogues, cookie writer, surface language) · number-formatter
│   ├── scripts/                    # generate-api-contract.mjs — writes http-client/infrastructure/apiContract.generated.ts from api/openapi.json
│   ├── tests/                      # Mirrors src/ (Vitest unit + Playwright e2e) + repo-guardrail tests (data-testid uniqueness, env allowlist, …)
│   ├── docs/                       # PWA-specific docs (prod deploy, etc.)
│   ├── package.json
│   ├── tsconfig.json               # strict: true, experimentalDecorators, emitDecoratorMetadata (Inversify)
│   ├── vitest.config.ts
│   ├── playwright.config.ts
│   ├── next.config.*               # Turbopack-aware
│   ├── eslint.config.*
│   └── Dockerfile                  # node:24-alpine (digest-pinned)
│
├── docs/                           # Repo-wide docs (primary AI retrieval source)
│   ├── index.md                    # ← Start here (generated index)
│   ├── project-context.md          # ← AI agent rules (load before generating code)
│   ├── project-overview.md
│   ├── architecture-api.md
│   ├── architecture-pwa.md
│   ├── integration-architecture.md
│   ├── bounded-contexts.md
│   ├── api-error-contract.md       # RFC 9457 Problem Details contract
│   ├── background-jobs-and-scheduling.md
│   ├── source-tree-analysis.md
│   ├── development-guide-api.md
│   ├── development-guide-pwa.md
│   ├── deployment-guide.md         # (+ vps-deployment.md, erpify-local-test-deployment.md)
│   ├── contribution-guide.md
│   ├── claude-code-quickref.md     # Full command catalog & recipes
│   ├── product-roadmap.md          # (+ saas-production-roadmap.md)
│   ├── adr/                        # Architecture decision records (bank-bankaccount-modeling, event-store-and-projections, …)
│   └── rules/                      # Authoritative coding rules (architecture, security, testing, …)
│
├── .github/workflows/
│   ├── ci.yml                      # Lint + test pipeline
│   └── codeql.yml                  # CodeQL security scanning
│
├── _bmad/                          # BMad module config
├── _bmad-output/                   # BMad outputs (planning + implementation artifacts)
├── design-artifacts/               # WDS design pipeline (product brief → trigger map → UX scenarios → design system → development)
├── docs-info/                      # Supplementary topic notes (mercure, local-fullstack-traffic, production-deployment, …)
├── binaries/ scripts/              # Local scripts/tools
├── make/                           # Make modules (ci, codeql, composer, config, db, deploy, docker, git, help, php, php-quality, php-test, pwa, super-lint, symfony, worktree, xdebug)
├── Makefile                        # Canonical entrypoint — includes make/*.mk
├── compose.yaml                    # Base Compose (php, pwa, postgres, messenger_worker)
├── compose.dev.yaml                # Dev overlay (bind mounts, hot reload)
├── compose.prod.yaml               # Prod overlay (worker, mailer)
├── compose.rehearsal.yaml          # Local prod rehearsal overlay (mailpit; tls-internal env file only)
├── compose.ci.yaml                 # CI overlay (ports on 127.0.0.1 only; added by make on a GitHub runner)
├── CLAUDE.md                       # Project-wide Claude Code guidance
└── README.md                       # Repo entry point
```

## Entry points

- **API HTTP**: FrankenPHP → `api/public/index.php` → `Erpify\Kernel` (`api/src/Kernel.php`).
- **API async workers**: `messenger_worker` Compose service running `php bin/console messenger:consume async --time-limit=3600`.
- **PWA**: `pwa/src/app/layout.tsx` + `pwa/src/app/page.tsx` (App Router defaults).

## Integration points

All browser traffic terminates at **FrankenPHP on `localhost`**. `/` is reverse-proxied to Next (`:3000` in-container); `/api/*` and `/.well-known/mercure` stay on PHP. See [`integration-architecture.md`](./integration-architecture.md).

## Critical folders — quick reference

| Path                                                          | Purpose                                                                                                                                                                                                                                                                                                                                                                                                                                                             |
|---------------------------------------------------------------|---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `api/src/{Backoffice,Frontoffice,Iam,Organization,Shared}/*/Domain/` | Pure domain — no framework imports                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| `api/src/Shared/ErrorContract/Domain/Exception/`              | Marker interfaces + `DomainException` base — see [`api-error-contract.md`](./api-error-contract.md)                                                                                                                                                                                                                                                                                                                                                                 |
| `api/src/Shared/ErrorContract/Application/`                   | `ProblemDetails` VO + `ProblemLocaliser` (its title in the reader's language) + framework-free redaction (`RedactionDenylist`, …)                                                                                                                                                                                                                                                                                                                                                                                |
| `api/src/Shared/Event/{Domain,Application,Infrastructure}/`   | Event backbone: `EventBus` port + `SymfonyMessengerEventBus`, hardened `DomainEvent` (`fromPrimitives` + injectable identity), raw-DBAL reproducible `event_store` (mapper/serializer/upcaster), and the projection runner (projector ≠ reactor, checkpointed catch-up + rebuild). Committed atomically with persistence at the use-case boundary; gate `make php.lint.event-bus`, see [`adr/event-store-and-projections.md`](./adr/event-store-and-projections.md) |
| `api/src/Shared/ErrorContract/Infrastructure/Http/`           | `ProblemDetailsFactory` (single throwable→wire mapping site), `ProblemDetailsResponder`, `EventListener/ExceptionResponder`, `EventListener/RateLimitListener`                                                                                                                                                                                                                                                                                                      |
| `api/src/Shared/Access/` | `Domain/Role` (the system roles) and `Infrastructure/Caller` (the acting user's id from the session, or `AccessDeniedException` — used by the Documents, Organization and Preferences controllers) |
| `api/src/Shared/Correlation/` | `Application/CorrelationContext` (the id of the unit of work in flight) and its adapters: `ScopedCorrelationContext` (delivery → main request → process), the Messenger stamp, its dispatch middleware and the worker listener that scope a delivery, and the Monolog processor |
| `api/src/Shared/Tenancy/` | `Application/TenantContext` (the organization of the unit of work in flight; throws when there is none) and its adapters: `ScopedTenantContext`, the `--organization` console option, the Messenger stamp with its dispatch middleware, worker listener, `#[TenantBound]` marker and refusal, and the Monolog processor |
| `api/src/Shared/Realtime/` | `Domain/RealtimeTopic` (a topic, addressed only inside an organization), the `RealtimePublisher` port with its Mercure adapter, and `Infrastructure/RealtimeSubscription` (the subscriber cookie, over the `RealtimeFeed` each module declares) |
| `api/src/Shared/Http/Infrastructure/`                         | `CorrelationIdListener`, content-addressed cache, JSON/Resource responders, `InterruptedRequestBody` and its listener (FrankenPHP's body-read failures → `Shared/Http/Domain/Exception/`)                                                                                                                                                                                                                                                                                                                                                                                          |
| `api/src/Shared/Http/Infrastructure/Upload/`                  | Raw-body upload plumbing shared by any route that reads `php://input`: `DiscardRawBodySpoolListener` (destroys the server's plaintext spool of the body on a route carrying `RawBodyRoute::ATTRIBUTE`) and the `PhpUploadBodySpool` it shares with the Documents `DiscardUploadSpoolListener` |
| `api/src/Shared/Search/Infrastructure/Persistence/Doctrine/`  | `FilterApplier` + `SearchFieldMap` — shared search-filter plumbing (mandatory allow-list); `DoctrineSearchEngine` (the ORM keyset entry point, 8-step pipeline) + `DoctrineKeysetSource` + `RowUniquenessGuard`, composing the pure `Keyset/` kernel. It governs the live ORM HTTP read-paths (Bank, BankAccount, User), producing a link-agnostic `Page` with opaque cursors; `Shared/Search/Infrastructure/Http/SearchResponder` is the single compositor of the cursor-only envelope                            |
| `api/src/Shared/Search/Infrastructure/Persistence/Keyset/`    | The persistence-agnostic keyset walk: `KeysetPaginator` over the `KeysetSource` port (ORM adapter `DoctrineKeysetSource`, DBAL adapter `Backoffice/Audit/…/Dbal/AuditTimelineKeysetSource`), plus the `Cursor`/`CursorCodec` wire token and `WirePaginationPolicy` both adapters consume |
| `api/translations/`                                           | Spanish titles of the problem types (ICU); the English is the literal in the code |
| `api/src/*/Application/`                                      | Use cases, DTOs, orchestration                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| `api/src/*/Infrastructure/`                                   | Doctrine, HTTP, Messenger adapters                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| `api/config/packages/`                                        | All bundle config (Doctrine, Messenger, Mercure, …)                                                                                                                                                                                                                                                                                                                                                                                                                 |
| `api/migrations/2026/`                                        | Doctrine migrations (timestamped per year)                                                                                                                                                                                                                                                                                                                                                                                                                          |
| `api/features/`                                               | Behat `.feature` files                                                                                                                                                                                                                                                                                                                                                                                                                                              |
| `pwa/src/app/`                                                | App Router routes & UI shells only                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| `pwa/src/context/<bc>/{domain,application,infrastructure}/`   | Business logic per bounded context                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| `pwa/src/components/ui/`                                      | Base UI primitives (`@base-ui/react`) + shared UI                                                                                                                                                                                                                                                                                                                                                                                                                   |
| `pwa/src/components/erpify/`                                  | Project-specific components                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| `pwa/src/context/shared/dependency-injection/infrastructure/` | Inversify container wiring                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| `pwa/src/context/shared/<capability>/`                        | Capability modules — the dissolved shared kernel (e.g. navigation, http-client, error, real-time, search); each is a vertical slice carrying only the DDD layers it needs                                                                                                                                                                                                                                                                                           |
| `docs/`                                                       | Primary AI retrieval source — start at `index.md`                                                                                                                                                                                                                                                                                                                                                                                                                   |
| `docs/rules/`                                                 | Authoritative coding rules                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| `make/`                                                       | Make modules included by root `Makefile`                                                                                                                                                                                                                                                                                                                                                                                                                            |
