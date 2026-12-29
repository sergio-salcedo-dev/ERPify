#!/usr/bin/env bash
# =============================================================================
# lib/prod-env.sh — the one reader of a prod env file and the compose files
# =============================================================================
# make/config.mk, make/deploy.mk (prod.env.check), deploy-local.sh, lib/common.sh,
# backup-prod.sh and restore-prod.sh all ask this file, so the project they act
# on, the overlays they load, the host they treat as production and the keys
# they require cannot drift apart; the ProdEnv*GateTest family executes it.
#
#   profile <env-file>                internal | public — the site TLS mode
#   project <env-file> [<root>]       the compose project a prod stack runs as
#   compose-files <env-file>          the -f list the prod stack loads
#   published-ports <env-file>        host ports it publishes, as <port>/<proto>
#   server-is-local <env-file>        exit 0 iff every SERVER_NAME host is local
#   required-keys [<root>]            every key compose aborts without
#   value <key> <env-file>            the value Compose would use; exit 1 if absent
#   check <env-file> [<root>]         refuse a file Compose would run wrongly
#
# Values are read the way Compose reads an env file: an optional `export ` and
# leading blanks are ignored, `=` or `:` separates the key, the LAST occurrence
# wins, an unquoted value loses a ` # comment` (a `#` after whitespace), a quoted
# one keeps what is inside its quotes. Two things are refused by `check` rather
# than modelled: a key declared twice, and a `$` outside single quotes, which
# Compose would interpolate. A variable exported in the calling shell beats the
# file for Compose, and does here too for the TLS profile and the published
# ports — `value`, `server-is-local` and `check` read the file alone.
#
# Sourced for its functions, or run with a subcommand.

PROD_ENV_LIB_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROD_ENV_ROOT_DEFAULT="$(cd "$PROD_ENV_LIB_DIR/../../.." && pwd)"

# The prod stack's compose files, base first; the rehearsal overlay is added on
# top by prod_compose_files when the profile is internal.
PROD_COMPOSE_BASE=(compose.yaml compose.prod.yaml)
PROD_COMPOSE_REHEARSAL=compose.rehearsal.yaml

# Optional knobs prod.env.check validates when set; each is a `*_MEM_LIMIT` the
# prod stack or the rehearsal overlay interpolates.
PROD_MEM_KNOBS=(PHP_MEM_LIMIT PWA_MEM_LIMIT DB_MEM_LIMIT WORKER_MEM_LIMIT SCHEDULER_MEM_LIMIT REHEARSAL_MAILPIT_MEM_LIMIT)

# Mirrors SecuritySenderAddress::UNDELIVERABLE_DOMAINS and its no-reply refusal,
# which otherwise fire only at send time.
PROD_UNDELIVERABLE_DOMAINS=(test example invalid localhost local)
# The roles compose names itself, and the passwords compose.yaml falls back to for a development stack.
PROD_RESERVED_DATABASE_ROLES=(erpify_app erpify_sweep)
PROD_COMMITTED_DATABASE_PASSWORDS=(erpify_password erpify_app_password erpify_sweep_password)

# The shortest APP_SECRET a deployment may run under: what `openssl rand -hex 16` yields. The container
# entrypoint refuses the same floor at start, and ApplicationSecretGuardGateTest holds the two equal.
PROD_APP_SECRET_FLOOR=32

PROD_ENV_KEY_PREFIX='^[[:space:]]*(export[[:space:]]+)?'
PROD_ENV_KEY_SEPARATOR='[[:space:]]*[=:]'

# The raw text after the separator on the LAST line declaring <key>.
prod_env_raw() {
  local key="$1" file="$2" line
  [[ -r "$file" ]] || return 1
  line="$(grep -E "${PROD_ENV_KEY_PREFIX}${key}${PROD_ENV_KEY_SEPARATOR}" "$file" 2>/dev/null | tail -n1)"
  [[ -n "$line" ]] || return 1
  line="$(printf '%s' "$line" | sed -E "s/${PROD_ENV_KEY_PREFIX}${key}${PROD_ENV_KEY_SEPARATOR}//")"
  printf '%s\n' "${line%$'\r'}"
  return 0
}

prod_env_value() {
  local raw value
  raw="$(prod_env_raw "$1" "$2")" || return 1
  value="${raw#"${raw%%[![:space:]]*}"}"
  if [[ "$value" =~ ^\"([^\"]*)\"[[:space:]]*(#.*)?$ ]] || [[ "$value" =~ ^\'([^\']*)\'[[:space:]]*(#.*)?$ ]]; then
    value="${BASH_REMATCH[1]}"
  else
    value="$(printf '%s' "$raw" | sed -E -e 's/[[:space:]]+#.*$//' -e 's/^[[:space:]]+//' -e 's/[[:space:]]+$//')"
  fi
  printf '%s\n' "$value"
  return 0
}

# Every key <file> declares more than once — any key, not a list of them.
prod_env_duplicates() {
  [[ -r "$1" ]] || return 0
  grep -oE "${PROD_ENV_KEY_PREFIX}[A-Za-z_][A-Za-z0-9_]*${PROD_ENV_KEY_SEPARATOR}" "$1" \
    | sed -E -e 's/^[[:space:]]*(export[[:space:]]+)?//' -e 's/[[:space:]]*[=:]$//' \
    | sort | uniq -d
  return 0
}

# The keys among <key>… whose value Compose would interpolate: a `$` outside
# single quotes.
prod_env_interpolated() {
  local file="$1" key raw
  shift
  for key in "$@"; do
    raw="$(prod_env_raw "$key" "$file" 2>/dev/null)" || continue
    raw="${raw#"${raw%%[![:space:]]*}"}"
    [[ "$raw" == \'* ]] && continue
    [[ "$raw" == *'$'* ]] && echo "$key"
  done
  return 0
}

# compose.prod.yaml reads `${CADDY_SERVER_EXTRA_DIRECTIVES-tls internal}`: an
# ABSENT key means `tls internal`, an EMPTY one means public ACME. No readable
# file means no profile to infer, so the historical public reading is kept.
prod_tls_profile() {
  local file="$1" directives
  if [[ -n "${CADDY_SERVER_EXTRA_DIRECTIVES+set}" ]]; then
    directives="$CADDY_SERVER_EXTRA_DIRECTIVES"
  elif [[ ! -r "$file" ]]; then
    echo public
    return 0
  elif ! directives="$(prod_env_value CADDY_SERVER_EXTRA_DIRECTIVES "$file")"; then
    directives="tls internal"
  fi
  if [[ "$directives" =~ (^|[[:space:]])tls[[:space:]]+internal($|[[:space:]]) ]]; then
    echo internal
  else
    echo public
  fi
  return 0
}

# The project a checkout's own stacks run as: `erpify` in the primary checkout,
# `erpify-<slug>` in a linked worktree — the rule make/config.mk applies to dev.
# Read from the checkout's SHAPE, never by running git: `.git` is a directory in
# a primary checkout and a `gitdir:` file in a linked worktree. Running git would
# make the answer depend on who runs it — as root over a checkout another user
# owns, git refuses ("dubious ownership"), which is how a nightly backup cron
# runs — and lifting that refusal would have root read that user's git config.
# No `.git` at all is no checkout and keeps `erpify`; a `.git` file that is not
# a readable `gitdir:` pointer FAILS, because guessing `erpify` there is
# guessing the primary's project.
prod_checkout_project() {
  local root="${1:-$PROD_ENV_ROOT_DEFAULT}" slug
  if [[ -d "$root/.git" || ! -e "$root/.git" ]]; then
    echo erpify
    return 0
  fi
  if ! grep -qE '^gitdir: ' "$root/.git" 2>/dev/null; then
    echo "prod-env.sh: $root/.git is neither a directory nor a readable gitdir: pointer — set COMPOSE_PROJECT_NAME explicitly" >&2
    return 1
  fi
  slug="$(basename "$(cd "$root" && pwd -P)" | tr '[:upper:]' '[:lower:]' | tr -c 'a-z0-9' '-' | sed -E 's/^-+|-+$//g')"
  echo "erpify-${slug}"
  return 0
}

# The rehearsal runs as its own project because on a dev machine the checkout's
# project is dev's, and sharing it hands prod dev's volumes (Postgres applies
# POSTGRES_PASSWORD only when it initialises one). Anything else runs as the
# checkout's project: `erpify` on a host deploying from its primary checkout.
prod_project_name() {
  if [[ "$(prod_tls_profile "$1")" == internal ]]; then
    echo erpify-prodlocal
    return 0
  fi
  prod_checkout_project "${2:-}"
}

prod_compose_files() {
  local args=() f
  for f in "${PROD_COMPOSE_BASE[@]}"; do args+=(-f "$f"); done
  [[ "$(prod_tls_profile "$1")" == internal ]] && args+=(-f "$PROD_COMPOSE_REHEARSAL")
  echo "${args[*]}"
  return 0
}

# The shell's value if exported (even empty), else the file's, then compose's
# `${VAR:-default}` — so an empty export falls to the default, not the file.
prod_port() {
  local var="$1" default="$2" file="$3" port
  if [[ -n "${!var+set}" ]]; then
    port="${!var}"
  else
    port="$(prod_env_value "$var" "$file" 2>/dev/null || true)"
  fi
  echo "${port:-$default}"
  return 0
}

prod_published_ports() {
  local file="$1"
  echo "$(prod_port HTTP_PORT 80 "$file")/tcp"
  echo "$(prod_port HTTPS_PORT 443 "$file")/tcp"
  echo "$(prod_port HTTP3_PORT 443 "$file")/udp"
  [[ "$(prod_tls_profile "$file")" == internal ]] && echo "$(prod_port MAILPIT_UI_PORT 8025 "$file")/tcp"
  return 0
}

# Fail safe: only an explicitly local SERVER_NAME is non-production. A real
# domain, an IP, a bare internal hostname, an empty or duplicated key all count
# as production, so an unrecognised target never takes the scriptable path.
# Caddy's site-address forms are understood: hosts split on blanks AND commas,
# with an optional scheme, port or [IPv6] brackets, in any case.
prod_server_is_local() {
  local file="$1" server host
  local -a hosts=()
  grep -qx SERVER_NAME <<< "$(prod_env_duplicates "$file")" && return 1
  server="$(prod_env_value SERVER_NAME "$file" 2>/dev/null || true)"
  IFS=$', \t' read -ra hosts <<< "$server"
  [[ ${#hosts[@]} -gt 0 ]] || return 1
  for host in "${hosts[@]}"; do
    host="$(printf '%s' "$host" | tr '[:upper:]' '[:lower:]')"
    host="${host#*://}"
    if [[ "$host" == \[* ]]; then
      host="${host#[}"; host="${host%%]*}"
    elif [[ "$host" == *:* && "$host" != *:*:* ]]; then
      host="${host%%:*}"
    fi
    case "$host" in
      *.local|*.localhost|localhost|127.0.0.1|::1) : ;;
      *) return 1 ;;
    esac
  done
  return 0
}

# Every `${VAR:?…}` or `${VAR?…}` outside a whole comment line, in the files
# every prod stack loads plus any overlay named after <root>. A missing file is
# an error, never a smaller set.
prod_required_keys() {
  local root="${1:-$PROD_ENV_ROOT_DEFAULT}" f
  local -a files=("${PROD_COMPOSE_BASE[@]}" "${@:2}")
  for f in "${files[@]}"; do
    [[ -r "$root/$f" ]] || { echo "prod-env.sh: cannot read $root/$f" >&2; return 1; }
  done
  for f in "${files[@]}"; do cat "$root/$f"; done \
    | sed -e '/^[[:space:]]*#/d' \
    | grep -oE '\$\{[A-Z0-9_]+:?\?' \
    | tr -d '$''{:?' \
    | sort -u
  return 0
}

prod_mem_limit_error() {
  local key="$1" val="$2" digits unit mult bytes
  if ! [[ "$val" =~ ^[0-9]{1,9}[bBkKmMgG]$ ]]; then
    echo "    - $key='$val': not a valid Docker memory limit (need a positive integer, max 9 digits, with a b/k/m/g suffix — a bare '512' reads as 512 BYTES)"
    return 0
  fi
  digits="${val%?}"
  unit="$(printf '%s' "${val: -1}" | tr '[:upper:]' '[:lower:]')"
  case "$unit" in b) mult=1 ;; k) mult=1024 ;; m) mult=1048576 ;; g) mult=1073741824 ;; esac
  bytes=$(( 10#$digits * mult ))
  if [[ "$bytes" -lt 6291456 ]]; then
    echo "    - $key='$val' ($bytes bytes): below Docker's own ~6 MiB minimum — the container fails to start with 'Minimum memory limit allowed is 6MB', naming neither key nor service"
  fi
  return 0
}

prod_env_check() {
  local file="$1" root="${2:-$PROD_ENV_ROOT_DEFAULT}" keys key value missing=() duplicated interpolated kek_bytes secret_chars
  local sender domain pw tmo dsn dsn_options dsn_timeout dsn_reason sentry_env bad_mem=""
  local locale
  local -a overlays=() passwords=()
  [[ "$(prod_tls_profile "$file")" == internal ]] && overlays=("$PROD_COMPOSE_REHEARSAL")
  keys="$(prod_required_keys "$root" "${overlays[@]}")" || return 1
  [[ -n "$keys" ]] || { echo "✗ No required keys derived from the prod compose files — refusing an empty set."; return 1; }

  duplicated="$(prod_env_duplicates "$file")"
  if [[ -n "$duplicated" ]]; then
    echo "✗ $file declares these keys more than once (Compose uses the last, so which value runs is hidden):"
    printf '%s\n' "$duplicated" | sed 's/^/    - /'
    return 1
  fi

  # shellcheck disable=SC2086 # $keys is a newline-separated list of identifiers
  interpolated="$(prod_env_interpolated "$file" $keys CADDY_SERVER_EXTRA_DIRECTIVES SERVER_NAME MAILER_SMTP_TIMEOUT "${PROD_MEM_KNOBS[@]}")"
  if [[ -n "$interpolated" ]]; then
    echo "✗ $file has a \$ that Compose would interpolate in these keys (single-quote the value to keep it literal):"
    printf '%s\n' "$interpolated" | sed 's/^/    - /'
    return 1
  fi

  for key in $keys; do
    if ! value="$(prod_env_value "$key" "$file")" || [[ -z "$value" || "$value" == CHANGE_ME* || "$value" == *examplePublicKey@* ]]; then
      missing+=("$key")
    fi
  done
  if [[ ${#missing[@]} -gt 0 ]]; then
    echo "✗ $file has unset or placeholder required keys:"
    printf '    - %s\n' "${missing[@]}"
    echo "  Edit $file and replace every CHANGE_ME value (see .env.prod.example)."
    return 1
  fi

  # The same floor the container entrypoint refuses to start under (api/frankenphp/docker-entrypoint.sh):
  # failing here names the key before anything is built or stopped.
  if [[ " ${keys//$'\n'/ } " == *" APP_SECRET "* ]]; then
    secret_chars="$(prod_env_value APP_SECRET "$file" | tr -d '\n' | wc -c)"
    if [[ "$secret_chars" -lt "$PROD_APP_SECRET_FLOOR" ]]; then
      echo "✗ APP_SECRET must be at least $PROD_APP_SECRET_FLOOR characters — got $secret_chars."
      echo "  Generate with: openssl rand -hex 16"
      return 1
    fi
  fi

  kek_bytes="$(prod_env_value AUDIT_KEK "$file" | tr -d '\n' | wc -c)"
  if [[ "$kek_bytes" -ne 32 ]]; then
    echo "✗ AUDIT_KEK must be exactly 32 bytes — got $kek_bytes."
    echo "  Generate with: openssl rand -base64 24   (-hex 32 and -base64 32 are the wrong length)"
    return 1
  fi

  sender="$(prod_env_value MAILER_SECURITY_FROM "$file" | tr '[:upper:]' '[:lower:]')"
  domain=""
  if [[ "$sender" == *@* ]]; then
    domain="${sender##*@}"; domain="${domain##*.}"
  fi
  if [[ "$sender" == *noreply* || "$sender" == *no-reply* ]] || [[ " ${PROD_UNDELIVERABLE_DOMAINS[*]} " == *" $domain "* ]]; then
    echo "✗ MAILER_SECURITY_FROM='$sender' is refused at send time: it must be a monitored, replyable mailbox"
    echo "  on a real domain (no no-reply@, no .local/.test/.example/.invalid/localhost)."
    return 1
  fi

  # The rehearsal runs APP_ENV=prod against the prod Sentry project, so the environment tag is the
  # only thing telling its events from the real deployment's — derived here from the same TLS
  # profile that selects the rehearsal overlay, rather than left to a line someone remembers.
  sentry_env="$(prod_env_value SENTRY_ENVIRONMENT "$file" 2>/dev/null || true)"
  if [[ ${#overlays[@]} -gt 0 && "$sentry_env" != rehearsal ]]; then
    echo "✗ SENTRY_ENVIRONMENT='$sentry_env': a tls-internal file is the local rehearsal and must set"
    echo "  SENTRY_ENVIRONMENT=rehearsal, or its events reach the prod Sentry project tagged prod."
    return 1
  fi
  if [[ ${#overlays[@]} -eq 0 && "$sentry_env" == rehearsal ]]; then
    echo "✗ SENTRY_ENVIRONMENT=rehearsal on a public host would tag real production events as the rehearsal."
    return 1
  fi

  # Provisioning would take from the owner everything its role needs, so it refuses, after the deploy has begun.
  value="$(prod_env_value POSTGRES_USER "$file" 2>/dev/null || true)"
  if [[ " ${PROD_RESERVED_DATABASE_ROLES[*]} " == *" $value "* ]]; then
    echo "✗ POSTGRES_USER='$value' is reserved: the application and its sweeps connect as erpify_app and erpify_sweep,"
    echo "  and the owner of the database is a third role."
    return 1
  fi

  # The runtime role is held to one organization and the other two are not, so a password they share would hand
  # whoever reads the application's the rows of every organization.
  for key in POSTGRES_PASSWORD DATABASE_APP_PASSWORD DATABASE_SWEEP_PASSWORD; do
    pw="$(prod_env_value "$key" "$file" 2>/dev/null)" || continue
    if ! [[ "$pw" =~ ^[A-Za-z0-9._~-]+$ ]]; then
      echo "✗ $key may hold only URL-unreserved chars (A-Z a-z 0-9 . _ ~ -) — anything else corrupts the database URL."
      echo "  Regenerate URL-safe, e.g.: openssl rand -hex 24"
      return 1
    fi
    if [[ " ${PROD_COMMITTED_DATABASE_PASSWORDS[*]} " == *" $pw "* ]]; then
      echo "✗ $key is a development password committed to the repository. Generate one, e.g.: openssl rand -hex 24"
      return 1
    fi
    if [[ " ${passwords[*]} " == *" $pw "* ]]; then
      echo "✗ $key repeats the password of another database role: each of the three needs its own."
      return 1
    fi
    passwords+=("$pw")
  done

  tmo="$(prod_env_value MAILER_SMTP_TIMEOUT "$file" 2>/dev/null || true)"
  if [[ -n "$tmo" ]]; then
    if ! [[ "$tmo" =~ ^[0-9]+(\.[0-9]+)?$ ]]; then
      echo "✗ MAILER_SMTP_TIMEOUT must be a plain number of seconds — got '$tmo'."
      echo "  A duration spelling like '10s' passes compose, the image build and the container lint,"
      echo "  then throws on the first email and returns false from every lockout tick, silently."
      return 1
    fi
    if [[ "$(awk -v v="$tmo" 'BEGIN { print (v >= 1 && v <= 300) ? 1 : 0 }')" != "1" ]]; then
      echo "✗ MAILER_SMTP_TIMEOUT must be between 1 and 300 seconds — got '$tmo'."
      echo "  Below 1 no relay completes a round trip, so mail is discarded while looking configured;"
      echo "  above 300 the bound no longer protects the five-minute lockout tick it exists for."
      return 1
    fi
  fi

  # The `timeout` option of the DSN itself. Symfony 8.2 refuses anything but a positive number of seconds, and does
  # it when the first email is sent rather than at boot. It reads the query with `parse_str`, so a second `timeout`
  # wins over the first and `timeout[]=` is an array; both are refused here rather than read the way bash would.
  # A key spelled with percent-escapes is not read, and the range is the one TimeBoundedSmtpTransportFactory
  # applies: outside it the option is dropped in favour of MAILER_SMTP_TIMEOUT.
  dsn="$(prod_env_value MAILER_DSN "$file" 2>/dev/null || true)"
  dsn="${dsn%%#*}"
  if [[ "$dsn" == *\?* ]]; then
    dsn_options="$(grep -oE '[?&]timeout(\[[^]=&]*\])?(=[^& )]*|&|$)' <<< "?${dsn#*\?}" || true)"
    if [[ -n "$dsn_options" ]]; then
      dsn_timeout="${dsn_options##*=}"
      dsn_reason=""
      if [[ "$(wc -l <<< "$dsn_options")" -gt 1 ]]; then
        dsn_reason="is repeated, and Symfony reads the last occurrence"
      elif [[ "$dsn_options" == *'['* ]]; then
        dsn_reason="is an array"
      elif [[ "$dsn_options" != *=* ]] || ! [[ "$dsn_timeout" =~ ^[0-9]+(\.[0-9]+)?$ ]]; then
        dsn_reason="is not a number of seconds"
      elif [[ "$(awk -v v="$dsn_timeout" 'BEGIN { print (v >= 1 && v <= 300) ? 1 : 0 }')" != "1" ]]; then
        dsn_reason="is outside 1-300 seconds, so it is silently replaced by MAILER_SMTP_TIMEOUT"
      fi
      if [[ -n "$dsn_reason" ]]; then
        echo "✗ MAILER_DSN: its timeout option $dsn_reason (got '${dsn_options//$'\n'/ }')."
        echo "  Symfony refuses a value that is not a positive number on the first email sent, not at boot, so the"
        echo "  deploy looks healthy until somebody asks for a password reset. Remove the option to use"
        echo "  MAILER_SMTP_TIMEOUT."
        return 1
      fi
    fi
  fi

  # Mirrors the two allowlists that read it, the PWA's Locale for pages and the API's Shared/I18n Locale for mail. Both
  # pass over any other value and speak Spanish without a word in a log.
  locale="$(prod_env_value APP_DEFAULT_LOCALE "$file" 2>/dev/null || true)"
  if [[ -n "$locale" && "$locale" != es && "$locale" != en ]]; then
    echo "✗ APP_DEFAULT_LOCALE='$locale': the installation's language is exactly 'es' or 'en' (unset means es)."
    echo "  Any other value is ignored at runtime, so the installation would speak Spanish whatever was meant."
    return 1
  fi

  for key in "${PROD_MEM_KNOBS[@]}"; do
    value="$(prod_env_value "$key" "$file" 2>/dev/null || true)"
    [[ -n "$value" ]] && bad_mem+="$(prod_mem_limit_error "$key" "$value")"$'\n'
  done
  if [[ -n "${bad_mem//$'\n'/}" ]]; then
    echo "✗ $file has invalid memory-limit knobs:"
    printf '%s' "$bad_mem" | sed '/^$/d'
    return 1
  fi
  return 0
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  set -uo pipefail
  cmd="${1:-}"; shift || true
  case "$cmd" in
    profile)         prod_tls_profile "${1:?env file}" ;;
    project)         prod_project_name "${1:?env file}" "${2:-}" || exit 1 ;;
    compose-files)   prod_compose_files "${1:?env file}" ;;
    published-ports) prod_published_ports "${1:?env file}" ;;
    server-is-local) prod_server_is_local "${1:?env file}" ;;
    required-keys)   prod_required_keys "${1:-}" ;;
    value)           prod_env_value "${1:?key}" "${2:?env file}" ;;
    check)           prod_env_check "${1:?env file}" "${2:-}" ;;
    *) echo "usage: $0 {profile|project|compose-files|published-ports|server-is-local|required-keys|value|check} …" >&2; exit 2 ;;
  esac
fi
