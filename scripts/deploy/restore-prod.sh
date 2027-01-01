#!/usr/bin/env bash
# =============================================================================
# restore-prod.sh — restore of the application state (Postgres + stored images)
# =============================================================================
#
# The inverse of backup-prod.sh: restores the db-<stamp>.dump and the
# images-<stamp>.tar produced by `make backup.prod`.
#
# DESTRUCTIVE: empties the live database and loads the dump into it, in one
# transaction, and replaces the whole image store with the archive's.
# It is meant first for the **restore drill and pre-prod verification** — prove a
# backup restores on the erpify.local rehearsal (project erpify-prodlocal)
# before you ever need it for real. The dump is fully verified up front, so a
# corrupt backup is caught before any live data is touched, and the run refuses
# to proceed without an explicit confirmation. A restore that changed nothing
# starts the writers again. One that replaced the database leaves the application in
# one of three ways:
# * open, when the comparison below says that nobody is back;
# * closed, when somebody is or nobody can say: `make restore.open` opens it once the
#   list is dealt with (open-prod.sh);
# * in recovery mode, which another restore ends: when the erasure ledger could not be
#   replayed over the restored database (until it is readable, or the documented
#   override is set), when that database could not be migrated or given its roles, when
#   the image store was not put beside it, when a run was cut short inside pg_restore
#   or before its list, and when it failed over writers that were already stopped.
#
# Images: the archive is read back against the dump, unpacked beside the live
# store and verified there BEFORE anything is stopped, and takes the store's place
# after pg_restore. A stamp whose archive is missing, or lacks an image its dump
# has a row for, is refused unless IMAGE_ARCHIVE_OVERRIDE names that very case.
# Page previews of documents are in no archive: their rows are dropped, and the
# preview route renders them again.
#
# Who may enter: a dump holds every organization, so whoever was erased, removed or
# suspended since is back in all of them. What the replaced database said is read
# before it is emptied and compared with the restored one (lib/access.sh). The list
# has facts and a command only for an account that had been secured: what to do about
# the rest, and in which order, is docs/vps-deployment.md § After a restore. It is
# kept in undone-<stamp>.txt in BACKUP_DIR, for whoever restores to delete once dealt
# with; backup-prod.sh deletes it after RETENTION_DAYS, as it does the dumps.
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
#   LIVE_STATE_OVERRIDE    live_unreadable — proceed although the live database could not be read, so that nobody will
#                          be able to say who this restore lets back in.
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
# shellcheck source=scripts/deploy/lib/terminal.sh
source "$REPO_ROOT/scripts/deploy/lib/terminal.sh"
# shellcheck source=scripts/deploy/lib/images.sh
source "$REPO_ROOT/scripts/deploy/lib/images.sh"
# shellcheck source=scripts/deploy/lib/database.sh
source "$REPO_ROOT/scripts/deploy/lib/database.sh"
# shellcheck source=scripts/deploy/lib/access.sh
source "$REPO_ROOT/scripts/deploy/lib/access.sh"

list_stamps() {
  find "$BACKUP_DIR" -maxdepth 1 -name 'db-*.dump' -printf '%f\n' 2>/dev/null \
    | sed -E 's/^db-(.*)\.dump$/\1/' | sort
}

# —— Preflight ————————————————————————————————————————————————————————————
require_running_stack
command -v flock >/dev/null || { log_error "flock not found (util-linux)."; exit 1; }
images_require_tar
case "${LIVE_STATE_OVERRIDE:-}" in
  "" | live_unreadable) ;;
  *) log_error "LIVE_STATE_OVERRIDE can only be live_unreadable. Nothing was changed."; exit 1 ;;
esac
[[ -d "$BACKUP_DIR" ]] || { log_error "BACKUP_DIR '$BACKUP_DIR' does not exist."; exit 1; }

# Normalise to an absolute path so the lock file, the dump and every logged path
# name the same directory whatever the caller passed in.
BACKUP_DIR="$(cd "$BACKUP_DIR" && pwd -P)"
# shellcheck source=scripts/deploy/lib/hold.sh
source "$REPO_ROOT/scripts/deploy/lib/hold.sh"

held_project="$(restore_hold_project)"
if [[ -n "$held_project" && "$held_project" != "$COMPOSE_PROJECT_NAME" ]]; then
  log_error "$BACKUP_DIR has a restore of another stack that nobody has finished: project '$held_project', and this one is"
  log_error "'$COMPOSE_PROJECT_NAME'. Finish that one, or give each its own BACKUP_DIR. Nothing was changed."
  exit 1
fi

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
live_state="$RESTORE_LIVE_STATE"
live_state_is_new=0
hold_is_new=0
# To a name no run reads back and every run names as still owed.
set_live_state_aside() {
  local aside
  aside="$BACKUP_DIR/undone-unlisted-$(date '+%Y-%m-%d_%H%M%S').txt"
  mv "$live_state" "$aside" || { log_error "$live_state could not be renamed."; return 1; }
  log_warn "A restore ended without the list of who is back. What it knew of the database before it is in"
  log_warn "$aside, to be read by hand (docs/vps-deployment.md § After a restore)."
}
restart_writers() {
  [[ "$writers_stopped" == "1" ]] || return 0
  if [[ -n "$hold_reason" ]]; then
    log_warn "RECOVERY MODE: ${writers[*]} stay stopped — $hold_reason."
    log_warn "Clear the cause and re-run the restore (it is repeatable); the ledger's override is in docs/runbooks/documents-erasure-ledger.md."
    return 0
  fi
  # Before a word is said, because saying it can fail or wait for ever.
  local said
  if said="$(compose start "${writers[@]}" 2>&1)"; then
    log_info "Writers restarted (${writers[*]})."
  else
    log_error "$said"
    log_error "could not restart writers — start them manually: 'compose start ${writers[*]}'."
  fi
  # Once the application runs, what was live before says nothing of today.
  [[ "$live_state_is_new" == "0" ]] || rm -f "$live_state"
}
on_exit() {
  set +e
  trap '' INT TERM
  survive_the_terminal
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
  log_warn "  6. EVERY organization goes back to '$STAMP', not only the one that asked: people erased, removed or suspended"
  log_warn "     since can enter again, and an organization created since is deleted. Its administrators know the moment."
  log_warn "  7. You are on the correct host (project '$COMPOSE_PROJECT_NAME')."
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
  log_warn "  • the database is emptied and loaded from db-$STAMP.dump"
  log_warn "  • EVERY organization goes back to that moment: people erased, removed or suspended since can enter again"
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
# Once the writers are down, an exit that changed nothing MUST bring them back: a
# failure otherwise leaves the app headless. The trap does it, unless `hold_reason`
# says why they may not come back. It is set in two places.
# * Before stopping: writers that are ALREADY stopped are not this run's to start on
#   a failure. An earlier restore may be holding them over a database with no ledger
#   replayed, and a pg_restore that fails rolls back to THAT database.
# * Before pg_restore: a signal is only acted on once the child has ended, when the
#   transaction may have committed, so an interrupted pg_restore has an unknown
#   outcome. Only its own refusal (exit 75 below) proves the rollback, and then the
#   writers come back like after any other failure, unless they were stopped before.
#
# From there each step names what is still missing, and the writers stay stopped over
# that database until nothing is: the ledger, because a key destroyed after the backup
# is live again in it; its pictures, because another stamp's are no recovery point; and
# the list, because whoever was erased, removed or suspended since can enter again the
# moment php answers. Nothing is served, scanned or swept over it meanwhile.
# RESTORE_HOLD says the same on the disk, for a run that is killed and for whoever
# starts the stack next.
mapfile -t writers < <(restore_writers)
(( ${#writers[@]} > 0 )) || { log_error "Compose could not say which services the stack has. Nothing was changed."; exit 1; }

inherited_hold=""
# A one-off container (the ledger replay is one) carries its service's name and is no writer.
if [[ "$(compose ps --status running --status restarting --format '{{.Label "com.docker.compose.oneoff"}}' "${writers[@]}")" != *False* ]]; then
  inherited_hold="the stack was already stopped when this run began"
  log_warn "The writers are already stopped: only a complete restore starts them."
fi
hold_reason="$inherited_hold"

log_info "Stopping writers (${writers[*]}) …"
survive_the_terminal
writers_stopped=1
aloud compose stop "${writers[@]}"

# —— Who may enter, before nobody can say it ———————————————————————————————————
# Kept outside the work directory until the list is made: a run that ends in recovery mode is run again, and by then
# the live database is the dump. What the first run saved holds only while no writer has started since, which is what
# its first line is for. A stack that was taken down cannot say it, and is read as one that ran.
#
# A database that cannot be read stops the run here, where nothing is lost yet and the writers come back: this is the
# last moment at which the list can be had, and only a person can say that it is not needed. Accepted, it is written
# down, or the next run would read the dump as what was live and find that nobody came back.
writers_started() {
  local ids
  ids="$(compose ps -a --format '{{.Label "com.docker.compose.oneoff"}} {{.ID}}' "${writers[@]}" | sed -n 's/^False //p')"
  [[ -n "$ids" ]] || return 0
  # shellcheck disable=SC2086
  docker inspect --format '{{.Id}} {{.State.StartedAt}}' $ids | sort | tr '\n' ' '
}
started="$(writers_started)" || started=""
if [[ -f "$live_state" ]]; then
  if [[ -n "$inherited_hold" && -n "$started" && "$(head -n 1 "$live_state")" == "writers"$'\t'"$started" ]]; then
    log_info "The restored database will be compared with what an earlier run saved on $(date -r "$live_state" '+%F %T %Z')."
  elif ! set_live_state_aside; then
    log_error "What it holds is of an earlier moment, and this run would take it for what is live. Nothing was changed."
    exit 1
  fi
fi
if [[ ! -f "$live_state" ]]; then
  if live="$(access_state)"; then
    :
  elif [[ "${LIVE_STATE_OVERRIDE:-}" == live_unreadable ]]; then
    live="unread"
    log_warn "The live database could not be read: this restore will not be able to say who it lets back in."
  else
    log_error "the live database could not be read, so nobody would know who this restore lets back in. Nothing was changed."
    log_error "If it is lost, LIVE_STATE_OVERRIDE=live_unreadable restores without that list (docs/vps-deployment.md § Restore)."
    exit 1
  fi
  if ! printf 'writers\t%s\n%s\n' "$started" "$live" > "$work_dir/live" || ! mv "$work_dir/live" "$live_state"; then
    log_error "could not write in $BACKUP_DIR (is it full?). Nothing was changed."
    exit 1
  fi
  live_state_is_new=1
fi

# One transaction, whatever schema the live database has (lib/database.sh): an error leaves it as it was.
log_info "Restoring database from $db_file …"
hold_reason="the outcome of pg_restore is unknown"
# What the hold says now is put back if nothing changes. Meanwhile it says that this restore is not finished: one that
# was listed would be opened over a database this one leaves half done.
earlier_is_owed=0
! restore_hold_is_owed || earlier_is_owed=1
[[ -e "$RESTORE_HOLD" ]] || hold_is_new=1
earlier_hold="$(cat "$RESTORE_HOLD" 2>/dev/null)" || true
put_hold_back() {
  if [[ "$hold_is_new" == "1" ]]; then rm -f "$RESTORE_HOLD"; else printf '%s\n' "$earlier_hold" > "$RESTORE_HOLD"; fi
}
unfinished=(unfinished)
(( earlier_is_owed == 0 )) || unfinished+=(owed)
if ! restore_hold_write "${unfinished[@]}"; then
  put_hold_back || true
  hold_reason="$inherited_hold"
  log_error "could not write in $BACKUP_DIR (is it full?). Nothing was changed."
  exit 1
fi
status=0
aloud compose exec -T database sh -c "$DATABASE_RESTORE" < "$db_file" || status=$?
if (( status == 75 )); then
  hold_reason="$inherited_hold"
  [[ "$live_state_is_new" == "0" ]] || rm -f "$live_state"
  put_hold_back || log_error "could not write in $BACKUP_DIR (is it full?): only another complete restore opens the application."
  log_error "pg_restore failed and rolled back: the database is what it was before this run."
  exit 1
elif (( status != 0 )); then
  log_error "pg_restore was cut short (exit $status): the database may or may not be the dump's."
  exit 1
fi
# From here the database is the dump's, whatever the ledger says.
hold_reason="the image store was not put beside the restored database"
# Asked now: what comes next writes events of its own.
backup_latest="$(access_ask "$ACCESS_LATEST")" || backup_latest=""

# —— Images —————————————————————————————————————————————————————————————————
# A preview's row promises bytes no archive holds, and it is a copy the original can always produce again.
log_info "Dropping the page previews of the restored database (rendered again on their next view) …"
# shellcheck disable=SC2016
aloud compose exec -T database sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -q -c "DELETE FROM image WHERE origin_id IS NOT NULL"' < /dev/null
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
if ! aloud compose run --rm --no-deps -T php php bin/console database:roles:assert --no-interaction; then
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
if aloud compose run --rm --no-deps -T php php bin/console documents:erasure:replay-ledger; then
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
  aloud compose run --rm --no-deps -T php php bin/console documents:erasure:set-override "$ERASURE_LEDGER_OVERRIDE" \
    || { log_error "the override could not be recorded — the stack stays in recovery mode."; exit 1; }
  log_warn "Override recorded. Write the reference above, your identity and today's date in the off-host operator log."
else
  log_error "RECOVERY MODE: the erasure ledger could not be replayed over the restored database."
  log_error "The stack stays stopped. Make the ledger readable and re-run this restore (it is repeatable), or accept the"
  log_error "loss with ERASURE_LEDGER_OVERRIDE=<ledger_unreachable|ledger_corrupt|ledger_lost> (docs/runbooks/documents-erasure-ledger.md)."
  exit 1
fi

# —— Who is back ————————————————————————————————————————————————————————————————
# Neither a full disk nor a lost terminal may hide it. Whatever fails here, the answer is that nobody knows who is back.
hold_reason="the list of who is back was not made"
set +e
# `compared`: 0, yes; 3, there was nothing to compare with; 1, it failed.
undone_file="$BACKUP_DIR/undone-$STAMP.txt"
mapfile -t owed < <(restore_lists)
compared=0
undone=""
if [[ "$(tail -n 1 "$live_state")" != end ]]; then
  compared=3
elif restored="$(access_state)"; then
  undone="$(access_differences "$live_state" <(printf '%s\n' "$restored"))" || compared=$?
  if (( compared != 0 )); then
    undone=""
    (( compared == 3 )) || compared=1
  fi
else
  compared=1
fi
list_of_differences() {
  local live_latest
  live_latest="$(grep -m 1 '^latest' "$live_state" || true)"
  echo "== Restore of $STAMP, run on $(date '+%F %T %Z')"
  if [[ -z "$backup_latest" ]]; then
    echo "WHICH DATABASE IS THE NEWER ONE IS NOT KNOWN: people below may simply have joined since; erase nobody on the strength of it."
  elif [[ "$backup_latest" > "$live_latest" ]]; then
    echo "THIS RESTORE GOES FORWARD: the backup is newer than the database it replaced (last entry ${backup_latest#*$'\t'} UTC, against"
    echo "${live_latest#*$'\t'} UTC). People below may simply have joined since: erase nobody on the strength of it."
  fi
  echo "What differs between the two databases, and never why. What to do, in which order and with which commands:"
  echo "docs/vps-deployment.md § After a restore. Beyond the accounts secured or whose factor was reset, if it names any, it does"
  echo "not have what else came back or went: passwords, second factors, recovery secrets and sessions, avatars and logos, bank"
  echo "accounts erased, trails erased with audit:gdpr:erase, and business data."
  echo "This file holds ids of people. Delete it when nothing in it is owed."
  echo
  printf '%s\n' "$undone"
}

# Said on every run, because the rows that said it went with the rest: only Documents erasures have a ledger.
log_warn "EVERY organization is back at $STAMP. What each did since is undone, and so are the rows of its trail:"
log_warn "  - people erased or removed can enter again, with the password and the picture they had; so can suspended ones;"
log_warn "  - an account secured since has the password it was taken from, and a second factor reset since is there again;"
log_warn "  - an ADMIN role taken away is back, and a withdrawn invitation works again until it expires;"
log_warn "  - an organization created since is gone, and so is the account of whoever joined any of them since;"
log_warn "  - a bank account erased since is back; an avatar or logo removed or replaced since is too, and no log lists those."
log_warn "Tell the administrators of each organization that moment: only they know what they did from the screen."
if [[ -n "$undone" ]]; then
  list="$(list_of_differences)"
  printf '%s\n\n' "$list" 2>/dev/null >> "$undone_file"
  kept=$?
  printf '%s\n' "$list"
  if (( kept == 0 )); then
    log_warn "It is kept in $undone_file. Delete that file when nothing in it is owed."
  else
    log_error "the list above could not be written to $undone_file (is it full?): copy it from here."
    compared=1
  fi
elif (( compared == 3 )); then
  log_warn "Who is back could not be compared: the replaced database was not read, or holds none of these organizations."
elif (( compared == 1 )); then
  log_warn "Who is back could not be compared."
elif (( ${#owed[@]} == 0 )) && (( earlier_is_owed == 0 )); then
  log_success "Nobody came back: whoever may enter now could enter the database this one replaced."
else
  log_warn "Nothing differs from the database this one replaced, which says nothing of the restores before it."
fi
if (( ${#owed[@]} > 0 )); then
  log_warn "Earlier restores left lists that nobody has deleted, so what they say is still owed:"
  printf '    %s\n' "${owed[@]}"
fi
# The hold first: with the saved state gone, it is what says that a list was owed.
closed_because=""
if [[ -n "$undone" ]]; then
  closed_because="the people of the list above can enter again"
elif (( compared != 0 )); then
  closed_because="nobody can say who can enter again"
elif (( ${#owed[@]} > 0 )) || (( earlier_is_owed == 1 )); then
  closed_because="nobody has said that an earlier restore was dealt with"
fi
if [[ -n "$closed_because" ]]; then
  restore_hold_write listed || { log_error "could not write in $BACKUP_DIR (is it full?)."; exit 1; }
fi
# With no organization in common nobody was listed either, and it may be this installation's after it lost all of them.
if (( compared == 1 )) || { (( compared == 3 )) && grep -q '^organization' "$live_state"; }; then
  set_live_state_aside
else
  rm -f "$live_state"
fi
log_warn "Now follow docs/vps-deployment.md § After a restore, in its order: the wrong one erases the account of somebody who works"
log_warn "elsewhere since. The off-host operator log holds what no list has. Repeat each entry of these there:"
log_warn "  iam:invitation:revoke, identity:membership:demote, identity:membership:remove, bank-account:gdpr:erase-subject,"
log_warn "  each with --organization=<organization id>; identity:account:secure, identity:gdpr:erase-subject and audit:gdpr:erase,"
log_warn "  with the id alone; and identity:second-factor:reset, with the address."
log_warn "An entry whose command exits non-zero is NOT done: keep it open until you know why (same document, gate 3)."

if [[ -n "$closed_because" ]]; then
  writers_stopped=0
  log_success "Restore of $STAMP complete."
  log_warn "THE APPLICATION IS CLOSED: ${writers[*]} stay stopped, because $closed_because."
  mapfile -t owed < <(restore_lists)
  if (( ${#owed[@]} > 0 )); then
    log_warn "Delete each of these once nothing in it is owed:"
    printf '    %s\n' "${owed[@]}"
  else
    log_warn "There is no list: the off-host operator log and the administrators of each organization are what you have."
  fi
  log_warn "Until then, run each command of that procedure in a container of its own, which publishes nothing:"
  log_warn "  $(compose_command_line) run --rm --no-deps -T php php bin/console <command>"
  log_warn "And then open it:"
  log_warn "  $(restore_opening_command "$COMPOSE_PROJECT_NAME" "$ENV_FILE")"
  exit 0
fi

hold_reason=""
rm -f "$RESTORE_HOLD" || exit 1
log_info "Starting writers (${writers[*]}) …"
aloud compose start "${writers[@]}" || exit 1
writers_stopped=0

log_success "Restore of $STAMP complete."
log_info "Smoke test: confirm the app answers and the recovery point's data is back (runbook: docs/vps-deployment.md § Backups)."
