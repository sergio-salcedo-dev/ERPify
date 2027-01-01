#!/usr/bin/env bash
# =============================================================================
# backup-prod.sh — backup of the application state (Postgres + stored images)
# =============================================================================
#
# Produces a pair of artifacts in $BACKUP_DIR under one stamp:
#   db-<stamp>.dump        PostgreSQL logical dump (pg_dump -Fc, MVCC-consistent)
#   images-<stamp>.tar     the bytes of the images that dump has a row for (bank
#                          logos, user avatars; never a document's page previews)
#
# The dump is taken FIRST and decides what the archive holds. The two are not
# atomic: an image deleted between them is a row with no bytes at this stamp, and
# one uploaded between them is in neither. Sealed documents (`document_storage`)
# are NOT here: their backup is unprovisioned (docs/runbooks/documents-restore-proof.md).
#
# A run fails when the archive cannot be made or read back, and when a live image
# has no intact bytes in the store. Both are the LAST thing it says: retention and
# the offsite copy of what there is come first, so a broken image store never
# leaves the database without a copy off this host.
#
# Restore the same stamp with restore-prod.sh (runbook:
# docs/vps-deployment.md § Backups).
#
# Knobs (env):
#   BACKUP_DIR             target directory            (default /var/backups/erpify)
#   RETENTION_DAYS         local retention             (default 14)
#   BACKUP_MIN_FREE_MB     min free space preflight    (default 500)
#   PROD_ENV_FILE          compose secrets file        (default .env.prod.local)
#   COMPOSE_PROJECT_NAME   compose project             (default: from the env file, lib/prod-env.sh)
#   BACKUP_SYNC_CMD        optional offsite hook, run after a successful backup
#                          (a snapshot tool, never a mirror — see docs/vps-deployment.md § Offsite copy;
#                          exit 0 must mean the snapshot was committed offsite). It
#                          receives BACKUP_DB_FILE and BACKUP_IMAGES_FILE and must
#                          copy BOTH: a dump without its images does not restore.
#                          BACKUP_IMAGES_FILE is empty when no archive could be made
#   BACKUP_SHOW_LOST       1 prints the keys of the lost images, for the person who
#                          is going to repair them. Never from cron: an avatar's
#                          identifier is personal data, and that output is a log
#
# Usage: scripts/deploy/backup-prod.sh   (or `make backup.prod`)
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$REPO_ROOT"

ENV_FILE="${PROD_ENV_FILE:-.env.prod.local}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/erpify}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"
MIN_FREE_MB="${BACKUP_MIN_FREE_MB:-500}"
# shellcheck source=scripts/deploy/lib/prod-env.sh
source "$REPO_ROOT/scripts/deploy/lib/prod-env.sh"
export COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-$(prod_project_name "$ENV_FILE")}"

source "$REPO_ROOT/scripts/deploy/lib/common.sh"
# shellcheck source=scripts/deploy/lib/images.sh
source "$REPO_ROOT/scripts/deploy/lib/images.sh"

# —— Preflight ————————————————————————————————————————————————————————————
require_running_stack
command -v flock >/dev/null || { log_error "flock not found (util-linux)."; exit 1; }
images_require_tar

# A non-numeric RETENTION_DAYS makes the later `find -mtime` error out mid-run
# (after a successful dump) or silently prune nothing.
[[ "$RETENTION_DAYS" =~ ^[0-9]+$ ]] || { log_error "RETENTION_DAYS must be a non-negative integer (got '$RETENTION_DAYS')."; exit 1; }
[[ "$MIN_FREE_MB" =~ ^[0-9]+$ ]] || { log_error "BACKUP_MIN_FREE_MB must be a non-negative integer (got '$MIN_FREE_MB')."; exit 1; }

# Dumps contain business data — keep the dir and every artifact unreadable to
# other users. umask must precede mkdir so a freshly created BACKUP_DIR is not
# left world-traversable by the default 022 mask.
umask 077
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

# Normalise to an absolute, SYMLINK-RESOLVED path. `pwd` alone is logical, and `find` defaults to `-P`: given
# a symlink as its starting point it examines the link, not the directory behind it — so on a host where
# BACKUP_DIR was relocated the usual way (a link to a bigger disk) retention would match nothing, report
# success, and let the directory grow until the free-space preflight starts aborting backups days later.
BACKUP_DIR="$(cd "$BACKUP_DIR" && pwd -P)"
# shellcheck source=scripts/deploy/lib/hold.sh
source "$REPO_ROOT/scripts/deploy/lib/hold.sh"

# Prevent overlapping runs (a cron tick overrunning into the next, or a manual
# run racing cron — or a restore racing a backup; restore-prod.sh takes the same
# lock) from interleaving two dumps and from racing the retention prune.
# Non-blocking: a second run bails rather than queuing.
exec 9>"$BACKUP_DIR/.backup.lock"
flock -n 9 || { log_error "another backup/restore is already running (lock: $BACKUP_DIR/.backup.lock)."; exit 1; }

# Decide the artifact name only after the lock is held, so two runs can never
# pick the same name before one holds the lock. UTC: a local-time stamp repeats
# an hour at the DST fall-back, which would collide two artifacts.
STAMP="$(date -u +%F_%H%M%S)"

# Fail before dumping if the target filesystem is short on space: a dump that
# fills the disk leaves a half-written, unrestorable artifact.
avail_mb=$(($(df -Pk "$BACKUP_DIR" | awk 'NR==2 {print $4}') / 1024))
if (( avail_mb < MIN_FREE_MB )); then
  log_error "only ${avail_mb}MB free in $BACKUP_DIR (need ≥ ${MIN_FREE_MB}MB; tune BACKUP_MIN_FREE_MB)."
  exit 1
fi

db_file="$BACKUP_DIR/db-$STAMP.dump"
images_file="$BACKUP_DIR/images-$STAMP.tar"

# The lists of image identifiers and the archive until it is proven: gone on every
# exit, so a failed run leaves neither a list of people's pictures nor half an archive.
images_sweep_work "$BACKUP_DIR"
work_dir="$(mktemp -d "$BACKUP_DIR/.backup-work.XXXXXX")"
trap 'rm -rf "$work_dir"' EXIT
trap 'exit 130' INT TERM

# —— 1) PostgreSQL logical dump (consistent MVCC snapshot, no downtime) ———
log_info "Dumping database to $db_file …"
# The single quotes are load-bearing: $POSTGRES_USER and $POSTGRES_DB are the
# container's environment, expanded by the shell inside it. Expanding them here
# would pass the host's empty values.
# shellcheck disable=SC2016
compose exec -T database sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc' > "$db_file"

# Prove the dump is fully restorable (magic + full read-back), not just headed.
verify_dump "$db_file" || exit 1

# The byte count is the cheap smoke signal a cron log can be grepped or thresholded on: verify_dump proves
# the archive is readable, never that it holds what you expect, and an empty schema dumps clean. It is taken
# BEFORE anything is deleted, so a run that produced a suspicious artifact can be judged before retention has
# acted on its strength; `|| echo unknown` keeps a cosmetic value from aborting a run under `set -e` after a
# good dump and before the offsite sync. `stat` is exact and unpadded, unlike `wc -c`.
db_bytes=$(stat -c %s "$db_file" 2>/dev/null || echo unknown)
# A plain line as well as the decorated one: log_success emits unconditional ANSI colour, and the cron log
# this number exists to be compared in is a file, not a terminal.
echo "backup_bytes=$db_bytes"

# —— 2) Stored images ————————————————————————————————————————————————————
# Every byte is read back from the finished archive and compared with the digest
# its row holds. What the archive lacks is either gone from the application too, and
# then listed inside it so that a restore of this stamp expects the gap, or lost.
# Every step is guarded by hand: `set -e` is off inside a function that is tested.
images_lost=0
archive_images() {
  local lists="$work_dir/lists" needed_kib free_kib status=0
  mkdir "$lists" || return 1
  images_recover \
    || { log_error "the image volume could not be read, or not put back in one piece after a killed run."; return 1; }
  images_of_dump "$db_file" "$lists/kib" > "$lists/expected" || status=$?
  case "$status" in
    0) ;;
    2) log_error "the list of images could not be written in $BACKUP_DIR (is it full?)."; return 1 ;;
    *) log_error "the dump holds no readable list of images."; return 1 ;;
  esac
  needed_kib=$(( $(< "$lists/kib") + MIN_FREE_MB * 1024 )) || return 1
  free_kib="$(images_free_kib "$BACKUP_DIR")" || return 1
  if (( free_kib < needed_kib )); then
    log_error "the images need $((needed_kib / 1024))MB free in $BACKUP_DIR, margin included, and there are $((free_kib / 1024))MB."
    return 1
  fi
  images_archive "$lists/expected" > "$work_dir/images.tar" \
    || { log_error "the stored images could not be archived."; return 1; }
  images_of_archive "$work_dir/images.tar" > "$lists/archived" \
    || { log_error "the image archive could not be read back."; return 1; }
  LC_ALL=C comm -23 "$lists/expected" "$lists/archived" > "$lists/absent" || return 1

  # A deletion removes the bytes, then the row, hence the pause before the live rows are asked.
  : > "$lists/lost"
  if [[ -s "$lists/absent" ]]; then
    sleep 2
    images_live_keys > "$lists/live" || { log_error "the live images could not be listed."; return 1; }
    awk 'FILENAME == ARGV[1] { live[$0]; next } substr($0, 67) in live' "$lists/live" "$lists/absent" > "$lists/lost" || return 1
    awk 'FILENAME == ARGV[1] { live[$0]; next } !(substr($0, 67) in live)' "$lists/live" "$lists/absent" > "$lists/.deleted" || return 1
    if [[ -s "$lists/.deleted" ]]; then
      images_record_deleted "$work_dir/images.tar" "$lists" \
        || { log_error "the images deleted since the dump could not be recorded in the archive."; return 1; }
      log_info "$(images_count "$lists/.deleted") image(s) were deleted while the backup ran; the archive says so."
    fi
  fi
  mv "$work_dir/images.tar" "$images_file" || return 1

  images_lost=$(images_count "$lists/lost")
  echo "backup_images=$(images_count "$lists/archived") backup_images_lost=$images_lost"
  if (( images_lost > 0 )) && [[ "${BACKUP_SHOW_LOST:-}" == "1" ]]; then
    sed 's/^.\{66\}/lost: /' "$lists/lost"
  fi
}

log_info "Archiving the stored images to $images_file …"
if ! archive_images; then
  log_error "This stamp has no image archive. The run goes on, so that the database still reaches the offsite copy, and fails at the end."
  images_file=""
fi

# —— 3) Local retention ———————————————————————————————————————————————————
# Retention intentionally runs before offsite sync.
# Local backups are the source of truth; offsite storage is a secondary copy.
#
# It expires the two artifact kinds this script writes, and what a restore left here
# about who it let back in, which names people the dumps beside it name too. Nothing
# else: an archive goes with its dump, so no picture outlives the rows it was taken with. A
# $BACKUP_DIR holding an objects-<stamp>.tar.gz beside a dump is holding an
# archive no run here produces or expires: sweeping those is a one-off operator
# task, documented in docs/vps-deployment.md § Backups.
# A pipeline rather than a process substitution, so `pipefail` sees a `find` that failed instead of the loop
# reading zero lines and the run reporting success over a retention that degraded to a no-op. `-print0` is
# what makes a filename containing a newline impossible to split into two paths, the second of which would
# resolve relative to the repo root.
#
# What a restore listed goes with them, unless the application is still closed for it (lib/hold.sh).
expiring=(-name 'db-*.dump' -o -name 'images-*.tar')
[[ -e "$RESTORE_HOLD" ]] || expiring+=(-o -name 'undone-*.txt' -o -name "$(basename "$RESTORE_LIVE_STATE")")
find "$BACKUP_DIR" -maxdepth 1 \( "${expiring[@]}" \) -mtime +"$RETENTION_DAYS" -print0 |
  while IFS= read -r -d '' expired_artifact; do
    rm -f -- "$expired_artifact"
    log_info "Expired $expired_artifact"
    expired_name="$(basename "$expired_artifact")"
    if [[ "$expired_name" == db-*.dump ]]; then
      expired_stamp="${expired_name#db-}"
      rm -f -- "$BACKUP_DIR/images-${expired_stamp%.dump}.tar"
    fi
  done

# The detective half of the decision to stop expiring object archives: this script steps over them, so
# without a line here the only thing that knows they exist is a runbook nobody is prompted to read. They
# carry the same personal data as the dump, so an unbounded pile of them is a retention problem, not clutter.
orphan_objects=$(find "$BACKUP_DIR" -maxdepth 1 -name 'objects-*.tar.gz' -printf . 2>/dev/null | wc -c)
if (( orphan_objects > 0 )); then
  log_warn "$orphan_objects object archive(s) in $BACKUP_DIR that nothing here produces or expires."
  log_warn "They hold the same personal data as the dump — see docs/vps-deployment.md § Backups."
fi

log_success "Backup $STAMP written: $db_file ($db_bytes bytes)${images_file:+ and $images_file}"
ls -lh "$db_file" ${images_file:+"$images_file"}

# —— 4) Optional offsite sync ————————————————————————————————————————————
# The command may embed credentials/tokens — log a static line, never the value.
if [[ -n "${BACKUP_SYNC_CMD:-}" ]]; then
  if [[ "$BACKUP_SYNC_CMD" != *BACKUP_IMAGES_FILE* ]]; then
    log_warn "BACKUP_SYNC_CMD does not name BACKUP_IMAGES_FILE: unless something it calls does, the images are NOT copied offsite"
    log_warn "and this stamp will not restore from there (docs/vps-deployment.md § Schedule it)."
  fi
  log_info "Running offsite sync hook …"
  BACKUP_DB_FILE="$db_file" BACKUP_IMAGES_FILE="$images_file" sh -c "$BACKUP_SYNC_CMD"
  log_success "Offsite sync done."
fi

# —— 5) Verdict ———————————————————————————————————————————————————————————
# Last on purpose: a lost picture must turn the run red, and must not keep the
# database and every other image from reaching the offsite copy.
if [[ -z "$images_file" ]] || (( images_lost > 0 )); then
  if [[ -z "$images_file" ]]; then
    log_error "The stored images are NOT in this backup (the reason is above)."
  else
    log_error "$images_lost live image(s) have no intact bytes in the store: this backup cannot bring them back."
  fi
  log_error "Repair it now (docs/vps-deployment.md § A lost image): every run fails until then, and the last archive"
  log_error "here that is whole expires after RETENTION_DAYS=$RETENTION_DAYS days."
  exit 1
fi
