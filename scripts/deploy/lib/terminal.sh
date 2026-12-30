# =============================================================================
# lib/terminal.sh — output that decides nothing
# =============================================================================
# Sourced by the scripts that stop what serves or works. A session that drops, or a pager that quits, leaves them with
# nowhere to write: under `set -e` the first message would then end the run, and leave the application stopped.
#
# shellcheck shell=bash

# With one of them closed, the next file opened would take its number and receive the messages.
[[ -e /proc/self/fd/1 ]] || exec > /dev/null
[[ -e /proc/self/fd/2 ]] || exec 2> /dev/null

# From here the run finishes by itself: what it started inherits this too. Ctrl-C still ends it.
survive_the_terminal() { trap '' PIPE HUP; }

# Runs a command and shows what it says, or reads it to its end when nobody is there. It ends as the command does,
# under pipefail.
aloud() { "$@" 2>&1 | { cat 2>/dev/null || cat > /dev/null; }; }
