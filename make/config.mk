# =============================================================================
# Config module for Makefile. Variables only, no targets.
# =============================================================================

# Defines paths, compose wiring, and the PHP/PWA exec helpers consumed
# by every other module.

# —— Paths ————————————————————————————————————————————————————————————————
PROJECT_ROOT := $(abspath $(dir $(lastword $(MAKEFILE_LIST)))/..)
API_ROOT     := $(PROJECT_ROOT)/api
PWA_ROOT     := $(PROJECT_ROOT)/pwa
ROOT_DIR     := $(PROJECT_ROOT)

# —— Compose services ——————————————————————————————————————————————————————
PHP_SERVICE  ?= php
PWA_SERVICE  ?= pwa
DB_SERVICE   ?= database

# —— Per-worktree stack isolation ————————————————————————————————————————
# Each git worktree runs its own Compose project so multiple checkouts can keep
# isolated stacks up at the same time — containers, networks, and volumes are
# all namespaced by the project name. The primary checkout keeps the bare
# `erpify` name (so its existing stack/volumes are untouched); a linked worktree
# under .claude/worktrees/ derives `erpify-<dir-slug>`.
#
# Linked-worktree stacks also publish their host ports ephemerally (port 0 → a
# random free port) so they never collide on 80/443/15432/8025 with the primary
# stack or with each other. They are meant to be driven through
# `docker compose exec` and the internal Docker network (e.g. MINK_BASE_URL,
# pwa→php), not fixed host ports — so the random ports don't matter for the
# checks/tests a worktree runs. Browse the UI from the primary checkout, or set
# the *_PORT vars explicitly to opt back into fixed ports.
#
# Everything below is `?=`/overridable: exporting COMPOSE_PROJECT_NAME or any
# *_PORT in your environment or on the command line wins.

# A prod/staging stack's project and overlays come from
# scripts/deploy/lib/prod-env.sh — the same answer every deploy, backup and
# restore script gets. A tls-internal env file is the local rehearsal
# (erpify.local): project `erpify-prodlocal`, never dev's volumes, plus
# compose.rehearsal.yaml (its own mailpit). Any other file runs as the checkout's
# project, the rule below for dev: `erpify` in the primary checkout,
# `erpify-<slug>` in a worktree.
PROD_ENV_FILE ?= .env.prod.local
PROD_ENV_PATH := $(if $(filter /%,$(PROD_ENV_FILE)),$(PROD_ENV_FILE),$(PROJECT_ROOT)/$(PROD_ENV_FILE))
ifneq ($(filter $(ENV),prod staging),)
  PROD_TLS_PROFILE := $(shell bash "$(PROJECT_ROOT)/scripts/deploy/lib/prod-env.sh" profile "$(PROD_ENV_PATH)")
  ifeq ($(origin COMPOSE_PROJECT_NAME),undefined)
    COMPOSE_PROJECT_NAME := $(shell bash "$(PROJECT_ROOT)/scripts/deploy/lib/prod-env.sh" project "$(PROD_ENV_PATH)" "$(PROJECT_ROOT)")
    ifeq ($(strip $(COMPOSE_PROJECT_NAME)),)
      $(error prod-env.sh resolved no compose project for $(PROD_ENV_PATH) — set COMPOSE_PROJECT_NAME explicitly)
    endif
  endif
endif

# True only inside a linked worktree (git-common-dir's parent != this checkout).
# Resolves a possibly-relative --git-common-dir against PROJECT_ROOT.
IS_LINKED_WORKTREE := $(shell cd "$(PROJECT_ROOT)" 2>/dev/null && \
	_c="$$(git rev-parse --git-common-dir 2>/dev/null)" && [ -n "$$_c" ] && \
	[ "$$(cd "$$_c/.." 2>/dev/null && pwd -P)" != "$$(pwd -P)" ] && echo true)

# Non-empty only for a dev-overlay worktree stack (see below). Elsewhere compose keeps resolving
# IMAGES_PREFIX from the shell or --env-file, so a prod deploy's registry prefix is untouched.
DOCKER_IMAGES_PREFIX_ENV :=

ifeq ($(IS_LINKED_WORKTREE),true)
  # Lower-cased dir name, non-alphanumerics → '-', trimmed (e.g. chore+x → chore-x).
  WORKTREE_SLUG := $(shell printf '%s' "$$(basename '$(PROJECT_ROOT)')" \
	| tr '[:upper:]' '[:lower:]' | tr -c 'a-z0-9' '-' | sed -E 's/^-+|-+$$//g')
  COMPOSE_PROJECT_NAME ?= erpify-$(WORKTREE_SLUG)
  # Ephemeral host ports for dev-overlay worktree stacks only; never touch the
  # fixed ports a real staging/prod deploy needs. `deploy.local` is evaluated
  # without ENV=prod and is prod all the same: these exports would reach its
  # nested `make ENV=prod` calls and publish the rehearsal on random ports.
  ifeq ($(filter $(ENV),prod staging)$(filter deploy.local%,$(MAKECMDGOALS)),)
    HTTP_PORT       ?= 0
    HTTPS_PORT      ?= 0
    HTTP3_PORT      ?= 0
    POSTGRES_PORT   ?= 0
    MAILPIT_UI_PORT ?= 0
    export HTTP_PORT HTTPS_PORT HTTP3_PORT POSTGRES_PORT MAILPIT_UI_PORT
    # Image names are `${IMAGES_PREFIX:-}app-php-dev` and `…app-pwa-dev` in every checkout, and the
    # php entrypoint comes from the IMAGE while api/ is bind-mounted from the worktree: one branch
    # rebuilding the shared tag changes what every other stack boots on its next recreation. A
    # private tag per worktree ends that. A deliberate IMAGES_PREFIX (shell, command line) wins, as
    # COMPOSE_PROJECT_NAME does, and is handed on all the same. Not exported, for the reason given
    # below the block: a nested `make -C` would inherit the caller's prefix. worktree.mk removes
    # `<slug>-app-{php,pwa}-dev` on teardown by this same rule.
    IMAGES_PREFIX ?= $(WORKTREE_SLUG)-
    DOCKER_IMAGES_PREFIX_ENV := IMAGES_PREFIX='$(IMAGES_PREFIX)'
  endif
else
  COMPOSE_PROJECT_NAME ?= erpify
endif
# Deliberately NOT exported — it is handed to compose via `-p` in DOCKER_COMPOSE
# below. Exporting it would leak into nested `make` calls ($(MAKE) -C <worktree>):
# the child inherits it as an env var, `?=` can't override an env-origin value, and
# the child would act on the *caller's* project instead of re-deriving its own
# erpify-<slug>. A deliberate override still wins — a shell `export
# COMPOSE_PROJECT_NAME=…` is a real env var (inherited by children) and a
# command-line assignment rides MAKEFLAGS; both are read here and forwarded by `-p`.

# —— Compose overlay by ENV ————————————————————————————————————————————————
# dev      : compose.yaml + compose.dev.yaml
# staging  : compose.yaml + compose.prod.yaml  (+ compose.rehearsal.yaml for a tls-internal env file)
# prod     : compose.yaml + compose.prod.yaml  (+ compose.rehearsal.yaml for a tls-internal env file)
#
# CI runs with ENV unset (= dev overlay), and a GitHub runner layers
# compose.ci.yaml on top: it only decides which address ports are published on.
#
# Prod/staging additionally load secrets through `--env-file $(PROD_ENV_FILE)`.
# Compose interpolation (`${VAR}` in a compose file) only reads the shell env
# or `--env-file`/default `.env` — NOT a service's `env_file:` — so prod
# secrets MUST flow through this wiring, not an `env_file:` on a service.
ifeq ($(ENV),prod)
  COMPOSE_FILES := -f compose.yaml -f compose.prod.yaml
  ENV_FILE_ARGS := --env-file $(PROD_ENV_FILE)
else ifeq ($(ENV),staging)
  COMPOSE_FILES := -f compose.yaml -f compose.prod.yaml
  ENV_FILE_ARGS := --env-file $(PROD_ENV_FILE)
else
  COMPOSE_FILES := -f compose.yaml -f compose.dev.yaml
  ifeq ($(GITHUB_ACTIONS),true)
    COMPOSE_FILES += -f compose.ci.yaml
  endif
  ENV_FILE_ARGS :=
  # A cloud agent session's machine-local overlay, written by `make cloud.bootstrap` and layered LAST,
  # on the dev stack only, when the file exists and never on a GitHub runner. The compose gates do not
  # read it: the stacks they judge stay the tracked files above. Runbook: docs/runbooks/cloud-agent-session.md.
  CLOUD_SESSION_OVERLAY ?= $(HOME)/.config/erpify/compose.cloud-session.yaml
  ifneq ($(GITHUB_ACTIONS),true)
    ifneq ($(wildcard $(CLOUD_SESSION_OVERLAY)),)
      COMPOSE_FILES += -f $(CLOUD_SESSION_OVERLAY)
    endif
  endif
endif
# The rehearsal's own overlay (mailpit), only for a tls-internal env file — the
# list prod-env.sh compose-files answers. ProdEnvProjectGateTest refuses a worker,
# consume command or replica count in it, so the worker stacks
# ScheduleConsumptionGateTest reads stay the ones above.
ifeq ($(PROD_TLS_PROFILE),internal)
  COMPOSE_FILES += -f compose.rehearsal.yaml
endif

# The Sentry release of a prod/staging deploy: the checkout's commit SHA, handed
# to compose (and from there to the API services and the pwa build) so the API
# and the PWA report one release. Nothing inside the build can derive it — `.git`
# is outside both build contexts. `SENTRY_RELEASE=… make …` overrides. The SHA
# names the commit, not the working tree, so a deploy from a dirty tree reports
# the commit it started from.
#
# Resolved ONCE with `:=`: an exported `?=` is re-expanded for every recipe line,
# so a HEAD that moves mid-run would hand the pwa build and the API services two
# different SHAs. Exported only when non-empty: outside a git checkout an empty
# export would outrank a value in `--env-file`, since Compose prefers the shell.
ifneq ($(filter $(ENV),prod staging),)
  ifeq ($(origin SENTRY_RELEASE),undefined)
    SENTRY_RELEASE := $(shell git -C '$(PROJECT_ROOT)' rev-parse HEAD 2>/dev/null)
  endif
  ifneq ($(strip $(SENTRY_RELEASE)),)
    export SENTRY_RELEASE
  endif
endif

DOCKER_COMPOSE := cd $(PROJECT_ROOT) && $(DOCKER_IMAGES_PREFIX_ENV) docker compose -p $(COMPOSE_PROJECT_NAME) $(ENV_FILE_ARGS) $(COMPOSE_FILES)
DOCKER_COMPOSE_EXEC := $(DOCKER_COMPOSE) exec

# —— PHP exec helpers ——————————————————————————————————————————————————————
# Ceiling for the full PHPUnit suite (consumed by php.unit in make/php-test.mk).
# Overridable so a one-off heavy run needs no tracked-file edit:
# `make php.unit PHPUNIT_MEMORY_LIMIT=1G`. `c=` cannot do this — it lands after
# the script name, so PHPUnit consumes the flag instead of PHP.
PHPUNIT_MEMORY_LIMIT ?= 512M

# IN_CONTAINER=true  → exec into the running php container (default)
# IN_CONTAINER=false → run on host in $(API_ROOT) (needs PHP + composer on PATH)
ifeq ($(IN_CONTAINER),false)
  PHP_CONT  := cd $(API_ROOT) &&
  PHP_ENVIRONMENT := printenv APP_ENV || echo dev
  PHP_TEST  := cd $(API_ROOT) && APP_ENV=test
  PHP_PROD  := cd $(API_ROOT) && APP_ENV=prod APP_DEBUG=0
  PHP_PROD_CAPTURE := cd $(API_ROOT) && APP_ENV=prod APP_DEBUG=0
  PHP_DEV_CAPTURE  := cd $(API_ROOT) && APP_ENV=dev APP_DEBUG=1
  PHP_TEST_COVERAGE := cd $(API_ROOT) && APP_ENV=test XDEBUG_MODE=coverage
  PHP_BEHAT := cd $(API_ROOT) && APP_ENV=test MINK_BASE_URL=$(MINK_BASE_URL)
  PHP_BEHAT_COVERAGE := cd $(API_ROOT) && APP_ENV=test XDEBUG_MODE=coverage MINK_BASE_URL=$(MINK_BASE_URL)
else
  PHP_CONT  := $(DOCKER_COMPOSE_EXEC) $(PHP_SERVICE)
  PHP_ENVIRONMENT := $(DOCKER_COMPOSE_EXEC) -T $(PHP_SERVICE) printenv APP_ENV
  PHP_TEST  := $(DOCKER_COMPOSE_EXEC) -e APP_ENV=test $(PHP_SERVICE)
  # The dev image serves prod-env console runs too: only the container that gets
  # compiled differs, which is the whole point of the prod-container gate.
  PHP_PROD  := $(DOCKER_COMPOSE_EXEC) -e APP_ENV=prod -e APP_DEBUG=0 $(PHP_SERVICE)
  # Same environment, but non-interactive: without -T, `docker compose exec` allocates a
  # pseudo-TTY whenever make's own stdin is one and the pty translates every \n into \r\n,
  # so a recipe that REDIRECTS the output writes a file whose bytes depend on whether a
  # human or CI ran it. Only for recipes that capture stdout; PHP_PROD stays interactive.
  PHP_PROD_CAPTURE := $(DOCKER_COMPOSE_EXEC) -T -e APP_ENV=prod -e APP_DEBUG=0 $(PHP_SERVICE)
  # The config-reference pass is registered only under `kernel.debug`, so this lane is dev+debug
  # rather than prod: asking the prod kernel for it would get a green over a file nothing wrote.
  PHP_DEV_CAPTURE  := $(DOCKER_COMPOSE_EXEC) -T -e APP_ENV=dev -e APP_DEBUG=1 $(PHP_SERVICE)
  # Xdebug ships in the image with XDEBUG_MODE=off; flip it to coverage just for
  # the coverage run so the default test/lint targets keep Xdebug's overhead off.
  PHP_TEST_COVERAGE := $(DOCKER_COMPOSE_EXEC) -e APP_ENV=test -e XDEBUG_MODE=coverage $(PHP_SERVICE)
  PHP_BEHAT := $(DOCKER_COMPOSE_EXEC) -e APP_ENV=test -e MINK_BASE_URL=$(MINK_BASE_URL) $(PHP_SERVICE)
  PHP_BEHAT_COVERAGE := $(DOCKER_COMPOSE_EXEC) -e APP_ENV=test -e XDEBUG_MODE=coverage -e MINK_BASE_URL=$(MINK_BASE_URL) $(PHP_SERVICE)
endif

# Runs a command as the owner of the database: migrations, truncating loads, the roles themselves. Everything else
# connects as the application does. Prefix of `php …`, after the environment: `$(PHP_CONT) $(AS_DB_OWNER) php …`.
AS_DB_OWNER := bin/as-database-owner

PHP       := $(PHP_CONT) php
COMPOSER  := $(PHP_CONT) composer
SYMFONY   := $(PHP) bin/console
SYMFONY_DB_OWNER := $(PHP_CONT) $(AS_DB_OWNER) php bin/console

# —— Route manifest ————————————————————————————————————————————————————————
# The committed inventory of the API's PRODUCTION routes, written by
# `sf.routes.manifest` (make/symfony.mk) and re-derived by `php.lint.route-manifest`
# (make/php-quality.mk). Two modules read it, so both names live here rather than in
# either one. Rationale and blind spots: api/tools/route-manifest/dump.sh.
ROUTE_MANIFEST      := $(API_ROOT)/.route-manifest.json
ROUTE_MANIFEST_DUMP := $(PHP_PROD_CAPTURE) sh tools/route-manifest/dump.sh

# —— API contract ——————————————————————————————————————————————————————————
# The committed OpenAPI document of the PRODUCTION routes, written by `sf.openapi`
# (make/symfony.mk) and re-derived by `php.lint.openapi` (make/php-quality.mk). The PWA generates
# its transport types from this file. Rationale and blind spots: api/tools/openapi/dump.sh.
OPENAPI_DOCUMENT := $(API_ROOT)/openapi.json
OPENAPI_DUMP     := $(PHP_PROD_CAPTURE) sh tools/openapi/dump.sh

# —— Config reference ——————————————————————————————————————————————————————
# `api/config/reference.php` is written by a FrameworkBundle compiler pass during a debug
# container compile, so it drifts from `composer.lock` on any bump that touches a bundle's
# Configuration and nothing notices. Regenerated by `sf.config.reference` (make/symfony.mk) and
# re-derived by `php.lint.config-reference` (make/php-quality.mk). Rationale, the snapshot/restore
# and the blind spots: api/tools/config-reference/dump.sh.
CONFIG_REFERENCE      := $(API_ROOT)/config/reference.php
# Repo-relative spelling, for reading the COMMITTED blob out of git. The gate compares that and
# not the working-tree file: a sibling of the same sweep repairs the file in place, and comparing
# what it repaired is what made the gate unable to fail. See php.lint.config-reference.
CONFIG_REFERENCE_PATH := api/config/reference.php
CONFIG_REFERENCE_DUMP := $(PHP_DEV_CAPTURE) sh tools/config-reference/dump.sh

# —— Overrides —————————————————————————————————————————————————————————————
MINK_BASE_URL      ?= http://php
XDEBUG_MODE_OFF    ?= off
XDEBUG_MODE_DEBUG  ?= develop,debug

# —— PWA host exec wrapper ————————————————————————————————————————————————
# IDEs (PHPStorm External Tool) launch sh with a minimal PATH. Prefer a
# login shell so nvm/fnm/brew/npm are visible; fall back to an inline
# PATH + nvm sourcing.
define pwa_cmd
	_pwa_l="$$(command -v zsh 2>/dev/null || command -v bash 2>/dev/null)"; \
	if [ -n "$$_pwa_l" ]; then \
		exec "$$_pwa_l" -lc "cd \"$(PWA_ROOT)\" && $(strip $(1))"; \
	fi; \
	export PATH="$$PATH:/usr/local/bin:/opt/homebrew/bin:$$HOME/.local/bin:$$HOME/.fnm/shims:$$HOME/.local/share/fnm"; \
	[ -s "$$HOME/.nvm/nvm.sh" ] && . "$$HOME/.nvm/nvm.sh" 2>/dev/null || true; \
	cd "$(PWA_ROOT)" && exec $(strip $(1))
endef

# —— Guards ————————————————————————————————————————————————————————————————
# Refuse to run destructive var/ operations outside dev/test. Usage:
#   @$(call guard_var_writable,target.name)
# Prints an error and exits non-zero when ENV is prod or staging.
define guard_var_writable
	@if [ "$(ENV)" = "prod" ] || [ "$(ENV)" = "staging" ]; then \
		echo "✗ refusing to run '$(1)' with ENV=$(ENV). Dev/test only."; \
		exit 1; \
	fi
endef

# Refuse to seed or reset a database outside a development stack. Usage, as the first line of the recipe:
#   $(call guard_dev_database,target.name)
# ENV says what whoever types the command believes, and it is `dev` when nothing is said: on a production host a bare
# `make` target runs in the production container, because that stack has the same project name. So the container is
# asked too, before any SQL, and one that answers neither `dev` nor `test`, or does not answer, is refused.
define guard_dev_database
	$(call guard_var_writable,$(1))
	@runs=$$( { $(PHP_ENVIRONMENT); } 2>/dev/null | tr -d '\r'); \
	if [ "$$runs" != "dev" ] && [ "$$runs" != "test" ]; then \
		echo "✗ refusing to run '$(1)': the php service answers APP_ENV='$$runs'. Dev/test only."; \
		exit 1; \
	fi
endef
