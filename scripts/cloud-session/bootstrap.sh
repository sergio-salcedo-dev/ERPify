#!/usr/bin/env bash
# =============================================================================
# Cloud agent session bootstrap
# =============================================================================
#
# Takes a fresh cloud agent container to the same local gate set a developer
# machine has, from the repository's own Dockerfile and compose files.
#
# WHAT IS DIFFERENT ABOUT A CLOUD SESSION (each one measured, see
# docs/runbooks/cloud-agent-session.md)
#
#   * A container or an image build on Docker's bridge network leaves through an
#     egress gateway that re-terminates TLS with a CA of its own. Nothing inside
#     a container trusts it, so Composer and PEAR fail certificate verification.
#   * That gateway answers an HTTP/1.0 request with `426 Upgrade Required`, and
#     PEAR's downloader speaks HTTP/1.0: trusting the CA is not enough to make
#     `pecl install` work.
#   * The session's agent proxy on 127.0.0.1 tunnels pecl.php.net untouched, and
#     is reachable only from the host network namespace.
#
# WHAT THIS DOES ABOUT IT, WITHOUT CHANGING WHAT SHIPS
#
#   * Image builds get the host network and the agent proxy as PREDEFINED build
#     arguments. BuildKit exposes those to RUN without an ARG line, keeps them
#     out of the image config and history, and leaves them out of the layer
#     cache key, so api/Dockerfile is used as committed. The one trace is PEAR's
#     own /root/.pearrc, which records the loopback address (no credential): the
#     image is a local dev image and is not one to push.
#   * The running containers get the session's CA bundle as a read-only bind mount
#     plus SSL_CERT_FILE (NODE_EXTRA_CA_CERTS for the PWA's). The CA is never copied into an image layer.
#   * Both live in ONE generated compose overlay outside every checkout, which
#     make/config.mk layers on the dev stack when it exists.
#
# No TLS verification is disabled anywhere, and nothing here is read by a
# production path: the overlay applies to the dev stack only, on this machine.
#
# Idempotent. It never stops, restarts or prunes a running Docker daemon and
# never touches another checkout's containers, volumes or images.
#
# Exit status: 0 when every step and every proof passed, 1 when any did not,
# 2 when this is not a cloud agent session.
# =============================================================================

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
CA_BUNDLE="${CLOUD_SESSION_CA_BUNDLE:-/root/.ccr/ca-bundle.crt}"
PROXY="${HTTPS_PROXY:-${https_proxy:-}}"
OVERLAY="${CLOUD_SESSION_OVERLAY:-$HOME/.config/erpify/compose.cloud-session.yaml}"
STATE_DIR="${XDG_STATE_HOME:-$HOME/.local/state}/erpify-cloud-session"
CA_MOUNT=/usr/local/share/cloud-session-ca.crt
# apt reads the proxy variables too and fetches over plain HTTP, which the agent
# proxy refuses (405): the Debian mirror is reached directly instead.
BUILD_NO_PROXY=deb.debian.org
VERIFY=true

# The four tests that drive the RUNNING dev stack through Caddy. They are the
# part of the suite most sensitive to how the stack was brought up.
LIVE_STACK_PROBES='BankLogoThroughCaddyTest|UserAvatarThroughCaddyTest|UploadFilenameAccessLogContainmentGateTest|UploadSpoolConcurrencyGateTest'

FAILED=()
NOTES=()

usage() {
	cat <<'EOF'
Usage: scripts/cloud-session/bootstrap.sh [--no-verify]

  --no-verify   Stop after the stack is up and the test database is prepared;
                skip the proofs (composer.check.missing-deps, live-stack probes).
EOF
}

step() { printf '\n→ %s\n' "$1"; }
ok() { printf '✓ %s\n' "$1"; }
note() {
	printf 'ℹ %s\n' "$1"
	NOTES+=("$1")
}
fail() {
	printf '✗ %s\n' "$1"
	FAILED+=("$1")
}

run_make() { make --no-print-directory -C "$ROOT" "$@"; }

require_cloud_session() {
	if [ ! -r "$CA_BUNDLE" ] || [ -z "$PROXY" ]; then
		echo "✗ not a cloud agent session: $CA_BUNDLE is not readable or HTTPS_PROXY is unset."
		echo "  On a developer machine use 'make app.dev'."
		exit 2
	fi
}

# Starts the daemon only when none answers. The lock is held until it does, so two
# sessions of one container cannot start two; the daemon must not inherit it, or
# it would keep every later run waiting for as long as it lives.
ensure_docker() {
	step "Docker daemon"
	if docker info >/dev/null 2>&1; then
		ok "already running — left untouched"
		return
	fi
	if ! command -v dockerd >/dev/null 2>&1; then
		fail "docker is not installed in this container"
		return 1
	fi
	mkdir -p "$STATE_DIR"
	if (
		flock 9
		docker info >/dev/null 2>&1 && exit 0
		setsid nohup dockerd >"$STATE_DIR/dockerd.log" 2>&1 9>&- &
		for _ in $(seq 1 60); do
			docker info >/dev/null 2>&1 && exit 0
			sleep 1
		done
		exit 1
	) 9>"$STATE_DIR/dockerd.lock"; then
		ok "started (log: $STATE_DIR/dockerd.log)"
	else
		fail "dockerd did not answer within 60 s — see $STATE_DIR/dockerd.log"
		return 1
	fi
}

# Written whole and moved into place, so a concurrent `make` never reads half a
# file. The proxy address changes between sessions, hence rewritten every run.
write_overlay() {
	step "Compose overlay"
	local tmp
	mkdir -p "$(dirname "$OVERLAY")"
	tmp="$(mktemp "$OVERLAY.XXXXXX")"
	cat >"$tmp" <<EOF
# Generated by scripts/cloud-session/bootstrap.sh for THIS machine; rewritten on every run.
# Layered on the dev stack by make/config.mk. Never commit it, never copy it into a checkout.
x-cloud-session-build: &cloud-session-build
  network: host
  args:
    HTTP_PROXY: "$PROXY"
    HTTPS_PROXY: "$PROXY"
    NO_PROXY: "$BUILD_NO_PROXY"
    no_proxy: "$BUILD_NO_PROXY"

x-cloud-session-trust-environment: &cloud-session-trust-environment
  SSL_CERT_FILE: "$CA_MOUNT"
  GIT_SSL_CAINFO: "$CA_MOUNT"

x-cloud-session-ca: &cloud-session-ca
  type: bind
  source: "$CA_BUNDLE"
  target: "$CA_MOUNT"
  read_only: true
  bind:
    create_host_path: false

services:
  php:
    build: *cloud-session-build
    environment: *cloud-session-trust-environment
    volumes:
      - *cloud-session-ca
  messenger_worker:
    build: *cloud-session-build
    environment: *cloud-session-trust-environment
    volumes:
      - *cloud-session-ca
  pwa:
    build: *cloud-session-build
    environment:
      NODE_EXTRA_CA_CERTS: "$CA_MOUNT"
    volumes:
      - *cloud-session-ca
EOF
	mv "$tmp" "$OVERLAY" || {
		fail "could not write $OVERLAY"
		return 1
	}
	ok "$OVERLAY"
}

# pip's `shellcheck-py` wheel is the first install route make/shell.mk names; the
# distribution package is tried second because its index may not be fetched yet.
ensure_shellcheck() {
	step "shellcheck"
	if command -v shellcheck >/dev/null 2>&1; then
		ok "$(shellcheck --version | awk '/^version:/ {print $2}') already installed"
		return
	fi
	if command -v pip >/dev/null 2>&1; then
		pip install --quiet --disable-pip-version-check shellcheck-py >/dev/null 2>&1 || true
	fi
	if ! command -v shellcheck >/dev/null 2>&1 && [ "$(id -u)" -eq 0 ] && command -v apt-get >/dev/null 2>&1; then
		apt-get install -y --no-install-recommends shellcheck >/dev/null 2>&1 || true
	fi
	if command -v shellcheck >/dev/null 2>&1; then
		ok "$(shellcheck --version | awk '/^version:/ {print $2}') installed"
	else
		note "shellcheck could not be installed: 'make shell.lint' cannot run here, CI's static job is its arbiter"
	fi
}

image_has_extensions() {
	local modules
	modules="$(docker run --rm --entrypoint php "$1" -m 2>/dev/null)" || return 1
	grep -qix 'apcu' <<<"$modules" && grep -qix 'xdebug' <<<"$modules"
}

# `#syntax=docker/dockerfile:1` makes BuildKit resolve that tag on Docker Hub on
# every build, cached or not. When Docker Hub refuses the daemon, the same file
# is built with BuildKit's built-in frontend instead: the directive line is
# dropped on the way in, nothing is written to disk.
build_with_builtin_frontend() {
	sed '1{/^#syntax=/d}' "$ROOT/api/Dockerfile" | docker buildx build \
		--network host \
		--build-arg "HTTP_PROXY=$PROXY" --build-arg "HTTPS_PROXY=$PROXY" \
		--build-arg "NO_PROXY=$BUILD_NO_PROXY" --build-arg "no_proxy=$BUILD_NO_PROXY" \
		--target frankenphp_dev --tag "$1" --file - "$ROOT/api"
}

# Built on every run: BuildKit's cache makes an unchanged Dockerfile cost seconds
# (a new worktree's private tag included), and an existence test would keep
# serving an image older than the Dockerfile it claims to come from.
ensure_php_image() {
	local image
	image="$(run_make cloud.image.name)"
	step "PHP image ($image)"
	if ! run_make cloud.image.build; then
		note "the compose build failed; retried with BuildKit's built-in Dockerfile frontend (Docker Hub may be refusing the daemon)"
		if ! build_with_builtin_frontend "$image"; then
			if ! image_has_extensions "$image"; then
				fail "the PHP image could not be built — read the build output above"
				return 1
			fi
			fail "the PHP image was not rebuilt: the existing one is in use and may be older than api/Dockerfile"
			return 0
		fi
	fi
	if image_has_extensions "$image"; then
		ok "built from api/Dockerfile with apcu and xdebug"
	else
		fail "the PHP image was built without apcu or xdebug — read the build output above"
		return 1
	fi
}

# A container created before the overlay existed has neither the CA mount nor
# the image just built; `up` recreates exactly the ones whose definition changed.
# The worker's compiled container is dropped first, as `make app.dev` does: it is
# never checked for freshness, so one compiled before a merge that changed a
# constructor would keep the worker, and `up --wait` with it, in a boot loop.
ensure_stack() {
	step "Stack (php, messenger_worker, database, mailpit)"
	run_make docker.worker.cache.reset >/dev/null 2>&1 || true
	if run_make docker.up.wait.no-build.api; then
		ok "healthy"
	else
		fail "the stack did not become healthy — 'make docker.logs'"
		return 1
	fi
}

ensure_test_database() {
	step "Test database"
	if run_make db.test.prepare; then
		ok "created and migrated"
	else
		fail "make db.test.prepare"
	fi
}

prove() {
	step "Proof: $1"
	shift
	if "$@"; then
		ok "passed"
	else
		fail "$*"
	fi
}

report() {
	local line
	printf '\n=============================================================================\n'
	for line in "${NOTES[@]}"; do
		printf 'ℹ %s\n' "$line"
	done
	if [ "$VERIFY" != true ]; then
		echo "ℹ proofs skipped (--no-verify): nothing above shows the gates are truthful yet"
	fi
	if [ "${#FAILED[@]}" -eq 0 ]; then
		echo "✓ cloud session bootstrap complete"
		return 0
	fi
	echo "✗ CLOUD SESSION BOOTSTRAP INCOMPLETE — these did not pass:"
	for line in "${FAILED[@]}"; do
		printf '    • %s\n' "$line"
	done
	echo "  A local gate that depends on one of them is NOT truthful in this session."
	return 1
}

main() {
	while [ "$#" -gt 0 ]; do
		case "$1" in
			--no-verify) VERIFY=false ;;
			-h | --help)
				usage
				exit 0
				;;
			*)
				usage >&2
				exit 2
				;;
		esac
		shift
	done

	require_cloud_session
	ensure_shellcheck
	if ensure_docker && write_overlay && ensure_php_image && ensure_stack; then
		ensure_test_database
		if [ "$VERIFY" = true ]; then
			prove "every package api/src imports is declared" run_make composer.check.missing-deps
			prove "the live-stack probes pass through Caddy" run_make php.unit "c=--filter '$LIVE_STACK_PROBES'"
		fi
	fi
	report
}

main "$@"
