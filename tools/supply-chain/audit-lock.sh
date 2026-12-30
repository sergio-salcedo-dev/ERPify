#!/usr/bin/env bash
# Asks a package registry which advisories the committed lock file is under, with the client of compose.yaml. Behind
# `make deps.audit`.
#
#   audit-lock.sh composer    api/composer.lock, development packages included
#   audit-lock.sh npm         pwa/package-lock.json, development packages included
#
# Exit 0: nothing that fails. Exit 1: a finding. Exit 2: no verdict, because the registry or the client did not answer
# with one after three attempts. That is neither a pass nor a finding, and it says so.
#
# What is read is each registry's own endpoint. Packagist relays the advisories a maintainer publishes on their own
# repository. FriendsOfPHP/security-advisories, which `symfony security:check` reads, holds what somebody submitted to
# it, and the GitHub database Trivy reads holds what was reviewed: an advisory can be missing from both.
#
# What fails. Composer: every advisory; one that must be tolerated goes in `config.audit.ignore` of api/composer.json,
# with its reason. npm has no such list, so the rule does its work: an advisory fails when a fix sits inside the ranges
# the tree already asks for, whatever its severity, and always from HIGH up. The rest is printed. Without that, a
# moderate advisory whose fix no consumer has adopted would hold every lock change red with nothing to do about it.
set -euo pipefail
cd "$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel)"

# Titles are a stranger's text and end in an issue: one line each, with nothing that closes a code block.
line='def line: gsub("[\\x00-\\x1f\\x7f`]"; " ");'

client="${1:-}"
case "$client" in
    composer)
        directory=api
        files=(composer.json composer.lock)
        ask=(composer audit --locked --abandoned=ignore --format=json --no-interaction --no-plugins)
        # The exit code of `composer audit` is not read: an answer is the JSON document, and a refused connection leaves none.
        # shellcheck disable=SC2016 # jq's variables
        read_answer="$line"'
            if (.advisories | type) as $t | $t == "object" or $t == "array" then . else error("no answer") end
            | [.advisories[] | .[] | {fails: true, text: "\(.packageName) \(.severity // "unrated") \(.link) \(.title)"}]'
        ;;
    npm)
        directory=pwa
        files=(package.json package-lock.json)
        ask=(npm audit --package-lock-only --json)
        # shellcheck disable=SC2016 # jq's variables
        read_answer="$line"'
            if .auditReportVersion == 2 and .metadata.dependencies.total > 0 then . else error("no answer") end
            | .metadata.vulnerabilities.total as $total
            | [.vulnerabilities[] | (.fixAvailable == true) as $fixable | .via[] | objects
                | {fails: ($fixable or .severity == "high" or .severity == "critical"),
                   text: "\(.name) \(.severity) \(.url) \(.title)"}]
            | if $total > 0 and length == 0 then error("vulnerabilities without an advisory") else unique end'
        ;;
    *)
        echo "usage: audit-lock.sh composer | npm" >&2
        exit 64
        ;;
esac

mounts=()
for file in "${files[@]}"; do
    # Docker creates a directory at a missing bind-mount source.
    [ -f "$directory/$file" ] || { echo "✗ $directory/$file not found" >&2; exit 64; }
    mounts+=(-v "$PWD/$directory/$file:/audit/$file:ro")
done
command -v jq > /dev/null || { echo "✗ jq is not installed" >&2; exit 64; }

echo "→ $directory/${files[1]}"
for attempt in 1 2 3; do
    [ "$attempt" -eq 1 ] || sleep "$((attempt * 10))"
    answer="$(docker compose -p supply-chain -f tools/supply-chain/compose.yaml run --rm -T "${mounts[@]}" \
        "$client" "${ask[@]}")" || true
    if findings="$(jq -ce "$read_answer" <<< "$answer")"; then
        jq -r "$line"' .[] | (if .fails then "✗ " else "· no fix in range, below HIGH: " end) + (.text | line)' <<< "$findings"
        if jq -e 'any(.fails)' <<< "$findings" > /dev/null; then
            exit 1
        fi
        echo "✓ nothing that fails"
        exit 0
    fi
done
echo "✗ NO VERDICT on $directory/${files[1]}: the registry or its client did not answer. This is not a finding, and not a pass."
exit 2
