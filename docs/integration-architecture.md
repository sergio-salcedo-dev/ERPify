# Integration Architecture

How the `api/` and `pwa/` parts communicate, and the traffic topology that makes it work.

## Parts

| Part | Role | Port(s) |
|---|---|---|
| `api/` (FrankenPHP) | Origin for all browser traffic; hosts Symfony API + serves Mercure Hub + reverse-proxies HTML | `:80` / `:443` (dev), `:443` (prod) |
| `pwa/` (Next.js) | Web UI rendering | `:3000` (inside the Compose network) |
| PostgreSQL | API's primary data store | Internal Compose network |
| Mercure Hub | SSE hub (separate or embedded) | Behind `/.well-known/mercure` on the FrankenPHP origin |
| `messenger_worker` (prod/ci only) | Symfony Messenger consumer | N/A (no HTTP) |

## Traffic topology (default: Docker dev)

```text
                       ┌─────────────────────────────┐
browser → localhost ──▶│     FrankenPHP (Caddy)      │
                       │   TLS + same-origin mux     │
                       └──────────────┬──────────────┘
                                      │
                ┌─────────────────────┼─────────────────────┐
                │                     │                     │
         GET / (HTML)           /api/*  (HTTP)         /.well-known/mercure  (SSE)
                │                     │                     │
                ▼                     ▼                     ▼
         pwa  :3000             Symfony Kernel          Mercure Hub
        (Next.js SSR/RSC)       (api/src/Kernel)        (JWT, topics)
                                      │
                                      ▼
                               PostgreSQL  (Doctrine)
                                      │
                                      ▼
                            Messenger transport (Doctrine)
                                      │
                                      ▼
                           messenger_worker  (prod/ci)
                                 │      │
                                 ▼      ▼
                             Mailer   Audit / async handlers
```

## Integration points

| # | From | To | Protocol | Notes |
|---|---|---|---|---|
| 1 | Browser → FrankenPHP | pwa Next SSR | HTTP (reverse-proxy) | HTML on `/`; FrankenPHP forwards to `pwa:3000` in the Compose network. |
| 2 | Browser → FrankenPHP | Symfony API | HTTP | Path `/api/*`. Same origin as HTML, so no CORS preflight in the default flow. |
| 3 | Browser → FrankenPHP | Mercure Hub | SSE / HTTP | Path `/.well-known/mercure`. JWT required. |
| 4 | Next SSR/RSC → Symfony API | Server-side fetch | HTTP | Uses `SYMFONY_INTERNAL_URL` (container-internal URL), **not** the browser URL. |
| 5 | Next client → Symfony API | Client-side fetch | HTTP | Uses `NEXT_PUBLIC_API_BASE_URL`. In the Docker dev flow this is same-origin. |
| 6 | Symfony → PostgreSQL | Doctrine DBAL | TCP (Compose network) | — |
| 7 | Symfony → Messenger transport | Internal | Doctrine transport | At-least-once delivery; handlers must be idempotent. |
| 8 | `messenger_worker` → Mailer | Async | Symfony Messenger + Mailer | Email is async — see [`architecture-api.md`](./architecture-api.md#async--messaging). |
| 9 | Symfony → Mercure Hub | Publish | HTTP + JWT | Server-side publish; every topic names its organization, and the token publishes nowhere else. |
| 10 | Symfony → Browser/PWA | Error contract | HTTP (`application/problem+json`) | All `/api/*` non-2xx responses are RFC 9457 Problem Details with stable `type`, per-request `correlation-id`, per-error `instance`. PWA routes UI by `type` only. See [`api-error-contract.md`](./api-error-contract.md). |

## Realtime (Mercure): same-origin requirement

The Mercure subscriber authorization cookie minted by the `authorize` endpoint
(integration point 3) is `SameSite=Strict` by design — the strongest CSRF
posture, and the `symfony/mercure` default, deliberately **not** overridden.
Realtime therefore **requires the PWA and the API to share one public origin**,
which is exactly the designed FrankenPHP topology above: one Caddy fronts both
the HTML and `/api/*`, so the browser treats every Mercure request as same-site
and sends the Strict cookie.

A cross-origin deployment — PWA origin ≠ the origin of
`NEXT_PUBLIC_API_BASE_URL` — silently breaks the `EventSource` subscription: the
Strict cookie is never sent cross-site, so the hub rejects the connection with
no visible error. That layout is **unsupported**. Supporting it would be a
deliberate future deployment feature (`SameSite=None` cookie + hub CORS with
credentials), not a config tweak.

The `authorize` answer names the topics to open, already in the session's organization; the PWA composes none itself. An answer without
them, which an API one release behind gives, is said in telemetry every time. A page with no stream stays on its reads and asks again later;
one that is renewing its cookie keeps the stream it has.

The hub admits no stream without a cookie, except in development, where hot reload needs it. `EventSource` never retries a refusal, so the PWA
authorizes and opens the stream again itself: at once the first time, then no sooner than 30 seconds after the last. Whenever a stream opens
after a gap the page refetches, once the stream is open, so nothing published in between is lost.

## Authentication / authorization flow

_(Quick scan — not read from source. Cross-check against `api/src/**` controllers and Symfony security config before relying on details.)_

- CORS: `nelmio_cors.yaml` / `nelmio_cors.php` — same-origin default; no wildcard `*` for credentialed requests.
- Auth checks performed at the **Application layer** (use cases), not only at controller `#[IsGranted]`.
- What a Mercure subscriber receives is what its cookie names, never what it asks for. Subscriptions require the JWT configured via `CADDY_MERCURE_JWT_SECRET` in prod.

## Data flow: domain event → email (example)

1. Application use case in a bounded context emits a domain event (marker interface from `Shared/`).
2. Messenger transport persists the message (Doctrine transport).
3. `messenger_worker` consumes the message asynchronously.
4. Handler orchestrates a mailer action (and/or publishes a Mercure update).
5. Audit entry written per [`architecture-api.md`](./architecture-api.md#async--messaging).

See [`adr/event-driven-architecture.md`](./adr/event-driven-architecture.md) for the full contract.

## Shared dependencies

- Both parts speak the same HTTP origin (default flow) — avoids CORS, enables cookie auth.
- Mercure JWT secret (`CADDY_MERCURE_JWT_SECRET`) is shared between FrankenPHP/Caddy (verification) and Symfony publishers (signing).
- Postgres has three roles: the owner (`POSTGRES_USER`, migrations and fixtures), `erpify_app` (the API and the workers, held to one organization) and `erpify_sweep` (platform sweeps). See [`deployment-guide.md`](./deployment-guide.md) § Database roles.

## Prod deployment notes

- `messenger_worker` and mail pipeline are separate Compose services in `compose.prod.yaml`.
- DNS, CORS origins, and Mercure cookie/CORS config: [`pwa/docs/production-deployment.md`](../pwa/docs/production-deployment.md).
- After deploy, run the documented smoke tests per [`pwa/docs/production-deployment.md`](../pwa/docs/production-deployment.md).
