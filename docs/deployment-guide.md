# Deployment Guide

This guide summarises how ERPify is deployed. For the detailed PWA prod playbook, see [`pwa/docs/production-deployment.md`](../pwa/docs/production-deployment.md); for FrankenPHP-specific options see [`api/docs/options.md`](../api/docs/options.md) and [`api/docs/tls.md`](../api/docs/tls.md). To stand up the prod profile locally first, see [`erpify-local-test-deployment.md`](./erpify-local-test-deployment.md); to promote to a public VPS and reach the database remotely, see [`vps-deployment.md`](./vps-deployment.md).

## Infrastructure requirements

- Host with Docker + Docker Compose (v2).
- TLS termination via FrankenPHP/Caddy (dev uses Caddy's local CA; prod uses real certs).
- PostgreSQL (Compose service in this repo).
- Mercure Hub (served at `/.well-known/mercure` on the FrankenPHP origin).
- Outbound SMTP (for async mailer).

## Environments

Switch overlay via `ENV=dev|staging|prod` (default `dev`).

| Env | Compose files |
|---|---|
| `dev` | `compose.yaml` + `compose.dev.yaml` |
| `dev` on a GitHub runner | `compose.yaml` + `compose.dev.yaml` + `compose.ci.yaml` |
| `staging` | `compose.yaml` + `compose.prod.yaml` |
| `prod` | `compose.yaml` + `compose.prod.yaml` |

## Prod services

Defined in `compose.prod.yaml` on top of the base stack:

- `php` — FrankenPHP + Symfony API (terminates TLS, reverse-proxies `/` to `pwa:3000`).
- `pwa` — Next.js production (`next start -p 80` inside the container).
- `postgres` — PostgreSQL.
- `messenger_worker` — **separate** Symfony Messenger consumer of the `async` transport (handlers must be idempotent; at-least-once delivery). Safe to scale horizontally (`ENV=prod make docker.up` then `docker compose … up -d --scale messenger_worker=N`): the Doctrine transport's `FOR UPDATE SKIP LOCKED` hands each queued message to exactly one replica.
- `scanner` — ClamAV's `clamd` (`clamav/clamav`, pinned by digest), the Documents malware scanner. Defined in `compose.yaml`, always started by the prod stack and gated behind the `scanner` profile in dev. See *Document scanner* below.
- `renderer` — the Documents page renderer (poppler behind a small TCP server, built from `renderer/`), reached by `php` only. Defined in `compose.yaml`, always started by the prod stack and gated behind the `renderer` profile in dev. See *Document page renderer* below.
- `scheduler_worker` — **single-replica** consumer of the `scheduler_maintenance`, `scheduler_audit_maintenance`, `scheduler_identity_maintenance` and `scheduler_documents_maintenance` transports. The Documents ticks (upload reaper, roll-forward, scan sweep and lease expiry every minute, staging age sweep and cap sweep every five, committed-intent prune and scan report hourly, the storage and the sealed-name reports daily) delete staged objects and, for the scan, unseal originals and stream them to the `scanner` service over the `backend` network, so this service mounts `document_storage` at `DOCUMENTS_STORAGE_PATH` like `php`, and its entrypoint runs the same storage boot probe (`documents:storage:probe`), refusing to start when the volume cannot stage, promote and delete. The other ticks: the daily `handled_domain_event` prune, the daily 30-day prune of the `failed` transport, the hourly dead-letter check, the projections' catch-up every minute and, every five, the report of a transaction that holds them back (without this worker an event committed late waits for the next event of anybody, and nothing reports such a transaction); the `audit_log` retention prune and the crypto-shredding erasure reconciliation, both daily; the daily person-reference reconciliation, stored-identity inspection and retired-session prune, plus the five-minute lockout notice, administrators' lockout alert, second-step notices and erasure re-sweep. Symfony Scheduler derives ticks from an in-process clock, so it is isolated here to fire once; on the scaled `messenger_worker` pool it would emit one tick per replica. **Must stay at `replicas: 1`**, and `make php.lint.schedule-consumption` now refuses any root compose file declaring more than one for it (and refuses `compose.prod.yaml` declaring none). That binds the repository, not the host: `docker compose up -d --scale scheduler_worker=2` was measured to start two containers anyway, exit 0 — Compose reads the value as a default, not a ceiling. The lock-based single-pool alternative was declined in #261. Every `#[AsSchedule]` owes its transport a slot in this command *and* in the dev `messenger_worker` one: the transport is created from the attribute and declared in no config, so a schedule nobody consumes ships dead with every check green — `make php.lint.schedule-consumption` is what refuses that.
    - **The scheduler's checkpoints live in PostgreSQL** (`cache.scheduler_checkpoint`, table `cache_items`, created by migration), not in the container's cache directory. That is what makes "daily" mean a day rather than a day *after the last deploy*: the pool the checkpoint used to sit on dies with the container, so each release re-anchored every period at the deploy instant and a release cadence at or below the period starved the tick outright — measured as 0 daily fires in seven days at cadences of 6 h, 12 h and 24 h. Restoring the database therefore restores the tick schedule with it; wiping `cache_items` costs one period of delay per schedule, restarts the clocks of the scanner alarms, and nothing worse.
- **Evidence upload capacity (`php`).** `compose.prod.yaml` fixes the FrankenPHP pool at `num_threads 4` regular plus 8 worker threads (`max_threads 12`), so the global cap of 4 concurrent evidence uploads is at most half the worker threads, and the 2 concurrent audit exports leave 2 of the 8 (four slow 100 MiB PUTs held the whole default pool of a 2-CPU container, measured). PHP spools each request body it reads to `upload_tmp_dir`, a 900m tmpfs (`compose.yaml`), and a thread holds its last spool until it serves another request; the upload route destroys its own spool when its response leaves (`DiscardUploadSpoolListener`), and the tmpfs stays sized for 8 retained 100 MiB spools for the cases it cannot (`PRODUCTION_SECURITY_CHECKLIST.md` §7); `PHP_MEM_LIMIT` (default 2g) is also the `memswap_limit`, so those plaintext pages are never swapped. The entrypoint refuses to start FrankenPHP when `upload_tmp_dir` is not a writable tmpfs. Caddy admits a 100 MiB body only on the canonical evidence PUT path and only for a request carrying the session cookie (`PHPSESSID`); the two image-write PUT paths (bank logo, user avatar) are admitted up to `erpify.images.max_input_bytes` (20 MiB) under the same cookie condition (`@imageWrite`); every other request, an anonymous PUT to any of those paths included, is bounded at 1MB. The sizing was measured on the prod image (four slow uploads leave other requests at their resting latency; eight retained spools plus four concurrent uploads stay at ~1.0 GB unreclaimable with no OOM) — figures in `PRODUCTION_SECURITY_CHECKLIST.md` §7. The PUT releases the PHP session lock before it streams, so an uploading user's other requests are not serialised behind the upload. Evidence ingest itself stays off (`documents.ingest_enabled`, 404) until a restore proof exists (`docs/runbooks/documents-restore-proof.md`). The audited read (`GET /api/v1/documents/{id}/content`) has its own switch, `documents.read_enabled` (404), which stays off until a valid `restore` record and a valid restore-drill record with `ledger_replay_verified` exist for the declared backup mechanism (`DocumentsReadProofGateTest`, same runbook).
- **`async` boot assertion.** The entrypoint of `php`, `messenger_worker` and `scheduler_worker` runs `event:transport:assert-transactional` and exits 1 unless `async` resolves to the Doctrine transport on the application's own connection — that is where the after-commit guarantee of every routed domain event comes from, and `MESSENGER_TRANSPORT_DSN` is interpolated per service. A wrong DSN shows as a restart loop with `✗ refusing to boot` in `docker compose logs <service>`: the container exits, so `docker compose up --wait` fails. It applies to one-off `docker compose run … bin/console` too, since a command publishing inside a transaction relies on the same guarantee; recovery commands run through `exec` in a running container are not affected. The check inspects the transport and never sends through it. The same question is asked again at every publication by `RequireTransactionalPublishMiddleware`, so a process that skipped the entrypoint (`run --entrypoint`, `docker run`, an `entrypoint:` override) still cannot publish outside the transaction: the use case throws before `event_store` or the outbox is written, and the caller sees a 500 whose body carries no detail (in prod the title is the fixed `An unexpected error occurred.`); the message class and the cause are in the log line and in Sentry. A business write the caller had already autocommitted outside a transaction is not undone.
- Mailer pipeline (async via Messenger).
- Mercure Hub — behind `/.well-known/mercure` (JWT-signed).

## Required env (prod fails to start without these)

- `APP_SECRET` — at least 32 characters (`openssl rand -hex 16`) and never a value committed to the repository: the container entrypoint refuses to start a PHP service under a weaker one, and `make prod.env.check` refuses the env file first.
- `CADDY_MERCURE_JWT_SECRET`
- `POSTGRES_PASSWORD`, `DATABASE_APP_PASSWORD` and `DATABASE_SWEEP_PASSWORD` — one password per database role, hex
  (`openssl rand -hex 24`) and all three different: see *Database roles* below. `make prod.env.check` refuses a repeated one.

Plus SMTP credentials and the `SERVER_NAME` / `NEXT_PUBLIC_API_BASE_URL`
origin for the deployment host.

`MAILER_SMTP_TIMEOUT` is optional (compose defaults it to `3` on `php`,
`messenger_worker` and `scheduler_worker`) but it is validated: `make
prod.env.check` refuses anything outside `1`–`300` seconds, and anything that
is not a plain number — `10s` is the spelling that otherwise passes every gate
and then fails every send. It bounds a single socket operation, not a whole
send; the arithmetic and the measurement are in
[docs-info/production-deployment.md](../docs-info/production-deployment.md).
The same check refuses a `timeout` option inside `MAILER_DSN` that is repeated, an array, or outside the same
range: Symfony throws on the first email sent, not at boot, for anything that is not a positive number.

The PWA prod image additionally **requires** `NEXT_PUBLIC_SENTRY_DSN` (the
`erpify-pwa-prod` project's DSN — Sentry → Settings → Client Keys (DSN)); the
`pwa` build aborts without it (`compose.prod.yaml` declares it `${VAR:?…}`). It
is **not a secret** — a write-only, browser-embeddable identifier baked into the
client bundle, with errors routed through the same-origin `/monitoring` tunnel
(no CSP `connect-src` widening). Dev uses the `erpify-pwa-dev` DSN, set in
`pwa/.env.local` (empty keeps the SDK inert).

Source-map upload is wired and **opt-in**: set `SENTRY_AUTH_TOKEN` (a real
secret) and `SENTRY_ORG` in `.env.prod.local` and the build uploads the maps,
then deletes the client maps from `.next/static`, so they are never served;
server maps stay inside the image, which Next never serves. Scope a personal
token to `project:releases`, which is enough: chunk upload, artifact-bundle
assembly and release creation all check Sentry's `OrganizationReleasePermission`,
which accepts it. Associating commits with the release would also need
`org:read` (it lists the organization's repositories), and the build never does
it, because `.git` is outside the build context. An organization token
(`sntrys_…`) comes with a fixed scope set that cannot be narrowed, and carries its organization, so
`SENTRY_ORG` may stay empty with one. Leave the token empty, or pair a personal
token with an empty `SENTRY_ORG`, and the build still succeeds with upload off
and says so in its log — prod traces simply stay minified; a malformed token
fails the build (cases: [`rules/security.md`](rules/security.md) → "Build-time
secrets"). The token travels as a BuildKit secret rather than a build arg,
because `docker history` prints build args.

Secrets are delivered through a **gitignored root `.env.prod.local`** (copy from
[`../.env.prod.example`](../.env.prod.example)), loaded via `--env-file` for
`ENV=prod|staging` (wired in `make/config.mk`). The prod overlay declares each
required secret as `${VAR:?msg}`, so a missing value aborts `docker compose` by
name — never a weak fallback. Validate before deploying:

```bash
make prod.env.check
```

### Installation language (`APP_DEFAULT_LOCALE`, optional)

The application speaks Spanish and English. A page is answered in the language the browser's
`erpify-locale` cookie holds, else the one its `Accept-Language` asks for, else the installation's:
`APP_DEFAULT_LOCALE`, `es` or `en`. A mail is written in the language its recipient stored, else in the
installation's, which is also what an invitation and the bank notice use. Unset, or any other value, is
`es`; `make prod.env.check` refuses a set value that is neither. The stack passes one value to the PWA and
to every API service that sends mail (`php`, `messenger_worker`, `scheduler_worker`), which read it at
runtime — it is not a build argument, so changing it needs no rebuild, but the containers have to be **recreated**
(`ENV=prod make docker.up`, that is `docker compose up -d`): `docker compose restart` keeps the environment
a container was created with. It decides nothing for a browser that asks for a supported language.

## Observability (Sentry)

Error + performance monitoring for the API. The `SentryBundle` loads in **dev and
prod** (never `test`). It is gated by `SENTRY_DSN`:

- **dev** — empty by default → inert. Set `SENTRY_DSN` in `api/.env.local`
  (gitignored) to watch your own errors while developing; events are tagged
  environment `dev`. Errors only, no performance tracing.
- **prod** (test machine + VPS, identical config) — a real `SENTRY_DSN` is
  **required**, with performance tracing.

The prod vars are wired into the `php` and `messenger_worker` services in
`compose.prod.yaml` (read from `.env.prod.local` via `--env-file`), so a normal
`make deploy.local` carries them to the containers. `SENTRY_DSN` and
`SENTRY_TRACES_SAMPLE_RATE` are **required** — they are in `make prod.env.check`'s
keys and guarded by `${VAR:?}` in `compose.prod.yaml`, so a prod stand-up **aborts
by name** if either is missing.

To stand up a prod host:

1. Provision the org/project and obtain the DSN via the **Sentry MCP**
   (`.mcp.json`, remote OAuth).
2. Set in the host's gitignored `.env.prod.local` (template:
   [`../.env.prod.example`](../.env.prod.example)):
   - `SENTRY_DSN` — the project DSN (**required**).
   - `SENTRY_TRACES_SAMPLE_RATE` — performance sampling, **required**; `0.2` in
     prod, `0` to disable tracing while keeping error capture.
3. `make deploy.local` (first stand-up) or `make docker.up ENV=prod` (restart)
   picks them up; `make prod.env.check` validates them first.

The Sentry `environment` tag is `SENTRY_ENVIRONMENT` when set, else `APP_ENV` (`dev` / `prod`) — for the API services at runtime, and for the PWA at build time through `NEXT_PUBLIC_SENTRY_ENVIRONMENT`. Leave it empty on a real host; the local prod rehearsal must set `rehearsal` (`make prod.env.check` refuses a `tls internal` file without it, and a public one with it), because it runs `APP_ENV=prod` against the prod Sentry project and would otherwise report as production.

**Release.** For `ENV=prod|staging`, `make` exports the checkout's commit SHA as
`SENTRY_RELEASE` (`make/config.mk`). Nothing inside a build can derive it
because `.git` is outside both build contexts. Compose hands it to the `php`,
`messenger_worker` and `scheduler_worker` services (the bundle reads
`%env(default::SENTRY_RELEASE)%`) and to the `pwa` build, which bakes it into
both bundles. The value is resolved once per `make` run, so every event from
that deploy carries one release. Sentry can then say which release introduced
an issue, reopen a resolved one as a regression, and act on "resolve in next
release". Sentry registers no deploy here, and it finalizes the release when the
image is **built**, not when it ships.

The `pwa` build is what creates the release, and it does so in the PWA project
only. The API services join it with their first event carrying that release, so
right after a deploy `erpify-api-prod` does not list it: measured on a rehearsal,
the release was absent from that project minutes after the deploy and present
after 40 health requests at `SENTRY_TRACES_SAMPLE_RATE=0.2`. Check the API project
after real traffic, not after the smoke test. The release is organisation-wide, so
the commits attached by the PWA build show under both projects.

When the value comes from `make`, a shell value beats `.env.prod.local`: run
`SENTRY_RELEASE=… make …` to override it. Outside a git checkout `make` exports
nothing, so a value written in `.env.prod.local` takes effect. With neither,
events carry no release and are still captured. A deploy from a dirty tree
reports the commit it started from.

Three paths break the one-release guarantee:
- A bare `docker compose … build` or `up` does not go through `make`, so it
  builds and starts with no release unless `SENTRY_RELEASE` is exported by hand.
- `make docker.up.wait.no-build` with `ENV=prod` stamps the API containers with
  the current HEAD while running images built from an older one.
- An image built on another host and loaded carries that host's SHA.

The cost is that the SHA changes on every commit. The `pwa` build's
`npm run build` layer therefore reruns on every deploy, even an API-only one,
and the API containers are recreated because their environment changed.

**Commits.** Set `SENTRY_REPOSITORY=<owner>/<name>` (exactly as the Sentry GitHub
integration lists the repository) and the PWA build, which holds the upload
token, associates the release with its commit. That association drives suspect
commits and resolving an issue from a `Fixes <SHORT-ID>` commit message. It
needs the integration installed first, and it needs source-map upload to be on,
because creating the release needs the token. A repository set while upload is
off is warned about in the build log. With the variable empty, nothing is
associated: the plugin falls back to its `auto` mode, which reads a `.git` the
build context does not contain and logs that failure only at debug level. It
cannot be pinned off, because `@sentry/nextjs` does not type `setCommits: false`.
A repository with no full-SHA release is warned about in the build log. A personal
token with `project:releases` and `org:read` is enough: `sentry-cli releases
set-commits <sha> --commit <owner>/<name>@<sha>` run with one associated the
release, and Sentry resolved the repository's history through the GitHub
integration from that single revision. The build's own call has run too: a
rehearsal deploy with the token in the owner's `.env.prod.local` left the
release with its commits attached. Whether the call also works without
`org:read`, and which scopes that token holds, have not been checked. If
Sentry refuses the call, the build log prints the error
(`silent: false`), the build still succeeds, and the release is left
unfinalized. That is loud on purpose, because the plugin's
`shouldNotThrowOnFailure` would log the refusal only at debug level.

`send_default_pii: false` + the `SentryEventScrubber` `before_send` keep
PII/secrets off events (see [`../PRODUCTION_SECURITY_CHECKLIST.md`](../PRODUCTION_SECURITY_CHECKLIST.md)).

### Performance tracing & the messenger worker (important gotcha)

Sentry performance tracing treats both an **HTTP request** and a **console command
execution** as a *transaction*. That second one is a trap for this stack.

The SentryBundle's `TracingConsoleListener` opens **one** transaction when a console
command starts (`ConsoleCommandEvent`) and closes it on terminate. But the
`messenger_worker` runs:

```
php bin/console messenger:consume async --time-limit=3600 …
```

So with tracing on, that single `messenger:consume` run becomes **one transaction
spanning up to an hour**, which:

- is useless as an APM transaction (it's the whole consume loop, not a unit of work), and
- **accumulates spans in memory for the life of the worker** → memory growth in the
  long-lived FrankenPHP/worker process.

It fires at **any** non-zero sample rate — dev at `1.0` *and* prod at `~0.2` (sampled
20% of the time). The fix is the bundle's native exclusion, set in both `when@dev`
and `when@prod` of [`../api/config/packages/sentry.yaml`](../api/config/packages/sentry.yaml):

```yaml
tracing:
    console:
        excluded_commands:
            - 'messenger:consume'   # matches $command->getName(); worker never opens a transaction
```

This leaves only real HTTP requests traced. **Dev** traces at `traces_sample_rate: 1.0`
(100% — cheap locally, full DB/HTTP waterfall, N+1 visible) opt-in via the
`SENTRY_DSN` in `api/.env.local`; **prod** stays at `~0.2`. If you add a *new*
long-running console command, exclude it here too.

A second, **dev-only** worker gotcha (the same long-lived process, a different
failure mode) is documented separately: the worker can crash on a dev DI
container that the web `php` container recompiled out from under it — see
[`troubleshooting/sentry-messenger-worker-dev-cache-crash.md`](./troubleshooting/sentry-messenger-worker-dev-cache-crash.md).

## Prod hardening (compose.prod.yaml)

- Every service runs `no-new-privileges`, drops all Linux caps and re-adds only
  the minimum, and carries parametrizable CPU/memory ceilings.
- Every service carries `restart: unless-stopped` in the **merged** prod config — `database` and
  `scheduler_worker` declare it in this overlay, the rest inherit it from `compose.yaml`, so
  grepping this file alone shows only two. The database's is not decoration: `depends_on` only
  orders a `compose up` — it has no say in the daemon's own restart pass, nor in an in-session
  restart (e.g. `database` OOM-killed under `${DB_MEM_LIMIT}`). **That is retryable, not
  terminal.** `php`, `messenger_worker` and `scheduler_worker` all run the same
  `api/frankenphp/docker-entrypoint.sh`, which retries up to 60 times (1s apart, each also
  booting a Symfony kernel to probe — so wall time exceeds 60s) before exiting 1; Docker then
  restarts the container and the wait runs again, self-healing once the database returns.
  Measured (`SIGKILL` under a live transaction): the database reported `pg_isready`-healthy in
  ~11s, and a `messenger_worker` crash-to-consuming-again cycle took ~36s. **No corruption risk
  either**: Postgres crash recovery replays the WAL to the last consistent committed state — there
  is no "half-restored schema" to reconnect to (measured: only the row committed before the kill
  survived; an in-flight uncommitted one did not). What is real is a bounded unavailability window
  that, until this change, nothing observed at all — the entrypoint's wait-exhaustion branch now
  logs it clearly, the one point in this retry loop that runs before Sentry's SDK even boots
  (Sentry's own `before_send` filter already lets a genuine mid-flight outage through; it drops
  only the worker's graceful-teardown noise — see `SentryEventFilter`). That log line is a
  readability fix, not an alert: nothing here pages anyone or sets a ceiling on the crash-loop —
  it only makes the state legible to whoever is reading `docker compose logs` at the time. (Dev
  overrides `restart` for `pwa` only — see `compose.dev.yaml`.)
- Every service caps its container log: `logging.driver: json-file` with `max-size: "10m"` and
  `max-file: "5"` (~50 MiB each). Declared in the **merged** config — the four services in
  `compose.yaml` carry it there and this overlay spells it only for `scheduler_worker`, the one
  service it introduces, so grepping this file alone shows one. Without the block Docker's default
  is UNBOUNDED, and that sink is where Monolog's prod handler flushes its `fingers_crossed` buffer
  (`php://stderr`), so a record reaching it outlived every other retention control the application
  has. The values are literals rather than `${...}` knobs: a bound an env file can widen is not a
  bound. **It caps size, not age** — rotation evicts by volume, so an idle deployment keeps its
  oldest line indefinitely; there is still no TTL and no erasure path, carried as an open residual
  in §7 of the security checklist. Gate: `make php.lint.log-retention`.
- Caddy's access log is **not** in that sink. It writes `/var/log/caddy/access.log` on the
  `caddy_access_log` volume (`php` service, `compose.yaml`), from a literal `output file` block in
  `api/frankenphp/Caddyfile`: rolled at 32 MiB and every day at 00:00 UTC, idle or not, once the
  process has written its first line (size rolling alone never rolls an idle file, and pruning runs
  only on a roll), rolled files deleted after 14 days, at most 20 kept — so a line lives about 15
  days. A restart with no traffic after it defers the next roll until the first request. It has its own budget, so neither
  the application's channels nor a request flood can evict the other's history. The same file in
  every environment, and no environment variable reaches the `log` block. Read it with
  `docker compose exec php tail -F /var/log/caddy/access.log`; `docker compose logs php` carries no
  access lines. The volume is deliberately in no backup, so a restore cannot bring back a line the
  retention deleted. No erasure path reaches it — open residual in §7 of the security checklist.
- Postgres is on an `internal` `backend` network with **no published host port**.
- `pwa` runs with a read-only root filesystem.
- `php`, `messenger_worker`, `scheduler_worker` and `scanner` disable core dumps (`ulimits.core: 0`; the
  first two and the scanner in the base `compose.yaml`, all environments, `scheduler_worker` in this overlay) — a crashing FrankenPHP otherwise dumps a
  ~1 GB core file into `/app/api` (bind-mounted into the repo tree in dev).
- TLS: a non-public host uses `CADDY_SERVER_EXTRA_DIRECTIVES=tls internal`
  (Caddy's own CA); a public domain clears it for automatic ACME — same overlay.

See [`../PRODUCTION_SECURITY_CHECKLIST.md`](../PRODUCTION_SECURITY_CHECKLIST.md).

## Database roles

Three roles, one password each. The names of the last two are fixed; the owner is whatever `POSTGRES_USER` says.

| Role | Connects as it | What it may do |
| --- | --- | --- |
| `POSTGRES_USER`, the owner | the `php` entrypoint (`DATABASE_OWNER_URL`), `pg_dump`, `pg_restore`, `make db.shell` | everything; it is a superuser, so no row-level security holds it |
| `erpify_app` (`DATABASE_APP_PASSWORD`) | the application and both workers (`DATABASE_URL`) | read and write rows, held to the organization of the request or message |
| `erpify_sweep` (`DATABASE_SWEEP_PASSWORD`) | a platform sweep, on a second connection (`DATABASE_SWEEP_URL`), from a worker or a command | read and write rows of every organization: the retention of sessions and of the audit trail, `identity:gdpr:reconcile-subject-references`, `identity:membership:missing`, `bank-account:gdpr:erase-subject` (whose the account was) and the reconcilers of the audit trail use it, and the Documents sweeps list their queues with it and write as `erpify_app`; the release of an image deletes its row with it |

The names `erpify_app` and `erpify_sweep` are reserved: `POSTGRES_USER` may not be either, and `make prod.env.check` refuses it.

Neither of the last two owns a table, can `TRUNCATE`, change the schema or become another role. Both have `SELECT`,
`INSERT`, `UPDATE` and `DELETE` on every table, except that `event_store` cannot be deleted from and
`doctrine_migration_versions` can only be read. A grant is the outer limit: which mutations of `event_store`, `audit_log` and
`document_custody` the code may issue is held by their own gates.

**Nobody creates them by hand.** At every start the `php` entrypoint, as the owner: creates or corrects both roles and their
passwords, migrates, grants again for the tables the migrations added, and drops the owner's and the sweep's credentials
before it starts FrankenPHP. The workers start once `php` is healthy. That covers an empty volume, an existing one and a
restored dump alike; on a development stack `make db.migrate` and `make db.roles` do the same.

### The release that introduces them, on an existing installation

1. Take a backup (`make backup.prod`).
2. Add `DATABASE_APP_PASSWORD` and `DATABASE_SWEEP_PASSWORD` to `.env.prod.local`, each from its own `openssl rand -hex 24`.
   Leave `POSTGRES_USER` and `POSTGRES_PASSWORD` as they are; the check refuses the development passwords and the two
   reserved names. `make prod.env.check` says whether anything is missing.
3. Deploy as usual. There is no database step to run by hand.
4. Check: `ENV=prod make sf c='database:roles:assert'` exits 0 when the policies hold the role the application is
   connected as, and otherwise says why they do not.

**Rolling back** to the release before it. If a later release has already isolated bank accounts, run **that** release's
`down()` first, whichever way is chosen: the account's own column and constraint refuse every earlier image (*The release
that gives bank accounts an organization*, below). Then, measured on a database with banks:

- **The whole release, its compose files and its image** (a checkout of the previous tag, deployed as usual): no database step.
  Those compose files connect as the owner, which the policies do not hold; people sign in and banks are listed, counted
  and created as before. The roles stay, unused.
- **The image alone, under this release's compose files: not without a database step.** That image connects as `erpify_app`
  and never says which organization it works for. It boots and looks healthy, the list and the count of banks are **empty**,
  creating one answers 500, and so does a sign-in while a bank event is waiting to be projected. Nothing is lost. Undo the
  policies first, then start it:

  ```bash
  ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261228230000" --down --no-interaction'
  ```

  With that done it signs in, lists, counts and creates, with either set of compose files.
- **Past the release that holds people** (migration `Version20261229015900`) its own `down()` comes first after that of
  `Version20261230120000`, whichever compose files are used (§ Operational notes).
- **Further back**, past the release that gave banks an organization, needs that migration's `down()` too, after this one
  (§ Operational notes). With both undone the release before it serves banks, with either set of compose files.

**Rolling back the release that gives the audit trail an organization** (`Version20261229014252`):

- **The whole release, its compose files and its image, to one that connects as the owner:** no database step is needed to
  serve. No policy holds the owner, so the trail is written, read, pruned and erased as before. What it writes belongs to nobody
  and stays hidden from every organization after rolling forward again.
- **To an image that connects as `erpify_app`, whichever its compose files: run this migration's `down()` first.** Without it,
  measured with that release's own statements: every audit row written with nobody in context is refused (a failed sign-in, a
  schedule), and the request goes on without it; the retention prune deletes nothing and reports success; and **an erasure
  rewrites only the rows of the organization it was asked from**, leaving the person in the rest while it answers that
  they are gone.
  `down()` of `Version20261230120000` comes first (*The release that rewrites five policies*, below).

  ```bash
  ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261229014252" --down --no-interaction'
  ```

  `down()` drops the column, so which organization a row belonged to is lost and the next `up()` works it out again by the
  rule for older rows: changes made from the console go from nobody's to the organization's, and rows about a member who has
  left since go from the organization's to nobody's. It refuses
  unless there is exactly one organization, as soon as the trail holds a row of one or an act of an account. Run it before the `down()` of any earlier migration.

### The release that gives documents an organization

`Version20261229040000` gives every document, series, custody row and upload to the only organization there is, and refuses
to run when there are rows and not exactly one organization.

**Deploying.** No worker of the previous image may run once it has migrated. `make docker.up` and `make docker.up.wait` with
`ENV=prod` build, stop both workers and only then start the new `php`, which migrates as it starts; the workers come back when
it is healthy. `scripts/deploy/deploy.sh` stops them around its own migration step. Anything else that replaces the image, a
bare `docker compose up` included, leaves the old workers running until the new `php` is healthy: stop them first with

```bash
ENV=prod make docker.workers.stop
```

What happens if one does run: its staging sweep asks for whom a staged object is and deletes the ones it is told are nobody's,
and its preview sweep does the same with images. The policies of these four tables therefore answer an error, and not "no such
row", to a connection that names no organization. The old worker logs `this connection acts for no organization` on every tick,
scans, promotes and erases nothing, and deletes no original and no preview of a document that exists. The work waits for the new
worker.

**Rolling back**, both shapes:

- **The whole release, compose files and image, to one that already has `erpify_app`; or the image alone:** stop the workers,
  run this migration's `down()`, and only then start the previous image. Its workers must not start before `down()`. Without it
  the previous image, with a person signed in, lists and opens documents, but every upload answers 500, and its workers
  fail as above.

  ```bash
  ENV=prod make docker.workers.stop
  ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261229040000" --down --no-interaction'
  ```

  It refuses while there is a document or an upload and more than one organization, even if only one of them has any:
  the migration could not be run again.
- **Further back**: this `down()` first, then that of the bank accounts, then that of the people, then that of the audit trail, then the steps above, newest migration first. It drops
  the function `required_organization()`, so once a later release holds another table with it, that release's `down()` goes
  before this one: PostgreSQL refuses to drop a function a policy still uses.

A restore replays the erasure ledger for every organization in one run and needs the sweep's password to do it:
`documents:erasure:replay-ledger` exits non-zero without it, and `restore.prod` then leaves the writers stopped.

### The release that gives images an organization

`Version20261229053000` gives the logo of a bank to the bank's organization and a page preview to its document's. A person's
avatar, and an image nobody holds, are of none. It refuses to run when a preview is of a document that no longer exists and
there is not exactly one organization. Nothing serves at that point: the new `php` stops at the migration and starts again for
ever. Start the previous image and its workers, let the orphan sweep finish (it runs every four hours; no preview without a
document is left), and deploy again.

**Deploying.** No worker of the previous image may run once it has migrated. `make docker.up` under `ENV=prod` and
`scripts/deploy/deploy.sh` stop them, as for Documents above; with anything else, `ENV=prod make docker.workers.stop` first.

**Nor may the previous `php` serve while it migrates.** `make docker.up` replaces the only one before the new one migrates.
With several replicas, or a migration run by hand beside a running `php`, stop them first. A logo is stored in one
transaction and given to its bank in the next, so a `php` that serves in between leaves the bank holding an image of nobody:
its logo is a 404 for ever and nothing reports it. After migrating, as the owner of the database, this must be empty:

```sql
SELECT b.id, i.id AS image FROM bank b JOIN image i ON i.id = b.logo_image_id
WHERE i.organization_id IS DISTINCT FROM b.organization_id;
```

If it is not, this gives each of those logos to its bank's organization:

```sql
UPDATE image i SET organization_id = b.organization_id FROM bank b
WHERE b.logo_image_id = i.id AND i.organization_id IS NULL;
```

What happens if a worker does run: its preview sweeps are refused with `this connection acts for no organization` and delete
nothing, and it ends the release of a logo as before. **The release of an avatar that somebody replaced or removed it ends by halves,
and says it worked:** it deletes the bytes, sees no row, and leaves it. What is left is a digest and two dimensions, with no
picture and no holder. This lists the rows no user and no bank holds, as the owner of the database and with the `async` queue drained:

```sql
SELECT i.id, i.created_at FROM image i
WHERE i.organization_id IS NULL AND i.origin_id IS NULL
  AND NOT EXISTS (SELECT 1 FROM identity_user u WHERE u.avatar_image_id = i.id)
  AND NOT EXISTS (SELECT 1 FROM bank b WHERE b.logo_image_id = i.id);
```

It also lists an avatar stored whose attach failed, which still has its bytes, so it is not what to delete by. The next backup
tells the two apart: it exits non-zero counting the live rows without bytes, and names them with `BACKUP_SHOW_LOST=1`. Delete by
id only the rows both of them name.

**Rolling back**, the image alone or the whole release: stop the workers, run the `down()` of `Version20261230120000` and then
this migration's, and only then start the previous image:

```bash
ENV=prod make docker.workers.stop
ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261230120000" --down --no-interaction'
ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261229053000" --down --no-interaction'
```

Without it the previous image shows a logo to its own organization and to no other, shows initials where there is an avatar, and
answers 500 to every upload of an image after storing its bytes, which then no row names. `down()` refuses while there is any
image and more than one organization: the previous version shows an image to whoever has its id.

Further back, this `down()` goes **before** the one of `Version20261229040000` (documents), which drops the function
`required_organization()` that the policy of images reads: PostgreSQL refuses to drop it while the policy exists.

### The release that holds the event log to an organization

`Version20261229075429` adds a foreign key, one closed constraint and three policies to `event_store`. It changes no row. On a
million events the key took 77 ms and the constraint 181 ms, with the table locked meanwhile.

**Deploying.** It refuses to run when an event of an aggregate other than `Iam.Identity`, `Iam.Session` and `Shared.Image`
names no organization, when one of those three names one, or when one names an organization that does not exist. The releases
before it only make sure that the events of banks, bank accounts and invitations name one, so a row written by hand or by a
migration of your own can be any of the three. Nothing serves at that point: the new `php` stops at the migration and starts again
for ever. Start the previous image and its workers. The message counts the events, names their aggregates or
organizations, and gives the query that lists them. What becomes of such a row is not the operator's to settle: the log is only
appended to, so whoever answers for the installation's data says which organization it belongs to, and it is corrected by a
migration of its own, reviewed, before deploying again. On a test database, `make db.test.reset`.

As with documents, no worker of the previous image may run once it has
migrated; the usual deploys stop them. One that does run fails on every event it has to log for nobody and its erasure re-sweep
answers `the event log is rewritten only for a person being erased`; both wait for the new worker.

**Rolling back**, the whole release or the image alone: this migration's `down()` **first**, with the workers stopped. The
release before it already connects as `erpify_app`, so the policies hold it in both shapes.

```bash
ENV=prod make docker.workers.stop
ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261229075429" --down --no-interaction'
```

`down()` loses nothing and never refuses, and going further back it goes before every earlier one. Measured with the previous
image's own append, read and erasure statements, as `erpify_app`:

| | without `down()` | after `down()` |
| --- | --- | --- |
| log an event of a session or an identity | refused (42501), so **every sign-in answers 500** | works |
| read the events a projection has pending | those of the organization in context alone, none with nobody in context | all |
| erase a person, or re-sweep one | refused (42501), nothing rewritten | works |

**Over more than one organization no older image runs, with or without `down()`** (§ Rollback).

**Restoring** a dump taken before this release, or before any release of this section: `restore.prod` drops the live schema
whole, loads the dump with the schema it had, and migrates it. A migration that would have refused that data at a deploy
refuses it here too, and the writers then stay stopped; the way out is that migration's own, above. Do it with the script of this
release or a later one: the ones before ran `pg_restore --clean`, which fails over a schema newer than the dump
(`cannot drop constraint organization_pkey`) and leaves the live database as it was.

### The release that puts roles and suspension on the membership

`Version20261229110000` copies the roles and the suspension of each person to their membership and drops
`identity_user.roles`. Its output counts the accounts that belong to no organization: they have nowhere to keep a role, so
they lose it, and a suspended one becomes deactivated, until *The release in which no organization retires an account*. None of them could sign in. Both directions stop before touching
anything if the role that runs them is held by the row policies, and before dropping anything if a copy differs.
`identity:membership:missing` lists them and `identity:membership:grant <userId> --organization=<id> --role=<ROLE>` gives one
its roles again.

**Deploying.** No `php` and no worker of the previous image works once it has migrated: they read a column that is gone, so
every request of a signed-in person and every sign-in fails until the new `php` serves. Nothing is lost and nobody is
let in. `make docker.up` under `ENV=prod` and `scripts/deploy/deploy.sh` stop the workers; with anything else,
`ENV=prod make docker.workers.stop` first.

**Rolling back**, the image alone or the whole release: stop the workers, run this migration's `down()`, and only then start
the previous image:

```bash
ENV=prod make docker.workers.stop
ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261229110000" --down --no-interaction'
```

It puts the roles and the suspensions back on the accounts. An alert to administrators that was still to be sent goes
back to the account as a lockout not yet reported, so the previous image tells them, and nobody without `ADMIN` is
announced. It refuses with more than one organization, because a role held in one of them would become a role in all.
The previous image cannot undo a suspension. Suspensions, reinstatements and changes of role made meanwhile stay in the
event log under names it does not read, and it ignores them.

Further back, this `down()` goes right after the one of `Version20261229130000`, and the one of `Version20261229075429` (the event log) after it.

### The release that lets a person belong to several organizations

`Version20261229130000` replaces the unique on `membership.user_id` with one on the person and the organization, and
adds `iam_session.choice_owed`, whose default is what the previous image writes: a session that owes no choice. The
previous image works over it while everybody belongs to one organization, so the image can be rolled back alone until
somebody belongs to two, which takes a second organization, and then § Rollback decides.

This `down()` drops the column, and with it the questions nobody has answered. It refuses while somebody belongs to several, and says how many. It goes before that of
`Version20261229110000`:

```bash
ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261229130000" --down --no-interaction'
```

A page that was open during the deployment sends no `X-Session-Tag`. It goes on working for whoever belongs to one
organization, and is loaded again on its first write for anybody else.

### The release whose invitations carry the address

`Version20261229170000` gives `iam_invitation` the address and the roles, takes `provisions_identity` away, and removes the
membership of everybody who has not accepted. **Links already sent go on working**, with the roles they offered. What it
ends: a pending invitation whose person was withdrawn or is in service already, and, of two pending for one person in one
organization, the older one. Identities left at `INVITED` or `REVOKED` stay in their table and no
organization sees them: `identity:membership:missing` lists them, and so exits 1 until none is left. The
operator erases one with `identity:gdpr:erase-subject <userId>`. It leaves out those whose address has a pending invitation: they may still
accept it, so wait for those, and run it again a month later.

**A link sent to somebody who already had an account carries no roles**, because the previous version never wrote which ones it offered.
Withdraw each and invite again, or whoever accepts it can do nothing. As the owner (`ENV=prod make db.shell`), before anybody accepts:

```sql
SELECT id, organization_id FROM iam_invitation WHERE status = 'SENT' AND roles::text = '[]';
```

Stop the previous image first. On the migrated schema:

- inviting, accepting, sending again and withdrawing answer 500, and so does `iam:invitation:revoke`; everything else goes on;
- **erase nobody with it.** It deletes the account and reports success with no invitation, and a pending one to that address stays,
  address included. It was run and seen. The repair, on this release, is `identity:gdpr:erase-subject --by-address`, which asks for the address of
  the person and ends what is left in every organization. There is no account left to find the address by, so take
  it from the request to erase.

`down()` refuses with more than one organization, and while an invitation is pending for an address with no identity
waiting for it, which is every one sent by this release. Withdraw those first, **with this release and not with the previous one**, and invite
again afterwards. As the owner, which ones and of which organization:

```sql
SELECT i.id, i.organization_id FROM iam_invitation i
WHERE i.status IN ('CREATED', 'SENT')
  AND NOT EXISTS (SELECT 1 FROM identity_user u WHERE u.email = i.address AND u.status = 'INVITED');
```

Then, for each, `ENV=prod make sf c='iam:invitation:revoke <id> --organization=<organization_id>'`. The `down()` goes before that of `Version20261229130000`:

```bash
ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261229170000" --down --no-interaction'
```

### The release that removes somebody from one organization

`Version20261229224500` adds `identity_erasure_resweep.organization_id` and replaces the unique on the subject with one on the
subject and the organization. The table holds the erasures being swept, those of the last hour, so it takes no time.

**Deploying.** Stop the workers of the previous image first; the usual deploys do. One that runs over the migrated table reads
the re-sweep of somebody who left an organization as one of an erased account, finds the person alive and forgets it. An
erasure asked of the previous image fails whole, because its upsert names a unique that is gone: nobody is erased, and it is
asked again of the new one.

**Rolling back**, the image alone or the whole release: stop the workers, run this migration's `down()`, and only then start the
previous image:

```bash
ENV=prod make docker.workers.stop
ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261229224500" --down --no-interaction'
```

It refuses while somebody who left an organization is still being swept: until the first tick that works after their hour is
over. Start the workers of this release, wait and ask again. A sweep that fails on every tick never ends, and then `down()`
refuses for good: `identity:gdpr:reconcile-subject-references` lists it as overdue after two hours, and the log of the
scheduler says why. Fix that; do not delete the row, which is the only record of whose rows are still owed. It goes before the one of
`Version20261229170702`.

### The release in which no organization retires an account

`Version20261230051300` suspends the membership of everybody whose account was `DEACTIVATED`, puts the account back in service
and adds a CHECK that refuses the value. **Nobody is let in by it**: where they were shut out they are suspended, and one who
belongs to nothing cannot sign in. From then on an administrator can lift the suspension, or remove the person. Before
deploying, as the owner (`ENV=prod make db.shell`), who they are:

```sql
SELECT u.id, m.organization_id, m.status FROM identity_user u LEFT JOIN membership m ON m.user_id = u.id
WHERE u.status = 'DEACTIVATED';
```

It refuses to run under a role the row policies filter. It locks the table of the accounts from its first statement to its
end, so nobody can be retired half way through, and a sign-in waits for it. By its code, and not by a run of it, the previous
image works on the migrated schema, except that deactivating somebody answers 500 and changes nothing: suspend them instead.

**Rolling back**, the image alone needs nothing. `down()` takes the CHECK away and leaves everybody as they are, because
which suspensions came from here is written nowhere: nobody is retired again. It goes after that of
`Version20261230090000` and before that of `Version20261229224500`:

```bash
ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261230051300" --down --no-interaction'
```

A page that was open during the deployment still offers to deactivate, and is answered 422.

### The release from which an installation may hold several organizations

`Version20261230090000` puts a trigger on `projection_checkpoint` and changes no row. Over one organization the previous image
works with it; from the second on, § Rollback decides. Its `down()` refuses with more than one
organization, and goes before that of `Version20261229224500`:

```bash
ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261230090000" --down --no-interaction'
```

### The release that waits for a late commit

It has no migration. Until it, an event whose transaction committed after a later one had been projected was never projected, so a
count can be wrong today. An image older than this one does not announce its events, so it can still lose some while it runs beside
this one. **After the last container of the previous image has stopped**, once:

```bash
ENV=prod make sf c='event:projection:rebuild --all'
```

It replays the log into the read models in one transaction each, and can be run again. Do the same after rolling back and forward.
The counts wait while it runs: 11 to 15 seconds for 21,000 bank events on a development machine. With one worker, so does whatever is
behind a bank event in `async`, mails included: its delivery waits for the count and the worker takes one message at a time.

**When the counts stop moving** it is one of two things. **An event nobody can read**: `scheduler_worker` says `Error thrown while
handling message …CatchUpProjectionsMessage` at `critical` every minute, with `The stored "<event>" (v<version>) of row <row> cannot be read`.
The counts of every organization stop until that row can be read (§ Repairing an event nobody can read), because the log is read in
order; everything else goes on, sign-ins included. **A transaction that
appended an event is still open**: no write waits for it, and the `observability` stream says `The projections wait for a transaction that appended to the event log.` at `error`, first between
five and ten minutes after that transaction began and then every five, with its `databaseProcess` and `openForSeconds`, the age of the
transaction and not of the wait. Look at it as the owner (`ENV=prod make db.shell`):

```sql
SELECT pid, usename, state, xact_start, pg_blocking_pids(pid) AS waits_for, query
FROM pg_stat_activity WHERE pid = <databaseProcess>;
```

If `waits_for` names a process, that one is the cause: run the same query on it, until one waits for nobody. End **that** one. It
undoes its work, and what it held back is projected within a minute:

```sql
SELECT pg_terminate_backend(<pid>);
```

No timeout ends such a transaction by itself. One opened by hand as the owner is not reported, because PostgreSQL does not tell the
application how old another role's transactions are.

### Repairing an event nobody can read

Only the owner of the database can: the application has no command for it and its role may not write there. Whoever runs the
installation decides the value, and one of the organization confirms it when it is a fact of theirs. Take a backup first.

1. **Look at the row** the log names (`ENV=prod make db.shell`). Without the log, this is the first one still to be counted, which is
   where to start looking; the damaged one may come after it:

   ```sql
   SELECT e.sequence, e.event_name, e.event_version, e.occurred_on, e.tenant_id, e.payload
   FROM event_store e JOIN projection_checkpoint c ON e.sequence > c.last_sequence
   WHERE c.name = 'bank_count'
     AND e.event_name IN ('erpify.backoffice.bank.created', 'erpify.backoffice.bank.deleted')
   ORDER BY e.sequence LIMIT 1;
   ```

2. **Compare it with another row of the same event.** If its version is one that only a newer release writes, nothing is damaged: this
   image is too old. Deploy that release and change nothing.
3. **Correct that one member and no more**, by its row, and commit only if it says `UPDATE 1`. Never delete the row nor move the
   checkpoint past it: the count would be wrong and nothing would say so.

   ```sql
   BEGIN;
   UPDATE event_store SET payload = jsonb_set(payload, '{<member>}', '"<value>"') WHERE sequence = <row>;
   COMMIT;
   ```

   A wrong version is `SET event_version = <version>` instead. Write down the row, what it said, what it says and why, because nothing
   else records it.
4. **The counts catch up within a minute**, and the line stops. If it names another row, repeat.
5. **Send the deliveries that ended in `failed` meanwhile.** `messenger:failed:status` counts them and `messenger:failed:show` lists
   them; retry those of the banks one by one, within the 30 days they are kept:

   ```bash
   ENV=prod make sf c='messenger:failed:retry <id> --force'
   ```

### Several `php` replicas starting at once

Roles belong to the server and the lock that orders two provisionings to one database, so two replicas can meet. One waits
for the other's `CREATE ROLE` and goes on. If a replica is inside a migration that changed a table's row security, the other
waits for it and then stops with `tuple concurrently updated`; the restart policy starts it again and it converges.
Migrating once, before the replicas start, avoids it
([`scaling.md`](../api/docs/production-ready/scaling.md)).

### What fails, and how it shows

| Situation | What happens |
| --- | --- |
| a password missing from `.env.prod.local` | `make prod.env.check` and Compose refuse, naming the variable |
| `php` started without `DATABASE_OWNER_URL` | it prints `✗ DATABASE_OWNER_URL is unset` and exits 1 |
| `DATABASE_URL` names the owner, a superuser, a role with `BYPASSRLS`, one that owns tables or one that can become another | `✗ refusing to boot: the check of the role DATABASE_URL connects as did not pass`, with the reason above it, exit 1, in the `php` service and in the workers |
| `erpify_app` was changed by hand: an attribute, a membership, an expiry, a stored setting | the next start of `php` puts it back |
| `erpify_app` owns a table, because somebody created one while connected as it | every process refuses to boot and says so. Provisioning does not repair it. As the owner: `ALTER TABLE <table> OWNER TO <POSTGRES_USER>`, or `REASSIGN OWNED BY erpify_app TO <POSTGRES_USER>` for everything it owns in the database, then start again |
| a restore whose roles are refused | `make restore.prod` stops before it replays the erasures and keeps the writers stopped; the reason is the roles, not the ledger, and the ledger's override does not apply |
| a worker whose role does not exist or whose password is wrong | it does not reach the database and exits 1 after its wait |
| a query run with no organization | no rows, and a write is refused: never everybody's rows. On the four Documents tables a read of a row that is there is refused too: `this connection acts for no organization`, a 500 over HTTP that shows no detail |

### Rotating a password

- **`erpify_app` or `erpify_sweep`**: change it in `.env.prod.local` and deploy. The entrypoint writes the new one, and the
  containers that held the old one are recreated by the same deploy. Until they are, a worker keeps the connection it has and
  cannot open another one.
- **The owner**: PostgreSQL reads `POSTGRES_PASSWORD` only when it creates the volume, so change it in the server first, then in
  the file, then deploy. `\password` sends a hash, so nothing is left in a log or in the shell's history:

  ```bash
  ENV=prod make db.shell      # then: \password
  ```

A managed PostgreSQL whose administrator is not a superuser is not supported as it is: creating a role with `BYPASSRLS` needs
one, or a role that has the attribute itself, and provisioning reads `pg_authid`.

## Document scanner (`scanner`)

Every evidence original is scanned before anything may read it: a document stays `Received` until `ScanDueDocuments` (a tick of the `documents_maintenance` schedule, run by `scheduler_worker`; `messenger_worker` runs a pass early on each wake-up) unseals it and streams the plaintext to clamd, and only a clean answer makes it `Ready`. Accounting and lock order: `docs/adr/documents-custody-log.md` D8.

- **Service.** `scanner` in `compose.yaml`, reached at `tcp://scanner:3310` (`DOCUMENTS_SCANNER_ADDRESS`, default that) by the scanning workers over the internal `backend` network. clamd's command port is unauthenticated (SHUTDOWN, RELOAD, INSTREAM) and listens on every interface, so the scanner is **not** on `frontend` beside `php` and `pwa`: its outbound access, which the image's `freshclam` needs to refresh signatures from the ClamAV mirror (`database.clamav.net`), is a network of its own, `scanner_egress`, that no other service joins (`DocumentScannerLimitsGateTest` reads the merged prod stack for both). Configuration is the tracked, read-only-mounted `api/clamav/clamd.conf`; the signature database is the `clamav_db` volume (not a backup subject — a cold start downloads it, about 300 MiB). The first start of a fresh volume takes minutes before the healthcheck passes; the scan probes before it claims, so documents wait, untouched, until it answers.
- **Limits** (measured by the scanner spike on clamd 1.4.6, 2026-11-12). `StreamMaxLength`, `MaxFileSize` and `MaxScanSize` are held at or above `UploadLimits::MAX_ORIGINAL_BYTES` (100 MiB) by `DocumentScannerLimitsGateTest`: exactly 104857600 bytes were accepted (`stream: OK`) and one byte more answered `INSTREAM size limit exceeded. ERROR`. With `AlertExceedsMax yes` an archive past `MaxFiles` (10100 entries), `MaxRecursion` (25 deep) or `MaxFileSize`/`MaxScanSize` (a 500 MiB gzip of zeros, 0.5 MB on the wire) answered `stream: Heuristics.Limits.Exceeded.<limit> FOUND`; the adapter maps both shapes to `ScanFailed`, never `Ready`. `MaxScanTime` is 90 s, under the 2-minute scan lease and the 10-minute per-claim deadline. A 100 MiB `INSTREAM` took 5–11 s against a local clamd.
- **The tmpfs against expanding archives** (measured 2026-12-29, clamd 1.5.5, the pinned image, 512 MiB). What fills it is nesting, since every layer above the one being read stays on disk: three entries of 99 MiB side by side peak at 99 MiB, three nested layers behind 0.1 MiB on the wire at 291 MiB, and a 98 MiB original with three layers at 392 MiB. **One scan fits; two or three of the nested kind at once do not**: three filled it, two answered `Can't write to file ERROR` within 3 s and the third finished. No scan answered `OK` for want of space: an EICAR string at the bottom of one to three layers was found when there was room, and with 162, 62 and 1 MiB free every scan that did not fit answered the error. The adapter takes that as no verdict: a counted attempt, retried, `ScanFailed` after three. The host and clamd are untouched.
- **Memory.** `mem_limit: 2g` with `memswap_limit: 2g`, literals. Measured `memory.peak`: about 1.0 GiB idle (the signatures), 1.2 GiB during one 100 MiB scan, 1.45 GiB with three at once; a signature `RELOAD` with `ConcurrentDatabaseReload no` added nothing to the peak — scanning pauses during a reload instead of holding two engines (the default would roughly double the resident set). `MaxThreads 3` assumes one `messenger_worker` replica plus the scheduler: every scanning process holds at most one scan at a time, so scaling `messenger_worker` past two replicas (`--scale messenger_worker=N`) can queue a scan behind clamd's thread limit and must raise `MaxThreads`, the tmpfs and `mem_limit` together.
- **Plaintext never reaches a persistent layer.** clamd's `TemporaryDirectory` is a tmpfs (`/run/clamav-scan`, 512 MiB), swap is off for the container (`memswap_limit` = `mem_limit`), and core dumps are off for the scanner, `php`, `messenger_worker` and `scheduler_worker`. The host's `core_pattern`, memory contents and the unencrypted hop on the internal network are residuals in `PRODUCTION_SECURITY_CHECKLIST.md` §7.
- **Hardening.** `no-new-privileges`, all capabilities dropped and `CHOWN`, `DAC_OVERRIDE`, `FOWNER`, `SETGID`, `SETUID` re-added (the image's init chowns its volume, then drops to `clamav`); a literal `json-file` logging block (`make php.lint.log-retention`); `SCANNER_CPU_LIMIT` caps CPU.
- **Dev and test.** (The `scanner` profile in `compose.dev.yaml` only, with the prod stack always starting the scanner, was accepted by the owner on 2026-11-12.) `make app.dev` does not start it: dev and test bind a fake scanner (clean, except a stream carrying the EICAR string). `make php.scanner.integration` starts the `scanner` profile and runs the opt-in real-clamd test (`ClamdScannerIntegrationTest`, group `scanner`).
- **Scanner alarms** (`observability`; bounds in `ScanPolicy`, reasons in the ADR's D8). `The malware scanner does not answer and documents wait for it.` (`error`, `since`, `waiting`) comes about five minutes into an outage and then hourly; `The malware scanner answers again.` (`notice`) ends it. Check the `scanner` container and its healthcheck; the documents need nothing. `The malware signatures are stale or of an unknown age; scans still count.` (`error`, `publishedAt`, `maxAgeSeconds`) comes when the signatures pass three days, then daily; `The malware signatures are fresh again.` ends it. `What the scanner was last seen doing cannot be stored; this process remembers it.` (`error`, `condition`) is about `cache_items`, not the scanner: the alarms go on inside that worker and start again with the next one. `The mail about a document has no link: DEFAULT_URI is not an https address.` (`error`, `documentId`) means the worker's `DEFAULT_URI` is wrong; the mail went, with the ids alone. Check that `freshclam` reaches `database.clamav.net` from `scanner_egress`; a null `publishedAt` means clamd loaded no dated database or refuses `VERSION`. A fresh `clamav_db` volume starts from the signatures baked into the image, so the alarm can come once until the first refresh.
- **Operating.** A `Quarantined` or `ScanFailed` document older than a day, a document stuck for more than 10 hours and one returned five times by an absent scanner each raise an `error` line on the `observability` channel (`ReportDocumentScansHandler`). An administrator reopens a failed scan with `POST /api/v1/documents/{id}/rescan` and a reason (`scanner_outage_resolved`, `scanner_limits_changed`, `failure_investigated`).
- **A name that does not open.** The listing and the custody trail show `name: null` for a document whose sealed filename cannot be opened and log nothing per request. The daily `ReportDocumentNamesHandler` raises ONE `observability` line, `Documents whose sealed name does not open.` (`error`), with the count per cause and the first 20 ids: `keyMissing` (the key is destroyed or was never minted: expected after an erasure, a surprise on a document nobody erased), `decryptionFailed` (authentication failed or the key row is corrupt: stored data was altered or damaged, compare the row with a backup) and `unreadable`. When the run ran out of its 60 s budget before the end of the table it writes `Documents whose sealed names were not all checked.` (`warning`, `complete: false`) instead, or inside the error line; the next run starts over from the lowest id. Nothing to do for an erased document, which is never examined.

## Document page renderer (`renderer`)

A page preview of a `Ready` document is rendered on its first view (`GET /api/v1/documents/{id}/preview/{page}`, ADMIN only, behind `documents.read_enabled`) and kept as a dependent image; later views read the kept page. Contract and discarded alternatives: `docs/adr/images-vs-documents-conservation-contract.md` D9.

- **Service.** `renderer` in `compose.yaml`, built from `renderer/` (poppler's `pdftoppm` behind `render_server.py`, FROM a digest-pinned Debian base) and reached at `tcp://renderer:3320` (`DOCUMENTS_RENDERER_ADDRESS`, default that) by `php` alone. `up --build` builds it with the rest of the stack.
- **Its own network.** `renderer` is an internal network (no route out, no published port) joined by `renderer` and `php` and nobody else, in dev, production and the rehearsal: the renderer cannot reach the database or the scanner, and no other container can reach its unauthenticated port. `DocumentRendererGateTest` asserts that membership on every merged stack.
- **It holds nothing.** No `environment`, no secret, no volume and never the KEK: `php` unseals the original and streams the plaintext, and sends the commit byte only after the bytes it sent matched the row's size and digest. It runs as uid 10001 on a read-only root filesystem with every capability dropped and `no-new-privileges`, in every stack. The server makes itself undumpable and each poppler process is forbidden a second process (`RLIMIT_NPROC` 0): measured in the built image, a process of the same user cannot `ptrace` the server or open `/proc/1/mem`, where it can for an ordinary same-user process.
- **Plaintext never reaches a persistent layer.** The PDF and the rendered page live in `/work`, a 384 MiB tmpfs, for the length of one render; swap is off for the container (`memswap_limit` = `mem_limit` = 1 GiB, a literal ceiling) and core dumps are off. The rendered page itself is then stored **in plaintext** on `image_storage` by the images pipeline — an accepted residual, `PRODUCTION_SECURITY_CHECKLIST.md` §7.
- **Limits** (constants of `render_server.py`; the ones `PreviewPolicy` repeats are held equal by the gate): PDF only, at most 100 MiB in, the first 10 pages, a page scaled to 1600 px on its long side and at most 16 MiB out; 10 s for `pdfinfo` and 20 s for `pdftoppm`, each under a 1 GiB address-space limit and a 20 s CPU limit. Three originals may be in the work directory at once and two renders run at once; a renderer is taken only once the whole original and its commit byte have arrived, a sender has 60 s in all, and a connection that sends no header is dropped after 5 s, so slow or idle sockets hold no renderer and do not starve the healthcheck. A PDF that passes a limit has no preview (404 `preview-unavailable`) — and a render the kernel kills at the memory ceiling reads the same, since the two kills cannot be told apart.
- **The API side is bounded too.** `php` renders at most two documents at once and a view that finds its document being rendered waits two seconds; over either bound it answers 503 `preview-renderer-unavailable` with `Retry-After: 5`, so previews cannot occupy the FrankenPHP thread pool.
- **Dev, test and CI.** `make app.dev` neither builds nor starts it: dev and test bind a fake renderer that answers a small labelled page for anything starting `%PDF-`. `make php.renderer.integration` builds and starts the `renderer` profile and runs the real-poppler test (`SidecarPageRendererIntegrationTest`, group `renderer`); CI runs it in the first shard of the *API Tests* job, and CodeQL analyses `renderer/` as Python.
- **Operating.** A renderer that is down costs previews only (503, which reaches Sentry); the original stays readable through its own route. Its log holds its start line and one line per refused render — a status name and a duration, never a document id, which it is never sent. A document whose page cannot be rendered writes one `notice` on the `observability` channel of `php` (`documentId`, `page`, `reason`); a kept page whose bytes are gone writes one `error` there, its release is requested, and the next view after the release has run renders it again.

## Reproducible local prod deploy (`erpify.local`)

To stand the prod profile up on a LAN box or laptop at `https://erpify.local`:

```bash
cp .env.prod.example .env.prod.local   # fill in the CHANGE_ME secrets
make deploy.local                      # preflight → up → migrate → smoke
make deploy.local.down                 # stop it (volumes kept) before `make app.dev`
```

With `tls internal` the stack runs as project `erpify-prodlocal`, never on dev's
`erpify` volumes; on public ACME it runs as the checkout's own project — `erpify` on a VPS deploying from its primary checkout
(`scripts/deploy/lib/prod-env.sh`); the rehearsal also loads `compose.rehearsal.yaml`,
which adds a loopback-only mailpit for its security mail.

Step-by-step (incl. internal-CA trust and `/etc/hosts`) and VPS promotion:
[`erpify-local-test-deployment.md`](erpify-local-test-deployment.md).

## Deploy process (operator view)

1. Build the images on the host, from scratch (base images are **digest-pinned** in the Dockerfiles; do not unpin):

   ```bash
   ENV=prod make docker.build
   ```

   `--pull --no-cache` is what the weekly image scan builds too. Step 2 alone would reuse the host's layer cache and
   ship the package versions it holds, which no scan has read.
2. Start them; the layers just built are reused:

   ```bash
   ENV=prod make docker.up
   ```

3. Apply DB migrations:

   ```bash
   ENV=prod make db.migrate
   ```

   **Steps 2 and 3 are a window in which the new code runs against the old schema** — `docker.up` starts the new image before `db.migrate` touches the database, and both `scripts/deploy/deploy-local.sh` and [`vps-deployment.md`](./vps-deployment.md) step 4 use that same order. A migration whose new code stops writing a column still declared `NOT NULL` fails every `INSERT` for the length of that window: `Version20260819091752` drops `membership.roles`, so an invitation or an administrator bootstrap that commits before step 3 lands fails with `null value in column "roles" … violates not-null constraint`.

   **Reversing the order does not close it for a drop, it moves the outage** — migrating while the old image is still serving breaks that image's *reads* instead (§ Rollback), which is worse. A bare column drop has no safe order. Either accept the write-failure window, take the deploy as planned downtime, or split the change across two releases: leave the column with a `DEFAULT` in the release that stops writing it and drop it in the next one. That last option removes the hazard in both directions rather than documenting it.

4. **Provision the organization and its administrators** — first install only; see below.
5. Watch `messenger_worker` logs: `ENV=prod make docker.logs` (filter by service).
6. Run smoke tests per [`pwa/docs/production-deployment.md`](../pwa/docs/production-deployment.md).

### Provisioning administrators (first install)

Migrations create the schema and nothing else: there is no public sign-up, so until these run the
installation has no organization and nobody who can sign in.

```bash
ENV=prod make sf c='organization:provision "<organization display name>"'   # asks for the first administrator's email
```

Give the address and the administrator receives an invitation and chooses their own password: nobody else ever holds it. It
needs a working mailer. Without one, say that nobody is invited, which only the first organization may, and create the
administrator with a password:

```bash
ENV=prod make sf c='organization:provision "<organization display name>" --without-administrator'
ENV=prod make sf c='organization:administrator:create'   # asks for the email and, hidden, for the password
```

With no terminal and neither that option nor `--administrator-from-stdin`, the command refuses and creates nothing.
**The name is permanent**: no command changes it.

**Omit the password argument.** It is optional precisely so the command can prompt for it hidden; passed
as an argument it is visible in the host's process list and lands in shell history. The plaintext is
hashed in Infrastructure and never printed or logged either way.

**Hand custody over immediately.** Whoever runs the command chooses that first password, so at this
moment the operator — not the customer — holds the customer's administrative credential. The
administrator's first action must be **Account ▸ change password**, which is the first credential the
operator never saw. Treat the bootstrap password as a delivery token, not as a credential: single use,
out of band, replaced on first sign-in.

**Provision a second administrator wherever the organization can name one**, from the signed-in first
administrator (*Users ▸ invite*, role `ADMIN`) or by CLI:

```bash
ENV=prod make sf c='iam:invitation:create --role=ADMIN'   # asks for the email
```

The invitee sets their own password when accepting, so no operator ever holds their credential. The command
prints nothing but a confirmation when the invitation email got out; add `--show-token` only if you intend to
deliver the link out of band, because the printed value is the whole credential and stdout survives in
scrollback, shell history and the logs of whatever ran the command. A send the mailer refused prints the token
regardless, saying why, and exits 3; under `--quiet` it does not print it — that is the case where out-of-band hand-over is the invitee's only
remaining route.

Why it is worth doing, stated exactly, because the reasons that sound obvious are not the ones that hold:

- **It is the only thing that makes an administrator's own GDPR erasure satisfiable.** Erasure refuses any
  subject still holding `ADMIN`, so it must be demoted first, and demotion is refused while it would leave
  the organization with no active administrator. A sole administrator therefore cannot be erased at all —
  a real obligation the day the installation has a customer.
- **It is what makes the administrative unlock reachable at all.** `POST /backoffice/users/{id}/unlock`
  clears another identity's lockout and refuses self-unlock, so it needs a SECOND administrator to exist and
  to be signed in. With one administrator the lever is present and unusable, which is exactly the case
  [#602](https://github.com/sergio-salcedo-dev/ERPify/issues/602) is about.
- **It still does not make the lockout harmless.** Both budgets an attacker spends are keyed per email
  address, so a second administrator multiplies their cost by two and nothing else, and it does nothing at
  all if both administrators are locked at once. The channel that does not depend on a peer is the recovery
  secret below; see [`adr/administrative-recovery-channel.md`](./adr/administrative-recovery-channel.md).
- **It is who hears when an administrator is locked out.** Within one five-minute tick, the other active
  administrators get a mail naming no account: for a **sign-in lockout**, at once and then at most after 1, 2, 4, 8
  and 16 hours and once a day while the lockouts go on, each mail saying how many it stands for and when the latest
  was; for a **second-step lock**, once per lock; and for a **reset of an administrator's second factor**, once per
  reset. The audit trail names the account
  (`USER_LOCKED`, `SECOND_FACTOR_LOCKED` or `SECOND_FACTOR_RESET`, unless they are in several organizations) and records each delivered alert
  (`ACCOUNT_LOCKOUT_ADMINISTRATORS_ALERTED`, `SECOND_FACTOR_LOCK_ADMINISTRATORS_ALERTED`,
  `SECOND_FACTOR_RESET_ADMINISTRATORS_ALERTED`); a second-step or reset alert the mail server refused is retried,
  backing off to every six hours, until one administrator is reached. A slow mail server can leave some of the others
  untold. With a single administrator nobody receives
  it. Make sure each administrator's address is a mailbox someone reads. An owed alert whose delivery fails for a
  reason other than the mail server writes `An administrators' owed alert could not be delivered; it is put off to
  a later tick.` on the `observability` stream, with the exception's class only, and is retried on the same backoff;
  the same line on every tick for hours is a row nothing will deliver, and its class says where to look. Every notice
  that has reached nobody for a day, whatever the reason — one of these alerts, or a lockout or second-step notice
  mailed to the owner of an account — is counted in one `error` line there, `Security notices have reached nobody for a
  day or more.`, with the age in hours and the attempts of the oldest, and is reported again each time its own age
  doubles, so an old one never hides a new one: alert on that line, and look at the mail server first. Every mail
  sweep stops sending after 15 seconds of its tick and leaves the rest for the next one, so a slow mail server delays
  these notices rather than holding the maintenance worker.

**It is a recommendation and the software does not enforce it** — deliberately. The enforced floor is *at
least one* active administrator. Raising it to two would make erasing an administrator require a **third**,
by the same demotion chain above, which is strictly worse than the gap it would be trying to close.

### Provisioning another organization

The same command, and the address is not optional. It is asked for once the name and the installation have passed. Without a
terminal, pipe it in; it is never an argument, because the process list shows those:

```bash
docker compose -p erpify --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml \
  exec php php bin/console organization:provision "<name>"
printf '%s\n' "$ADDRESS" | docker compose -p erpify --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml \
  exec -T php php bin/console organization:provision "<name>" --administrator-from-stdin
```

`ENV=prod make sf c='organization:provision "<name>"'` does the same, but `make` ends with 2 whenever the command fails: the
exit of this table is then the number in its last line, `Error 1` or `Error 3`.

At the terminal the address is shown again and has to be confirmed: read it. Piped in, nobody asks.

| Exit | What happened | What to do |
| --- | --- | --- |
| 0 | created; the mailer took the invitation | note the organization's id, which every command that acts for one organization now asks for (`--organization=<id>`), and the `iam:invitation:resend …` line, which is printed under `--quiet` too |
| 1 | nothing was created, unless the connection was lost at the very end | read the reason: the name is taken, the address is missing or is not one, or **this installation cannot hold another organization yet**, with what it owes. If it is a lost connection, the organization may exist: run the query below before trying again |
| 2 | nothing was created: no name, no address on standard input, both options at once, or neither with no terminal | write the command again |
| 3 | created, and the mail did not leave | run the `iam:invitation:resend …` it prints |

**Killed, disconnected or without its output**, ask which organizations have nobody and what sends their invitation again
(`ENV=prod make db.shell`):

```sql
SELECT o.name, o.id AS organization,
       'iam:invitation:resend ' || i.id || ' --organization=' || o.id AS send_again
FROM organization o
LEFT JOIN iam_invitation i ON i.organization_id = o.id AND i.status = 'SENT' AND i.roles::jsonb ? 'ADMIN'
WHERE NOT EXISTS (
    SELECT 1 FROM membership m
    WHERE m.organization_id = o.id AND m.status = 'ACTIVE' AND m.roles::jsonb ? 'ADMIN'
)
ORDER BY o.created_at DESC;
```

An organization with an empty `send_again` has no invitation of an administrator pending: give it one as below.

A refusal that lists what is owed is not overridden: it says which table, route or command of this release, or which policy
of this database, would mix two companies. This release owes nothing.

**Until the invitation is accepted the organization has nobody.** Whether the address has an account is not said: whoever has one joins with it.

| When | How it gets its administrator |
| --- | --- |
| in the first 3 days | the link in the mail |
| after that, for 30 days | `iam:invitation:resend <invitation id> --organization=<id>`, which mails a new link of 3 days and starts the count again |
| later | the invitation has ended by itself and its address is gone, so the resend answers `Cannot transition an invitation from EXPIRED to SENT.`: `iam:invitation:create --role=ADMIN --organization=<id>`, which asks for the address |
| once the person asked to be erased | the invitation went with the address, so the resend answers `No invitation was found for the given id.`: invite somebody else, the same way |
| at any time, with no mail | `organization:administrator:create --organization=<id>`, which asks for the address, with the invited address or another. It ends the pending invitation to that address. It refuses an address that has an account, which can only be invited |

Nothing warns that nobody has answered, and no screen or command lists the organizations: run the query above a few days later.

These two commands take the address as an argument too, which the process list shows: leave it out and they ask, showing it again to be
confirmed. Without a terminal `iam:invitation:create --email-from-stdin` reads it from standard input. It exits 3 when the invitation is
live and its mail did not leave, as `iam:invitation:resend` does, and the previous link is dead then.

**A mistyped address** has been sent a link that makes its reader the administrator.

- **Nobody has accepted yet:** withdraw it at once with `iam:invitation:revoke <invitation id> --organization=<id>`, whose two ids are those of
  the resend line, and invite the right person with `iam:invitation:create --role=ADMIN --organization=<id>`.
- **It was accepted**, so the revocation is refused: a stranger is the only administrator. Run these two one after another:

  ```bash
  organization:administrator:create --organization=<id>            # another address, with a password you hand over
  identity:membership:demote <stranger's id> --organization=<id>   # refused while they are the only one
  ```

  The id: `SELECT user_id, roles, created_at FROM membership WHERE organization_id = '<id>';`. Until the second one the stranger can still
  act, and may demote, suspend or remove the administrator you have just made. The second one is then refused again: start over with another
  address.

  **Before you remove them**, read what they did, because the removal takes their id out of the trail:

  ```sql
  SELECT occurred_on, action, resource_type, resource_id, metadata FROM audit_log
  WHERE organization_id = '<id>' AND actor_id = '<account id>' ORDER BY id;
  ```

  Withdraw each invitation they sent (`INVITATION_CREATED` and `INVITATION_RESENT`, whose `resource_id` is the invitation) with
  `iam:invitation:revoke <resource_id> --organization=<id>`. One that is refused was accepted: that person is a member too, and the
  query of the ids above shows them. Demote and remove them in the same way. Then, the stranger:

  ```bash
  identity:membership:remove <stranger's id> --organization=<id>
  ```

  If the connection is lost at the demotion, the command says so: run it again. A session of theirs may be left open, with no more than
  a member may do, and the removal ends it.

**What changes for the installation with the second organization.** Read it before creating one:

- **No older image may run any more**, not by a rollback nor as a leftover worker (§ Rollback).
- **Backup and restore are the installation's.** Going back for one customer takes every other back to the same moment
  ([`vps-deployment.md`](./vps-deployment.md) § Restore). There is no restore, export or removal of one organization.
- **There is one erasure ledger**, replayed whole after a restore, and **one encryption key** for the sealed data of every company.
- **What the companies of one installation still share** is listed, for the owner to accept before a second real one, in
  [`PRODUCTION_SECURITY_CHECKLIST.md`](../PRODUCTION_SECURITY_CHECKLIST.md) §7. The software does not wait for that; whoever runs the command has to.

### The recovery secret — mint it before it is needed, or it cannot help

An installation with one administrator has no peer to unlock it, and the persisted lockout is keyed by an
email address anyone can learn. The recovery secret is the edge that does not depend on anybody else:

1. Signed in, go to **User Profile ▸ My profile** and mint one. It asks for the current password.
2. It is displayed **exactly once**. Only its digest is stored, so nothing — no operator, no database, no
   support request — can show it again.
3. Store it away from the machine that runs the application, the way a root CA key or a PKI seed is stored.
4. To use it, open `/recovery` and paste it. That establishes a session and clears the lockout, and the
   session survives every later re-locking.
5. To replace one, revoke it from the same screen and mint again — an account holds one at a time. Revoking
   asks for the current password too, so that a stolen session cannot destroy the channel it exists to guard.

**Say this to the customer in these words: mislaying it is permanent loss of the channel.** That is the cost
B1 was chosen with, not an implementation shortcoming, and what follows from it — vendor rescue by writing to
the database, or reinstallation — is a contractual question this repository does not answer.

**Do it during handover, not later.** The moment it is needed is the moment the administrator cannot sign in
to mint one, so a secret minted after a lockout does not exist. Pair it with the first password change: the
administrator changes the password the operator chose, then mints the secret in the same sitting.

Operationally there is nothing to configure and nothing to back up separately — the row lives in Postgres and
travels with the ordinary dump. It has a **ten-year** expiry, visible on the profile screen beside its minting
date; that is the only way it dies without anyone acting, and it is a deliberate, accepted risk
recorded in `PRODUCTION_SECURITY_CHECKLIST.md` §6.

### Resetting a lost second factor

An identity with two-step verification whose owner has lost both the authenticator and every recovery code is
reset by **another administrator** through the API (`POST /api/v1/backoffice/users/{id}/second-factor/reset`, the
administrator's own password and code re-proved; the back-office user detail offers it as "Reset second factor").
Only when no other
administrator exists — the sole administrator is the one locked out — does the operator run it:

```bash
ENV=prod make sf c='identity:second-factor:reset <email> --dry-run'   # who, and whether the factor is enabled or locked
ENV=prod make sf c='identity:second-factor:reset <email>'             # asks before destroying the factor's key
```

It asks for no password, deletes the factor and its recovery codes, destroys the key that sealed them, ends every
session of the identity, records `SECOND_FACTOR_RESET` as `system` and mails the owner. **A locked factor** (ten
wrong codes behind the right password) **is reset only with `--confirm-locked`**: someone else very likely knows the
password, and the owner is told to change it at once. Exit codes: `0` reset or nothing to reset, `1` a read or the
reset failed, `2` nothing was attempted (an address naming no identity, a locked factor without `--confirm-locked`,
or a run that needs `--force`). It is governance, not the customer's recovery path
([`adr/administrative-recovery-channel.md`](adr/administrative-recovery-channel.md) D5): the record names the
process, never the operator.

### Securing a compromised account

Somebody else has the password of an account, or a session of it. An administrator can suspend the person in their own
organization; the operator stops the account in all of them at once, by its id (the last part of the address of the
person's page; for an account that no organization has, `identity:membership:missing` lists it):

```bash
ENV=prod make sf c='identity:account:secure <userId>'             # asks; --force skips the question, --dry-run changes nothing
```

It ends every session and makes the password, the reset links already sent and the recovery secret useless. Roles and
memberships stay. The owner then sets a new password with the forgotten-password link, so:

1. **The mailbox comes first.** Whoever reads it can ask for that link too. Have the owner secure it before the command, or
   run the command again after they have.
2. **Read what it says of the second factor.** It keeps it, because it is what stops somebody who reads the mail. If the
   owner did not enrol it, or has lost it, run `identity:second-factor:reset`, with `--confirm-locked` if it says it is locked.
3. **Tell the owner yourself.** It sends no mail.
4. **Look at what the account did while somebody else had it.** The command undoes none of it. In the audit trail of each of its
   organizations, the rows with that person as the actor: invitations sent, which are a way back in for whoever sent them
   (`iam:invitation:revoke <invitation id> --organization=<org>`); roles given, and people added
   (`identity:membership:demote` or `suspend <userId> --organization=<org>`); and people or documents erased, which cannot be undone. Look **after** the
   command: an act of an administrator that had proved the password just before can still end just after it.
5. **Write the id and the date in the off-host operator log.** A backup from before brings the old password back, and then
   the command has to be repeated ([`vps-deployment.md`](./vps-deployment.md) § After a restore).

A browser of whoever had it can go on receiving the realtime notices of the organization it was in for up to 15 minutes: which bank or account
changed, and no IBAN or holder name. It opens nothing else.

It records `ACCOUNT_SECURED` as `system` in the trail of each organization of the person. Exit codes: `0` secured; `1` it
failed, and it says whether nothing changed or that is not known; `2` nothing was attempted (no such account, one that
never had a password, or a run that needs `--force`).

## CI/CD

- GitHub Actions workflows under `.github/workflows/`:
  - `ci.yml` — lint + test pipeline (runs `make ci.quality` + `make ci.test`).
- Static security analysis (CodeQL): the `codeql.yml` workflow scans the PWA (JavaScript/TypeScript), the page renderer's Python server and the GitHub Actions workflows on push/PR and weekly; results land in **Security ▸ Code scanning** (needs Code Scanning enabled — GitHub Advanced Security on private repos). CodeQL has no PHP analyzer, so scan `api/` locally with `make codeql.run`.
- SuperLinter (container-based): `make super-lint.full` (requires `GITHUB_TOKEN`).
- Supply chain: `ci.yml`'s static job runs gitleaks over the whole tree and, on a pull request, over each commit it adds
  (`make secrets.scan`, `make secrets.scan.diff`). `image-scan.yml` builds our three production images from scratch (`php`,
  `pwa`, `renderer`) and fails on a fixable HIGH/CRITICAL vulnerability in one or in the PWA's lock file
  (`make images.build.scan`, `make images.scan`), on pull requests that touch what they are built from, and every Monday. It is outside `CI Status`; a red Monday run
  opens an issue. Nothing is published. Exceptions: `.gitleaks.toml` and `.trivyignore.yaml`.
- Advisories: `dependency-audit.yml` asks Packagist about `api/composer.lock` and the npm registry about
  `pwa/package-lock.json` (`make deps.audit`), on pull requests that touch either and every day. The daily run
  also fails when a Dependabot lane failed the last time it ran. It is outside `CI Status` too, and a red daily run opens
  an issue. A Composer exception goes in `config.audit.ignore` of `api/composer.json`.
- Dependabot tracks Docker digests at `/api`, `/pwa` and `/renderer`, the images of the root compose files and of `tools/supply-chain`,
  and composer/npm dependency updates.

## Rollback

- Images are immutable (digest-pinned). Redeploy the previous image tag.
- Roll back DB changes only if the migration is reversible — otherwise restore from the most recent Postgres backup and replay.
- **Redeploying the previous image does not undo its migrations — `down()` never runs**, so the old code meets the new schema. **Four** shapes break under that, and they break different parts of the application:
  - **A `NOT NULL` column added without a `DEFAULT` breaks the old *writer*.** Every `INSERT` from code that predates the column fails. It needs no rolling deploy and no second replica; one replica rolled back is enough. On `audit_log` the consequence is tiered by how the write is issued — the `change` tier writes inside `onFlush` with no `catch`, so the **business** write fails with the audit write. A `NOT NULL` column therefore keeps a persistent `DEFAULT`; if a `postGenerateSchema` listener is the table's source of truth, declare it there so `make db.diff` stays clean instead of dropping the default to silence the diff. Gate: `MigrationColumnDefaultGateTest` (a closed exemption list of the four migrations that predate it, plus the owner columns, named one by one in `MigrationColumnDefaults::OWNER_COLUMNS`: a default there would be a guess at whose row it is, so those releases need `down()` before the previous image serves).
  - **A dropped column breaks the old *reader*, which is strictly worse — and no gate sees it.** Doctrine enumerates every mapped column in the entity `SELECT`, so the previous image asks for a column the migration removed and Postgres answers `ERROR: column … does not exist`: the failure is on reads, not confined to write paths, and both halves are individually correct so nothing goes red before the deploy. `Version20260819091752` drops `membership.roles`, and the previous image reads `membership` on **every successful login** — `SessionMintingSuccessListener` (`LoginSuccessEvent`) asks for the person's memberships — where the `catch (Throwable)` invalidates the session and rethrows. Rolling that image back onto the migrated schema is an authentication outage: nobody can log in, including the administrator who would fix it. `Version20261229110000` drops `identity_user.roles` with the same effect, on purpose (§ *The release that puts roles and suspension on the membership*).
  - **A relaxed `NOT NULL` breaks the old *reader* on the first `NULL` it meets.** `Version20261225085431` makes `audit_log.correlation_id` nullable, and the previous image throws on a `NULL` there, so both audit reads answer 500 for any page holding an anonymised or erasure-evidence row. Run `down()` **before** starting the old image (command below); it fills each `NULL` with the row's own id, which joins to no log. During a rolling overlap the old replicas fail the same way until they are replaced, and a browser tab opened before the deploy shows its error state on those rows until it is reloaded. `Version20261225121535` makes `iam_user_preferences.theme` nullable, with the same shape: the previous image answers 500 on `GET` and `PUT /api/v1/me/preferences` for every person whose row holds only a language. Run its `down()` before the old image too; it deletes those rows, and the language of the others.
  - **A row-level policy empties the old *reader* without an error.** `Version20261228230000` holds banks to the organization of the connection. The image before **it** names none, so under the current compose files it finds no banks and cannot create one. Rolling back its compose files as well, or running this migration's `down()` first, avoids it (§ Database roles). `Version20261229020000` holds `bank_account` and `bank_account_evidence` the same way, and which image reads them empty is the same one: the image just before `Version20261229020000` does name its organization, so it lists accounts right, and fails when it writes one (*The release that gives bank accounts an organization*, below). `Version20261229040000` holds documents, series, custody rows and uploads the same way, and refuses with an error whoever names no organization, which is what the old workers do: they fail on every tick and delete nothing. A signed-in person reads documents and cannot upload. It needs its `down()` in both shapes, before any old worker starts, because the compose files before it already connect as `erpify_app` (§ Database roles). `Version20261229053000` holds images: a person's avatar becomes absent to the image before it, and every upload of an image a 500. It needs its `down()` in both shapes too (*The release that gives images an organization*, above). `Version20261229075429` holds the event log, and the previous image cannot sign anybody in over it: `down()` first in both shapes too (*The release that holds the event log to an organization*).
- **The release that rewrites five policies** (migration `Version20261230120000`: `audit_log`, `membership`, `iam_session`, `iam_invitation`, `image`, and an index of the audit trail):
  - It admits the same rows, so the image just before it reads and writes as it did, with or without `down()`. That image does refuse to create another organization (`organization:provision`), because it does not recognise their text.
  - **Going back further, its `down()` is the first of all.** Three earlier migrations hold these policies (`Version20261229014252`, `Version20261229015900`, `Version20261229053000`). Taken down and up again they write the older text, and the first takes the index too, while this migration stays recorded as done and does not run again. `organization:provision` then refuses, saying that no policy in force holds those tables, though each still shows an organization its own rows alone.

    ```bash
    ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261230120000" --down --no-interaction'
    ```

    If it was skipped, once forward again run that and then the same with `--up`; while the older policies are down it fails, naming one that does not exist. `--up` alone is refused, because the migration is recorded as done. Executed on 2026-12-30 over an empty installation, in the order of the list of *The release that holds memberships, sessions and invitations*: without it the five policies came back in the older text and the index was gone; the two commands put both back; with it first, going forward again needed nothing more.
  - **It gives way to the application.** It waits 800 ms for each lock and then fails, leaving nothing: the migrations of a release are one transaction. The `php` container exits and `restart: unless-stopped` starts it again until it gets them, so whatever reads the audit trail for longer than that, a `psql` or a backup, holds up the deploy; end it, or wait. By hand, run it again. **The site is down meanwhile**, because the previous `php` is gone, and `make docker.up` may end in error with both workers stopped: once `php` is healthy run `ENV=prod make docker.up` again, or `deploy.sh`, and check that `messenger_worker` and `scheduler_worker` run. Without them nothing is scanned, mailed or swept.
  - It builds the index with the audit trail locked: 2 s and 114 MB for 1.7 million rows. For a much larger one, build it first, as the owner and while everything serves; the migration then finds it. If it is interrupted, drop what it left before trying again: an unfinished index has the name and is not used, and the migration refuses it.

    ```sql
    CREATE INDEX CONCURRENTLY audit_log_organization_resource_type_idx ON audit_log (organization_id, resource_type, occurred_on, id);
    ```
- **With more than one organization, no older image runs: go forward with a fix, or restore.** Older is any image from before `Version20261230090000`, the release that allows a second one. What each would do differs: from before `Version20261229110000` it reads the roles from a column that is gone and serves nobody; from before `Version20261229130000` it answers 500 to whoever belongs to two; from before `Version20261229075429` it also sees part of the event log and would move a projection's checkpoint past the rest, which is then lost to every total with no error.
  - **What the database stops** is that last step and no other. `Version20261230090000` puts a trigger on `projection_checkpoint`: over more than one organization, a session that never named the events it projects cannot advance it. Measured with the release before both over three organizations: without the trigger its worker moved the checkpoint, with it the message failed with `SQLSTATE[55000] … this release may not run over more than one organization` and the checkpoint stayed.
  - **What people see is the intent**: whatever has an event to project fails, a message by going to retry and then to the dead letter, a request that projects in its own transaction with a 500 and nothing written. Signing in already answered 500 there. Deploy the current release again: messages still waiting are handled, those in `failed` are retried, and no total is wrong.
  - **It guards against an accident and is not a boundary**: any session can set `app.projected_events`. It costs a release that sets it a comparison, and an older one over a single organization under 0.05 ms for each advance.
  - **What it does not stop is a rule of this guide and nothing enforces it.** The trigger stops neither what an older image reads, nor anything it writes elsewhere, nor its start. No script refuses the rollback either: a rollback runs the older checkout, which holds none of this. This migration's `down()` refuses with more than one organization, so `migrate prev` stops there; `migrations:execute` of an earlier one alone does not, and leaves a table of two companies with nothing between them.
  - Before any rollback, count them: `ENV=prod make db.shell`, then `SELECT COUNT(*) FROM organization`. More than one means going **forward** with a fix.
- **An old image serving after that migration leaves ids an erasure should have cleared**, and `audit:gdpr:reconcile-erasures` then exits 1 and logs an error every day until they are repaired. Rolling back with `down()` and forward again repairs them, because `up()` repeats the clearing. After a rolling overlap, run the two statements once, in one transaction, when no old replica is left:

  ```sql
  BEGIN;
  UPDATE audit_log SET correlation_id = NULL WHERE id IN (
    SELECT id FROM audit_log
    WHERE correlation_id IS NOT NULL
      AND (actor_erased OR resource_erased OR action IN ('GDPR_ERASURE_EXECUTED', 'GDPR_SUBJECT_ERASED'))
    ORDER BY id FOR UPDATE);
  UPDATE event_store SET metadata = metadata - 'correlation_id' WHERE sequence IN (
    SELECT e.sequence
    FROM (SELECT DISTINCT CAST(metadata->>'anonymized_actor_id' AS UUID) AS id
          FROM audit_log WHERE action = 'GDPR_ERASURE_EXECUTED') pseudonym
    JOIN event_store e ON e.aggregate_id = pseudonym.id
      OR event_store_uuids(e.payload) @> ARRAY[pseudonym.id]
      OR event_store_uuids(e.metadata) @> ARRAY[pseudonym.id]
    WHERE jsonb_exists(e.metadata, 'correlation_id')
    UNION
    SELECT sequence FROM event_store
    WHERE event_name = 'erpify.shared.image.deletion_requested' AND jsonb_exists(metadata, 'correlation_id'));
  COMMIT;
  ```

  A count that comes back after the repair with no old replica running is a defect in a statement or a writer, not a leftover ([`audit-activity-log.md`](adr/audit-activity-log.md) D4).
- **An old image serving after `Version20261225223000` leaves memberships of people who never joined.** It revokes an invitation without removing the membership, so the member list shows that person again, and rolling forward does not run `up()` a second time. Rolling back with `down()` and forward again repairs it. Otherwise run the statement once, when no old replica is left:

  ```sql
  DELETE FROM membership m USING identity_user u WHERE u.id = m.user_id AND u.status = 'REVOKED';
  ```

- **Rolling back past a column drop means running `down()` first, and no `make` target does it.** `make/db.mk` exposes `db.migrate` and nothing that reverses it. Take the schema back one migration **before** starting the old image:

  ```bash
  ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:migrate prev --no-interaction'
  ```

  `bin/as-database-owner` is what makes it run: the application's own role may not change the schema (§ Database roles).

  `down()` restores the column's **shape, not its content** — measured, `migrate prev` exits 0 and `Version20260819091752` re-adds `membership.roles` empty and `NOT NULL` with no default. So the order is `down()` **then** the old image, never the reverse, and the schema it leaves is again one only the old image can write to. That is enough here only because the dropped column had no reader in the previous image either (`Membership::hasRole()`/`roles()` had no caller in `api/src`); it was written and never consulted, which is why it was droppable at all. A drop whose column the old image genuinely read back is not recoverable this way — that one is the backup, not the migration.
- **Drain the queues before rolling back past the release that stamps messages.** The transports serialise with `PhpSerializer`, so every envelope in `async` and in `failed` (kept 30 days) names the class `CorrelationIdStamp`. An image that predates that class cannot decode them: each is diverted to `failed`, the dead-letter alarm fires and the queue stalls. Nothing is lost — the bytes stay and decode again after rolling forward — but the old image handles none of it. Check `messenger:failed:status` and an empty `async` first. The same reason orders a rolling deploy: start the worker with, or before, the web container, never after it. And it freezes the class name: renaming or moving `CorrelationIdStamp` is a queue migration, not a refactor ([`event-driven-architecture.md`](adr/event-driven-architecture.md) D8).
- **Settle both queues before deploying the release that adds `TenantStamp`, and before rolling back past it.** Rolling back is the case above and covers `async` **and** `failed`: the class name is in the envelope of both. Deploying has one of its own: a message queued by the previous release names no organization, so this one refuses it for a handler marked `#[TenantBound]` (the bank notification mail and the realtime refreshes). From `async` it goes to `failed` whole, its projection trigger included. From `failed` a replay is refused again and the message stays there, hidden for a minute after each attempt, until the 30-day prune. So: stop the web container; on the **old** release replay (`messenger:failed:retry <id>`) or discard (`messenger:failed:remove <id>`) the bank and bank-account messages in `failed`; let the worker empty `async`; check `failed` again; then deploy. One that was missed can no longer be repaired by replaying it: the event is already in `event_store`, so `event:projection:rebuild` restores the read models and only the mail is lost.
- **The release that puts the organization in the realtime topics needs open pages reloaded to be live again.** A page loaded before it listens on topics nobody publishes any more. It still refetches when its stream reopens (every 10 minutes at most), unless it reconnects with no valid cookie, which the hub now refuses: then not until it is reloaded. Reading, writing and navigating work. Reasoned from the previous client's code, not run.
- A recovery point is one stamp: the Postgres dump and the archive of the stored images it names. `STAMP=<stamp> make restore.prod` restores both (runbook: [`vps-deployment.md`](./vps-deployment.md) § Backups).

## An upgrade refused for want of an organization

The migrations that give the banks, the audit trail, the bank accounts and the documents to an organization refuse to run over rows and no
organization, and the containers restart on it. **What they print no longer holds.** They say to run `organization:provision` past the
entrypoint, but it writes to the audit trail in the shape of its own release, which that database does not have yet: it creates
nothing and says that the database is behind the release. A merged migration's text cannot be corrected.

Create the organization as the owner of the database, with the image restarting or stopped:

```bash
docker compose -p erpify --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml exec -T database \
  sh -c 'psql -v ON_ERROR_STOP=1 -v name="$1" -U "$POSTGRES_USER" -d "$POSTGRES_DB"' sh "<name>" <<'SQL'
INSERT INTO organization (id, name, created_at, updated_at)
SELECT uuidv7(), trim(:'name'), now() AT TIME ZONE 'UTC', now() AT TIME ZONE 'UTC'
WHERE NOT EXISTS (SELECT 1 FROM organization)
RETURNING id, name;
SQL
```

It answers with one row, or with none when there is an organization already. **The name is permanent.** Then start the image again,
which migrates, and if nobody can sign in create the administrator: `ENV=prod make sf c='organization:administrator:create'`. This
organization has no `ORGANIZATION_PROVISIONED` entry in its trail.

Run on 2026-12-29 over the schemas just before `Version20261228190000` (banks), `Version20261229014252` (audit trail) and
`Version20261229040000` (documents), each with one row to give and no organization: the three then migrate to the end.

## Operational notes

- `make docker.down.clean-volumes` drops volumes and is **destructive** — never on prod without explicit confirmation. On prod that includes `database_data` (all application state) and `caddy_data` (ACME account key and issued certificates).
- Do not run `db.reset` outside dev/ci.
- DNS, CORS origins, and Mercure cookie/CORS config: see [`pwa/docs/production-deployment.md`](../pwa/docs/production-deployment.md).
- Backups: `make backup.prod` takes a verified Postgres dump and a verified archive of the stored images; cron, offsite sync, restore and the quarterly drill are in [`vps-deployment.md`](./vps-deployment.md) § Backups.
- Xdebug must be disabled in prod images.
- **The release that gives the audit trail an organization** (migration `Version20261229014252`):
  - **Check before starting the new image.** The entrypoint migrates first, and the migration refuses an installation whose
    trail holds rows to give to somebody and that has not exactly one organization: the containers then restart for ever.

    ```sql
    SELECT (SELECT COUNT(*) FROM organization) AS organizations,
           EXISTS (SELECT 1 FROM audit_log
                    WHERE actor_type NOT IN ('anonymous', 'system') OR level = 'change'
                       OR (resource_type = 'User' AND resource_id IN (SELECT user_id FROM membership))) AS rows_to_give;
    ```

    One organization, or no rows to give: go on. No organization and rows to give:
    [An upgrade refused for want of an organization](#an-upgrade-refused-for-want-of-an-organization). Two organizations: this release cannot say whose the rows are.
  - **It locks `audit_log` until it commits**, and every audited request waits for it. Measured over 1.5 million rows
    (950 MB with its indexes): 14 to 17 s up, 10 to 13 s down.
  - An entry about nobody known (a refused sign-in for an unknown address, an anonymous request, a task of the installation)
    is no longer shown in the audit screen. What is about a member, a lockout included, is shown to that member's
    organization. To look at the others, as the owner: `make db.shell`,
    `SELECT … FROM audit_log WHERE organization_id IS NULL`.
  - **Where the history of one action splits.** A change made from the console by a command without `--organization` is
    nobody's from this release on, and those older than it are the organization's. A row about somebody who had left by
    then stays nobody's.
  - Open audit pages get `invalid-cursor` once and restart from the first page.
- **The release that gives banks an organization** (migration `Version20261228190000`):
  - **Check before starting the new image.** The entrypoint migrates first, and the migration refuses an installation that
    has banks, or bank events, and not exactly one organization: the containers then restart for ever and serve nothing.

    ```sql
    SELECT (SELECT COUNT(*) FROM organization) AS organizations,
           (SELECT COUNT(*) FROM bank) AS banks,
           (SELECT COUNT(*) FROM event_store WHERE aggregate_type = 'Backoffice.Bank') AS bank_events;
    ```

    One organization, or neither banks nor bank events: go on. No organization: provision it on the **old** release
    (`ENV=prod make sf c='organization:provision "<name>"'`) and ask again.
  - If the new image is already restarting on that refusal:
    [An upgrade refused for want of an organization](#an-upgrade-refused-for-want-of-an-organization).
  - Before it, drain `async` and settle the bank messages in `failed` on the old release. A bank event that names no
    organization is refused before it is logged or handled, and kept in `failed`; no replay makes it succeed.
  - Open pages holding a list cursor get `invalid-cursor` once and restart from the first page.
  - `DEFAULT_NOTIFICATION_EMAIL` is no longer read; bank notices go to the organization's active administrators.
  - **The previous image does not serve banks on the migrated schema.** It reads them and people sign in, but it cannot
    create one (`bank.organization_id` has no default), and it cannot change or delete one either: the event it writes names
    no organization, the constraint on `event_store` refuses it and the whole transaction fails. `GET …/banks/count`
    fails too, because it reads `bank_count.id`, a column that is gone; and a bank event it had not yet projected would
    fail its projector, and with it every sign-in on that image. So run `down()` **before** starting it, after the one that
    added the policies, because the column cannot be dropped while a policy reads it:

    ```bash
    ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261228230000" --down --no-interaction'
    ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261228190000" --down --no-interaction'
    ```

    `down()` refuses once two organizations have banks or bank events; from then on this release is not rolled back.
    **It does not refuse, and should not be run, with a second organization that has none**: it would pass, and `up()`,
    which wants exactly one organization, would then refuse on every start and leave the containers restarting. Count
    the organizations first (`SELECT COUNT(*) FROM organization`).
- **The release that gives bank accounts an organization** (migration `Version20261229020000`):
  - **Check before starting the new image**, as for banks above: with accounts, or account events, and not exactly one
    organization, the migration refuses and the containers restart for ever. The way out is the same.

    ```sql
    SELECT (SELECT COUNT(*) FROM organization) AS organizations,
           (SELECT COUNT(*) FROM bank_account) AS accounts,
           (SELECT COUNT(*) FROM event_store WHERE aggregate_type = 'Backoffice.BankAccount') AS account_events;
    ```

  - Before it, drain `async` and settle the bank account messages in `failed` on the old release: an account event that
    names no organization is refused, and no replay makes it succeed.
  - Open pages holding a cursor of an account list get `invalid-cursor` once and restart from the first page.
  - `bank-account:gdpr:erase-subject` needs `--organization` once there is more than one. It exits **2** for an id that
    organization never held, another organization's included, where it used to exit 0; and **1** for a live key no event accounts
    for. A job that reads `$?` has to know both.
  - **No previous image serves accounts on the migrated schema**, whichever compose files start it: it lists them, but it
    cannot create one (it names no `bank_account.organization_id`) nor change or delete one (the constraint on `event_store`
    refuses its event). Going back to the release just before, code and compose files or the image alone, needs this
    `down()` **first**:

    ```bash
    ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261229020000" --down --no-interaction'
    ```

    Going back further undoes the two migrations of the banks after this one, never before. `down()` refuses with accounts,
    or account events, and more than one organization, **even if one organization has them all**: `up()` could not run
    again. From then on this release is not rolled back.
- **The release that holds memberships, sessions and invitations** (migration `Version20261229015900`):
  - The migration refuses an installation that has invitation events and not exactly one organization, or a session or an
    invitation naming an organization that does not exist. An empty database migrates. Its output counts the accounts that
    belong to no organization, when there are any. No organization sees them, and they could not sign in before either. It does not guess whose they are:
    `identity:membership:missing` lists them, and each one is given to an organization
    (`identity:membership:grant <userId> --organization=<id>`) or erased (`identity:gdpr:erase-subject <userId>`).
  - **Stop `messenger_worker` and `scheduler_worker` before migrating**, and start them again on this release. A worker of
    the previous one reads these tables as empty on the migrated schema, so its hourly repetition of an erasure deletes
    nothing, says it is done and forgets the person.
  - **The previous release does not work on the migrated schema, compose files and image alike**: it connects as
    `erpify_app` and does not say what it has proven, so it finds nobody's membership and no session, and refuses every
    sign-in. It also does harm while it runs:
    - whoever sends one request with a live session is signed out for good: the browser's session is destroyed, and
      `down()` does not bring it back;
    - **erase nobody with it.** An erasure deletes the account, finds none of the person's sessions, invitations or
      membership, and reports success. The repair, on this release: `identity:gdpr:reconcile-subject-references` lists the
      ids still held with no account behind them, and `identity:gdpr:erase-subject <userId>`, which accepts an account
      that is gone, removes the rest of each.

    Run `down()` before starting it, and that of `Version20261230120000` before this one:

    ```bash
    ENV=prod make php.exec cmd='bin/as-database-owner php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261229015900" --down --no-interaction'
    ```

    `down()` refuses once there are two organizations, whatever they hold: that release shows everybody all of them, and
    this migration could not be applied again.
    Coming back from a later release, the order is newest first: the text of five policies
    (`Version20261230120000`), the guard of the projections' checkpoint (`Version20261230090000`), the retired accounts
    (`Version20261230051300`), the organization of a re-sweep (`Version20261229224500`), what a security notice needs (`Version20261229170702`), the address of an invitation
    (`Version20261229170000`), several memberships for one person (`Version20261229130000`), roles on the membership (`Version20261229110000`), the
    event log (`Version20261229075429`), images (`Version20261229053000`), documents (`Version20261229040000`), bank accounts
    (`Version20261229020000`), this one, the audit trail (`Version20261229014252`), and then those of the banks.
