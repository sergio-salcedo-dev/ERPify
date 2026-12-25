# Architecture — PWA (`pwa/`)

## Executive summary

The `pwa/` deployable is a Next.js 16 (App Router) + React 19 + TypeScript 6 application styled with Tailwind 4 (CSS-first config) and Shadcn primitives. Business logic is wired through **Inversify 8** for runtime DI and organised by **bounded context** under `src/context/`, mirroring the API's DDD layering (`domain / application / infrastructure`). Tests split between Vitest (unit) and Playwright (E2E).

## Technology stack

Versions are deliberately absent here. They live in [`docs/project-context.md`](project-context.md),
which `make php.lint.project-context` binds to the manifests that own them. A number restated in this
table would be a second copy nothing compares against — seven of them had drifted before anyone noticed.

| Category        | Technology                                        |
| --------------- | ------------------------------------------------- |
| Runtime         | Node                                              |
| Language        | TypeScript                                        |
| Framework       | Next.js (App Router, Turbopack dev)               |
| UI runtime      | React / React DOM                                 |
| Styling         | Tailwind CSS                                      |
| Component lib   | Shadcn                                            |
| Headless UI     | @base-ui/react                                    |
| Icons           | lucide-react                                      |
| Animation       | tw-animate-css (+ CSS)                            |
| Forms           | @hookform/resolvers                               |
| Translations    | next-intl (no locale routing), ICU MessageFormat  |
| DI              | Inversify (+ reflect-metadata)                    |
| Class utilities | class-variance-authority, clsx, tailwind-merge    |
| Unit tests      | Vitest (jsdom)                                    |
| Testing library | @testing-library/react, @testing-library/jest-dom |
| E2E             | Playwright                                        |
| Linting         | ESLint + `@next/eslint-plugin-next`               |
| Formatting      | Prettier                                          |

## Architecture pattern

**DDD + Hexagonal / Clean Architecture**, mirrored from the API. Dependencies point inward to `domain/`. The `app/` directory is the App Router shell only — business logic lives in `src/context/<bounded-context>/{domain,application,infrastructure}/`. Inversify wires concrete adapters to ports declared in `domain/` / `application/`.

### Bounded contexts

```text
pwa/src/context/
├── backoffice/
│   └── audit/ bank/ bankaccount/ health/ user/   # each {application,domain,infrastructure}
├── frontoffice/
│   └── health/{application,domain,infrastructure}
└── shared/                        # capability modules (each {domain,…,infrastructure}) — adr/shared-module-organization.md
    ├── access/ error/ resource/ dev-tools/                          # IAM, error, CRUD, dev tooling
    ├── date-time-provider/ notification/ observability/ real-time/  # ports + adapters
    ├── rate-limit/ search/ validation/ debug-token/ storage/
    ├── http-client/ dependency-injection/                           # kernel: fetch transport + Inversify container
    ├── images/                                                      # image write port + adapter, pre-upload check, Problem Details copy
    ├── i18n/                                                        # Locale allowlist + resolution (domain); next-intl request config + catalogue registry (infrastructure)
    ├── preferences/                                                 # the signed-in person's stored preferences (theme): port + API adapter + provider
    └── connectivity/ environment/ keyboard/ navigation/ routing/ system-status/ theme/ uuid/ view-state/
```

`src/components/` holds presentational components only:

- `ui/` — Shadcn primitives.
- `erpify/` — entity-agnostic backoffice design-system primitives, barrel-exported from `@/components/erpify`.

Pure cross-cutting helpers/hooks live as capability modules under `src/context/shared/<capability>/` (the former `src/lib/` bucket was dissolved) — never business logic.

### Images — one upload control, one display (`context/shared/images`, `components/erpify`)

Every consumer of `Shared/Images` (bank logo, user avatar) composes the same pair: `<ImageDisplay>` and `<ImageUploadField>` from `@/components/erpify`. A consumer screen never writes its own `<img>` over a stored image or its own `<input type="file">`.

- **Transport.** `HttpClient.putRaw(url, blob, guard?, options?)` sends the blob as the body of a `PUT` with no `Content-Type` of its own (the browser takes it from `blob.type` and fills `Content-Length`), over the same `request()` as the JSON verbs — one timeout, one 401 bounce, one set of minted `network-error` / `request-timeout`.
- **Port.** `ImageUploader` (`upload(url, file)`, `remove(url)`), bound as a singleton and implemented by `ApiImageUploader`. The **consumer passes its own write URL**: there is no generic upload route, so no write key lives in `API_ENDPOINTS`. Only the shared read route does (`IMAGES.GET`), composed by `imageReadUrl()` through `safeHref` and `encodeURIComponent`.
- **Domain.** `checkImageFile()` refuses an empty file, a type outside `image/jpeg|png|webp|gif` and a size over the 20 MiB cap before any byte leaves; it never truncates, resizes or re-encodes, and the server stays the authority. `imageProblemMessage()` maps each `ImageProblemType` (`image-length-required`, `image-too-large`, `image-unsupported-type`, `image-invalid`) and `invalid-uuid`, 401, 403, 404, 429, `network-error`, `request-timeout` to its own English message, with an unknown fallback.
- **Components.** `<ImageDisplay>` shows a placeholder when no id is held, while loading and on **any** load failure (an `<img>` does not expose the status), unmounting the `<img>` so no broken-image glyph paints. `<ImageUploadField>` receives async callbacks rather than resolving the port, because no `components/erpify` piece reaches the container: precheck refusals are inline, a server refusal is a persistent `<MutationError>` naming the kept file with a retry, and a second pick while one is in flight is ignored.
- **First consumer: the bank logo.** `BankLogoControl` (edit screen, behind `<Can permission={Permission.BANK_WRITE}>`) hands the field the bank's own write URL (`API_ENDPOINTS.BACKOFFICE.BANKS.LOGO_SET` / `LOGO_REMOVE`, one path, one verb each). The edit page owns `logoImageId` — seeded from the loaded bank and set from the write's answer, never refetched — and the control sits outside `BankForm`, so a name typed and not yet saved survives a logo change. The list (table name cell, cards, stacked rows) and the detail header show `<ImageDisplay alt="">` keyed by `row.id`; `Bank.logoImageId` and the realtime row carry the id (`null` when none), and a logo-only change pushes nothing, so other open clients learn of it on their next load.
- **Second consumer: the user avatar.** The avatar is read and written on the user's own routes, never by image id: `ImageDisplay` and `ImageUploadField` take an optional `src`, an owner-supplied URL (`API_ENDPOINTS.BACKOFFICE.USERS.AVATAR_READ`, through `ownerImageReadUrl()` and `safeHref`) that replaces the shared-route URL, and `src={null}` means nothing to read, never a fallback to `/images/{id}`. `AvatarControl` (profile and the user's own detail page only; the profile seeds it from `Identity.hasAvatar`, which `/me` carries, and both surfaces report each write to the session through `useOwnAvatarSessionSync` (`override`) so a return to the profile does not seed the answer given before it; the API refuses anyone else's write) uses `AVATAR_SET`/`AVATAR_REMOVE`, discards the image id the `PUT` answers, and bumps a revision in the query after a write so a replaced avatar re-fetches from its stable, `no-store` URL. The back-office top bar shows the signed-in user's avatar, read from the session's `hasAvatar` over the initials monogram; `Identity.avatarRevision` is a client-only token `/me` never carries, set on each of those writes and kept by `AuthProvider` across a re-probe of the same user, so the top bar requests the bytes just written. `User.hasAvatar` (absent reads as false) gates the read on the list screens, so a row without an avatar issues no request; the initials monogram is the fallback everywhere, including a failed load.
- **Harness.** `/backoffice/dev-tools/image-upload` drives the control against a stub write URL (`tests/e2e/backoffice/image-upload.spec.ts`).

### Documents — evidence upload (`context/shared/documents`, first consumer `bankaccount`)

Evidence keeps its original byte, so it never travels through the images pipeline (ADR `images-vs-documents-conservation-contract.md` D2/D3).

- **Port.** `DocumentUploader` (`DOCUMENT_UPLOADER_KEY`), implemented by `ApiDocumentUploader`: the declare (`POST /api/v1/documents/uploads`, size and the retention terms) then the raw `PUT …/{id}/content?filename=<encodeURIComponent(name)>` with the `File` itself as the body, so the browser streams it and sets the exact `Content-Length`. `checkDocumentFile()` refuses an empty file and one over 100 MiB before declaring; the timeout follows the server's own deadline (`uploadBudgetMs`).
- **Erasure.** `DocumentEraser` (`DOCUMENT_ERASER_KEY`), implemented by `ApiDocumentEraser`: `POST /api/v1/documents/{id}/erase` with the reason (`ErasureReason`, the API's four values) and the caller's current password in the JSON body, never the URL. `documentEraseProblemMessage` maps the answers, and an outcome the client cannot know (a lost connection, a gateway or 500 answer, `erasure-outcome-unknown`) is reported as unknown, never as a failure.
- **Progress.** `RequestOptions.onUploadProgress` on `putRaw`: `fetch` cannot report request-body progress, so `FetchHttpClient` sends that one request through an `XMLHttpRequest` that answers a `Response` and rejects like `fetch`, keeping the budget, the expiry bounce, the debug token and Problem Details parsing on one path (same-origin cookies, as `fetch`'s default).
- **First consumer: bank-account evidence.** `BankAccountEvidenceSection` on the account detail (shown with `bankAccount.readEvidence`; attach needs `bankAccount.attachEvidence` and `document.write`; download needs `document.download`) lists the evidence, attaches a new document and erases a document filed by mistake (`EraseEvidenceDialog`, `document.erase`, reason `uploaded_in_error`, the caller's password re-proved through `<PasswordInput>`; the right original is then filed again). A link never changes account and is never removed on its own, so no screen can leave a certificate linked to no account or move it out of the way of a holder's erasure. A failed erasure lands in the section's persistent `MutationError`. The kind fixes the retention terms (`EVIDENCE_RETENTION`), never the screen. The control's own label and help say the original is kept unchanged, which is the D3 misfiling guard for a screen with no image control.

### Languages — locale resolution and catalogues (`context/shared/i18n`, `messages/`)

Two languages, `en` and `es`, with no locale in the URL. Decisions: [`adr/i18n.md`](adr/i18n.md).

- **Domain** — `Locale` (the closed set), `parseLocale` (exact-token allowlist), `negotiateLocale` (`Accept-Language` against the allowlist, a bounded number of ranges) and `resolveLocale`: cookie `erpify-locale`, else the header, else the installation default (`APP_DEFAULT_LOCALE`, `es` when unset or unrecognised). No framework import.
- **Infrastructure** — `request.ts` is the `next-intl` request configuration (`next.config.ts` names it through the plugin): it runs once per page request on the server and returns the locale and that locale's messages. `catalogues.ts` is a static registry of imports, so a catalogue is selected by an admitted `Locale` and never by a path built from a request value. `next-intl.d.ts` types translation keys against the English catalogue, so an unknown key is a `tsc` error.
- **Catalogues** — `pwa/messages/<locale>/<namespace>.json`, ICU MessageFormat, one file per surface. English is the source of the key set; nothing falls back at runtime.
- **Root layout** — `<html lang>` is the resolved locale, and `NextIntlClientProvider` hands the same locale and messages to client components, so the server render and hydration agree. Every page already renders per request (the CSP nonce), so resolving a locale costs no static prerender.
- **Migrated so far** — the sign-in form. Its route title is still a literal `metadata.title` (route titles move together, with the gate that reads them). Shared components it renders (`SecondStepCodeForm`, `AccessWall`, `PasswordInput`'s toggle name, `FormField`'s required suffix) and every other surface are still English literals, each under a root that declares `lang="en"` until its story moves it.
- **Layering** — `next-intl` is imported from `app/`, `components/` and `context/**/infrastructure`; `context/**/domain` and `application` may not reach it (dependency-cruiser `i18n-library-stays-out-of-domain-and-application`). A schema keeps its own English message; the form picks the catalogue key by the schema's issue code.
- **Gates** — `tests/i18n-catalogue-parity.test.ts`, `tests/hardcoded-copy.test.ts`, `tests/ui-copy-language.test.ts`; what each proves and cannot see: [`../pwa/CLAUDE.md`](../pwa/CLAUDE.md) → "Rendered copy is a catalogue key".

### Shared execution toolkits — access (IAM) & resource (CRUD)

Two `context/shared/` modules abstract repeated **logic**, not repeated **structure**: entity modules keep owning their tables, forms, columns, and badges explicitly, and wire that UI into these hooks. The Bank module is the reference and is deliberately left untouched by them.

- **`context/shared/access/`** — the IAM core. `domain/` holds the access primitives (`UserStatus`, `Role`, `Permission` + `*` wildcard, `AccessContext`) plus the `Session`/`Identity` types and the pure `authorize(session, permission)` evaluator (`ALLOW = status===ACTIVE ∧ hasPermission ∧ roleContextValid ∧ domainPolicyAllow`). `AccessPolicyRegistry` is an intentionally empty seam for a future ABAC engine. `infrastructure/ui/` provides the `AuthProvider`, the `<Can permission|role>` hide-guard, the `RequireAuth` redirect guard, and a dev-only `DevSessionSwitcher`. The `AuthProvider` seeds nothing and persists nothing client-side: it is `hydrating` until a `GET /me` probe answers, and maps it as 200 → `authenticated` (the identity the server returned, permissions narrowed to the ones this client declares); 401 → `unauthenticated`; 502, 503 or 504 of any `type` → `unavailable` (the adapter raises `IdentityUnavailableError`; the sign-in form sits behind the same gateway); any other failure (network, client timeout, malformed body, another 5xx) → `unauthenticated` — except while an outage is already known, when a probe that reached no decision keeps `unavailable` instead of sending the visitor to a sign-in form behind the same gateway; only a 200 or a 401 ends a known outage. Probes are sequenced: the cold probe, a per-route re-probe and `login()` each take a ticket when they start and only the latest may apply its answer, and `logout()` invalidates any still in flight, so a slow probe never overwrites a later sign-in or sign-out; a superseded `login()` resolves to the session of the probe that won (or `null` when a sign-out did), never to a `null` its caller would read as a failed sign-in. `RequireAuth` renders its children only when `authenticated`, replaces `unavailable` with `/maintenance?next=…` and `unauthenticated` with `/login?next=…`, and holds either redirect while a document departure is claimed; the maintenance page's `Try again` returns to `next` through `safeInternalPath` (fallback `/backoffice`), and the landing navbar replaces `Sign in` and the Backoffice entry with a `Sign-in temporarily unavailable` notice while `unavailable`, whose `Try again` calls the provider's `refresh()` — a re-probe on the same route, since no navigation would ask again. The provider is mounted once in the root layout, so an `unavailable` verdict (502, 503 or 504) is bound to the route it was seen on: a client navigation reads `hydrating` again in the same render and re-probes, rather than bouncing back to `/maintenance` after the outage has ended. Once that re-probe starts the verdict is bound to no route at all, so returning to the original one before it answers probes again instead of replaying it, and `Try again` refuses a `next` that names `/maintenance` itself. `application/` exposes `useSession` and `useCan`/`useCanRole`. `infrastructure/ui/RecoveryReadinessProvider` (mounted in `BackOfficeLayoutClient`; it is a `.tsx`, so it sits in `infrastructure/ui/` like `AuthProvider` — `application/` hosts hooks and never a `.tsx` — and the hook that reads its context is in `application/`) holds the caller's recovery-secret readiness — `unknown`, `live`, or `not-live` (`none`/`expired`), the server's `live` and never a client clock reading: it reads `GET /me/recovery-secret` once, only for an ACTIVE `ADMIN` session; a pending or failed read stays `unknown`, and only `not-live` shows the shell's `<NoticeBanner>`. `useRecoveryReadiness` reads it; `useRecoveryReadinessPublisher` (a no-op without the provider, or outside that audience) is how `useRecoverySecret` folds its read and the mint/revoke answers in, so the shell never re-reads after a mutation. Access-level `UserStatus` is an auth primitive and is kept separate from any business status of the same name.
- **Second factor (TOTP).** `Identity.secondFactorEnabled` (from `GET /me`) tells every form that re-proves the password to ask for a code too: `useSecondFactorProof()` answers `asksForCode` from the session, and an `invalid-second-factor-code` answer (`demandCode()`) both shows the field and corrects the session's flag, since it proves an enabled factor; the field takes the focus when it appears, never on mount. The form sends a `PasswordProof` (domain: `currentPassword` and an optional `code`) through its port, and the adapters build the body with `passwordProofBody()` (infrastructure), which leaves a blank code out. The shared `CurrentPasswordDialog` does it for every administrative write and erasure, and `ChangePasswordForm`, the recovery-secret mint and the ADMIN invitation do it inline, each keeping a refused code on the code field; the recovery-secret revoke dialog closes on any failure like before, leaves the refusal on the panel's banner and asks for the code from its next opening. After any answer to a request that carried a code, except success, the code field is emptied — a code that reached the server is spent or counted — and a failure that was not the code's asks for a new one. The field is `SecondFactorCodeField` over the `OneTimeCodeInput` primitive (plain text, `one-time-code` autocomplete, the text-assist attributes off, the type not overridable). The sign-in, the reset completion and the recovery redemption route `second-factor-required` (401) to an outcome of their own and repeat the SAME request with the code (`SecondStepCodeForm`), holding the credential in component state only (the login form's own field gives its copy up on entering the step); a refused code is the uniform 401 `unauthenticated` to a request that carried a code, the code budget's 429 `rate-limited` asks the user to wait (the login reads a 429 that way only when a code was sent, so the first step stays neutral), and a credential the server accepted is never posted again — when the session probe after it fails, the form offers only another probe. The profile's `SecondFactorPanel` enrols (secret and `otpauth://` URI shown as text with copy controls — no QR encoder is in the tree), confirms, shows the recovery codes once, issues new ones and disables, through the `SecondFactorRepository` port (`SECOND_FACTOR_REPOSITORY_KEY`); while the codes are on screen it holds the reload a credential replacement triggers (`holdCredentialReplacementReload()`, released on acknowledgement) and guards leaving with `beforeunload`, and an activation whose 2xx body cannot be read (`SecondFactorActivationUnreadable`) is reported as "very likely on, issue new codes"; the user detail's `UserSecondFactorControl` (`users.resetSecondFactor`, shown when the detail's `secondFactorEnabled` is true) resets another identity's factor, asking for an explicit confirmation sent as `confirmLockedFactor: true` when `secondFactorLocked` is true. Rationale: ADR [`two-step-verification.md`](adr/two-step-verification.md).
- **`context/shared/preferences/`** — the signed-in person's own preferences, held by the API so they follow the person across devices ([`adr/user-preferences.md`](adr/user-preferences.md)). `domain/` is `UserPreferences` (`{ theme }`, reusing `theme/domain/Theme`) and the `UserPreferencesRepository` port (`read`, `replace`); `infrastructure/ApiUserPreferencesRepository` speaks `GET`/`PUT /api/v1/me/preferences` and refuses a theme the client does not know as a malformed answer. `application/ThemePreferenceSync` is the framework-free policy — a stored theme is applied once per sign-in; a person with nothing stored (`read()` answers `null`) keeps the device's theme and an explicit one is stored for them; a choice is applied at once and then stored with `keepalive`; writes leave one at a time and only the last of several is sent; a refused write restores the last acknowledged theme — and `infrastructure/ui/ThemePreferenceProvider` binds it to `next-themes` and the session in the root layout. Every control changes the theme through `application/useThemePreference()` (the settings page's radio group and `<ThemeToggle>` alike); `next-themes`' `erpify:theme` key survives only as the cache its inline script paints from before any request answers.
- **`context/shared/resource/`** — the generic CRUD execution core. `domain/` defines the `CrudRepository<T,TInput>` port, the cursor-only `ResourceSearchCriteria`/`ResourceSearchPage<T>` (reusing the shared `PageEnvelope`), and the `ResourceSearchNavigator`. `infrastructure/` ships an `InMemoryCrudRepository` + `InMemoryResourceNavigator` over opaque base64 offset links (the client forwards links verbatim, mirroring the real keyset contract). `application/` provides `useQueryState`, `useResourceItem`, `useResourceMutations`, and `useResourceList` — the list state machine generalized from the Bank list page (two load paths, monotonic request guard, query-reset-on-change, optimistic single + bulk delete, record peek, empty-page recovery) **minus** the Mercure realtime block.

The first consumer is the **User module** (`context/backoffice/user/` + `app/backoffice/users/` + the public `app/(auth)/` pages), which binds an `InMemoryUserRepository` into the DI container and is backend-swap-safe: an `Api*Repository` later fills the same ports with no consumer change. Design record: `docs/superpowers/specs/2026-06-14-iam-user-management-frontend-design.md`, removed from the tree and readable in git history.

### Audit investigation (Backoffice)

`context/backoffice/audit/` + `app/backoffice/audit/` is the read-only investigation UI over the 4.1 `audit_log` timeline read model (`GET /api/v1/backoffice/audit/timeline`). It deliberately does **not** reuse the `shared/resource` CRUD toolkit: Backoffice consumes the audit trail and never writes it (D5), so the ports are read-only (`AuditTimelineRepository.search` + `AuditTimelineNavigator.follow`) and the list hook is a lean, dedicated `useAuditTimeline` (keyset load + monotonic request guard + empty-tail recovery + derived boundary state, no selection/bulk/delete) — depending on the fat `CrudRepository` here would be an ISP violation with throwing write stubs.

- **DI bindings** (`shared/dependency-injection/infrastructure/Container.ts`): `BackOfficeAuditTimelineRepository` → `ApiAuditTimelineRepository`, `BackOfficeAuditTimelineNavigator` → `ApiAuditTimelineNavigator` (both singletons). The endpoint is registered once in `ApiEndpoints` (`BACKOFFICE.AUDIT.TIMELINE`).
- **State lives entirely in URL params** (`useAuditUrlState`), never `localStorage` — an `actor_id`/`resource_id`/`ip` is PII, and the URL keeps an investigation shareable for a ticket. The serialized filter has a stable memo identity so the keyset cursor never thrashes; `?entry=<id>` deep-links the drawer.
- **One grouped table** (`AuditTimelineTable`) renders per-day `<tbody role="rowgroup">` dividers, with one roving tabindex over a native table (sidestepping the `jsx-a11y` S6847 focusable-row antipattern), a 2px `{color.security}` lateral accent as a second channel, and a read-only `<RecordSheet>` drawer whose pivots re-filter the same log. `correlation_id` is a per-row chip and a filter axis of its own ("Follow this correlation"), never a rendered grouping. It is `null` on a row an erasure anonymised or recorded: the table shows a dash and the pivot is not offered.
- **PII-aware presentation**: `ActorChip` reads the materialised `actorErased` GDPR flag as a distinct "anonymized (GDPR)" chip (the post-erasure UUID is never shown as an id); the drawer suppresses the follow-this-actor **and** follow-this-resource pivots on an erased axis, symmetrically — the leftover identifier is a pseudonym, so pivoting on it would filter the trail by an identity that denotes nobody while presenting it as a live reference; `RedactedValue` renders the `[REDACTED]` sentinel (≠ a real null «—»); `MetadataBlock` escapes JSON with a size guard. The drawer's detail-only `ip`/`userAgent`/`metadata` sections are **specified-but-dormant** until the 4.2a detail endpoint lands (deferred until auth) — the drawer renders them from an optional `detail` prop, dormant otherwise.

- **A record's own history** (`infrastructure/ui/RecordHistory.tsx`, mounted on the Bank and BankAccount detail pages) is the same read model narrowed to one record: `recordHistoryCriteria` filters by `resourceType` + `resourceId` + `level = change`, `useRecordHistory` accumulates pages ("Load more" follows the server's `next` link and appends), and an entry's diff is `useAuditEventDetail`, read when that entry is first opened. The component gates itself on `Permission.AUDIT_TRAIL_READ` and on the id being a UUID — without either it renders nothing and resolves no repository, so no request leaves. Every read of the trail is recorded, so nothing reads without a press: the section starts closed, what was read stays loaded while hidden, and a new `revision` (the record's `updatedAt`) raises a "record changed" notice with a Reload button instead of a re-read. The resource types it is asked for live in `domain/AuditedRecord.ts` and are read back out of the API entities by `tests/audit-resource-type-agreement.test.ts`. It adds no binding and no endpoint; the decisions are [`docs/adr/audit-activity-log.md`](adr/audit-activity-log.md) D5.1. The same permission gates the audit page (`<Can>` in `app/backoffice/audit/page.tsx`) and its menu entry, and `ApiAuditTimelineNavigator` follows only links whose path is the timeline route.

UX contract: [`pwa/DESIGN.md`](../pwa/DESIGN.md) → _Audit surfaces_ (shipped in #377, its UX run committed in `4c5bb241`; the journey toggle and its `?view=` axis were retired in #928, so correlation reads as a per-row chip plus a filter axis). The access and identity screens follow _Access surfaces_ in the same file (#458).

### Where shared code goes (decision rule)

Cross-cutting code has several homes; pick by **purpose**, not just "is it reused". Mirrored in [`pwa/CLAUDE.md`](../pwa/CLAUDE.md).

| Put it in…                                                                                 | When it is…                                                                                                                                                     | Examples                                                                                                                             |
| ------------------------------------------------------------------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------ |
| `context/shared/<module>/infrastructure/`                                                  | backed by a **domain port** / swappable adapter, or part of a port-backed module                                                                                | `notification/`, `date-time-provider/`, `validation/`, `observability/`; `http-client/`, `dependency-injection/` (kernel)            |
| `app/_components/` (or a route's own `_components/`)                                       | a **landing/marketing** presentational component (its own raw-palette + `tw-animate-css` / CSS language) used only by its `app/` route — co-located, not shared | `Navbar`, `Footer`, `FeatureCard`                                                                                                    |
| `components/erpify/`                                                                       | an **entity-agnostic backoffice / app-shell design-system primitive**, reused across surfaces, barrel-exported from `@/components/erpify`                       | `DataTable`, `AsyncBoundary`, `EmptyState`, `StatusBadge`, `Spinner`, `Logo`, `SidebarItem`, `StatCard`                              |
| `components/ui/`                                                                           | a raw **Shadcn** primitive                                                                                                                                      | `button`, `dialog`, `input`                                                                                                          |
| `context/shared/<capability>/`                                                             | a **pure helper or generic hook** with no domain identity (promoted from the former `src/lib/`)                                                                 | `safeHref` (`navigation/`), `uuidV7` (`uuid/`), `useDebouncedValue` (`search/`)                                                      |
| `components/` (root)                                                                       | the **one** foundational helper `components/ui/` is allowed to import — it must not reach up into the context tree for it                                       | `cn` (`components/cn.ts`)                                                                                                            |

The back-office (token-driven Shadcn + `@/components/erpify`) and the landing/marketing surface (raw-palette + `tw-animate-css` / CSS, under `app/_components/`) are two deliberate design languages — use the one matching the surface; don't cross-import. App-shell primitives reused by both (e.g. `Logo`) live in `@/components/erpify`. The former `context/shared/infrastructure/ui/components/` folder (atomic-design `atoms`/`molecules`/`organisms`) was retired: app-shell primitives → `@/components/erpify`, marketing components → `app/_components/`.

The `notification` module (`context/shared/notification/{domain,infrastructure}/`) provides transient user feedback. Its first channel is **Toast**: the `ToastNotifier` port with a Sonner adapter (`SonnerToastNotifier` + `SonnerToaster`, mounted once in the root layout) and the `toastNotifier` singleton. The naming leaves room for additional channels (`Banner`, `Push`) and alternative adapters without renaming the port.

### Observability — Telemetry seam

The `observability` module provides a non-user-facing diagnostic channel for infrastructure failures (network errors, malformed payloads, authorization retries) that should never surface as UI toasts.

- **Port** — [`Telemetry.ts`](../pwa/src/context/shared/observability/domain/Telemetry.ts) declares `warn(message, ctx?)` / `error(message, ctx?)` with an optional `TelemetryContext { scope?, cause? }`. `domain/` depends only on this interface. The `cause` contract is adapter-dependent: a _local_ adapter (console) may forward it as-is, but any _external/network_ adapter (Sentry/Datadog) MUST serialize + scrub it before transmission.
- **Adapter** — [`ConsoleTelemetry.ts`](../pwa/src/context/shared/observability/infrastructure/ConsoleTelemetry.ts) implements the port; it emits to `console.warn` / `console.error` when `NEXT_PUBLIC_APP_ENV` is `dev` or `staging`, and is a no-op in `prod` (or unknown). `NODE_ENV` alone cannot distinguish staging from prod — both build images run in `production` mode — so `NEXT_PUBLIC_APP_ENV` is the correct gate.
- **Decorator** — [`ThrottledTelemetry.ts`](../pwa/src/context/shared/observability/infrastructure/ThrottledTelemetry.ts) wraps any `Telemetry` and coalesces a flood of identical diagnostics (same level + scope + message) into one emit per window (10s default), surfacing the suppressed count as a `(+N suppressed)` suffix on the next emit. It protects the console today and a metered Sentry/Datadog sink tomorrow. The backing key map is bounded (size cap + TTL sweep, defaults 1000 keys / 1h) so a future dynamic-keyed call site can't grow it without limit in a long-lived tab.
- **Singleton** — `telemetry` exported from `@/context/shared/observability/infrastructure` (`index.ts`) is the only instance: `ThrottledTelemetry` wrapping a `CompositeTelemetry` fan-out, so the coalescing happens once, before **any** sink. `ConsoleTelemetry` is always a sink; `SentryTelemetry` joins it only when `NEXT_PUBLIC_SENTRY_DSN` holds an `https://` DSN, so tests and bare checkouts never emit. Datadog slots in as one more composite entry behind the same kind of gate — the throttle and every call site stay put. Every `dataCollection` category is set to its restrictive value, and events and streamed spans are scrubbed on the way out by `scrubSentryEvent` (`beforeSend`) and `scrubSentrySpan` (`beforeSendSpan`), mirroring the API's denylist, and routed through a same-origin `/monitoring` tunnel, so the locked-down CSP `connect-src` needed no widening.
- **Realtime integration** — [`useMercureRealtime.ts`](../pwa/src/context/shared/real-time/infrastructure/useMercureRealtime.ts) is a generic hook centralising Mercure authorize / subscribe / reconnect-reauth for all entity-specific realtime hooks. Entity hooks (e.g. [`bankRealtime.ts`](../pwa/src/context/backoffice/bank/infrastructure/bankRealtime.ts)) delegate to it by supplying `{ topics, authorizePath, parse, onEvent, scope }`. Failures — subscription skipped, cookie refresh failed, malformed payload — route through `telemetry.warn` with the hook's `scope` for traceability, never to the UI. The authorize goes through the injected `HttpClient` port, so a refusal arrives as a typed `HttpError`: **a 401 or 403 is a terminal denial** (expired session, revoked permission) and closes the subscription, because the transport reconnects on its own and would otherwise re-authorize forever against a gate that keeps refusing. Any other failure keeps the stream and the debounced retry. An abandoned feed reports `realtime authorization revoked` and stays stale until the surface remounts.

## Layer responsibilities

| Layer             | Contains                                                                                                | Must NOT depend on                                     |
| ----------------- | ------------------------------------------------------------------------------------------------------- | ------------------------------------------------------ |
| `domain/`         | Entities, value objects, repository / port **interfaces**, domain errors                                | React, Next, Inversify, fetch, third-party SDKs        |
| `application/`    | Use cases, DTOs, orchestration                                                                          | Infrastructure implementations (only their interfaces) |
| `infrastructure/` | HTTP clients, Inversify bindings, Next-aware adapters, presentational hooks bridging React to use cases | — (outermost)                                          |

## Routing

- **App Router** under `src/app/`.
- Entry: `app/layout.tsx` (root layout) + `app/page.tsx` (root page).
- `app/globals.css` holds Tailwind 4's CSS-first `@theme` / `@config` directives.
- `app/backoffice/` is the backoffice route segment. `/backoffice/health` is the internal admin health page: same Atlassian-style status presentation as `/status`, but in the backoffice design language (design tokens + `@/components/erpify`, never the marketing palette). It auto-runs `BackOfficeCheckHealth` on mount, renders an aggregate `SystemStatusBanner` plus a per-component `<StatusBadge>` row, and — being an internal diagnostic surface — keeps surfacing the technical `ProblemDetails` / correlation id on failure. Both status pages reuse the pure status model in `@/context/shared/system-status/domain/SystemStatus` (`SystemStatus`, `deriveSystemStatus`, `systemHeadline`, `componentStatusLabel`) and the styling-agnostic `StatusBannerView` (`@/context/shared/system-status/infrastructure/ui/`), each passing its own design-language theme (palette + layout) so structure is shared without crossing palettes.
- `app/status/` — public, unauthenticated service status page (Atlassian-style). Auto-runs the existing `FrontOfficeCheckHealth` use case on mount, renders an aggregate banner and per-component rows. Presentation components live in `app/status/_components/` in the marketing design language (raw Tailwind palette, not `@/components/erpify`). Linked from the navbar and footer. Distinct from the internal admin `app/backoffice/health/` page.

## Dependency injection

- Inversify 8 container assembled in `src/context/shared/dependency-injection/infrastructure/`.
- `tsconfig.json`: `strict: true`, `experimentalDecorators: true`, `emitDecoratorMetadata: true` (required for Inversify class decorators).
- `reflect-metadata` imported once at the React entry point (`app/layout.tsx`).

## Data fetching & integration

- Same-origin under FrankenPHP in dev/prod: `/api/*` is served by Symfony on `localhost`.
- Server-side fetches use `SYMFONY_INTERNAL_URL` (Compose-internal); client-side fetches use the public URL.
- Mercure SSE consumed at `/.well-known/mercure` (same origin, JWT subscribed).
- **Transport types are generated.** `context/shared/http-client/infrastructure/apiContract.generated.ts` is written by `make pwa.contract` from `api/openapi.json` and exposes `ApiSchemas`, `ApiOperations` (keyed by the API's route name), `ApiRequestBody<Id>` and `ApiResponseBody<Id, Status>`. An adapter types its wire shapes from it and maps to its hand-written domain type, so a member the API renames stops the adapter compiling; `domain/` and `application/` never import it. A facet the API does not type is `unknown`. The runtime `ResponseGuard`s stay — the type is a claim, the guard is the check. Migrated so far: the four typed bank operations (search, get, create, update), pinned by type-level assertions in `tests/context/backoffice/bank/infrastructure/bankApiContract.test.ts`; the bank count and the logo write stay hand-typed because the API registers those operations as untyped. Decision: [`adr/api-contract-openapi.md`](./adr/api-contract-openapi.md).

Every `/api/*` response is read once in `FetchHttpClient`, which publishes the Symfony profiler token from the `X-Debug-Token` / `X-Debug-Token-Link` headers through the `DebugTokenObserver` domain port (`context/shared/debug-token/domain/`). A dev-only `<SymfonyDebugToolbar>`, mounted in `app/layout.tsx` behind `isDevToolsAvailable()`, subscribes to that port and, on the **first** token of the session, fetches Symfony's `/_dev/wdt-loader/{token}` loader once and mounts the real interactive toolbar inside the PWA. A later token neither re-fetches nor re-wipes the host — sfjs installs global XHR/fetch hooks that already track later requests, and re-wiping would deref the toolbar DOM under them — so the main bar stays bound to the session's first request; the latch flips only on a successful mount, so a failed load still retries on the next token. The fragment's **head nodes mount ahead of its body ones**: the parser hoists the loader's leading `<link rel="stylesheet">` into `<head>`, so a body-only read drops the toolbar's entire stylesheet. In production the container binds an inert `NoopDebugTokenObserver` and the component is never mounted (dead-code-eliminated), and the prod API emits no debug-token headers. Under automated e2e the live-stack runs the PWA in dev mode, so the toolbar would mount and its profiler DOM (the AJAX panel grows a `<tbody><tr>` per `/api/*` call) would inflate document-wide Playwright locators such as `tbody tr`; Playwright therefore sends an `x-erpify-e2e` request header and the layout suppresses the toolbar for those runs via `isAutomatedTestRequest()`. Design record: `docs/superpowers/specs/2026-06-14-pwa-symfony-debug-toolbar-design.md`, removed from the tree and readable in git history.

### Leaving the document: the request budget and the session-expiry claim

Two invariants live in `FetchHttpClient` because it is the only place that can hold them for every caller.

**No request hangs forever.** Every request carries an `AbortController` armed with a 30 s default; `RequestOptions.timeoutMs` overrides it per call. The budget covers the **body**, not just the handshake — `request()` drains the response while the controller is still armed and hands the text back, because `fetch()` resolves on response _headers_ and a timer cleared at that point leaves a stalled body unbounded (a chunked reply held open by a proxy, a half-closed connection), which is the whole invariant failing in the one direction nobody looks. Giving up mints `request-timeout` (status 0) rather than `network-error` — an offline client sent nothing, while a timed-out request may well have been received and applied, and reading them as one thing misleads triage. The per-call override is what lets a caller state a tighter bound: sign-out passes 3 s down through `SessionsRepository.revokeCurrent(budgetMs)`, a port that speaks in milliseconds so no transport type reaches it. Sign-out **also** races that budget in the layout, and the two are not alternatives — the transport bound covers a _request_, the race covers the _operation_, and only the race keeps the interaction from being pinned on something that is not a fetch. It is also what makes the sign-out recovery reachable: `logout()` clears the session in its own `finally`, and the guarded subtree the menu and its status region live in goes away with it, so waiting for `logout()` to settle before navigating guarantees there is nothing left to announce into.

**A session-expiry bounce happens once, and is bounded.** A non-handshake 401 claims `sessionExpiry` (`context/shared/access/application/`) and hard-navigates to `/login?next=…&reason=session-expired`. The claim is the single-flight guard — a burst of concurrent 401s navigates once — and it is also what `<SessionExpiryCurtain>` (mounted by `AuthProvider`) reads to replace the application while the document is on its way out. `location.replace()` _schedules_ a navigation rather than stopping execution, so the 401 still travels back to its caller and still throws; suppressing the render from above is what keeps every error UI quiet during the unload window without a single caller learning a second failure shape.

Both the bounce and the sign-out navigation go through `navigation/infrastructure/hardNavigate`, which exists because a full-document navigation has three outcomes and only one is observable by catching: it can be **refused** (throws), **commit** (the document is discarded), or be **ignored** — a sandboxed navigable drops it silently, raising nothing. Keying recovery on the throw left both callers latched for the life of the document. `hardNavigate` reads the missing signal by elimination: a document that committed never observes its own budget elapsing, so a budget that does elapse (with no `pagehide`) means the document stayed, and the caller releases whatever it latched. The reading is deliberately one-sided — a real-but-slow navigation reports the same way — which is why the budget is generous, why every caller treats the report as "assume nothing left, make the affordance usable again", and why the sign-out message states the _wait_ rather than the _outcome_: announcing a failure there would be a lie told to the one user who cannot see the page change under them. `pagehide` is read with its `persisted` flag, because it states two different facts: `false` is the document being discarded (this navigation committed), `true` is bfcache entry or a freeze — iOS Safari fires it whenever the app is backgrounded — from which the document can come back, and treating that as a commit disarms the caller's only bound permanently. The destination is refused rather than trusted: `hardNavigate` is the one line the navigation linter will never look at again, so it puts every candidate through `safeInternalPath` and reports a non-internal one as `refused`.

### Server-driven filtered search

Filterable lists are **server-driven**: filtering, sorting, and keyset pagination are resolved by the API, not in the browser. The shared vocabulary mirrors the API's generic `filters[]` contract:

- `context/shared/search/domain/` — `Filter` (discriminated union by `FilterOperator`:
  `eq | in | contains | gte | lte`) is the typed, framework-free vocabulary.
- `context/shared/search/infrastructure/buildSearchParams.ts` — serializes a `Filter[]` into the exact wire
  grammar (`filters[N][field|operator|value]`; `filters[N][value][]` for `in`), returning a composable
  `URLSearchParams`. **Filters-only** since PR3 — it never emits `after`/`before` (W11): a cursor only ever
  reaches the API via a server link replayed verbatim, never one the client builds.
- **Cursor-only consumer (PR3, W11).** The API wire is cursor-only: the `pagination` envelope is
  `{ hasNext, hasPrev, count, links: { next, prev } }` (`context/shared/search/domain/PageEnvelope.ts` +
  `PaginationLinks.ts`; `next`/`prev` are `string | null`, always present). There are **no** page numbers and
  **no** exposed cursor scalar — the opaque cursor lives inside `links.next`/`links.prev`. Two seams keep the
  client from ever decoding or reconstructing it:
  - **first page / query change** → the _domain_ port `BankRepository.search(criteria)` is **link-free**
    (`criteria` = `filters` + `sort` + `direction` + `limit`, no cursor). It sends no `paginationMode`, so the
    API defaults to `LIGHT` (no `COUNT(*)`, `count: null`); request `paginationMode=detailed` only on a view that
    renders a total. `limit` is clamped to `WIRE_MAX_LIMIT` (100, mirror of the API ceiling, D-Cap).
  - **next / prev** → the _application_ port `BankSearchNavigator.follow(link)`
    (`context/backoffice/bank/application/BankSearchNavigator.ts`; impl `ApiBankSearchNavigator`) re-sends
    `envelope.links.next!` / `links.prev!` **verbatim** after a same-origin/relative `safeHref` check — it never
    parses the link to extract a cursor or filters. The transport `string` lives in the application layer, never
    the domain port. See `context/backoffice/bank/infrastructure/ApiBankRepository.ts` as the reference consumer.

Two list-behaviour rules are load-bearing:

- **Discard the cursor when the query changes (W8).** Any change to a filter, the sort, or the page size resets
  to the first page via `search(criteria)` (no cursor) — so a stale cursor is dropped by construction. Only
  sequential prev/next navigation follows the last response's `links`. **A dead cursor restarts the list**:
  a followed link answered 422 `invalid-cursor` (a rotated secret, a release that changed the cursor format)
  is dropped and the first page of the same query is read, once — `isDeadCursor`
  (`context/shared/search/application/`), applied by `useResourceList`, the bank-accounts page,
  `useAuditTimeline` and `useRecordHistory`. The same answer to a request that carried no cursor is shown as
  the problem, so the restart cannot loop. A `null` link renders as a **disabled
  (not hidden)** prev/next control (D-A11y, AR15 — see `pwa/CLAUDE.md`; `BanksPagination.tsx`).
- **Reconcile realtime by refetching.** Under server-driven search the client cannot decide whether a Mercure
  `created`/`updated`/`deleted` belongs on the current page, so every event triggers a coalesced silent
  refetch of the current page (yielding to an in-flight optimistic bulk delete). There is no in-memory merge.

Recipe to make a new list filterable → [`pwa/docs/server-driven-search.md`](../pwa/docs/server-driven-search.md).

## Error consumption

The PWA consumes the API's [RFC 9457 Problem Details](./api-error-contract.md) contract. Routing/UI logic determines the semantic category from `type` (opaque, stable identifier) — never from message text or status code alone. `correlation-id` from the body (or the `X-Correlation-Id` response header) links to server-side log lines for support tickets.

## Configuration

- Build/dev: `next.config.*` (Turbopack-aware), `eslint.config.*`, `tsconfig.json`.
- Tailwind 4: configured via CSS in `app/globals.css` (no separate `tailwind.config.*` required).
- Tests: `vitest.config.ts`, `playwright.config.ts`.
- Env: `pwa/.env.local` for host overrides; `NEXT_PUBLIC_*` vars are inlined at build time. `APP_DEFAULT_LOCALE` (`es` | `en`) is server-only and read per request, so one image serves either value.

## Testing strategy

| Layer         | Tool                                           | Entry                                                                                                                                              |
| ------------- | ---------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| Unit          | **Vitest** (jsdom)                           | `pwa/vitest.config.ts`, run via `make pwa.test.unit`                                                                                               |
| E2E           | **Playwright**                            | `pwa/playwright.config.ts`, run via `make pwa.test.e2e`                                                                                            |
| Watch         | Vitest                                         | `make pwa.test.unit.watch`                                                                                                                         |
| Reports       | Playwright HTML                                | `make pwa.test.e2e.reports`                                                                                                                        |
| Lint / format | ESLint + dependency-cruiser + Prettier + `tsc` | `make pwa.quality` (all four), `make pwa.lint.graph` (graph boundaries only), `make pwa.lint` (ESLint --fix), `make pwa.format` (Prettier --write) |

`tests/` mirrors `src/`. Tests are colocated by bounded context.

## Source tree

See [`source-tree-analysis.md`](./source-tree-analysis.md) for the full annotated tree.

## Development & deployment

- Dev setup: [`development-guide-pwa.md`](./development-guide-pwa.md).
- Prod deploy: [`deployment-guide.md`](./deployment-guide.md).
