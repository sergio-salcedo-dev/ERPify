#!/usr/bin/env bash
# Fails on a HIGH or CRITICAL vulnerability that has a fix available, with the Trivy image of compose.yaml. Behind
# `make images.scan`; also what to run on an upstream image before pinning it.
#
#   scan-images.sh <target>...    a local image, or `lock:<path>` for a package lock file (production packages only)
#
# Every target is scanned before the verdict.
set -euo pipefail
cd "$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel)"

if [ "$#" -eq 0 ]; then
    echo "✗ Nothing to scan: name at least one image." >&2
    exit 64
fi

# One date per exception, counted rather than parsed: Trivy accepts an entry without one and never expires it.
entries="$(sed 's/^[[:space:]]*#.*//' .trivyignore.yaml)"
ids="$(grep -oE "(^|[^a-z_])id[\"']?[[:space:]]*:" <<< "$entries" | wc -l || true)"
dates="$(grep -oE "expired_at[\"']?[[:space:]]*:[[:space:]]*[0-9]{4}-[0-9]{2}-[0-9]{2}" <<< "$entries" | wc -l || true)"
if [ "$ids" -ne "$dates" ]; then
    echo "✗ .trivyignore.yaml holds $ids exception(s) and $dates expired_at date(s): each needs its own." >&2
    exit 1
fi

# trivy <subcommand> <file> <subcommand argument>...: stdin is stored as <file>, which spares it the docker socket.
trivy() {
    # shellcheck disable=SC2016 # expanded by the container's shell
    docker compose -p supply-chain -f tools/supply-chain/compose.yaml run --rm -T \
        -v "$PWD/.trivyignore.yaml:/trivyignore.yaml:ro" --entrypoint sh trivy -euc \
        'command="$1" file="$2"; shift 2; mkdir -p "$(dirname "$file")"; cat > "$file"; exec trivy "$command" "$@"' sh \
        "$@" --scanners vuln --severity HIGH,CRITICAL --ignore-unfixed --ignorefile /trivyignore.yaml \
        --show-suppressed --exit-code 1 --no-progress
}

status=0
for target in "$@"; do
    echo "→ $target"
    case "$target" in
        lock:*)
            lock="${target#lock:}"
            copy="/tmp/lock/${lock##*/}"
            trivy fs "$copy" /tmp/lock < "$lock" || status=1
            ;;
        *) docker save "$target" | trivy image /tmp/image.tar --input /tmp/image.tar || status=1 ;;
    esac
done
exit "$status"
