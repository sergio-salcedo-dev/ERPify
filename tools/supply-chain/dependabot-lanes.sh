#!/usr/bin/env bash
# Says which lanes of .github/dependabot.yaml failed on their last run. GitHub shows that only in the Dependabot tab: no
# pull request, no red check, no mail. Reads the runs with `gh`, and needs `actions: read`.
#
# Exit 0: every last run ended well. Exit 1: one did not. Exit 2: no verdict, no answer or no run of any lane in it.
#
# A lane's run is named "docker in /api, /pwa - Update #123". One named "… for node - …" is about a single pull request
# or advisory, may never run again, and is left out. A lane is its ecosystem, which dependabot.yaml names once each: the
# directories in the name change with the file, and a name no longer used would keep its last failure. A cancelled or
# skipped run says nothing about the lane, so the one before it counts.
set -euo pipefail

since="$(date -u -d '10 days ago' +%F)"
echo "→ Dependabot lanes"
if runs="$(gh api --paginate --slurp \
        "repos/$GH_REPO/actions/runs?event=dynamic&branch=main&status=completed&per_page=100&created=%3E%3D$since")" &&
    lanes="$(jq -ce '[.[].workflow_runs[] | select(.path == "dynamic/dependabot/dependabot-updates")
            | select(.conclusion | IN("cancelled", "skipped") | not)
            | select(.name | test(" for .* - Update #") | not) | .lane = (.name | sub(" - Update #.*"; ""))]
        | group_by(.lane | sub(" in .*"; "")) | map(max_by(.created_at)) | if length > 0 then . else error("no lane") end' <<< "$runs")"; then
    failed="$(jq -r '.[] | select(.conclusion != "success")
        | "✗ \(.lane): \(.conclusion) \(.html_url)"' <<< "$lanes")"
    [ -z "$failed" ] || { echo "$failed"; exit 1; }
    echo "✓ nothing that fails"
    exit 0
fi
echo "✗ NO VERDICT on the Dependabot lanes: GitHub did not answer, or named no run."
exit 2
