# Database Configuration, Migrations & Fixtures

ERPify uses PostgreSQL 19 managed by Docker Compose. This document covers
credentials, data persistence, backups, port security, and how Doctrine
migrations and fixtures behave in production.

---

## Credentials

`compose.yaml` builds `DATABASE_URL` dynamically from four environment variables,
so you never have to keep the two in sync by hand.

### Development / test defaults

The repository ships with safe-for-local-use defaults that take effect when no
override is provided:

| Variable            | Default                  |
|---------------------|--------------------------|
| `POSTGRES_USER`     | `erpify_user`            |
| `POSTGRES_PASSWORD` | `erpify_password`        |
| `DATABASE_APP_PASSWORD`   | `erpify_app_password`   |
| `DATABASE_SWEEP_PASSWORD` | `erpify_sweep_password` |
| `POSTGRES_DB`       | `erpify_db`              |
| `POSTGRES_VERSION`  | `19` (see note below)    |
| `POSTGRES_PORT`     | `15432` (host-side only) |

These values appear in:

- `api/.env` → `DATABASE_URL` used by Symfony
- Root `compose.yaml` → `POSTGRES_*` env on the `database` service and the `DATABASE_URL`
  env on the `php` service

> [!IMPORTANT]
>
> `POSTGRES_VERSION` feeds **only** `serverVersion=` in `DATABASE_URL`. It does **not** select the
> image: `compose.yaml` pins the `database` service to a literal tag plus a digest, because
> dependabot's compose parser reads the tag position with a regex that stops dead at `$` — an
> interpolated reference yields neither tag nor digest and is skipped in silence, leaving the one
> image production actually runs untracked. Raising this variable without moving the pin tells
> Doctrine a version the server is not running; move the two together.

The database is exposed on host port **15432** so you can connect from a local
client (e.g. DBeaver, TablePlus, `psql`) without touching the container. This is the owner, which sees every
organization's rows; the application connects as `erpify_app`:

```console
psql "postgresql://erpify_user:erpify_password@localhost:15432/erpify_db"
```

> [!NOTE]
>
> Inside the Docker network the `php` container always connects on the standard
> port `5432`. The `15432` mapping is **host-side only** and has no effect on
> the application.

### Production credentials

**Never use the development defaults in production.**
Set the following in `api/.env.prod.local` on the server (see [secrets.md](secrets.md)):

```dotenv
# api/.env.prod.local — on the server only, never committed to git
POSTGRES_USER=erpify_prod
POSTGRES_PASSWORD=<strong-random-password>
DATABASE_APP_PASSWORD=<another>
DATABASE_SWEEP_PASSWORD=<another>
POSTGRES_DB=erpify_prod
# serverVersion= for Doctrine only; the image tag is pinned in compose.yaml — keep the two in step
POSTGRES_VERSION=19
```

`compose.yaml` will automatically assemble `DATABASE_URL` inside the `php`
container from these values:

```text
postgresql://erpify_app:<DATABASE_APP_PASSWORD>@database:5432/erpify_prod?serverVersion=19&charset=utf8
```

Generate a safe password (alphanumeric only — avoids URL-encoding issues):

```console
openssl rand -base64 24 | tr -d '+/='
```

> [!CAUTION]
> Do not use special characters (`@`, `#`, `/`, `?`) in any of the three passwords.
> They would break URL parsing in `DATABASE_URL`.

> [!IMPORTANT]
> Do **not** publish port `15432` (or any database port) in production.
> The `ports:` block for `database` lives in `compose.dev.yaml` only — the
> base `compose.yaml` and `compose.prod.yaml` deliberately publish nothing,
> so PostgreSQL is reachable only from within the Docker internal network
> when the prod overlay is in use. Do not add a `ports:` entry to
> `compose.prod.yaml`.

---

## Data Persistence

All PostgreSQL data is stored in the `database_data` Docker named volume.
Confirm it exists before and after every deployment:

```console
docker volume ls | grep database_data
```

> [!WARNING]
>
> Running `docker compose down --volumes` or `make docker.down.clean-volumes` **permanently
> destroys** the `database_data` volume and all data in it.
> Never run these commands on a production server.

### Changing the PostgreSQL major

A data directory written by one major does not start under the next: the new container refuses the
`database_data` volume. The image pin and the `serverVersion` defaults (`compose.yaml`,
`compose.prod.yaml`, `api/.env`, `doctrine.yaml`) move together; the data does not. The move is a logical
dump and restore, in this order:

1. **Close writes first.** `backup-prod.sh` dumps a live database from an MVCC snapshot, so a write
   accepted after it is lost. Stop public traffic and drain the writers and workers of the old stack, keep
   its `database` service running, then take the final backup.
2. **Prepare the target before confirming anything.** `restore-prod.sh` runs
   `pg_restore --clean --if-exists` in one transaction against the `database` service of the Compose
   project it selects, so pointing it at the old project overwrites the old database. Bring the new
   image up on a **new** volume with an empty database, check which project and volume the script will
   address, and keep the document storage volume: its files are in neither artifact of the backup. The
   image store is replaced from `images-<stamp>.tar`. The
   script ends with `compose start`, so `php`, `messenger_worker` and `scheduler_worker` must already be
   created and stopped in the target. A second project on the same host also has to resolve the fixed
   production subnet and be given the document storage volume, which Compose names per project.
3. Restore. The script verifies the archive, replays the erasure ledger and restarts the writers itself;
   validate the application before reopening traffic, because that restart is not a validation.
4. **Run `ANALYZE` and re-check the plans.** A dump carries no optimizer statistics, and the
   `ORDER BY id LIMIT … FOR UPDATE` deletes of `audit_log` and `messenger_messages` are pinned by plan
   gates that read seeded, analysed data only; a first prune on production-sized data is the first look
   at the real plan.
5. Nothing needs reindexing after this path: the dump carries the definitions of the `pg_trgm` indexes and
   `pg_restore` builds them with the target cluster's locale. Reindex only after a physical upgrade
   (`pg_upgrade`), where the old index files are reused.
6. Rollback is the old image on the old volume, at the state of the cutover; every write accepted by the
   new cluster afterwards is lost unless reconciled by hand, and a document erased there would have its key
   back: replay the erasure ledger with the writers stopped before reopening. Loading a dump from the newer
   major into the older one is not supported by PostgreSQL; it loaded here (19.0 into 18.7, this schema)
   and that proves nothing for another one.

Rehearsed on 2026-12-13 for 18.7 → 19.0 with the repository's migrations, 200 bank rows and 300 audit rows:
`pg_dump -Fc` on 18, then the exact `pg_restore` of `restore-prod.sh` into 19 — onto an empty and onto an
already populated database — gave identical row counts and the trigram index `audit_log` had then was still
chosen by the planner. Not rehearsed: production-sized data, `pg_upgrade`, and the scripts themselves.

First releases of a major (`.0`) are where planner and extension defects surface: rehearse the whole
sequence on a copy of production data before the real cutover.

---

## Backups

Set up automated backups **before** going live. A minimal approach using
`pg_dump` inside the running container:

```console
docker compose -f compose.yaml -f compose.prod.yaml exec database \
  pg_dump \
    --username="${POSTGRES_USER}" \
    --format=custom \
    "${POSTGRES_DB}" > backup-$(date +%Y%m%dT%H%M%S).pgdump
```

**Recommended setup:**

- Schedule with `cron` (e.g. daily at 03:00).
- Ship the file to off-site storage (S3, GCS, Backblaze B2, etc.).
- Test restores regularly — a backup you have never restored is not a backup.

Restore from a `.pgdump` file:

```console
docker compose -f compose.yaml -f compose.prod.yaml exec -T database \
  pg_restore \
    --username="${POSTGRES_USER}" \
    --dbname="${POSTGRES_DB}" \
    --clean --if-exists \
    --no-owner --no-privileges \
    < backup-<timestamp>.pgdump
```

Over a database that has a view the dump does not know, drop the view first (`DROP VIEW public.<name>;`): PostgreSQL
refuses to drop a table a view reads. `make restore.prod` does it by itself, in the transaction of the restore.

---

## Never Expose the Database Port

The `database` service in `compose.yaml` does **not** publish any port to the
host — PostgreSQL is only reachable from within the Docker internal network
by the `php` container. Keep it this way.

If you need direct one-off access (e.g. to inspect data), use:

```console
docker compose -f compose.yaml -f compose.prod.yaml \
  exec database psql --username="${POSTGRES_USER}" "${POSTGRES_DB}"
```

Never add a `ports:` block under `database` in production.

---

## Migrations

Migration files live under `migrations/<year>/` and follow the naming
convention `Version<timestamp>.php`. They are included in the production image
at build time.

### Automatic migrations on startup

`frankenphp/docker-entrypoint.sh` runs the following on every container start
of the `php` service, as the owner of the database, with the roles provisioned before and after:

```bash
bin/as-database-owner php bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing
```

The `--all-or-nothing` flag wraps all pending migrations in a single
transaction: if any migration fails, the whole set is rolled back and the
container exits with an error — preventing a half-migrated schema.

### Manual migrations (staged deploy)

If you prefer to run migrations manually before bringing the new container up:

```console
# 1. Run migrations against the live database
docker compose -f compose.yaml -f compose.prod.yaml \
  exec php bin/as-database-owner php bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing

# 2. Then restart the app
docker compose -f compose.yaml -f compose.prod.yaml up --wait --detach
```

> [!IMPORTANT]
>
> Always back up the database before deploying a version that includes schema
> changes. See [Backups](#backups) above.

### Adding a new migration

Migrations are generated in development and committed to git. The workflow is:

```console
# In the dev container
bin/as-database-owner php bin/console doctrine:migrations:diff   # generates migrations/<year>/Version*.php
```

Review the generated SQL, commit it, and the next production deploy will pick
it up automatically.

---

## Fixtures

`DoctrineFixturesBundle` is registered only for the `dev` and `test`
environments in `config/bundles.php`:

```php
Doctrine\Bundle\FixturesBundle\DoctrineFixturesBundle::class => ['dev' => true, 'test' => true],
```

This means `doctrine:fixtures:load` is **not available** in `prod` — the
command simply does not exist. Do not change this registration to `all`.

> [!CAUTION]
>
> Never run `doctrine:fixtures:load` against the production database under any
> circumstances. Fixtures are seeding tools for development and testing only;
> loading them in production will wipe or pollute real data.
>
> Never run `hautelook:fixtures:load` against the production database under any
> circumstances. Fixtures are seeding tools for development and testing only;
> loading them in production will wipe or pollute real data.
