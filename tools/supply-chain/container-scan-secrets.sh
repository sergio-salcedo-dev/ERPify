#!/bin/sh
# The half of scan-secrets.sh that runs inside the gitleaks container.
#
#   tree <file>...        a tar of the tracked files on stdin; the named ones are read again without their path
#   range <repo> <range>  the repository mounted at <repo>; on stdin, the log of the files to read without their path
set -eu

mode="$1"
shift
status=0

# --redact because a finding is printed in a public CI log; the two ignore flags leave .gitleaks.toml as the only place
# an exception can be written. An `ERR` or `FTL` line is a part of the input gitleaks gave up on, which it does not
# reflect in its exit code.
scan() {
    rc=0
    gitleaks "$@" --config=/scan-config.toml --redact=100 --verbose --no-banner --no-color \
        --ignore-gitleaks-allow --gitleaks-ignore-path=/dev/null > /tmp/scan.log 2>&1 || rc=$?
    cat /tmp/scan.log
    if [ "$rc" -ne 0 ] || grep -qE ' (ERR|FTL) ' /tmp/scan.log; then
        status=1
    fi
}

if [ "$mode" = tree ]; then
    mkdir /tmp/scan
    cd /tmp/scan
    # A stream that arrives empty or cut short fails here rather than being scanned as a clean tree.
    tar -xf -
    test -f CLAUDE.md
    scan dir .
    for file in "$@"; do
        echo "→ $file"
        scan stdin < "$file"
    done
else
    cat > /tmp/skipped.log
    scan git "$1" --log-opts="--text $2"
    echo "→ files gitleaks skips by path"
    scan stdin < /tmp/skipped.log
fi

exit "$status"
