#!/usr/bin/env bash
# Scans for committed secrets with the gitleaks image of compose.yaml. Behind `make secrets.scan` and
# `make secrets.scan.diff`.
#
#   scan-secrets.sh tree               every tracked file, as the working tree holds it
#   scan-secrets.sh range <git range>  the commits of the range, one by one
#
# Fails closed: gitleaks reports "no leaks" over whatever part of its input it managed to read, so each input is read
# once here first, and any error it logs fails the scan (container-scan-secrets.sh).
set -euo pipefail

usage() {
    echo "usage: scan-secrets.sh tree | range <git range>" >&2
    exit 64
}

mode="${1:-}"
range="${2:-}"
case "$mode" in
    tree) ;;
    range) [ -n "$range" ] || usage ;;
    *) usage ;;
esac

root="$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel)"
cd "$root"

# Text that gitleaks' own ruleset skips by path, with no setting to turn that off. Read a second time on stdin, where
# there is no path to skip. Binary formats of the same list (images, fonts, office documents) are left out.
skipped=(
    '*gitleaks.toml*' ':(icase)*.svg' ':(icase)*.bin' ':(icase)*.socket' ':(icase)*.v2' ':(icase)*.gltf'
    '*package-lock.json' '*npm-shrinkwrap.json' '*yarn.lock' '*pnpm-lock.yaml' '*deno.lock' '*poetry.lock'
    '*Pipfile.lock' '*go.mod' '*go.sum' '*go.work*' '*gradle.lockfile' '*gradlew*' '*mvnw*'
    '*MavenWrapperDownloader.java' '*node_modules/*' '*bower_components/*' '*vendor/*' '*.dist-info/*'
    '*env/lib/*' '*env/lib64/*' '*lib*/python*' '*python/*/lib*' '*javascript.json' '*verification-metadata.xml*'
    '*Database*refactorlog*' '*angular*.js*' '*bootstrap*.js*' '*jquery*.js*' '*plotly*.js*' '*swagger*.js*'
)

# gitleaks obeys a `.gitleaksignore` in the directory it scans whatever its flags say, so one would silence the scan
# from inside the change being scanned.
refuse_ignore_file() {
    [ -z "$1" ] || {
        echo "✗ A .gitleaksignore silences this scan. An exception goes in .gitleaks.toml, with its reason. Found:" >&2
        echo "$1" >&2
        exit 1
    }
}
refuse_ignore_file "$(git ls-files -- '*.gitleaksignore')"
if [ -e .gitleaksignore ]; then
    refuse_ignore_file "$root/.gitleaksignore"
fi

gitleaks() {
    docker compose -p supply-chain -f tools/supply-chain/compose.yaml run --rm -T \
        -v "$root/.gitleaks.toml:/scan-config.toml:ro" \
        -v "$root/tools/supply-chain/container-scan-secrets.sh:/scan.sh:ro" \
        "${mounts[@]}" --entrypoint sh gitleaks /scan.sh "$@"
}
mounts=()

if [ "$mode" = tree ]; then
    # Streamed, so that an untracked file (a local .env, a vendor tree) is never read. pipefail carries tar's verdict
    # on a tracked file it could not read.
    mapfile -d '' -t again < <(git ls-files -z -- "${skipped[@]}")
    git ls-files -z | tar --null --files-from=- --create | gitleaks tree "${again[@]}"
    exit 0
fi

count="$(git rev-list --count --no-merges "$range")"
echo "→ $count commit(s) in $range"
refuse_ignore_file "$(git log --format= --name-only "$range" -- '*.gitleaksignore')"

# --text: without it a `.gitattributes` line or one NUL byte turns a file into "Binary files differ".
git log -p --text "$range" > /dev/null

# The common git dir is mounted at its own path because a linked worktree's `.git` is a file pointing to it.
common="$(git rev-parse --path-format=absolute --git-common-dir)"
mounts=(-v "$common:$common:ro" -v "$root:$root:ro")
git log -p -U0 --text "$range" -- "${skipped[@]}" | gitleaks range "$root" "$range"
