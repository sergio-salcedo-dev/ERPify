# =============================================================================
# lib/hold.sh — an application a restore left closed
# =============================================================================
# Sourced by restore-prod.sh, open-prod.sh and backup-prod.sh, after BACKUP_DIR is set.
#
# RESTORE_HOLD is there from before a restore touches the database until it may be used again, so a run that is killed
# leaves it too. `restore-prod.sh` takes it away when nobody is back or nothing was changed, and `open-prod.sh` when
# somebody says that whoever is back has been dealt with. RESTORE_LIVE_STATE beside it means that the restore did not
# get as far as its list, and only another one finishes it. RESTORE_LISTED in it means that one did.
#
# shellcheck shell=bash
# shellcheck disable=SC2034

RESTORE_HOLD="$BACKUP_DIR/.restore-held"
RESTORE_LIVE_STATE="$BACKUP_DIR/.restore-live-state"
RESTORE_LISTED="listed"

# What nobody has deleted yet of the lists of who is back.
restore_lists() { find "$BACKUP_DIR" -maxdepth 1 -name 'undone-*.txt' | sort; }

# The services that serve or work: the scheduler too, when the stack has it, so ask Compose. Captured first, then
# searched: under pipefail a `grep -q` that exits on its first match can hand `compose config` a SIGPIPE, and a service
# that is there would read as absent.
restore_writers() {
  local services
  services="$(compose config --services)" || return
  printf '%s\n' php messenger_worker
  ! grep -x scheduler_worker <<< "$services" || return 0
}
