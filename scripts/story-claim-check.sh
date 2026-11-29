#!/usr/bin/env bash
# =============================================================================
# Story claim check
# =============================================================================
#
# Answers one question before a story is started: is someone already on it?
#
# Two sessions once built the same story (doc-12) in parallel, each unaware of
# the other, and the second found out through 51 merge conflicts after the first
# had merged. A worktree reserves files and nothing reserves a STORY, so the
# claim is made public the only way every session can see it: a pull request
# (draft is fine) whose title names the story id, opened as soon as the branch
# exists. This script reads both places a claim can show:
#
#   A. Open pull requests naming the id (GitHub search, title or body).
#   B. Recent commits naming the id as "(<id>)" on any remote branch other than
#      the default one — work pushed before its pull request was opened.
#
# Advisory by default (exit 0); --strict exits 1 when anything is found, and
# exits 2 when GitHub could not be asked, so a caller can tell "nobody" from
# "could not tell". Read-only: it fetches nothing and writes nothing.
#
# Usage: scripts/story-claim-check.sh <story-id> [--strict] [--days N]
#   e.g. scripts/story-claim-check.sh doc-12
# =============================================================================

set -uo pipefail

STRICT=false
DAYS=14
STORY=""

while [ "$#" -gt 0 ]; do
	case "$1" in
		--strict) STRICT=true ;;
		--days)
			shift
			DAYS="${1:-}"
			;;
		-h | --help)
			sed -n '2,26p' "$0" | sed 's/^# \{0,1\}//'
			exit 0
			;;
		*) STORY="$1" ;;
	esac
	shift
done

if ! printf '%s' "$STORY" | grep -Eq '^[A-Za-z0-9][A-Za-z0-9._-]*$'; then
	echo "usage: $0 <story-id> [--strict] [--days N]   (story id like doc-12, mfa-1, ic-3)" >&2
	exit 64
fi

if ! printf '%s' "$DAYS" | grep -Eq '^[0-9]+$'; then
	echo "--days takes a whole number of days" >&2
	exit 64
fi

found=0
unknown=0

remote_url="$(git remote get-url origin 2>/dev/null || true)"
repo="$(printf '%s' "$remote_url" | sed -E 's#^(https://[^/]+/|git@[^:]+:|.*/git/)##; s#\.git$##' | grep -Eo '[^/]+/[^/]+$' || true)"

echo "Story claim check — ${STORY}"

# A. Open pull requests naming the id.
if [ -n "$repo" ] && command -v gh >/dev/null 2>&1; then
	prs="$(gh api -X GET search/issues \
		-f q="repo:${repo} is:pr is:open \"${STORY}\"" \
		--jq '.items[] | "  #\(.number)  \(.title)"' 2>/dev/null)"
	status=$?

	if [ "$status" -ne 0 ]; then
		echo "  ? Could not ask GitHub for open pull requests (gh not authenticated or offline)."
		unknown=1
	elif [ -n "$prs" ]; then
		echo "  ✗ Open pull request(s) already name ${STORY}:"
		printf '%s\n' "$prs"
		found=1
	else
		echo "  ✓ No open pull request names ${STORY}."
	fi
else
	echo "  ? Could not ask GitHub for open pull requests (no origin repository or no gh)."
	unknown=1
fi

# B. Recent commits naming the id on a remote branch other than the default one.
default_ref="$(git symbolic-ref -q --short refs/remotes/origin/HEAD 2>/dev/null || echo origin/main)"
branches="$(git for-each-ref --format='%(refname:short)' refs/remotes/origin 2>/dev/null \
	| grep -vxF "origin/HEAD" | grep -vxF "$default_ref" || true)"
hits=""
shipped=""
# A squash merge leaves the branch's own commits outside the default branch for ever, so "not merged" alone would
# report every shipped branch. A branch whose last naming commit is older than one on the default branch that names
# the same story is reported as probably shipped, not as a claim.
shipped_at="$(git log -1 --format='%ct' --fixed-strings --grep="(${STORY})" "$default_ref" 2>/dev/null || true)"

for branch in $branches; do
	commit="$(git log -1 --since="${DAYS} days ago" --format='%ct %h %s' --fixed-strings \
		--grep="(${STORY})" "$branch" --not "$default_ref" 2>/dev/null || true)"

	[ -z "$commit" ] && continue

	if [ -n "$shipped_at" ] && [ "${commit%% *}" -le "$shipped_at" ]; then
		shipped="${shipped}  ${branch}: ${commit#* }"$'\n'
	else
		hits="${hits}  ${branch}: ${commit#* }"$'\n'
	fi
done

if [ -n "$shipped" ]; then
	echo "  · Branch(es) whose work ${default_ref} already carries a later commit for (${STORY}) — probably shipped:"
	printf '%s' "$shipped"
fi

if [ -n "$hits" ]; then
	echo "  ✗ Commits of the last ${DAYS} days name (${STORY}) on branch(es) not merged into ${default_ref}:"
	printf '%s' "$hits"
	found=1
else
	echo "  ✓ No unmerged branch has a recent commit naming (${STORY}) (as of the last fetch)."
fi

if [ "$found" -eq 1 ]; then
	echo "→ Someone may already be on ${STORY}. Ask the owner before starting it."
elif [ "$unknown" -eq 0 ]; then
	echo "→ Unclaimed. Claim it now: push the branch and open a draft pull request whose title names ${STORY}."
fi

if [ "$STRICT" = true ]; then
	[ "$found" -eq 1 ] && exit 1
	[ "$unknown" -eq 1 ] && exit 2
fi

exit 0
