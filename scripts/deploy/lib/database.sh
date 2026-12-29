# =============================================================================
# Database side of restore-prod.sh
# =============================================================================
#
# Not executable on its own; meant for `source`.
# shellcheck shell=bash

# Makes the database of its container the one of the dump on its stdin, or leaves it as it was.
#
# `pg_restore --clean` drops only what the dump lists. A key, a function or a table a later release added is not in
# it: the key refuses the DROP of the table it points at, and the function is still there when the migration creates
# it. So every schema that is not PostgreSQL's own goes first and the dump is loaded into none, in ONE transaction. An
# extension goes with the schema it lives in, whichever that is, and comes back from the dump; one in `pg_catalog`
# (plpgsql) stays. One that owns its schema refuses the DROP, and the run rolls back.
#
# That the dump is this application's is settled before anything stops: images_of_dump() refuses one with no `image`
# table of the known shape, which an empty database's or another application's is.
#
# The COMMIT is written only after pg_restore ends well. A dump that stops half-way leaves psql with an open
# transaction and nothing more to read, and the server rolls it back: `--single-transaction` would commit there,
# because all psql sees of a pg_restore that died is the end of its input.
#
# `public` comes back as initdb makes it. The dump's owners and grants name roles this server may not have, and one
# missing role would roll the whole restore back: the php container provisions the roles and their grants.
#
# Exit: 0, committed. 75, refused and rolled back. Anything else, the outcome is unknown: a signal, or psql's 2, a
# connection lost, which may have been while the server was committing.
#
# Without `pipefail` the end of pg_restore would go unseen, so a shell that has none restores nothing.
#
# The quotes are load-bearing: $POSTGRES_USER and $POSTGRES_DB are the container's environment, expanded inside it.
# shellcheck disable=SC2034,SC2016
DATABASE_RESTORE='(set -o pipefail) 2>/dev/null || { echo "this shell has no pipefail" >&2; exit 75; }
set -o pipefail
{
  cat <<"SQL"
BEGIN;
SET LOCAL client_min_messages = warning;
SELECT format($$DROP SCHEMA %I CASCADE$$, nspname) FROM pg_namespace
WHERE nspname !~ $$^pg_$$ AND nspname <> $$information_schema$$ \gexec
CREATE SCHEMA public AUTHORIZATION pg_database_owner;
GRANT USAGE ON SCHEMA public TO PUBLIC;
COMMENT ON SCHEMA public IS $$standard public schema$$;
SQL
  pg_restore -f - --no-owner --no-privileges && echo "COMMIT;"
} | psql -X -q -o /dev/null -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" && exit 0
status=$?
if [ "$status" -eq 2 ] || [ "$status" -ge 128 ]; then exit "$status"; fi
exit 75'
