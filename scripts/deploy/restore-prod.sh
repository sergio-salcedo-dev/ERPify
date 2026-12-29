#!/usr/bin/env bash
# =============================================================================
# restore-prod.sh — restore of the application state (Postgres + stored images)
# =============================================================================
#
# The inverse of backup-prod.sh: restores the db-<stamp>.dump and the
# images-<stamp>.tar produced by `make backup.prod`.
#
# DESTRUCTIVE: runs pg_restore (in a single transaction) over the live database,
# and replaces the whole image store with the archive's.
# It is meant first for the **restore drill and pre-prod verification** — prove a
# backup restores on the erpify.local rehearsal (project erpify-prodlocal)
# before you ever need it for real. The dump is fully verified up front, so a
# corrupt backup is caught before any live data is touched, and the run refuses
# to proceed without an explicit confirmation. The writers are restarted on any
# exit, so a failed restore never leaves the app headless — EXCEPT in recovery mode,
# which keeps the writers and the scheduler stopped: when the erasure ledger could
# not be replayed over the restored database (until it is readable, or the documented
# override is set), when that database could not be migrated or given its roles, when
# the image store was not put beside that database, when a run was cut short inside
# pg_restore, and when the writers were already stopped before it.
#
# Images: the archive is read back against the dump, unpacked beside the live
# store and verified there BEFORE anything is stopped, and takes the store's place
# after pg_restore. A stamp whose archive is missing, or lacks an image its dump
# has a row for, is refused unless IMAGE_ARCHIVE_OVERRIDE names that very case.
# Page previews of documents are in no archive: their rows are dropped, and the
# preview route renders them again.
#
# Environment guard: when SERVER_NAME (from the env file) is anything other than
# an explicitly local host the run is treated as PRODUCTION and requires a second
# opt-in (ALLOW_PROD_RESTORE) plus a typed phrase that includes the stamp —
# RESTORE_YES is ignored there, so a production restore can never be
# scripted/unattended.
#
# Knobs (env):
#   STAMP                  dump to restore (or pass as $1); omit to list options
#   BACKUP_DIR             source directory            (default /var/backups/erpify)
#   PROD_ENV_FILE          compose secrets file        (default .env.prod.local)
#   COMPOSE_PROJECT_NAME   compose project             (default: from the env file, lib/prod-env.sh)
#   RESTORE_YES            set to 1 to skip confirmation — NON-production only
#   ALLOW_PROD_RESTORE     set to 1 to permit a restore when SERVER_NAME is non-local
#   ERASURE_LEDGER_OVERRIDE  ledger_unreachable | ledger_corrupt | ledger_lost — proceed although the erasure ledger
#                          could not be replayed, accepting that keys destroyed since the backup may be live again.
#                          Production asks for a typed phrase. Reads answer 410 until a readable ledger is replayed.
#   IMAGE_ARCHIVE_OVERRIDE   archive_missing | archive_incomplete — proceed although this stamp cannot bring every
#                          stored image back. Bytes the live store still holds intact for a restored row are kept, every other object is
#                          deleted, and so is the row of an image left without bytes. Production asks for a typed phrase.
#
# Usage: scripts/deploy/restore-prod.sh <stamp>   (or `STAMP=<stamp> make restore.prod`)
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$REPO_ROOT"

ENV_FILE="${PROD_ENV_FILE:-.env.prod.local}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/erpify}"
# shellcheck source=scripts/deploy/lib/prod-env.sh
source "$REPO_ROOT/scripts/deploy/lib/prod-env.sh"
export COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-$(prod_project_name "$ENV_FILE")}"
STAMP="${1:-${STAMP:-}}"

source "$REPO_ROOT/scripts/deploy/lib/common.sh"
# shellcheck source=scripts/deploy/lib/images.sh
source "$REPO_ROOT/scripts/deploy/lib/images.sh"

list_stamps() {
  find "$BACKUP_DIR" -maxdepth 1 -name 'db-*.dump' -printf '%f\n' 2>/dev/null \
    | sed -E 's/^db-(.*)\.dump$/\1/' | sort
}

# —— Preflight ————————————————————————————————————————————————————————————
require_running_stack
command -v flock >/dev/null || { log_error "flock not found (util-linux)."; exit 1; }
images_require_tar
[[ -d "$BACKUP_DIR" ]] || { log_error "BACKUP_DIR '$BACKUP_DIR' does not exist."; exit 1; }

# Normalise to an absolute path so the lock file, the dump and every logged path
# name the same directory whatever the caller passed in.
BACKUP_DIR="$(cd "$BACKUP_DIR" && pwd -P)"

# Serialize against backup-prod.sh via the shared lock: a cron backup must not
# dump the DB while this restore is reloading it (which would produce a silently
# corrupt backup).
exec 9>"$BACKUP_DIR/.backup.lock"
flock -n 9 || { log_error "a backup or restore is already running (lock: $BACKUP_DIR/.backup.lock)."; exit 1; }

# Classify the target. Fail safe: ONLY an explicitly local SERVER_NAME is treated
# as non-production. A real domain, an IP, or a bare internal hostname all gate
# the stricter production confirmation below — an unrecognised target must never
# silently fall through to the scriptable non-prod path.
# Read as Compose reads it (lib/prod-env.sh): the last occurrence wins, and a
# duplicated SERVER_NAME counts as production.
SERVER_NAME="$(prod_env_value SERVER_NAME "$ENV_FILE" 2>/dev/null || true)"
IS_PROD=1
prod_server_is_local "$ENV_FILE" && IS_PROD=0

# —— Resolve the stamp ————————————————————————————————————————————————————
if [[ -z "$STAMP" ]]; then
  log_error "no STAMP given. Available stamps in $BACKUP_DIR:"
  list_stamps | sed 's/^/    /' >&2 || true
  log_error "Re-run: scripts/deploy/restore-prod.sh <stamp>   (or STAMP=<stamp> make restore.prod)"
  exit 1
fi

db_file="$BACKUP_DIR/db-$STAMP.dump"
images_file="$BACKUP_DIR/images-$STAMP.tar"

[[ -f "$db_file" ]] || { log_error "missing dump: $db_file"; exit 1; }

if [[ -f "$BACKUP_DIR/objects-$STAMP.tar.gz" ]]; then
  log_warn "$STAMP carries objects-$STAMP.tar.gz, an object archive this restore does not unpack."
  log_warn "Abort now if the object data in that archive matters."
fi

# —— Verify the artifact BEFORE touching live data ————————————————————————
# Full read-back (not just the TOC), so a dump truncated in its data section is
# rejected here rather than failing halfway through the destructive restore.
log_info "Verifying backup $STAMP …"
verify_dump "$db_file" || exit 1
log_success "Dump verified (size below)."
ls -lh "$db_file"

# —— What every exit owes ————————————————————————————————————————————————
# One handler from here on: the lists name people's pictures, so their directory
# goes; images unpacked and not installed go; writers this run stopped come back,
# unless the run holds them (the reasons are given where it stops them).
#
# In this order, and deaf to a second Ctrl-C: the writers are what must not be left
# undecided, and a leftover that cannot be deleted must not cost the application.
umask 077
images_sweep_work "$BACKUP_DIR"
work_dir="$(mktemp -d "$BACKUP_DIR/.restore-work.XXXXXX")"
images_staged=0
writers=()
writers_stopped=0
hold_reason=""
restart_writers() {
  [[ "$writers_stopped" == "1" ]] || return 0
  if [[ -n "$hold_reason" ]]; then
    log_warn "RECOVERY MODE: ${writers[*]} stay stopped — $hold_reason."
    log_warn "Clear the cause and re-run the restore (it is repeatable); the ledger's override is in docs/runbooks/documents-erasure-ledger.md."
    return 0
  fi
  log_info "Restarting writers (${writers[*]}) …"
  compose start "${writers[@]}" \
    || log_error "could not restart writers — start them manually: 'compose start ${writers[*]}'."
}
on_exit() {
  trap '' INT TERM
  restart_writers
  if [[ "$images_staged" == "1" ]]; then
    images_recover || log_error "could not tidy the image volume (.images-restoring, .images-replaced): the next backup or restore does it."
  fi
  rm -rf "$work_dir" || log_error "could not delete $work_dir, which lists people's pictures: delete it by hand."
}
trap on_exit EXIT
trap 'exit 130' INT TERM

# Nothing below may be read as a damaged artifact when it is this directory that is full.
if (( $(images_free_kib "$BACKUP_DIR") < IMAGES_MARGIN_KIB )); then
  log_error "less than $((IMAGES_MARGIN_KIB / 1024))MB free in $BACKUP_DIR: the lists of images do not fit. Nothing was changed."
  exit 1
fi
status=0
images_of_dump "$db_file" "$work_dir/kib" > "$work_dir/expected" || status=$?
case "$status" in
  0) ;;
  2) log_error "could not write in $BACKUP_DIR (is it full?). Nothing was changed."; exit 1 ;;
  *) log_error "the dump holds no readable list of images: it was taken under another schema (docs/vps-deployment.md § Backups)."; exit 1 ;;
esac

# Compared with the dump, not trusted: what counts is the bytes each restored row will find.
: > "$work_dir/archived"
: > "$work_dir/deleted"
if [[ -f "$images_file" ]]; then
  status=0
  images_of_archive "$images_file" > "$work_dir/archived" || status=$?
  if (( status == 2 )); then
    log_error "could not write in $BACKUP_DIR (is it full?). Nothing was changed."
    exit 1
  elif (( status != 0 )); then
    log_warn "the image archive cannot be read to its end."
  fi
  images_deleted_since_dump "$images_file" | LC_ALL=C sort > "$work_dir/deleted"
fi
LC_ALL=C comm -12 "$work_dir/expected" "$work_dir/archived" > "$work_dir/verified"
LC_ALL=C comm -23 "$work_dir/expected" "$work_dir/verified" > "$work_dir/missing"
LC_ALL=C comm -23 "$work_dir/missing" "$work_dir/deleted" > "$work_dir/unexplained"

images_case=""
images_absent=$(images_count "$work_dir/unexplained")
if (( images_absent > 0 )); then
  if [[ -f "$images_file" ]]; then
    images_case=archive_incomplete
    log_error "$images_absent of the dump's $(images_count "$work_dir/expected") image(s) have no intact bytes in $images_file."
  else
    images_case=archive_missing
    log_error "missing image archive: $images_file"
    log_error "the dump has a row for $images_absent image(s) (bank logos, user avatars)."
  fi
else
  log_success "Image archive verified: $(images_count "$work_dir/verified") image(s) match the digests of the dump."
  if [[ -s "$work_dir/missing" ]]; then
    log_info "$(images_count "$work_dir/missing") more had been deleted by the time the archive was made, and are not expected back."
  fi
fi

if [[ -n "$images_case" && "${IMAGE_ARCHIVE_OVERRIDE:-}" != "$images_case" ]]; then
  log_error "Fetch this stamp's archive from the offsite copy. To restore without it, IMAGE_ARCHIVE_OVERRIDE=$images_case"
  log_error "keeps the bytes the live store still holds intact and DELETES THE ROW of every other image: its logo or avatar"
  log_error "is gone from this system (docs/vps-deployment.md § Backups). Nothing was changed."
  exit 1
fi

# —— Confirm (destructive) ————————————————————————————————————————————————
confirm_tty() { # $1 = expected phrase, $2 = prompt
  local expected="$1" prompt="$2"
  # Open it rather than test it: `-r` passes on a session that has the device node but no controlling
  # terminal, and the printf below would then die under `set -e` with a bare "No such device or address".
  if ! { true < /dev/tty; } 2>/dev/null; then
    log_error "no TTY for confirmation — refusing to run unattended."
    exit 1
  fi
  local reply
  printf '%s' "$prompt" > /dev/tty
  read -r reply < /dev/tty
  [[ "$reply" == "$expected" ]] || { log_error "confirmation did not match — aborted."; exit 1; }
}

if [[ "$IS_PROD" == "1" ]]; then
  log_warn "════════════════════════════════════════════════════════════════"
  log_warn " PRODUCTION restore — SERVER_NAME='$SERVER_NAME', project '$COMPOSE_PROJECT_NAME'"
  log_warn " This OVERWRITES live data and cannot be undone."
  log_warn "════════════════════════════════════════════════════════════════"
  log_warn "Mandatory checks before you continue:"
  log_warn "  1. A fresh backup of the CURRENT state exists (run 'make backup.prod' first)."
  log_warn "  2. '$STAMP' is the intended recovery point (check the sizes/date above)."
  log_warn "  3. A maintenance window is in effect — php, messenger_worker and the scheduler WILL be stopped (downtime)."
  log_warn "  4. The offsite copy of '$STAMP' is intact, in case this restore goes wrong."
  log_warn "  5. The image store is replaced too: a picture uploaded after '$STAMP' is deleted."
  log_warn "  6. You are on the correct host (project '$COMPOSE_PROJECT_NAME')."
  if [[ "${ALLOW_PROD_RESTORE:-}" != "1" ]]; then
    log_error "production restore is gated: re-run with ALLOW_PROD_RESTORE=1 once the checklist is satisfied."
    exit 1
  fi
  # Typing the project AND the stamp guards against fat-fingering the wrong host
  # or the wrong recovery point. RESTORE_YES never bypasses this in production.
  confirm_tty "restore $COMPOSE_PROJECT_NAME $STAMP" \
    "Type 'restore $COMPOSE_PROJECT_NAME $STAMP' to proceed: "
  if [[ -n "$images_case" ]]; then
    confirm_tty "override image archive $COMPOSE_PROJECT_NAME $STAMP" \
      "Type 'override image archive $COMPOSE_PROJECT_NAME $STAMP' to restore rows without a picture: "
  fi
elif [[ "${RESTORE_YES:-}" != "1" ]]; then
  log_warn "This DESTROYS current data in project '$COMPOSE_PROJECT_NAME':"
  log_warn "  • pg_restore --clean over the current database (db-$STAMP.dump)"
  log_warn "  • the image store is replaced (images-$STAMP.tar)${images_case:+ — override: $images_case}"
  confirm_tty "$COMPOSE_PROJECT_NAME" \
    "Type the project name ($COMPOSE_PROJECT_NAME) to proceed: "
fi

# —— Unpack the images beside the live store ——————————————————————————————
# Before anything stops: the slow part and the one that can run out of disk costs
# no downtime, and a failure here leaves the live system as it was.
log_info "Unpacking $(images_count "$work_dir/verified") image(s) beside the live store …"
images_staged=1
status=0
images_stage "$work_dir/verified" "$images_file" "$(( $(< "$work_dir/kib") + IMAGES_MARGIN_KIB ))" || status=$?
if (( status == 28 )); then
  log_error "the image volume has no room for a second copy of the images. Nothing was changed."
  exit 1
elif (( status != 0 )); then
  log_error "the images could not be unpacked intact on the image volume. Nothing was changed."
  exit 1
fi

# —— Restore (stop writers → DB → images → replay the erasure ledger → start writers) ——
# Once the writers are down, every exit path MUST bring them back: a failure
# mid-restore (pg_restore error, Ctrl-C) otherwise leaves the
# app headless. The trap restarts them on any exit; `compose start` is
# idempotent, so the happy path clearing the flag below just makes it a no-op.
#
# ONE exit is the exception, and it is the point of the ledger: once pg_restore
# has SUCCEEDED, a database that the erasure ledger has not been replayed over may
# hold a document whose key was destroyed after the backup and is live again here.
# Until the replay succeeds (or an operator sets the documented override) the
# stack stays in RECOVERY MODE: writers and the scheduler — whose sweeps delete
# objects and complete erasures — stay stopped, so nothing is served, scanned or
# swept over that database. The image store is put in place inside the same window,
# since a database beside another stamp's pictures is not a recovery point either.
#
# `hold_reason` says why the writers may not come back, and is set in two places.
# * Before stopping: writers that are ALREADY stopped are not this run's to start on
#   a failure. An earlier restore may be holding them over a database with no ledger
#   replayed, and a pg_restore that fails rolls back to THAT database.
# * Before pg_restore: a signal is only acted on once the child has ended, when the
#   transaction may have committed, so an interrupted pg_restore has an unknown
#   outcome. Only its own refusal (exit 75 below) proves the rollback, and then the
#   writers come back like after any other failure, unless they were stopped before.
# The replay clears it, or the override. A target whose writers were created and
# never started (a move to another Postgres major) is started by that same success.
writers=(php messenger_worker)
# The prod stack runs the Documents sweeps in their own scheduler; the rehearsal
# overlay has none (its messenger_worker consumes the schedule), so ask Compose.
# Captured first, then searched: under pipefail a `grep -q` that exits on its first match can hand
# `compose config` a SIGPIPE, and the pipeline would then report "not found" for a service that is there.
services="$(compose config --services)"
if grep -qx scheduler_worker <<< "$services"; then
  writers+=(scheduler_worker)
fi

inherited_hold=""
# A one-off container (the ledger replay is one) carries its service's name and is no writer.
if [[ "$(compose ps --status running --status restarting --format '{{.Label "com.docker.compose.oneoff"}}' "${writers[@]}")" != *False* ]]; then
  inherited_hold="the stack was already stopped when this run began"
  log_warn "The writers are already stopped: only a complete restore starts them."
fi
hold_reason="$inherited_hold"

log_info "Stopping writers (${writers[*]}) …"
writers_stopped=1
compose stop "${writers[@]}"

# One transaction holds the whole restore, the --clean DROPs included: any error rolls the database back to its
# pre-restore state instead of leaving it half-restored. COMMIT is sent only when pg_restore has read the whole archive,
# and the word after it is the only proof that it was reached: psql leaves with 0 when its input merely ends.
#
# The views go first. A dump older than a view does not drop it, and PostgreSQL refuses to drop a table a view reads, so
# the restore could never go back past the release that added one. A dump that has them creates them again. The views of
# an extension are the extension's.
# shellcheck disable=SC2016
drop_views='DO $$
DECLARE dropped text;
BEGIN
  FOR dropped IN
    SELECT format('\''DROP VIEW IF EXISTS public.%I CASCADE'\'', c.relname) FROM pg_class c
    WHERE c.relkind = '\''v'\'' AND c.relnamespace = '\''public'\''::regnamespace AND NOT EXISTS (
      SELECT FROM pg_depend d WHERE d.classid = '\''pg_class'\''::regclass AND d.objid = c.oid AND d.deptype = '\''e'\'')
  LOOP EXECUTE dropped; END LOOP;
END $$;'
log_info "Restoring database from $db_file …"
# The single quotes are load-bearing: $POSTGRES_USER and $POSTGRES_DB are the
# container's environment, expanded by the shell inside it. Expanding them here
# would pass the host's empty values.
# The dump's grants name roles this server may not have, and one missing role would roll the whole restore back.
# Neither they nor the owners are taken from it: the one-off php container below provisions the roles and their grants
# before anything connects as them.
hold_reason="the outcome of pg_restore is unknown"
status=0
# shellcheck disable=SC2016
compose exec -T -e DROP_VIEWS="$drop_views" database sh -c '
  proof=$({
    printf "%s\n" "BEGIN;" "$DROP_VIEWS"
    pg_restore --clean --if-exists --no-owner --no-privileges -f - && printf "%s\n" "COMMIT;" "\\echo committed"
  } | psql -X -q -v ON_ERROR_STOP=1 -o /dev/null -U "$POSTGRES_USER" -d "$POSTGRES_DB")
  status=$?
  [ "$proof" = committed ] && exit 0
  [ "$status" -ge 128 ] && exit "$status"; exit 75' < "$db_file" || status=$?
if (( status == 75 )); then
  hold_reason="$inherited_hold"
  log_error "pg_restore failed and rolled back: the database is what it was before this run."
  exit 1
elif (( status != 0 )); then
  log_error "pg_restore was cut short (exit $status): the database may or may not be the dump's."
  exit 1
fi
# From here the database is the dump's, whatever the ledger says.
hold_reason="the image store was not put beside the restored database"

# —— Images —————————————————————————————————————————————————————————————————
# A preview's row promises bytes no archive holds, and it is a copy the original can always produce again.
log_info "Dropping the page previews of the restored database (rendered again on their next view) …"
# shellcheck disable=SC2016
compose exec -T database sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -q -c "DELETE FROM image WHERE origin_id IS NOT NULL"' < /dev/null
# What the archive lacks may still be intact in the live store: it is asked before that store goes.
: > "$work_dir/lost"
if [[ -s "$work_dir/missing" ]]; then
  images_salvage "$work_dir/missing" > "$work_dir/lost"
fi
images_install_staged
images_staged=0
log_success "Image store replaced: $(( $(images_count "$work_dir/expected") - $(images_count "$work_dir/lost") )) image(s)."
if [[ -s "$work_dir/lost" ]]; then
  images_forget_rows "$work_dir/lost"
  log_warn "$(images_count "$work_dir/lost") image(s) could not be brought back: their row is deleted, and the logo or avatar shows as absent until it is uploaded again."
fi

# —— Schema and roles ——————————————————————————————————————————————————————————
# The entrypoint of any one-off php container migrates the restored database and gives it its roles. It is done here
# by a container of its own, because a refusal there says nothing of the ledger: accepting the loss of a ledger that
# was never read would start the writers over a database they cannot use.
hold_reason="the schema or the database roles were refused"
log_info "Migrating the restored database and provisioning its roles …"
if ! compose run --rm --no-deps -T php php bin/console database:roles:assert --no-interaction; then
  log_error "RECOVERY MODE: the php container did not get as far as a migrated database with its roles (the reason is above)."
  log_error "The stack stays stopped. Correct it and re-run this restore: it is repeatable (docs/deployment-guide.md § Database roles)."
  exit 1
fi
hold_reason="the erasure ledger was not replayed over this database"

# —— Erasure ledger (recovery mode until it is replayed) ——————————————————————
# The ledger lives off this host and outside Postgres's restore domain, so a
# restore to an older dump cannot bring back a key it recorded as destroyed
# unless the replay is skipped. The replay runs in a ONE-OFF php container, never
# in a writer: the writers are down. It exits non-zero when the ledger is not
# readable in full (`restic check --read-data`, and no skipped snapshot) or when
# a scope it names is still not erased afterwards.
log_info "Replaying the erasure ledger over the restored database (writers and sweeps stay stopped) …"
if compose run --rm --no-deps -T php php bin/console documents:erasure:replay-ledger; then
  hold_reason=""
  log_success "Erasure ledger replayed."
elif [[ -n "${ERASURE_LEDGER_OVERRIDE:-}" ]]; then
  # The documented override: the ledger is a single copy off this host, and losing it fails closed. This lets the
  # restore proceed ACCEPTING that a key destroyed since the backup may be live again. While the flag is set every
  # Documents read, listing and trail answers 410; it clears itself only after a completion run has replayed a
  # readable ledger and found nothing not erased. The row holds a closed reason and a random reference, never a
  # name: write that reference, your identity and the date in the off-host operator log.
  case "$ERASURE_LEDGER_OVERRIDE" in
    ledger_unreachable | ledger_corrupt | ledger_lost) ;;
    *)
      log_error "ERASURE_LEDGER_OVERRIDE must be one of: ledger_unreachable, ledger_corrupt, ledger_lost."
      exit 1
      ;;
  esac
  log_warn "The erasure ledger could not be replayed. Override requested: $ERASURE_LEDGER_OVERRIDE."
  log_warn "Erased documents' keys may be live again in this database; reads answer 410 until the ledger is replayed."
  if [[ "$IS_PROD" == "1" ]]; then
    confirm_tty "override erasure ledger $COMPOSE_PROJECT_NAME $STAMP" \
      "Type 'override erasure ledger $COMPOSE_PROJECT_NAME $STAMP' to accept that and proceed: "
  elif [[ "${RESTORE_YES:-}" != "1" ]]; then
    confirm_tty "$COMPOSE_PROJECT_NAME" "Type the project name ($COMPOSE_PROJECT_NAME) to override the ledger: "
  fi
  compose run --rm --no-deps -T php php bin/console documents:erasure:set-override "$ERASURE_LEDGER_OVERRIDE" \
    || { log_error "the override could not be recorded — the stack stays in recovery mode."; exit 1; }
  hold_reason=""
  log_warn "Override recorded. Write the reference above, your identity and today's date in the off-host operator log."
else
  log_error "RECOVERY MODE: the erasure ledger could not be replayed over the restored database."
  log_error "The stack stays stopped. Make the ledger readable and re-run this restore (it is repeatable), or accept the"
  log_error "loss with ERASURE_LEDGER_OVERRIDE=<ledger_unreachable|ledger_corrupt|ledger_lost> (docs/runbooks/documents-erasure-ledger.md)."
  exit 1
fi

log_info "Starting writers (${writers[*]}) …"
compose start "${writers[@]}"
writers_stopped=0

log_success "Restore of $STAMP complete."
# Said on every run because nothing in the database can say it: only Documents erasures have a ledger.
log_warn "Identity, bank-account and audit erasures confirmed after $STAMP are undone — the person's avatar included."
log_warn "So is every avatar or logo its owner removed or replaced since: the old picture is back, and no log lists those."
log_warn "Re-run each erasure from the off-host operator log now (docs/vps-deployment.md § Disaster-recovery readiness, gate 3)."
log_warn "A bank account needs its organization, which the log records beside the id: bank-account:gdpr:erase-subject <id> --organization=<organization id> --force."
log_warn "An entry whose command exits non-zero is NOT done: keep it open until you know why (same section)."
log_info "Smoke test: confirm the app answers and the recovery point's data is back (runbook: docs/vps-deployment.md § Backups)."
