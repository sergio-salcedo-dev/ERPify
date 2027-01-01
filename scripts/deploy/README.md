# Deployment Scripts

This directory holds the scripts for the prod / staging profile:

| Script            | Run via                        | Purpose                                                                                                                              |
|-------------------|--------------------------------|--------------------------------------------------------------------------------------------------------------------------------------|
| `deploy-local.sh` | `make deploy.local`            | **First stand-up** on a host: preflight → `docker.up` → migrate → smoke → internal-CA export + trust guidance.                       |
| —                 | `make deploy.local.down`       | **Stop** the stack `deploy.local` stood up; volumes kept.                                                                            |
| `trust-local.sh`  | `sudo make deploy.local.trust` | **Privileged client-trust** steps (`/etc/hosts`, system CA store, Chromium NSS). Splits the root-requiring work out of the stand-up. |
| `deploy.sh`       | `./scripts/deploy/deploy.sh`   | **Post-deploy operations on an already-running stack**: workers stopped, migrations, cache warmup, workers started, health checks (+ a `--ci` mode). |
| `backup-prod.sh`  | `make backup.prod`             | **Backup**: a timestamped `pg_dump -Fc` of Postgres and `images-<stamp>.tar`, the bytes of the images it names (`lib/images.sh`), each verified by full read-back. Sealed documents are not included.                            |
| `restore-prod.sh` | `STAMP=<s> make restore.prod`  | **Restore** (inverse of the backup) — verifies the dump and the image archive (full read-back), empties and reloads the database in one transaction, whatever schema it has, replaces the image store, replays the erasure ledger, restarts writers on any failure, and lists who the restore lets back in, in every organization; while somebody is, the application stays closed. **Destructive**; any non-local target needs `ALLOW_PROD_RESTORE=1` + a typed confirmation.  |
| `open-prod.sh`    | `make restore.open`            | **Opens** an application that a restore left closed, once whoever is back was dealt with (`docs/vps-deployment.md` § After a restore): the whole stack, `pwa` too. `--check` is what `docker.up` and `deploy.sh` ask first. |

`deploy.sh` does **not** bring the stack up — run `make deploy.local` for the
initial stand-up, then use `deploy.sh` for subsequent redeploys. Every script
here resolves the compose project and overlays from the env file (`lib/prod-env.sh`):
`tls internal` → `erpify-prodlocal`, public ACME → the checkout's own project (`erpify` in a primary checkout); an exported
`COMPOSE_PROJECT_NAME` wins. The full
runbook (secret setup, TLS trust, VPS promotion) is in
`docs/erpify-local-test-deployment.md`. The rest of this file documents
`deploy.sh`.

## Quick Commands

**Simple Deployment** (workers stopped → migrations → cache → workers started)

```bash
./scripts/deploy/deploy.sh --simple
```

**Advanced** (with health checks)

```bash
./scripts/deploy/deploy.sh --advanced
```

**Options:**

- `--dry-run` — Test without making changes
- `--check-only` — Validate environment only
- `--skip-migrations` — Skip DB migrations
- `--ci` — CI/CD mode (structured output)

## Deployment Steps

1. **Database Migrations** — Updates schema with `--all-or-nothing`
2. **Cache Warmup** — Compiles Symfony cache (routes, services)
3. **Worker Reload** — Signals workers to restart gracefully

## Production Workflow

Assumes the stack is already up (`make deploy.local` on first stand-up).

```bash
# 1. Validate environment
./scripts/deploy/deploy.sh --check-only

# 2. Test deployment
./scripts/deploy/deploy.sh --dry-run

# 3. Deploy
./scripts/deploy/deploy.sh --advanced

# 4. Verify
make ENV=prod docker.logs   # follows every service from now; for history: docker compose -p <project> … logs php messenger_worker
# HTTP access lines are not in either: Caddy writes them to its own file (rolled daily once it has logged
# a line since its last start, kept 14 days)
docker compose -p <project> … exec php tail -F /var/log/caddy/access.log
```

## Manual Commands

If scripts fail, run directly from repository root:

```bash
make docker.workers.stop       # No worker runs while the schema changes
make db.migrate                # Run migrations
make sf.cache.warmup           # Warm cache
make docker.workers.start      # Start them again
```

## Environment Variables

```bash
DEPLOY_ENV=prod              # ENV passed to every `make` call (default: prod). Use staging/dev to switch overlay.
SERVER_NAME=erpify.local     # Host used to derive the default health URL (default: erpify.local)
HEALTH_URL=https://app.example.com/api/v1/health  # Override the health endpoint outright
```

> `DEPLOY_ENV=prod`/`staging` makes the script run `make prod.env.check` first and
> load secrets via `--env-file` (see `make/config.mk`); a missing/incomplete
> `.env.prod.local` aborts before the stack is touched.

## Troubleshooting

| Issue                     | Solution                                              |
|---------------------------|-------------------------------------------------------|
| **"Makefile not found"**  | Run from repo root: `cd /path/to/ERPify`              |
| **Migrations fail**       | Check status: `make db.status` then `make db.migrate` |
| **Health check fails**    | Wait for containers: `sleep 5 && make ENV=prod docker.ps` |
| **The migration step failed** | The workers stay stopped on purpose. Repair the migration or run its `down()`, then `make ENV=prod docker.workers.start` |
| **Workers not reloading** | `make ENV=prod docker.workers.stop docker.workers.start` |

## CI/CD Integration

Use `--ci` flag for GitHub Actions, GitLab CI, Jenkins:

```bash
./scripts/deploy/deploy.sh --ci
```

**GitHub Actions:**

```yaml
- name: Deploy
  env:
    DEPLOY_ENV: prod
  run: |
    cd ${{ github.workspace }}
    ./scripts/deploy/deploy.sh --ci
```

**GitLab CI:**

```yaml
deploy:
  stage: deploy
  script:
    - DEPLOY_ENV=prod ./scripts/deploy/deploy.sh --ci
  only:
    - main
```

## Notes

- Always test with `--dry-run` before production
- Run from repository root or use full path
- Check logs: `make ENV=prod docker.logs` (new lines only) or `docker compose -p <project> … logs php` for history
- HTTP access history is not in `docker compose logs`: read `/var/log/caddy/access.log` inside `php`
  (`docker compose -p <project> … exec php tail -n 200 /var/log/caddy/access.log`); earlier days are the
  rolled files beside it in `/var/log/caddy/`, deleted after 14 days and in no backup
- Monitor workers post-deploy for issues
