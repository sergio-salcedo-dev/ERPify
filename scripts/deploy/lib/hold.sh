# =============================================================================
# lib/hold.sh — an application a restore left closed
# =============================================================================
# Sourced by restore-prod.sh, open-prod.sh and backup-prod.sh, after BACKUP_DIR is set.
#
# RESTORE_HOLD is there from before a restore touches the database until it may be used again, so a run that is killed
# leaves it too. `restore-prod.sh` takes it away when nobody is back or nothing was changed, and `open-prod.sh` when
# somebody says that whoever is back has been dealt with. Its lines:
#
#   <compose project>   the one stack it holds: two that share a BACKUP_DIR are not each other's
#   listed | unfinished whether the restore reached its list of who is back. Only a listed one can be opened, and
#                       nothing else says it: another restore is what finishes the other
#   owed                only when unfinished: an earlier restore was listed, and nobody has said it was dealt with
#
# RESTORE_LIVE_STATE is what a restore that did not reach its list knew of the database before it.
#
# shellcheck shell=bash
# shellcheck disable=SC2034

RESTORE_HOLD="$BACKUP_DIR/.restore-held"
RESTORE_LIVE_STATE="$BACKUP_DIR/.restore-live-state"

restore_hold_project() { [[ ! -e "$RESTORE_HOLD" ]] || sed -n 1p "$RESTORE_HOLD"; }

restore_hold_is_listed() { [[ -e "$RESTORE_HOLD" && "$(sed -n 2p "$RESTORE_HOLD")" == listed ]]; }

# Whether nobody has said yet that an earlier restore was dealt with.
restore_hold_is_owed() {
  [[ -e "$RESTORE_HOLD" ]] || return 1
  restore_hold_is_listed || [[ "$(sed -n 3p "$RESTORE_HOLD")" == owed ]]
}

# $@ = the lines after the project
restore_hold_write() { printf '%s\n' "$COMPOSE_PROJECT_NAME" "$@" > "$RESTORE_HOLD"; }

# What opens the stack RESTORE_HOLD holds, ready to paste. $1 = its project, $2 = its env file
restore_opening_command() {
  printf 'BACKUP_DIR=%q PROD_ENV_FILE=%q COMPOSE_PROJECT_NAME=%q make restore.open\n' "$BACKUP_DIR" "$2" "$1"
}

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
