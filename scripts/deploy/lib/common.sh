# =============================================================================
# lib/common.sh — shared helpers for the backup/restore scripts
# =============================================================================
# Sourced by backup-prod.sh and restore-prod.sh. The caller must already have
# cd'd to the repo root, sourced lib/prod-env.sh (compose() takes its overlay
# list from prod_compose_files) and set COMPOSE_PROJECT_NAME and ENV_FILE before
# invoking compose()/require_running_stack()/verify_dump().
#
# Not executable on its own; meant for `source`.
#
# No shebang, so shellcheck cannot infer the dialect: both callers are bash and
# the helpers below use bash-only constructs, so name it rather than let the
# analysis fall back to an unknown shell.
# shellcheck shell=bash

RED='\033[0;31m'; GREEN='\033[0;32m'; BLUE='\033[0;34m'; YELLOW='\033[0;33m'; NC='\033[0m'
log_info()    { echo -e "${BLUE}ℹ ${*}${NC}" || true; }
log_success() { echo -e "${GREEN}✔ ${*}${NC}" || true; }
log_warn()    { echo -e "${YELLOW}! ${*}${NC}" || true; }
log_error()   { echo -e "${RED}✗ ${*}${NC}" >&2 || true; }

compose() {
  local files
  read -ra files <<< "$(prod_compose_files "$ENV_FILE")"
  docker compose -p "$COMPOSE_PROJECT_NAME" --env-file "$ENV_FILE" "${files[@]}" "$@"
  return $?
}

# The command line compose() runs, ready to paste before a sub-command.
compose_command_line() {
  local files
  read -ra files <<< "$(prod_compose_files "$ENV_FILE")"
  printf 'docker compose -p %q --env-file %q %s\n' "$COMPOSE_PROJECT_NAME" "$ENV_FILE" "${files[*]}"
}

# Preflight of every script: repo root, env file and docker.
require_compose() {
  [[ -f compose.yaml ]] || { log_error "Run from the repo root (compose.yaml not found)."; exit 1; }
  [[ -f "$ENV_FILE" ]] || { log_error "$ENV_FILE not found — see 'make prod.env.check'."; exit 1; }
  command -v docker >/dev/null || { log_error "docker not found."; exit 1; }
}

# The same, and a RUNNING database service (a created/exited/restarting container has an id too but
# cannot answer pg_dump/pg_restore).
require_running_stack() {
  require_compose

  if [[ -z "$(compose ps --status running -q database)" ]]; then
    log_error "database service is not running (project '$COMPOSE_PROJECT_NAME'). To start it alone, and nobody can enter meanwhile:"
    log_error "  $(compose_command_line) up --detach --wait database"
    exit 1
  fi

  return 0
}

# Prove a pg_dump custom-format archive is fully restorable. The PGDMP magic
# rules out an empty/garbage file; `pg_restore -f /dev/null` then reads and
# decompresses the WHOLE archive (TOC + every data block) so a dump truncated in
# its data section is rejected here — `pg_restore -l` only parses the leading TOC
# and would pass such a file. Runs in the database container; reads the host file
# over stdin and emits no SQL anywhere (no -d), so it has no side effects.
# $1 = path to the db-<stamp>.dump file.
verify_dump() {
  local file="$1"
  head -c 5 "$file" | LC_ALL=C grep -qa 'PGDMP' \
    || { log_error "$file is not a pg_dump custom archive."; return 1; }
  compose exec -T database pg_restore -f /dev/null > /dev/null 2>&1 < "$file" \
    || { log_error "$file is unreadable by pg_restore (truncated/corrupt)."; return 1; }
}
