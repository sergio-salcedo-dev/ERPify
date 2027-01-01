#!/usr/bin/env bash
# =============================================================================
# open-prod.sh — opens an application a restore left closed
# =============================================================================
#
# restore-prod.sh leaves php, messenger_worker and the scheduler stopped when it lists people who are back, and when it
# cannot say whether anybody is. Running this is how whoever restored says that they have been dealt with
# (docs/vps-deployment.md § After a restore). It refuses while one of those lists is still there, and while the last
# restore did not finish: another one is then what the database needs.
#
# --check starts nothing: it exits 1 while a restore holds the application. The make targets that start the production
# stack ask it first. `docker compose up`, `start` and `restart` run by hand do not.
#
# Knobs (env), the same values the restore ran with:
#   BACKUP_DIR             where the restore left its lists  (default /var/backups/erpify)
#   PROD_ENV_FILE          compose secrets file              (default .env.prod.local)
#   COMPOSE_PROJECT_NAME   compose project                   (default: from the env file, lib/prod-env.sh)
#
# Usage: make restore.open
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$REPO_ROOT"

ENV_FILE="${PROD_ENV_FILE:-.env.prod.local}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/erpify}"
source "$REPO_ROOT/scripts/deploy/lib/common.sh"
# shellcheck source=scripts/deploy/lib/hold.sh
source "$REPO_ROOT/scripts/deploy/lib/hold.sh"

# shellcheck source=scripts/deploy/lib/prod-env.sh
source "$REPO_ROOT/scripts/deploy/lib/prod-env.sh"
export COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-$(prod_project_name "$ENV_FILE")}"
held_project="$(restore_hold_project 2>/dev/null)" || held_project=""

if [[ "${1:-}" == --check ]]; then
  if [[ -d "$BACKUP_DIR" && ! -x "$BACKUP_DIR" ]]; then
    log_warn "$BACKUP_DIR cannot be read by this user, so whether a restore holds the application is not known."
  elif [[ -n "$held_project" && "$held_project" != "$COMPOSE_PROJECT_NAME" ]]; then
    log_warn "A restore holds another stack closed ($RESTORE_HOLD): project '$held_project', and not '$COMPOSE_PROJECT_NAME'."
  elif [[ -e "$RESTORE_HOLD" ]]; then
    log_error "A restore holds the application of project '$COMPOSE_PROJECT_NAME' closed ($RESTORE_HOLD), and this would open it."
    log_error "Finish docs/vps-deployment.md § After a restore, and then:"
    log_error "  $(restore_opening_command "$COMPOSE_PROJECT_NAME" "$ENV_FILE")"
    exit 1
  fi
  exit 0
fi

# shellcheck source=scripts/deploy/lib/terminal.sh
source "$REPO_ROOT/scripts/deploy/lib/terminal.sh"

require_compose
[[ -d "$BACKUP_DIR" ]] || { log_error "BACKUP_DIR '$BACKUP_DIR' does not exist."; exit 1; }
# The lock of restore-prod.sh and backup-prod.sh: a restore may be running.
exec 9>"$BACKUP_DIR/.backup.lock"
flock -n 9 || { log_error "a backup or restore is running (lock: $BACKUP_DIR/.backup.lock)."; exit 1; }

if [[ ! -e "$RESTORE_HOLD" ]]; then
  log_error "No restore holds the application closed in $BACKUP_DIR. Nothing was started."
  exit 1
fi
if [[ -n "$held_project" && "$held_project" != "$COMPOSE_PROJECT_NAME" ]]; then
  log_error "The restore in $BACKUP_DIR is of project '$held_project', and not of '$COMPOSE_PROJECT_NAME'. Nothing was started."
  exit 1
fi
if [[ -e "$RESTORE_LIVE_STATE" ]] || ! restore_hold_is_listed; then
  log_error "The last restore did not finish, so the database may hold keys of erased documents, or not be the dump's."
  log_error "Nothing was started. Run the restore again (it is repeatable)."
  exit 1
fi
mapfile -t owed < <(restore_lists)
if (( ${#owed[@]} > 0 )); then
  log_error "These lists of who is back are still there. Nothing was started:"
  printf '    %s\n' "${owed[@]}" >&2
  log_error "Delete each one when nothing in it is owed (docs/vps-deployment.md § After a restore)."
  exit 1
fi

log_info "Opening the application (project '$COMPOSE_PROJECT_NAME') …"
survive_the_terminal
# The whole stack, and `up` and not `start`: it may have been taken down meanwhile, and `pwa` is nobody's dependency.
if ! aloud compose up --detach --no-build; then
  log_error "The stack did not start whole. What is running now, and whoever reaches php can already enter:"
  compose ps --status running --services | sed 's/^/    /' >&2 || true
  log_error "$RESTORE_HOLD stays, so the make targets still refuse. Correct the cause (it is above) and run this again."
  exit 1
fi
rm -f "$RESTORE_HOLD"
log_success "The application is open."
