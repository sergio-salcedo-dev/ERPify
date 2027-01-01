# VPS deployment & remote operations

Central reference for running ERPify on a public VPS: promoting the prod profile
to a real domain, accessing the database from your workstation (CLI or a GUI
client) without weakening the production hardening, and the backup/restore
runbook for the stack's stateful volumes.

For the **local** `erpify.local` rehearsal (internal TLS, pre-prod on a laptop),
see [`erpify-local-test-deployment.md`](./erpify-local-test-deployment.md). The
prod overlay is byte-identical between the two — only `.env.prod.local` and host
setup differ.

---

## Promote to a public VPS

On a VPS with a real domain:

1. **Host prep.** Install Docker + Compose v2, check out the repo. Open the
   firewall for **inbound 80/443 only** (e.g. `ufw allow 80,443/tcp`). Postgres
   has no published port (backend-internal), so nothing else is exposed. SSH
   (22) stays restricted to your management access — never open 5432.
2. **DNS.** Point an `A`/`AAAA` record for your domain at the box — no
   `/etc/hosts` entry needed.
3. **Secrets / origins** in `.env.prod.local` (freshly generated, never reused
   from the LAN box):
   - `SERVER_NAME=your.domain`
   - `NEXT_PUBLIC_API_BASE_URL=https://your.domain`
   - **Clear** `CADDY_SERVER_EXTRA_DIRECTIVES=` (empty) so Caddy switches from
     `tls internal` to automatic **ACME** — a publicly-trusted cert, so clients
     import **no** CA.
   - For real outbound mail, set a real `MAILER_DSN=` (the default `null://null`
     silently discards mail). `MAILER_SECURITY_FROM` (a monitored, replyable
     mailbox) is **required**: `compose.prod.yaml` aborts without it.
   - Leave `SYMFONY_TRUSTED_PROXIES` unset: FrankenPHP is the edge, so Symfony
     trusts no hop. Set it only to the address of a load balancer you put in front.
   - **Sentry is required in prod:** set `SENTRY_DSN=` (from the Sentry MCP) and
     `SENTRY_TRACES_SAMPLE_RATE=0.2` — `make prod.env.check` and the compose `:?`
     guards abort the deploy without them. Events are tagged environment `prod`
     (= `APP_ENV`). Wired in `compose.prod.yaml`
     (see [`deployment-guide.md`](deployment-guide.md)).
   - Optionally tune the `*_CPU_LIMIT` / `*_MEM_LIMIT` knobs to the VPS size — but the prod defaults set a
     floor: **`php` alone asks for 4.0 CPUs and 2g** (`PHP_CPU_LIMIT`, `PHP_MEM_LIMIT`), and 900m of those 2g are
     the evidence-upload spool tmpfs, which `memswap_limit` keeps unswappable. Docker refuses to start a container
     asking for more CPUs than the host has (measured: *range of CPUs is from 0.01 to N.00, as there are only N
     CPUs available*), so the box needs **at least 4 vCPU and 4 GB** — and the memory limits (4.25 GiB together without the scanner) are ceilings, so even that minimum overcommits them. The Documents malware scanner adds a 2g ceiling (6.25 GiB together) and raises the box to **6–8 GB**; the page renderer adds a 1g ceiling it reaches only while rendering (7.25 GiB together) (see *Resource limits* below). Lowering `PHP_CPU_LIMIT`/`PHP_MEM_LIMIT`
     below that means resizing the FrankenPHP pool and the spool tmpfs with it — the sizing and its measurements
     are in [`deployment-guide.md`](deployment-guide.md) (evidence upload capacity) and
     `PRODUCTION_SECURITY_CHECKLIST.md` §7.
4. **Deploy:** `ENV=prod make docker.build`, then `make deploy.local` (or
   `ENV=prod make docker.up.wait && ENV=prod make db.migrate`). The first builds the
   images from scratch (`--pull --no-cache`), which is what the weekly image scan checks;
   the second reuses those layers and stops both workers before the new
   `php` starts, because `php` migrates as it starts and no old worker may run
   over the new schema. Without it the host ships whatever package versions its
   layer cache holds, and a green scan says nothing about them. No compose edits
   — the overlay is identical. ACME needs ports 80/443 reachable from the
   internet to issue the cert on first boot. **The new image is up before the
   migration runs**, so between the two commands the new code meets the old
   schema and a migration that stops writing a still-`NOT NULL` column fails
   every `INSERT` until the migration lands — and rolling the image back later
   needs `down()` run by hand first, which no `make` target does. Both windows
   and the commands that close them:
   [`deployment-guide.md`](deployment-guide.md) § Deploy process / § Rollback.
5. **Verify:** `https://your.domain/api/v1/health` returns `200` with a valid
   public cert; `docker compose … ps` shows every service healthy.

### Promotion risks — review before and on VPS day

The laptop rehearsal cannot exercise these, because each one depends on the VPS itself: its hardware, its
provider, its public reachability, or a value only a public file carries. Each is a reason a promotion that
was green on `erpify.local` fails on the box. Tracked in #1148; tick each one there when it is settled.

| Risk | Why it bites | Check |
|---|---|---|
| **CI does not build the prod images for every commit** | `image-scan.yml` builds them weekly and on pull requests touching their Dockerfiles, locks or build config, not on one that changes only source, and outside `CI Status`. A `composer install --no-dev` or `next build` failure from a source change can therefore surface at the first image build on a host. | Build it on the laptop with `make deploy.local` from the exact commit you will deploy, before touching the VPS. |
| **CPU architecture** | `api/Dockerfile` pins `dunglas/frankenphp` by digest. An arm64 VPS can only use it if that digest is a multi-arch index or an arm64 manifest. | `docker buildx imagetools inspect dunglas/frankenphp@<digest>` lists the VPS platform. |
| **Build memory** | `next build` and `composer install` run inside the image build, outside the runtime `*_MEM_LIMIT` knobs. A 1–2 GB VPS can OOM-kill the build. Peak build memory has not been measured here. | Measure the peak on the laptop. Then build on the VPS only if it has headroom; otherwise build elsewhere and ship the image, or size the box for it. |
| **`tls internal` → ACME** | Clearing `CADDY_SERVER_EXTRA_DIRECTIVES` changes the certificate source **and** the compose project (`erpify-prodlocal` → the checkout's own). ACME needs inbound 80/443 on first boot. Losing the `caddy_data` volume forces re-issuance, which Let's Encrypt rate-limits. | DNS resolves before the first `up`. 80/443 are reachable from outside. `caddy_data` is never removed. Never promote the laptop in place. |
| **`SENTRY_ENVIRONMENT`** | The rehearsal **requires** `SENTRY_ENVIRONMENT=rehearsal`, and `make prod.env.check` **refuses** a public file that sets it. A file copied from the laptop fails the check. | Start from `.env.prod.example`, not from the laptop's file. Every secret is freshly generated. `AUDIT_KEK` and the env file are backed up under *Disaster-recovery readiness*. |
| **Outbound SMTP** | Many VPS providers block outbound 25, and some block 587. The relay then times out within `MAILER_SMTP_TIMEOUT` (default 3 s per socket operation). Password resets and lockout notices fail while everything else stays green. | From the VPS, `nc -vz <relay> <port>` succeeds before the deploy. After the deploy, send one forgot-password mail end to end. |
| **Mercure on a real domain** | `SERVER_NAME` expands to `<domain>, php:80`, so Caddy runs two servers sharing one named hub. Subscribers authorise through the `mercureAuthorization` cookie on the public origin. `tls internal` and ACME differ in the certificate but not in that wiring, which is why the rehearsal is a good predictor yet not a proof. The hub also runs in compatibility mode (`PRODUCTION_SECURITY_CHECKLIST.md` §7). | Open two tabs on Banks, edit in one, and watch the other update. A publish without a token gets `401`. |
| **Resource limits** | The `*_MEM_LIMIT` defaults in `compose.prod.yaml` add up to 7.25 GiB: php 2g (900m of it the unswappable upload-spool tmpfs), pwa 512m, database 1g, worker 512m per replica, scheduler 256m, and the Documents malware scanner (`scanner`, ClamAV `clamd`) a literal 2g that holds about 1 GiB of signatures at idle and 1.45 GiB with three 100 MiB scans at once, and the Documents page renderer (`renderer`) a literal 1g it reaches only while a page is being rendered — so the box is sized to **at least 6–8 GB** (decided 2026-11-11), not the 4 GB the rest of the stack needed. The scanner also needs outbound access to the ClamAV mirror (`database.clamav.net`, HTTPS) to refresh signatures, and a signature reload pauses scanning while it runs (`ConcurrentDatabaseReload no`, chosen over doubling memory), so documents wait `Received` for those seconds; `php` alone asks for 4.0 CPUs, and Docker refuses a container asking for more CPUs than the host has. The box therefore needs at least 4 vCPU and, with the scanner, 6–8 GB. Memory limits are ceilings, not reservations: a 6 GB box already overcommits their 7.25 GiB sum (the scanner peaks near 1.45 GiB of its 2g in practice, and the renderer uses its 1g only while a page is being rendered), and a smaller box overcommits further and OOM-kills under load. | Confirm the VPS has ≥4 vCPU and ≥6 GB (8 GB recommended). Measure real usage with `docker stats` during an e2e run on the laptop; lowering `PHP_CPU_LIMIT`/`PHP_MEM_LIMIT` needs the pool and the spool resized with it ([`deployment-guide.md`](deployment-guide.md), `PRODUCTION_SECURITY_CHECKLIST.md` §7). |
| **Reboot and restart** | Nothing gates that the stack survives a host reboot. The scheduler's checkpoint lives in Postgres (`cache.scheduler_checkpoint`), so a recreated container must keep its daily ticks rather than re-anchor them. | Reboot the VPS once before go-live. Then confirm every service is healthy and `scheduler_worker` logs its next tick on schedule. |
| **Container log rotation** | Rotation is declared per service as literals (`make php.lint.log-retention`), but it binds only if the daemon honours the `json-file` options. | `docker inspect <container> --format '{{.HostConfig.LogConfig}}'` shows `max-size`/`max-file` on the VPS. |

The migration-before-image window (step 4), the network exposure rules (step 1) and the backup, offsite and
restore gates (*Backups* below) are already stated where they apply, and are not repeated here.

---

## Database access from your workstation

Under the prod overlay Postgres sits on the `internal: true` `backend` network
with **no published port** — unreachable from the host and the internet by
design. **Never publish 5432 to the internet** to work around this. Reach it
over SSH instead.

The `database` service has a **stable internal IP** (`DB_BACKEND_IP`, default
`10.89.0.10`, on `DB_BACKEND_SUBNET`, default `10.89.0.0/24`; both set in
`compose.prod.yaml`, overridable in `.env.prod.local`). That fixed address is
what the SSH-tunnel options below target — it survives restarts, so a saved GUI
data source keeps working.

### Option A — CLI over SSH (quick monitoring)

```bash
ssh user@your.domain
make ENV=prod db.shell   # interactive psql via `docker exec` — no port, no tunnel
```

Best for ad-hoc inspection and monitoring. Fully SSH-gated; nothing to open or
tear down.

### Option B — GUI client, built-in SSH tunnel → container IP (recommended)

No sidecar on the VPS. The client SSHes in and connects to the pinned container
IP from the VPS's perspective:

- **PhpStorm / DataGrip:** *Data Source → SSH/SSL → Use SSH tunnel* → VPS host,
  user, key. **General tab:** Host = `10.89.0.10`, Port = `5432`.
- **DBeaver:** *Connection settings → Network → SSH* → VPS host, user, key.
  Main tab: Host = `10.89.0.10`, Port = `5432`.
- Database / user / password come from `.env.prod.local`
  (`POSTGRES_DB` / `POSTGRES_USER` / `POSTGRES_PASSWORD`). That user is the owner of the database and sees every
  organization. To look as the application does, connect as `erpify_app` with `DATABASE_APP_PASSWORD` and set
  `app.organization_id`; without it `bank` is empty.

Works because the Docker host can route to the container on the internal network
(`internal: true` blocks external egress and host-port publishing, not the host
reaching a container on its own bridge). See the firewall caveat below.

### Option C — `~/.ssh/config` LocalForward (one config, no GUI tunnel tab)

Put the forward in your SSH config so a plain `ssh` opens it, and point the GUI
at plain `localhost` with **no** SSH settings:

```sshconfig
# ~/.ssh/config
Host erpify-vps
    HostName your.domain
    User youruser
    IdentityFile ~/.ssh/id_ed25519
    LocalForward 15432 10.89.0.10:5432   # endpoint resolved on the VPS → DB container
```

```bash
ssh -fN erpify-vps                       # open the forward in the background
# GUI / psql → 127.0.0.1:15432, no tunnel config
```

The `LocalForward` target resolves on the VPS, so it lands on the pinned
container IP. PhpStorm can also reuse this entry via *SSH tunnel → Authentication
type: OpenSSH config and authentication agent*.

### Option D — socat sidecar fallback (when forwarding is blocked)

If the VPS firewall drops host→container forwarding (see caveat), publish a
**loopback-only** port with the bundled sidecar, then SSH-forward it:

```bash
# on the VPS
make ENV=prod db.tunnel   # socat sidecar → binds 127.0.0.1:15432 (loopback only)
# from your laptop
ssh -N -L 15432:127.0.0.1:15432 user@your.domain
# GUI / psql → 127.0.0.1:15432
# when done, on the VPS:
make ENV=prod db.tunnel.stop
```

`db.tunnel` bridges `frontend` (to publish) and `backend` (to reach the db); it
binds `127.0.0.1` only and is never exposed to the internet. Run it only while
you need it — never as a standing service.

### Which option to use

| Option | Setup on VPS | GUI config | Best for |
|--------|--------------|------------|----------|
| A — `db.shell` over SSH | none | n/a (CLI) | Quick checks, monitoring |
| B — GUI SSH tunnel → IP | none | SSH tab + Host=`10.89.0.10` | Day-to-day GUI work |
| C — `~/.ssh/config` forward | none | plain `127.0.0.1:15432` | One config for shell + GUI |
| D — socat sidecar | `make ENV=prod db.tunnel` | plain `127.0.0.1:15432` | Firewall blocks B/C |

### Firewall caveat (test before relying on B/C)

Options B and C depend on Docker's default `FORWARD` accept rule, which is
standard but can be broken by a strict host firewall (custom `iptables` /
`nftables`, or `ufw` configured to drop forwarded traffic). Test on the VPS:

```bash
nc -vz 10.89.0.10 5432        # succeeds → B/C work; refused/timeout → use D
```

### Subnet collision

If `10.89.0.0/24` clashes with an existing network on the VPS (some providers
use `10.x` for private networking), override both knobs in `.env.prod.local`:

```dotenv
DB_BACKEND_SUBNET=10.123.45.0/24
DB_BACKEND_IP=10.123.45.10
```

Recreate the stack so the database picks up the new address
(`ENV=prod make docker.up`), then update the host/IP in your GUI / ssh config.

---

## Backups

`database_data` (PostgreSQL) holds the **rows** of application state and `image_storage` the bytes of the
stored images; a recovery point is the **pair** of artifacts one run produces under one stamp. The archive holds
the bank logos and the user avatars. It leaves out the page previews of documents, which share the volume in
plaintext: an archived page would stay legible after its document's key was destroyed, and the application renders
it again on its next view ([decision](./adr/images-vs-documents-conservation-contract.md), D10).
`make php.lint.volume-backup` fails when a production volume has neither a backup nor a declared reason.
The `document_storage` volume (`DOCUMENTS_STORAGE_PATH`, `staging/` and `final/`) is the evidence
scope: nothing writes to it while production keeps `documents.ingest_enabled` closed, and its encrypted offsite backup and restore drill are
owned there (`PRODUCTION_SECURITY_CHECKLIST.md` §7). `caddy_data` holds Caddy's ACME account key and issued
certificates, and `caddy_config` its autosave. Losing them costs a certificate
re-issue on the next boot, not data — but on a real domain that re-issue counts
against the Let's Encrypt duplicate-certificate rate limit, so snapshot
`caddy_data` too before rebuilding a host. `pg_dump` covers one database, not cluster roles: the owner is
recreated from `POSTGRES_USER` by Compose, and `erpify_app` and `erpify_sweep` by the `php` entrypoint from their passwords
in `.env.prod.local` ([`deployment-guide.md`](./deployment-guide.md) § Database roles). A drill confirms it rather than assumes.

### Taking a backup — `make backup.prod`

`scripts/deploy/backup-prod.sh` produces two artifacts under one stamp in
`BACKUP_DIR` (default `/var/backups/erpify`):

- `db-<stamp>.dump` — `pg_dump -Fc` exec'd inside the running `database`
  container (MVCC-consistent, no downtime, no published port needed), then
  proven restorable by a full `pg_restore` read-back before the run reports
  success.
- `images-<stamp>.tar` — the bytes of every image **that dump** has a row for, read through a one-off container
  of the `php` image. Every member is read back from the finished archive and compared with the digest its row
  holds. Uncompressed: images already are.

**The dump comes first and decides what is archived.** The two are not atomic, so each direction of drift has an
answer. An image *uploaded* between them is in neither. One *deleted* between them is a row of the dump with no
bytes: the run checks that the live row is gone too and writes its name in a list inside the archive (`.deleted`),
so restoring that stamp expects the gap and needs no override. The opposite order could archive bytes no restored row names,
which no erasure could ever find.

**A problem with the images fails the run, last.** When a *live* image has no intact bytes
(`backup_images_lost=<n>` with n > 0), or no archive can be made at all, the run still prunes, still hands the hook
what there is (`BACKUP_IMAGES_FILE` is empty when there is no archive), and then exits non-zero: the heartbeat stops,
every night, until it is settled. **The deadline is `RETENTION_DAYS`:** retention goes on, so the last whole archive
on this host expires 14 days after it was made. Settle it with *A lost image*, below.

**A dump older than the `image` table's `origin_id` and `byte_size` columns is refused** by the restore, because
nothing in it tells a page preview from a logo. Restore it with the checkout of the release that took it, which has
its own `restore.prod`, and deploy forward from there.

The run emits the dump's exact byte count twice: once as a plain `backup_bytes=<n>` line for grepping (the
decorated status lines carry ANSI colour unconditionally, and a cron log is a file, not a terminal), and once
on the success line. It is taken **before** retention runs, so a suspicious artifact can be judged before
anything has been deleted on its strength. That number is the signal worth watching over time: the read-back
proves the archive is *readable*, never that it holds what you expect — an empty schema dumps perfectly
cleanly — so a run whose size falls off a cliff against yesterday's is the cheapest thing you can alert on.

#### A lost image

The run prints a count and no identifier, because an avatar's is personal data and cron keeps the output. Ask for the
names on your own terminal, never in the cron job; each line is `lost: <key>`, and the last part of a key is the image's id:

```bash
dc() { docker compose -p erpify --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml "$@"; }
BACKUP_SHOW_LOST=1 make backup.prod
KEY=<aa>/<bb>/<id>; ID="${KEY##*/}"

# whose it is
echo "SELECT 'bank ' || id FROM bank WHERE logo_image_id = '$ID'
      UNION ALL SELECT 'user ' || id FROM identity_user WHERE avatar_image_id = '$ID'" \
  | dc exec -T database sh -c 'psql -At -U "$POSTGRES_USER" -d "$POSTGRES_DB"'

# which archives here have it (older ones: pull them back from the offsite copy)
for a in /var/backups/erpify/images-*.tar; do tar -tf "$a" "$KEY" >/dev/null 2>&1 && echo "$a"; done
```

**An archive has it:** put the bytes back, as the user the application runs as.

```bash
tar -xOf /var/backups/erpify/images-<stamp>.tar "$KEY" | dc run --rm --no-deps -T --entrypoint sh php -euc \
  'f="$STORAGE_LOCAL_PATH/images/$1"; mkdir -p "${f%/*}"; cat > "$f"' sh "$KEY"
```

**No archive has it:** delete what is left of the file, then the row, in that order. The logo or avatar reads as
absent until it is uploaded again.

```bash
dc run --rm --no-deps -T --entrypoint sh php -euc 'rm -f -- "$STORAGE_LOCAL_PATH/images/$1"' sh "$KEY" </dev/null
echo "DELETE FROM image WHERE id = '$ID'" | dc exec -T database sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB"'
```

Then run `make backup.prod` again: `backup_images_lost=0` closes it.

The run also warns when it finds `objects-*.tar.gz` in `BACKUP_DIR`: nothing produces or expires those any
more, and they carry the same personal data as the dump. See *Orphan object archives* below.

Knobs (env vars): `BACKUP_DIR`, `RETENTION_DAYS` (default 14, local pruning),
`BACKUP_MIN_FREE_MB` (default 500, abort if the target FS is below it),
`COMPOSE_PROJECT_NAME` (default: from the env file's TLS profile — the checkout's
own project on a public host, `erpify` from a primary checkout; `erpify-prodlocal`
for the `tls internal` rehearsal;
`make ENV=prod docker.info` prints it), `BACKUP_SYNC_CMD` (offsite hook, below).

### Schedule it (cron)

```cron
PATH=/usr/local/bin:/usr/bin:/bin
15 3 * * * cd /opt/erpify && set -a && . /etc/erpify/backup.env && set +a && BACKUP_SYNC_CMD='restic backup "$BACKUP_DB_FILE" "$BACKUP_IMAGES_FILE" --tag erpify' make backup.prod >> /var/log/erpify-backup.log 2>&1 && curl -fsS -m 10 --retry 3 "$HC_PING_URL" >/dev/null || logger -t erpify-backup "FAILED (backup, upload or ping)"
```

`/etc/erpify/backup.env` is `chmod 600` and holds `RESTIC_REPOSITORY`, `RESTIC_PASSWORD_FILE`, the backend's
credentials and `HC_PING_URL`. The ping URL is a capability secret — anyone holding it can send a green
ping — so it lives there and never in the crontab or a process listing. The script
hands the hook the pair it has just written, as `BACKUP_DB_FILE` and `BACKUP_IMAGES_FILE`, and **the hook must copy
both**: a dump without its images is refused by the restore. **Upgrading a crontab from before the image archive:**
its hook names `BACKUP_DB_FILE` alone, exits 0 and pings green while the images stay on this host. Replace it with the
line above. The run warns in the log when `BACKUP_SYNC_CMD` does not name `BACKUP_IMAGES_FILE`; that a hook really
copies both is proven by a restore from the offsite copy (gate 2 of *Disaster-recovery readiness*), not by the drill,
which starts from local files. A snapshot of the whole `BACKUP_DIR` would carry up to fourteen pairs and stretch the retention
below by that much.

cron runs with a stripped `PATH` — set it explicitly (or use absolute paths) so
`make`/`docker`/`restic` resolve, otherwise the job dies with
`make: command not found` and only the `|| logger` fires with no detail. The log
captures `ls -lh` output and tool errors (which may include remote names), so
create it `umask 077` / `chmod 600 /var/log/erpify-backup.log`.

**The heartbeat is the alert, `logger` is only the local trace.** The ping fires only when the whole
pipeline exited 0 — dump, images, read-back of both, **and** the offsite hook — because `backup-prod.sh` runs under
`set -e` and a failing `BACKUP_SYNC_CMD` fails the run. Configure the check (Healthchecks.io or any
dead-man's switch) to alert when the daily ping is **missing**, with a grace period longer than the
backup-plus-upload time measured in gate 1 and re-checked as the database grows (there is no start ping,
so a run that is merely long looks the same as one that never began). A dead cron, a full disk or a
destroyed VPS leave no log anyone can read, and absence is the only signal they produce. A locally
successful dump with a failed upload is not a disaster-recovery backup and must not ping.

Three limits. **A check that has never been pinged never alerts**: send one ping by hand and confirm the
check reads *up* before relying on it. **The ping proves cron ran and the hook exited 0**, not that the data
is intact, and anyone with the URL can forge it. And the single `logger` message cannot tell a failed backup
from a failed ping; read the log before concluding which. The offsite RPO is 24 hours **only on nights the
ping arrived**: local retention runs before the upload, so a failed upload leaves the local copy fresh and
the offsite one a day older, with the ping as the only signal.

### Offsite copy (required)

A backup on the same disk as the data does not survive the failure modes that
matter (disk loss, VPS compromise, fat-fingered `rm`). Ship `BACKUP_DIR` to an
independent failure domain via `BACKUP_SYNC_CMD`. **Use a snapshot tool (`restic`, or `borg`), not a
mirror.** `rclone sync` propagates a local deletion to the remote on the next run, so one bad `rm` or one
compromised host erases the offsite copy too. A snapshot repository keeps history, **but only a backend that
refuses deletes from the VPS makes that history un-rewritable** (first bullet). **Dumps contain business data
(PII), so the repository is encrypted** — restic does so by default.

`BACKUP_SYNC_CMD` has one contract: **exit 0 means the snapshot was committed to the offsite repository**.
It does not mean the snapshot restores: that is proven by `restic check --read-data-subset=<n>%` from the
admin host and by the drills, never by the nightly exit code. Keep provider details (backend, credentials,
flags) inside the command, so the script never learns what sits behind it.

- **Credentials — to be proven, not assumed.** Retention and verification run from a different host with a
  separate administrative credential; the VPS holds one that cannot delete snapshots. "Cannot delete" is not
  "put-only": `restic backup` reads the repository's config, index and snapshots, and takes and removes
  its own lock files. `rest-server --append-only` is the setup restic documents for this and permits lock
  removal; a bucket with object-lock or an IAM policy without delete can make that lock removal fail and
  leave stale locks, and clearing them (`restic unlock`) needs the admin credential. **Do not add a
  lifecycle rule that expires objects by age**: restic deduplicates, so it would delete packs newer
  snapshots still reference and corrupt the repository, detected only at restore. Gate 2 must show, with the
  VPS's credential and the exact backend, two consecutive successful `restic backup` runs, a successful
  `restic check`, and a refused `restic forget`. `restic init` runs once, from the admin host. If the test
  fails, use `rest-server` or keep the delete-capable credential off the VPS.
- **The repository password is custodied outside the VPS** (password manager or printed copy). A
  password that lives only on the host it protects makes a destroyed VPS an unrecoverable backup. The VPS
  also holds a copy to run the backup, so a compromised VPS can decrypt the repository's whole history:
  append-only protects against deletion, **not against disclosure**.
- **Offsite retention is independent of the 14-day local one**, and it is **provisional**. Run from the admin
  host, away from the 03:15 backup (prune takes an exclusive lock):
  `restic forget --group-by tags --keep-daily 14 --keep-weekly 4 --keep-monthly 3 --prune`.
  `--group-by tags` is required: each snapshot holds files with different paths, and the default grouping
  by host and path would put every dump in its own group, so no snapshot would ever be forgotten. The counts
  are snapshots, not calendar days, so missed nights stretch them. The ceiling is not an operational
  question: an old snapshot holds the `dek_keystore` rows of subjects erased since, and their pictures, so **about
  three months** is also how long a restore can undo an erasure (see *Disaster-recovery readiness*). Do not lengthen
  it without the privacy decision recorded in `PRODUCTION_SECURITY_CHECKLIST.md` §7.
- **Run `restic check` periodically** (monthly, with a read-data subset). Pruning is a separate command from
  backing up; neither verifies the other.
- **To pull a stamp back** (both files travel in one snapshot): find the snapshot whose paths name the stamp with
  `restic snapshots --tag erpify`, then `restic restore <snapshot> --target <dir>` with the repository password.
  restic recreates the absolute path, so the files are under it: `BACKUP_DIR=<dir>/var/backups/erpify` for
  `make restore.prod`.

The backup strategy assumes local storage is the primary retention layer.
Offsite sync failures do not block local retention management — retention prunes
before the sync hook runs, by design.

### Orphan object archives (an operator sweep, not a one-off)

Retention expires `db-*.dump` and `images-*.tar`, an archive always with its dump, and what a restore leaves about who
it let back in (`undone-*.txt`, those named `undone-unlisted-` too, and `.restore-live-state`), and nothing else. A `BACKUP_DIR` may also hold `objects-<stamp>.tar.gz`, from a host that ran the paired backup or from a snapshot-based offsite
(`restic`/`borg`) restoring the whole
directory back. **Those archives carry the same personal data as the dump**, and nothing expires them any
more — so this is a retention obligation you now own by hand, not housekeeping.

**It is not one-off, and the reason is a date this repository does not know.** The producer is the script
running on the VPS, so a host still on a pre-removal checkout keeps writing them, and its deployed retention
keeps expiring them. Sweeping before that deploy is undone by the next cron tick. Sweep **after** the deploy
lands, and then once more after `RETENTION_DAYS + 1` days, when the last archives the old code wrote have
aged past the window.

Look first. Run as the same user cron runs as — `BACKUP_DIR` is `chmod 700`, so a different user gets
permission errors that `find` will not make obvious:

```bash
export BACKUP_DIR="${BACKUP_DIR:?set it to the value your cron line uses}"
ls -lh "$BACKUP_DIR"/objects-*.tar.gz 2>/dev/null || echo '(none)'
```

Then delete, only if the listing is what you expect. `-print` is not decoration: without it "swept nothing"
and "swept twelve" look identical, and every failure mode below reports as success.

```bash
find "$BACKUP_DIR" -maxdepth 1 -name 'objects-????-??-??_??????.tar.gz' -print -delete
```

The name pattern is anchored to the stamp shape on purpose — a bare `objects-*.tar.gz` also matches an
`objects-before-migration.tar.gz` somebody parked there. There is deliberately **no `-mtime`**: the archives
still present are the freshest ones, so an age filter spares exactly what you came to remove. If instead you
are pruning a directory that a snapshot offsite handed back intact, add
`-mtime +"${RETENTION_DAYS:?}"` to keep an archive whose paired dump is still inside the window — and note
`find` discards the fractional part of an age, so **`-mtime +N` needs at least N+1 whole days**.

Two consequences worth knowing before you run it:

- **The offsite copy does not follow.** A mirroring backend (`rclone sync`) propagates the deletion on the
  *next* `make backup.prod`, not when you sweep; a snapshot backend (`restic`/`borg`) does not propagate it at
  all until an explicit `restic forget --prune` / `borg prune`. Until then the archive, and the personal data
  in it, is still offsite.
- **`restore-prod.sh` warns when the stamp you are restoring carries one of these**, and that warning is what
  tells you the recovery point had object data this restore does not unpack. Sweeping removes the file the warning
  tests for, so record the stamps you swept (or leave a marker beside them) if that distinction may still matter.

The sweep does not take the `.backup.lock` that `backup-prod.sh` and `restore-prod.sh` share. It does not need
to: those two contend over `db-*.dump`, `images-*.tar` and the lock file itself, which this touches neither of. Do not extend
the pattern without taking the lock.

### Restore — `make restore.prod`

Restore is destructive: it empties the live database, loads the dump into it and replaces the image store.
`make restore.prod` wraps the procedure with up-front artifact verification
(PGDMP header + a full `pg_restore` read-back of the whole dump, so a corrupt or
truncated backup is caught *before* any live data is touched), a typed
confirmation, an **atomic DB restore** (the database is emptied and loaded in one transaction, and an error leaves it
as it was), and an automatic **writer restart on any failure** so a botched
restore never leaves the app headless — with one deliberate exception, the
**erasure ledger**: after `pg_restore` the script replays the ledger over the
restored database in a one-off container (`documents:erasure:replay-ledger`) and
keeps the writers stopped when that fails (see gate 3).

**A restore that lets somebody back in ends with the application closed.** `php`, `messenger_worker` and
`scheduler_worker` stay stopped, and nobody can enter, when the script lists who is back, when it could not make that
list, and while the list of an earlier restore is still there. It starts them only when the comparison says that nobody
is back, which includes an account secured with `identity:account:secure`, or whose second factor was reset, after the backup. A drill is held to the same rule. Closed, the script exits 0 and prints where the list is, how to run a command
meanwhile, and the command that opens it:

```bash
BACKUP_DIR=<dir> make restore.open      # refuses while an undone-*.txt is there, or the last restore did not finish
```

`restore.open` starts the whole stack, `pwa` too, so it also serves after a `make docker.down`. To work on the list meanwhile, a stack that was
taken down needs its database and nothing else, and nobody can enter with that:
`docker compose -p erpify --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml up --detach --wait database`.

What says that it is closed is `.restore-held`, in `BACKUP_DIR`, with the compose project it holds. Two stacks can share a `BACKUP_DIR`
only while neither is held: the other one starts as always, and is neither opened nor restored until the first is finished. `make docker.up`, `docker.restart`,
`docker.workers.start` and `docker.reset` for the production stack, and `deploy.sh`, refuse while it is there (`deploy.sh --check-only` says it and ends with an error); running
the restore again never opens it over a list nobody dealt with. They look in the `BACKUP_DIR` they are given, so a restore
with another one needs the same one there. **`docker compose up`, `start` or `restart` written by hand opens the
application**, and so does `up` of the `pwa` alone, which starts `php`. A reboot does not: a container that was stopped stays stopped.

**A dump older than the live schema restores.** The live one is dropped whole, not table by table from the dump's
list, so a key or a function that a later release added is not in the way; the one-off php container then migrates the
restored database to the release that is checked out. The limit is the `image` table (*A dump older than…*, above).

**A dump holds every organization, and so does its restore.** Restoring for one customer takes all of them back to the
moment of the dump; there is no restore of one. A dump taken while there was **one** organization, restored over an
installation that has **two**, loses the second one whole: its row, the memberships, sessions and invitations of its people,
its banks and accounts, the rows and the keys of its documents, its trail and its events. So are the accounts of its
people that were created since. Nothing reports it as missing. Three things outlive it:

- **The sealed documents** in `document_storage`, which this script neither restores nor empties. Without the keys nobody can read
  them, and no row leads to them, so no erasure and no sweep of the application deletes them. List them against the restored rows before removing any.
- **The erasure ledger**, which says no organization. The replay finds no row for what the second one had erased, writes the key down as
  destroyed and deletes the object. That is the intended end.
- **The people**, who were told nothing. The organization has to be created again, under a new id.

**What each organization did since is undone in all of them**, and the rows of the trail that recorded it go as well:

- people erased, or removed from an organization, can enter again with the password and the picture they had, and so can suspended ones;
- an account secured because somebody else had its password has that password again, and a second factor reset since is there again;
- an ADMIN role taken away is back;
- a withdrawn invitation works again until it expires, for whoever has the link.

Most of that was done from the screen, which no operator's log records. So **tell the administrators of every organization, not only of the
one that asked, the moment restored to**: they know what they did after it, and the Users page is where they repeat a
suspension or a change of role.

**The script lists what differs.** With the writers stopped, and before it empties anything, it reads from the live
database who may enter: accounts, memberships with their state and roles, invitations and organizations, by id and with no name or address of a
person. When the restored database is migrated it reads the same again, and prints the difference. The list has
facts and no command, because two databases say what differs and never why. The exception is an account secured, or whose factor was reset, after the
backup: the trail says what was done, so the command goes with it. What to do about it is *After a restore*, below.

- The list is `undone-<stamp>.txt` in `BACKUP_DIR`, mode 0600, one dated block per restore of that stamp. It holds ids of people who were
  erased. **Whoever restores deletes it when nothing in it is owed**; the nightly backup deletes it after `RETENTION_DAYS`, as it does the
  dumps, which hold the same people whole, but not while the application is closed. While any is there, a later restore names it and does not say that nobody came back.
- A new host, or a database with none of the organizations of the dump, has nothing to compare with, and the script says so.
- **If the live database cannot be read, the script stops before changing anything**, and starts the writers again. When it is lost and there is
  nothing to save, `LIVE_STATE_OVERRIDE=live_unreadable` restores without the list.
- A run that ended in recovery mode is run again, and the second one compares with what the first saved (`.restore-live-state`, same mode and
  same expiry). That holds only while no writer has started since. When one has, or the stack was taken down, or a restore ended
  without its list, what was saved becomes `undone-unlisted-<date>.txt`, which no run compares with: it is owed, and read by hand (below).

Before restoring, compare what is about to be lost: `SELECT id, name, created_at FROM organization` in the live database
against the moment of the stamp. If an organization is younger than the stamp, restore the dump on a scratch host and
bring back what is needed from there.

**Two more cases keep the writers stopped.** Writers that were *already* stopped when the run began are not started
by a run that fails: an earlier restore may be holding them over a database with no ledger replayed, and a rollback
returns to that same database. And a run interrupted inside `pg_restore`, or whose connection to
the server is lost there, cannot know whether it committed. Both end
the same way: clear the cause and run the restore again until it completes.

**The images come back with the rows.** Before anything stops, the script reads the archive back against the dump
and unpacks it beside the live store, where it verifies every file again (the volume needs room for a second copy;
a full disk is reported as such). After `pg_restore` it drops the rows of
page previews and puts the unpacked store in the place of the live one. The whole store is replaced, so a picture
uploaded after the dump does not stay behind without a row, out of reach of every erasure. If this step fails,
the writers stay stopped, as they do for the ledger; re-run the restore.

A stamp that cannot bring every image back is **refused before anything stops**. `IMAGE_ARCHIVE_OVERRIDE` accepts
exactly the case it names, and production asks for a second typed phrase
(`override image archive <project> <stamp>`):

- `archive_missing` — there is no `images-<stamp>.tar`, and the dump has rows for some images.
- `archive_incomplete` — the archive lacks intact bytes for some rows, other than those it lists as deleted while the
  backup ran.

Either way the store keeps what is intact in the archive or in the live store, every other object is deleted, **and
so is the row of an image left without bytes**: its logo or avatar reads as absent. Fetch the
archive from the offsite copy first; a later run of the same stamp with its archive brings everything back.

Use it first for the **restore drill and
pre-prod verification** — exercise it on the `erpify.local` rehearsal or a scratch
worktree stack before you ever need it for real.

First find the stamp to restore (newest last):

```bash
ls -1 /var/backups/erpify/db-*.dump   # each db-<stamp>.dump → a <stamp> you can pass (with its images-<stamp>.tar)
```

Then restore that stamp:

```bash
STAMP=<stamp> make restore.prod                    # asks for confirmation
RESTORE_YES=1 STAMP=<stamp> make restore.prod      # drills/CI: skip the prompt (NON-prod only)
```

Knobs mirror the backup: `BACKUP_DIR`, and `COMPOSE_PROJECT_NAME`, which
resolves from the env file exactly as it did for the backup — set it only if
you overrode it then. If the local dump was already pruned by retention, pull
`db-<stamp>.dump` **and** `images-<stamp>.tar` back from the offsite copy into `BACKUP_DIR` first.

**Production guard.** Unless `SERVER_NAME` in the env file is explicitly local
(`*.local`/`*.localhost`/`localhost`/`127.0.0.1`/`::1`) the run is treated as
**production** — a real domain, an IP, or even a bare internal hostname all
qualify, so an unrecognised target fails safe rather than slipping into the
scriptable path. In production: `RESTORE_YES` no
longer bypasses anything, the script prints the mandatory pre-restore checklist,
and it requires both `ALLOW_PROD_RESTORE=1` and an interactive typed phrase that
**includes the stamp** (`restore <project> <stamp>`) — so a production restore
can never be scripted, and you cannot fat-finger the wrong host or recovery
point. The checklist it enforces:

1. A fresh backup of the **current** state exists (`make backup.prod`) — you are about to overwrite live data.
2. `<stamp>` is the intended recovery point (the script prints the artifact size to confirm).
3. A maintenance window is in effect — `php`, `messenger_worker` and `scheduler_worker` (where the stack has one) are stopped (downtime).
4. The offsite copy of `<stamp>` is intact, in case the restore goes wrong.
5. The image store is replaced too: a picture uploaded after `<stamp>` is deleted.
6. **Every** organization goes back to `<stamp>`, not only the one that asked, and its administrators know the moment.
7. You are on the correct host (`COMPOSE_PROJECT_NAME`).

Under the hood (the raw commands, e.g. for a host without this checkout —
substitute the project name the backup ran under for `erpify`, and on the
`tls internal` rehearsal add `-f compose.rehearsal.yaml`):

```bash
# 0) stop writers FIRST — they must not race the restore below (scheduler_worker too: its sweeps delete
#    objects and complete erasures, and must not run over a database the ledger has not been replayed on)
docker compose -p erpify --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml \
  stop php messenger_worker scheduler_worker

# 1) database — in one transaction: empty it, whatever schema it has, and load the dump. An error leaves it as it
#    was (exit 75). Any other failure: the outcome is unknown. The command is DATABASE_RESTORE of
#    scripts/deploy/lib/database.sh, where each part of it is explained
docker compose -p erpify --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml \
  exec -T database sh -c '(set -o pipefail) 2>/dev/null || { echo "this shell has no pipefail" >&2; exit 75; }
set -o pipefail
{
  cat <<"SQL"
BEGIN;
SET LOCAL client_min_messages = warning;
SELECT format($$DROP SCHEMA %I CASCADE$$, nspname) FROM pg_namespace
WHERE nspname !~ $$^pg_$$ AND nspname <> $$information_schema$$ \gexec
CREATE SCHEMA public AUTHORIZATION pg_database_owner;
GRANT USAGE ON SCHEMA public TO PUBLIC;
COMMENT ON SCHEMA public IS $$standard public schema$$;
SQL
  pg_restore -f - --no-owner --no-privileges && echo "COMMIT;"
} | psql -X -q -o /dev/null -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" && exit 0
status=$?
if [ "$status" -eq 2 ] || [ "$status" -ge 128 ]; then exit "$status"; fi
exit 75' < /var/backups/erpify/db-<stamp>.dump

# 2) images — drop the page previews (no archive holds them), then replace the store with the archive's
docker compose -p erpify --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml \
  exec -T database sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -c "DELETE FROM image WHERE origin_id IS NOT NULL"'
docker compose -p erpify --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml \
  run --rm --no-deps -T --entrypoint sh php -euc \
  'cd "$STORAGE_LOCAL_PATH"; rm -rf .images-restoring; mkdir .images-restoring; tar -C .images-restoring -xf - --no-same-owner --exclude=.deleted; rm -rf images .images-replaced; mv .images-restoring images' \
  < /var/backups/erpify/images-<stamp>.tar

# 3) replay the erasure ledger over it — a one-off container, the writers are down. Non-zero means the ledger
#    was not readable in full, or a scope it names is still not erased: DO NOT start the writers
docker compose -p erpify --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml \
  run --rm --no-deps -T php php bin/console documents:erasure:replay-ledger

# 4) only when whoever is back was dealt with (After a restore, below), bring the writers back up
docker compose -p erpify --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml \
  start php messenger_worker scheduler_worker
```

Unlike `make restore.prod`, this raw sequence has no safety net: if step 1
fails, the writers stay stopped — rerun step 4 yourself to bring them back; if
step 2 or 3 fails they must stay stopped (recovery mode, below); nothing compares
the images with the digests of their rows; and nothing lists who is back, or stops anybody from starting them.

#### After a restore

The application is closed, and steps 1 to 6 are done so. In this order: no erasure before its address, its organizations and its invitations were
looked at, and no invitation before the erasures. Each command runs in a container of its own, which publishes no port and ends with it
(the script prints this line with the values of the stack):

```bash
docker compose -p erpify --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml \
  run --rm --no-deps -T php php bin/console <command>
```

Each statement goes to `ENV=prod make db.shell`: the database is up. `<id>` is a person, `<org>` an organization, both as the list has them.
Without a terminal (`-T`) no command can ask: give `--force` where it is shown, and leave `-T` out for the ones that ask for an address.

**Three things need the application open**, and wait for step 8: a change of role other than taking `ADMIN` away, putting somebody suspended back in
service, and the acceptance of an invitation. Nobody is left able to enter for that: whoever has more than they should is suspended first.

**If the list begins with THIS RESTORE GOES FORWARD**, or the database replaced had itself come from an older backup, whoever is "in the backup
and not in the replaced database" may only have joined in between. Steps 1 to 3, 7 and 8 hold. In 4, 5, 6 and 9 act on what somebody confirms, and never on the list.

1. **Tell the administrators of every organization the moment restored to**, and ask what they did after it: erasures, removals,
   suspensions, roles, invitations. **Ask them to invite nobody until you say so** (step 8). Under "gone now" are the people and
   organizations to add again. An organization is made with `organization:provision` and has **a new id**: it is that one, and not the
   list's, which every command below needs.
2. **An organization none of whose administrators should be one** (each `ACTIVE, ADMIN` it has now was removed, demoted or suspended since) has nobody to
   do the rest. Make another, with an address that has no account here, and a password you hand over:

   ```bash
   organization:administrator:create --organization=<org>      # asks for both
   ```

   If that address is of somebody to erase in step 5, it has an account and is refused: use another.
3. **Suspensions and roles.** The list has both values: `ACTIVE, ADMIN -> ACTIVE, VIEWER` is somebody who was an administrator and is not now.

   ```bash
   identity:membership:suspend <id> --organization=<org>           # also ends their sessions there
   identity:membership:demote <id> --organization=<org>            # takes ADMIN away, leaves their other roles or VIEWER
   ```

   **Suspend here whoever waits for a later step**, too, and whoever has any other role they should not have: an administrator of that organization
   corrects the role and lifts the suspension from its Users page, in step 8. The suspension of the only administrator is refused: step 2 comes first.
   What shuts somebody out of an organization is the suspension of their membership there, and nothing in an account does:
   `account … INVITED -> ACTIVE` needs nothing by itself. Whoever had a deactivated account in a backup of an older release comes back with it in service
   and suspended in each organization they were in: `ACTIVE -> SUSPENDED` in the list, where it was lifted since.
4. **Withdraw the invitations** that say `open until` now and were withdrawn, accepted or deleted since. Before any erasure, which deletes the
   invitations of that person: the command then answers that there is none, and exits 1.

   ```bash
   iam:invitation:revoke <invitation id> --organization=<org>
   ```

   One that was accepted since is of somebody who has no membership now. The list says what theirs was, and nothing else will: `SUSPENDED` or `absent`, withdraw it; `ACTIVE`,
   leave it, and its first link serves again. One open in both was sent again since: `iam:invitation:resend` replaces the link that came back.
5. **Repeat the erasures of whole accounts**: those of the off-host log, and those an administrator says they made. **Before anybody is
   invited again**, because somebody erased may have come back since with the same address, and then has a new id. The list shows two people, one back and one
   gone, and nothing in it says that they are the same: only the address does. Inviting that address first would give the old account the new
   place, and this erasure would take both. For each one:

   ```sql
   SELECT email, status FROM identity_user WHERE id = '<id>';
   SELECT organization_id, status, roles FROM membership WHERE user_id = '<id>';
   SELECT id, organization_id, expires_at FROM iam_invitation WHERE status = 'SENT'
     AND address = (SELECT email FROM identity_user WHERE id = '<id>');
   ```

   The list and the log hold no address: this is the last moment it can be read. **If they are in, or have an invitation to, an organization other than those the erasure
   was asked in, stop and ask its administrator**: this command takes the person out of every organization and ends every invitation to their
   address, and as an operator nothing refuses it. Otherwise:

   ```bash
   identity:membership:demote <id> --organization=<org>            # first, for whoever is ADMIN: the erasure refuses one
   identity:gdpr:erase-subject <id> --force                        # erased whole, from every organization
   ```

   The demotion of the only administrator is refused: step 2 comes first. When a stranger is that administrator, follow
   **A mistyped address** in [`deployment-guide.md`](./deployment-guide.md).
6. **Take back again the accounts that had been secured**, and **repeat what no list has, from the off-host log** (gate 3, below). The list has the first
   ones under "Secured, or its second factor reset", unless the live database could not be read: then they are in the log too.

   ```bash
   identity:account:secure <id> --force                                       # its password is again the one somebody else had
   identity:second-factor:reset <its address> --force                         # the factor taken away is there again; --confirm-locked if it is locked
   bank-account:gdpr:erase-subject <id> --organization=<org> --force
   audit:gdpr:erase <id> --force
   ```

   The address is `SELECT email FROM identity_user WHERE id = '<id>';`. The first exits 2 for an account that had no password yet at the backup, and the
   second says so when there is no factor to reset: neither leaves anything to do. An owner who had set a new password since needs the forgotten-password link once more: tell them.
7. **Delete the list and open.** `undone-<stamp>.txt` can go when nobody in it can enter who should not: each line was done, was confirmed to need nothing, or
   is of somebody suspended who waits for step 8 or 9. **Write those last ones in the off-host log first**, id and organization: nothing else will have them.

   ```bash
   BACKUP_DIR=<dir> make restore.open
   ```

   Then sign in, and check that a record of the recovery point is there.
8. **Now invite again**, and tell the administrators that they can, and that the roles and suspensions of step 3 are theirs to correct. Invite everybody under
   "gone now", and **whoever works in another organization since**. The backup
   has the second ones only where they were removed, and removing them there erases the account of somebody no other organization has. In
   the list they have a line under "In the backup…" for one organization and one under "gone now" for another, with the same id; with two ids, if they were
   erased in between. The administrator of the later one knows the address; whether it has an account here is `SELECT id FROM identity_user WHERE email = lower('<address>');`,
   and if that is somebody of step 5, step 5 is not done. Invite them with the roles they had there, and **wait until they accept** before step 9:

   ```sql
   SELECT id, address, expires_at FROM iam_invitation WHERE organization_id = '<later org>' AND status = 'SENT';
   ```

   ```bash
   iam:invitation:create --organization=<later org> --role=EDITOR --role=AUDIT_READER   # asks for the address
   iam:invitation:resend <invitation id> --organization=<later org>                     # when it has one pending: the first exits 1, `already in use`
   ```

   Somebody who has an account accepts with the password they had at the backup. It is done when
   this names the later one: `SELECT organization_id, status, roles FROM membership WHERE user_id = '<id>';`.
   `identity:membership:grant` does not serve: it refuses an account that another organization has.
9. **Repeat the removals from one organization.** They were suspended there in step 3, so nobody enters meanwhile; somebody who works nowhere else since can be
   removed before opening. Check each against the off-host log or with the administrator of
   that organization first: the list cannot tell somebody removed from somebody a loss of data took, and this cannot be undone.

   ```bash
   identity:membership:demote <id> --organization=<org>            # first, for whoever is ADMIN: the removal refuses one
   identity:membership:remove <id> --organization=<org> --force    # says whether the account stayed
   ```

**An `undone-unlisted-<date>.txt`** is what a restore read and never listed: the `account`, `membership` and `invitation` lines of the database it replaced, tab-separated, or `unread`
when there was nothing to read. Whoever is in this and not in the file came back; then the same steps:

```sql
SELECT user_id, organization_id, status, roles FROM membership ORDER BY organization_id;
SELECT id, organization_id, status, expires_at FROM iam_invitation WHERE status = 'SENT';
```

### Restore drill (quarterly)

A backup is only proven by a restore. Once a quarter, restore the latest dump
into the `erpify.local` rehearsal — never the live host once customers exist (the one pre-customer
exception is gate 1 below). On the workstation that
runs it (`make deploy.local`, see `erpify-local-test-deployment.md`), copy the
dump and its image archive into a local `BACKUP_DIR`, run
`BACKUP_DIR=<dir> STAMP=<stamp> make restore.prod` and confirm a record and a picture seeded
before the backup come back. The target is the rehearsal env file's project,
`erpify-prodlocal`, so neither the live host nor a dev stack is it.

#### End-to-end smoke checklist

Run the whole loop on the `erpify.local` rehearsal (project `erpify-prodlocal`)
— never first on real production:

- [ ] **Stand up the prod profile** — `make deploy.local` (preflight → up → migrate → smoke). Confirm the stack is healthy.
- [ ] **Seed a record** — `POST /api/v1/backoffice/banks` with a JSON body; note the returned `{id}`. `GET /api/v1/backoffice/banks/{id}` → 200.
- [ ] **Seed a picture** — `PUT /api/v1/backoffice/banks/{id}/logo` with a PNG body; it answers `{"imageId"}`. Keep the digest of what the application serves: `GET /api/v1/images/{imageId}` piped to `sha256sum`.
- [ ] **Back up** — `make backup.prod`. Confirm `db-<stamp>.dump` and `images-<stamp>.tar` exist (`ls -1 /var/backups/erpify/`) and the run printed `backup_images_lost=0`.
- [ ] **Mutate after the backup** — delete that bank (and ideally add a different one), so a successful restore is *observable* (the deleted bank reappears, the post-backup one is gone). Its logo's bytes leave the volume with it, once the worker has run.
- [ ] **Restore** — `RESTORE_YES=1 STAMP=<stamp> make restore.prod`. Watch the up-front verification pass (PGDMP + full `pg_restore` read-back, then the image archive against the digests of the dump).
- [ ] **Verify the recovery point** — `GET /api/v1/backoffice/banks/{id}` for the seeded bank → 200; the post-backup mutation is gone.
- [ ] **Verify the picture's bytes** — sign in again, `GET /api/v1/images/{imageId}` piped to `sha256sum` gives the digest kept before the backup.
- [ ] **Confirm how it ended** — nobody came back in this loop, so `docker compose … ps` shows `php`/`messenger_worker` running again. To rehearse the other ending, invite and accept somebody after the backup, or remove somebody: it ends closed, `BACKUP_DIR=<dir> ENV=prod make docker.up` refuses, and after deleting `undone-<stamp>.txt` `BACKUP_DIR=<dir> make restore.open` opens it.
- [ ] **(prod dry-run)** Optionally rehearse the production path: with a real `SERVER_NAME`, confirm the run refuses without `ALLOW_PROD_RESTORE=1` and demands the typed `restore <project> <stamp>` phrase.

Only after this loop passes is the backup/restore procedure trusted for real
production.

### Disaster-recovery readiness (go-live gates)

The rehearsal loop above proves the **restore procedure**. It does not prove that the VPS is recoverable:
the dump was too small to say anything about timing, the paths were scratch paths, nothing came back from
offsite, and nobody noticed a silent cron. Three gates stand between the procedure and a recovery, to be
ticked with their evidence before the first customer: gates 1 and 2 are boxes in
`PRODUCTION_SECURITY_CHECKLIST.md` §8, gate 3 is the open §7 item about restores undoing erasures.

1. **Drill on the real VPS**, with the production `BACKUP_DIR` and permissions, on a database of realistic
   size. It is a destructive restore over the live database, acceptable **only before the first customer**;
   afterwards the same drill runs on a scratch host. Record backup, upload, download-and-decrypt, restore and
   application-recovery durations separately: they are the RTO, and none exists until this runs. Include the
   production refusal (`ALLOW_PROD_RESTORE` and the typed phrase) and one authenticated login after the
   restore.
2. **Restore from the offsite repository alone**, on a host that has never seen the VPS, using only the
   independently custodied repository password and the secrets backup below. A recovery that needs the
   failed host is not a recovery. The code must be reachable without the VPS too: the ref the dump was taken under,
   or a later one, whose migrations the restore runs. On any host that is not the VPS: stop
   `messenger_worker` and `scheduler_worker` (or point the mailer at mailpit) so nobody real is emailed from
   restored data, use a neutral `SERVER_NAME` so Caddy does not request a certificate for the production
   domain, and destroy the database afterwards — it holds the resurrected keys of gate 3.
3. **The erasure ledger holds across a restore.** A restore returns the whole database to the dump's
   instant: the `dek_keystore` row of a document erased since comes back with its `wrapped_dek`, and the
   document's row comes back un-erased. Nothing inside the database can notice that —
   `SubjectErasureReconciler` is an anti-join between destroyed keys and `GDPR_SUBJECT_ERASED` evidence, both
   restored — so the Documents erasure writes its scope id to a **ledger outside the database's failure and
   restore domain** before it destroys the key (`docs/adr/documents-custody-log.md` D11): a restic repository
   behind an append-only REST server on a **second host**, kept apart from the backup repository, whose write
   credential cannot delete or shorten retention. Operations (initialising it, the independent copy of its
   credentials, rotation) are in [`docs/runbooks/documents-erasure-ledger.md`](./runbooks/documents-erasure-ledger.md).
   What the restore does with it, in order:
   - `restore-prod.sh` stops `php`, `messenger_worker` **and `scheduler_worker`**, runs `pg_restore`, then
     starts a one-off container that migrates the restored database and provisions its roles
     (`database:roles:assert`; a refusal there keeps the writers stopped, says it is the roles and offers no ledger
     override), then runs `documents:erasure:replay-ledger` in another: it proves the ledger readable in full
     (`restic check --read-data` exits 0 **and** the listing exits 0 with no `Ignoring` line — restic up to
     0.19 skips an unreadable snapshot file and still exits 0), then replays every scope: the row `Erased`, the key
     tombstoned, the sealed object queued for deletion, an object under a scope this database never held
     deleted.
   - **Only a successful replay lets the writers start**, at once when nobody is back and otherwise with `make restore.open` (*Restore*, above). A ledger that cannot be read in full, or a scope still not
     erased afterwards, leaves the stack in **recovery mode**: writers and the scheduler stay stopped, so nothing
     is served, scanned or swept over resurrected data, and the exit trap says so rather than restarting them.
     Make the ledger readable and re-run the restore (it is repeatable).
   - **The override is the only other way past.** The ledger is a single copy (a deleted entry leaves no trace;
     losing it fails closed). `ERASURE_LEDGER_OVERRIDE=<ledger_unreachable|ledger_corrupt|ledger_lost> STAMP=<stamp>
     make restore.prod` records a database flag, asks (in production) for the typed phrase
     `override erasure ledger <project> <stamp>`, and goes on to the list of who is back **accepting that keys destroyed since the
     backup may be live again**. While the flag is set every Documents read, listing and custody trail answers
     **410 `gone`**, whatever `documents.read_enabled` says, and the completion tick writes an `error` line while it
     stands. **Nothing clears it by itself:** a person runs `documents:erasure:clear-override`, which refuses unless the
     ledger is readable in full, every scope of it is finished and no row of it is un-erased, and then clears exactly
     the overrides it read first (see the runbook; for a new empty ledger those checks hold vacuously). The
     flag's row holds a closed reason, a date and a random `record_ref` the script prints — **no name, label,
     OS user or key fingerprint**. Write that reference, your identity and the date in the **off-host operator
     log** (personal data about an operator, deleted when the last snapshot older than its entries has expired):
     that log is where "who" lives.
   - The other erasures (identity, bank account, audit) have no such ledger. Until they do, the runbook for
     them is unchanged: keep an operator log of confirmed erasures **off the VPS** (an opaque subject
     reference and a date, never a name, and for a bank account the **id of its organization** beside it, which the
     command needs and a restore may no longer be able to tell you), and after a restore re-run
     `docker compose … run --rm php bin/console identity:gdpr:erase-subject <id>` (which also ends the invitations pending for the
     address of an account the restore brought back; somebody erased by address and with no account has no id to log, and the invitation a
     restore brings back ends by itself 33 days after it was sent) (and
     `bank-account:gdpr:erase-subject <id> --organization=<organization id>` / `audit:gdpr:erase` where they apply) for
     every subject in it, **with `--force` when nobody is there to answer**. **A removal from one organization comes undone
     too**, and gives the person their access back: log it as well, the person's id **and the organization's**, the ones made
     from the screen included, and after a restore run
     `identity:membership:remove <id> --organization=<organization id> --force` for each, in the order of *After a restore*, above: it erases the account
     of somebody who joined another organization since. It says which of its two ends it was: the account stays, or it was erased. **Log two more acts the same way**, each with
     the id of its organization, and repeat them: `identity:membership:demote <id> --organization=<organization id>` and
     `iam:invitation:revoke <invitation id> --organization=<organization id>`. **And two that name no organization**, with the person's id and the date:
     `identity:account:secure <id>` and the reset of a second factor, from the screen or with `identity:second-factor:reset`, which takes the address. After a removal, 2 means one of: a
     person's id that is malformed, no such account, an organization that holds nothing of the person, a person no
     organization has (erase the account instead), or one who administers it in the backup, from whom the role has to be taken first
     (`identity:membership:demote`; when they are the only administrator there, follow the whole sequence of **A mistyped address** in
     [`deployment-guide.md`](./deployment-guide.md)). Check
     both ids against the entry before you read it as nothing left to do. **An entry whose command exits non-zero is not
     done**: keep it open and read what it says. For a bank account, 2 means the id is not of an account that organization
     held: check the entry's organization first, and only once it is right does 2 mean the account was opened after the
     backup and is not in it, which leaves nothing to erase; 1 means the erasure failed, or there is a live key
     and no event says whose it is: find out before anybody destroys it, because it may seal another organization's data.
     A key already destroyed exits 0 and says so, and that entry is done. The person's
     **avatar** comes back with them, row and bytes; the identity erasure deletes both again, which it can because the
     restore leaves no picture without a row. An avatar its owner **removed or replaced** since the backup comes back
     too, and there is nothing to re-run for it: no log lists those, and erasing the identity would delete the account
     (open in `PRODUCTION_SECURITY_CHECKLIST.md` §7). The restore script prints this reminder on every run, after its own list of
     what differs (*Restore*, above), which cannot be made when the live database is lost: then the log is all there is.

Declared objectives, to be accepted rather than assumed: **RPO 24 hours** on the nights the heartbeat
arrived (nightly dump), RTO unknown until gate 1. A shorter RPO needs WAL archiving, whose base backup is a
physical one — `pg_dump` cannot seed PITR. Introduce it when a formal RPO below a day is stated, when a
ledger of time-sensitive financial movements goes live, or when a contract requires it, and not before: an
untested WAL archive is not a recovery guarantee. The quarterly drill above stays after go-live, and is
repeated after any change of repository, credential or major version of Postgres or restic: an RTO measured
once goes stale as the database grows.

**Secrets are part of the backup.** A dump without `AUDIT_KEK` cannot be decrypted where it matters, and
the rest of `.env.prod.local` is needed to bring the stack back. Keep them in a secrets store of their own,
reached by a different credential from the data backups', and re-save them on every change of
`.env.prod.local`: a stale copy is the likely failure, and nothing alerts on it. There is one KEK and it is
not rotated (re-wrap tooling is unshipped, checklist §1), so it is kept as long as any live data or retained
dump exists; losing it makes every dump useless. Once rotation exists, a retired KEK is kept as long as the
oldest dump it opens. Keeping the KEK beside an old dump makes any resurrected DEK decryptable, so the dump
retention above is the only bound on that. Store the exact env string: `make prod.env.check` on the clean
host refuses a wrong-length value.

The Documents module widens this: its encrypted blobs are not in the database dump, nor in the image archive
above, while the keys that open them are. Its backup scope is the blobs and the keystore, restored together, and
the erasure ledger (gate 3) is what keeps a destroyed key destroyed across that restore. The ledger is a **single
copy** off this host: losing it fails closed, and the operator's way past is the override above, exercised in the
restore drill. A drill that has not proved the ledger readable from the independent copy of its credentials alone,
a planted corrupted entry holding recovery mode, and no resurrected document served before the replay completes is
not a recovery; the proof record the read switch waits on is
[`documents-restore-proof.md`](./runbooks/documents-restore-proof.md). The Documents boundary itself is decided in the
[conservation contract](./adr/images-vs-documents-conservation-contract.md), so a Documents spec cites both.

---

## Security notes

- The database stays `internal: true` with **no published port** in every
  option here — the pinned IP changes nothing about exposure.
- Keep the inbound firewall at **80/443 only**; never open 5432 to the internet.
- Authenticate SSH with keys, not passwords; restrict who can reach port 22.
- `make db.tunnel` is a **local / SSH-gated convenience**. Bind stays
  `127.0.0.1`; stop it (`make db.tunnel.stop`) when finished. Never leave it
  running on a VPS.
- See [`../PRODUCTION_SECURITY_CHECKLIST.md`](../PRODUCTION_SECURITY_CHECKLIST.md)
  and [`rules/security.md`](./rules/security.md).
