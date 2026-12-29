# Secrets & Environment Variables

## Required Secrets — What Must Change

> [!CAUTION]
>
> The defaults baked into `compose.yaml` and `.env` are **intentionally insecure**
> placeholders meant for local development only.
> **Every value in this section is a security requirement, not a suggestion.**

| Variable                   | Insecure default                     | What to set                                                                      |
|----------------------------|--------------------------------------|----------------------------------------------------------------------------------|
| `APP_SECRET`               | *(empty)*                            | 32-character cryptographically random hex string                                 |
| `POSTGRES_PASSWORD`        | `erpify_password`                    | Strong random password — avoid `@`, `#`, `/`, `?` to prevent URL-encoding issues |
| `DATABASE_APP_PASSWORD`    | `erpify_app_password`                | Same rules, a value of its own                                                   |
| `DATABASE_SWEEP_PASSWORD`  | `erpify_sweep_password`              | Same rules, a value of its own                                                   |
| `CADDY_MERCURE_JWT_SECRET` | `!ChangeThisMercureHubJWTSecretKey!` | Random string ≥ 32 characters                                                    |

Generate secure values with `openssl`:

```console
# APP_SECRET
openssl rand -hex 32

# POSTGRES_PASSWORD, DATABASE_APP_PASSWORD, DATABASE_SWEEP_PASSWORD (alphanumeric only, safe in URLs; one run each)
openssl rand -base64 24 | tr -d '+/='

# CADDY_MERCURE_JWT_SECRET
openssl rand -hex 32
```

**Never commit these values to git** — not in `.env`, `compose.yaml`,
`compose.prod.yaml`, or anywhere else that is version-controlled.

---

## Recommended: `.env.prod.local`

Store all production secrets in a `.env.prod.local` file **on the server
only**. This file must be in `.gitignore` and should never be copied off the
server except to an encrypted secrets vault.

```dotenv
# api/.env.prod.local  — server only, never committed
APP_ENV=prod
APP_SECRET=<32-char-hex>
SERVER_NAME=api.your-domain.com

POSTGRES_USER=erpify_prod
POSTGRES_PASSWORD=<strong-random-password>
DATABASE_APP_PASSWORD=<another>
DATABASE_SWEEP_PASSWORD=<another>
POSTGRES_DB=erpify_prod
POSTGRES_VERSION=19

CADDY_MERCURE_JWT_SECRET=<32-char-hex>
```

Wire it into `compose.prod.yaml` via the `env_file` attribute:

```yaml
# compose.prod.yaml
services:
  php:
    image: ${IMAGES_PREFIX:-}app-php-prod
    build:
      context: .
      target: frankenphp_prod
    env_file:
      - .env.prod.local
    environment:
      APP_SECRET: ${APP_SECRET}
      MERCURE_PUBLISHER_JWT_KEY: ${CADDY_MERCURE_JWT_SECRET}
      MERCURE_SUBSCRIBER_JWT_KEY: ${CADDY_MERCURE_JWT_SECRET}
```

With this in place, Docker Compose reads the file and passes all variables to
the container without exposing them on the command line.

---

## Full Environment Variable Reference

All variables are consumed by `compose.yaml` through shell-environment
interpolation.

| Variable                   | Used by       | Required | Dev default                          | Notes                                                                    |
|----------------------------|---------------|----------|--------------------------------------|--------------------------------------------------------------------------|
| `APP_ENV`                  | Symfony       | Yes      | `dev`                                | Must be `prod` in production                                             |
| `APP_SECRET`               | Symfony       | Yes      | *(empty)*                            | 32-char random hex                                                       |
| `APP_DEBUG`                | Symfony       | No       | `0` in prod                          | Do not set to `1` in production                                          |
| `SERVER_NAME`              | Caddy         | Yes      | `localhost`                          | Your public domain, e.g. `api.example.com`                               |
| `POSTGRES_USER`            | DB + php      | Yes      | `erpify_user`                        | Change to a dedicated prod user                                          |
| `POSTGRES_PASSWORD`        | DB + php      | Yes      | `erpify_password`                    | Strong random password — see [database.md](database.md)                  |
| `DATABASE_APP_PASSWORD`    | php + workers | Yes      | `erpify_app_password`                | Role `erpify_app`, which row-level security holds to one organization    |
| `DATABASE_SWEEP_PASSWORD`  | php + workers | Yes      | `erpify_sweep_password`              | Role `erpify_sweep`, for platform sweeps; different from the other two   |
| `POSTGRES_DB`              | DB + php      | Yes      | `erpify_db`                          | Change to a dedicated prod database name                                 |
| `POSTGRES_VERSION`         | php           | No       | `19`                                 | Only `serverVersion=` in `DATABASE_URL`; the image tag is pinned literally in `compose.yaml`, so this does not select it — keep the two in step |
| `POSTGRES_PORT`            | host only     | No       | `15432`                              | Dev overlay only; not published by `compose.yaml` or `compose.prod.yaml` |
| `POSTGRES_CHARSET`         | php           | No       | `utf8`                               |                                                                          |
| `CADDY_MERCURE_JWT_SECRET` | Caddy/Mercure | Yes      | `!ChangeThisMercureHubJWTSecretKey!` | Random string ≥ 32 chars                                                 |
| `HTTP_PORT`                | Caddy         | No       | `80`                                 |                                                                          |
| `HTTPS_PORT`               | Caddy         | No       | `443`                                |                                                                          |
| `HTTP3_PORT`               | Caddy         | No       | `443`                                |                                                                          |
| `IMAGES_PREFIX`            | Compose       | No       | *(empty)*                            | Prefix for built image names                                             |

### Async email & Symfony Messenger (production)

| Variable                     | Used by                   | Notes                                                                                                     |
|------------------------------|---------------------------|-----------------------------------------------------------------------------------------------------------|
| `MESSENGER_TRANSPORT_DSN`    | `php`, `messenger_worker` | Usually `doctrine://default?auto_setup=0`; queue name `async` is in `api/config/packages/messenger.yaml`. |
| `MAILER_DSN`                 | `php`, `messenger_worker` | Real SMTP/API DSN in production (not `null://null`). Set in env for both services.                        |
| `MAILER_FROM`                | Symfony Mailer            | Operational sender (may be no-reply). Must be authorised by your mail provider.                           |
| `MAILER_SMTP_TIMEOUT`        | `php`, `messenger_worker`, `scheduler_worker` | Seconds an `smtp`/`smtps` server may hold a caller **per socket operation**, not per send — one send costs round-trips × this value. Default `3`, accepted range `1`–`300`, enforced by `make prod.env.check` before the stack starts and refused again by the app at first send, and the same check refuses a `timeout` option inside `MAILER_DSN` that is repeated, an array, or outside that range. Compose supplies the default on all three services, so unsetting it is a no-op. Ignored by API-bridge and `sendmail://` transports, which carry their own timeouts. |
| `MAILER_SECURITY_FROM`       | Security emails           | Sender of invitation/reset/password-changed mails. Must be a monitored, replyable mailbox — outside dev/test an empty or no-reply value fails loudly at send time. Provisional prod value: the monitored operator mailbox, until a dedicated `seguridad@…` mailbox exists. |

Overview: [docs-info/production-deployment.md](../../../docs-info/production-deployment.md) and [architecture-api.md](../../../docs/architecture-api.md#async--messaging).

---

## Secret Rotation

If a secret is accidentally committed to git:

1. Immediately rotate it — generate a new value with `openssl`.
2. Update `.env.prod.local` on the server. For a database password follow [deployment-guide.md](../../../docs/deployment-guide.md)
   (*Database roles*): the owner's has to change in the server first.
3. Restart the stack to pick up the new value.
4. Purge the secret from git history using `git filter-repo` or GitHub's
   "Secret scanning" remediation flow.
5. Revoke any tokens or sessions that may have used the exposed value.

Rotating `APP_SECRET` also unmatches every stored evidence idempotency key (HMAC-SHA256 under `kernel.secret`): a
client retrying an upload across the rotation files the same evidence twice — a duplicate, never a loss — and
nothing reports it. Recorded, not closed: the user chose documentation over a separate secret, 2026-11-08
(`PRODUCTION_SECURITY_CHECKLIST.md` §7).
