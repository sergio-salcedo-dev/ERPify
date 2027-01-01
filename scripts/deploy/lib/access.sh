# =============================================================================
# lib/access.sh — what differs between two databases in who may enter
# =============================================================================
# Sourced by restore-prod.sh after lib/common.sh.
#
# A dump holds who could enter every organization at its moment. Loading it undoes each erasure, removal, suspension
# and withdrawn invitation made since, together with the rows of the trail that recorded them. The database about to
# be replaced is the only place that still knows, so its answer is kept and compared with the restored one.
#
# A state is one line per row, tab-separated: what it is, its id, its organization or `-`, and what is compared. No
# address and no name of a person; an organization carries its name, because once it is gone its id leads to nobody.
#
#   latest       <last instant written down in the database, UTC>
#   organization <id>      -              <name>
#   account      <id>      -              <status>
#   membership   <account> <organization> <status, then the roles in order>
#   invitation   <id>      <organization> <status, or `open until <instant>` while its link works>  <account that accepted it>
#   secured      <account> -              <last instant somebody secured it, UTC>
#   factor-reset <account> -              <last instant its second factor was reset, UTC>
#   end
#
# shellcheck shell=bash

# When the last event or entry of the trail was written: which of two databases is the newer one.
# The dollar signs are PostgreSQL's quotes.
# shellcheck disable=SC2016
ACCESS_LATEST='SELECT $$latest$$ || chr(9) || coalesce(to_char(greatest(
  (SELECT max(recorded_on) FROM event_store), (SELECT max(occurred_on) FROM audit_log)
) AT TIME ZONE $$UTC$$, $$YYYY-MM-DD HH24:MI:SS.US$$), $$$$);'

# The status of an account is read through its row as JSON, so that a release with no such column answers with none, and
# nothing is said of a status only one of the two databases has. Every other column has to be there: a database of another shape is an error, never a
# shorter list. An empty one, on a new host, holds no organization and compares with nothing.
# shellcheck disable=SC2016
ACCESS_STATE='SELECT to_regclass($$public.identity_user$$) IS NULL AS blank \gset
\if :blank
\else
'"$ACCESS_LATEST"'
SELECT concat_ws(chr(9), $$organization$$, id, $$-$$, regexp_replace(name, $$[[:cntrl:]]$$, $$ $$, $$g$$)) FROM organization
UNION ALL
SELECT concat_ws(chr(9), $$account$$, id, $$-$$, to_jsonb(u) ->> $$status$$) FROM identity_user u
UNION ALL
SELECT concat_ws(chr(9), $$membership$$, user_id, organization_id, concat_ws($$, $$, status,
  (SELECT string_agg(role, $$, $$ ORDER BY role) FROM json_array_elements_text(roles) role)))
FROM membership
UNION ALL
SELECT concat_ws(chr(9), $$invitation$$, id, organization_id,
  CASE WHEN status <> $$SENT$$ THEN status
       WHEN expires_at > now() AT TIME ZONE $$UTC$$ THEN $$open until $$ || to_char(expires_at, $$YYYY-MM-DD HH24:MI:SS$$)
       ELSE $$EXPIRED$$ END,
  CASE WHEN status = $$ACCEPTED$$ THEN invited_user_id END)
FROM iam_invitation
UNION ALL
SELECT concat_ws(chr(9), CASE action WHEN $$ACCOUNT_SECURED$$ THEN $$secured$$ ELSE $$factor-reset$$ END, resource_id, $$-$$,
  to_char(max(occurred_on) AT TIME ZONE $$UTC$$, $$YYYY-MM-DD HH24:MI:SS.US$$))
FROM audit_log
WHERE action IN ($$ACCOUNT_SECURED$$, $$SECOND_FACTOR_RESET$$) AND resource_id IN (SELECT id FROM identity_user)
GROUP BY action, resource_id;
\endif
SELECT $$end$$;'

# Asks the database that is live now.
# $1 = statement
access_ask() {
  # The single quotes are load-bearing: the variables are the container's.
  # shellcheck disable=SC2016
  compose exec -T database sh -c \
    'psql -X -q -At -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f -' <<< "$1"
}

# Prints the state of the database that is live now. Fails unless all of it arrived.
access_state() {
  local state
  state="$(access_ask "$ACCESS_STATE")" && [[ $'\n'"$state" == *$'\n'end ]] && printf '%s\n' "$state"
}

# What differs, as facts: two databases say what, and never why. An account secured, or its second factor reset, is the
# exception: the trail says what was done, and whoever it was taken from holds again what the backup has, so the command
# goes with it. Prints nothing when they say the same, and returns 3
# when they have no organization in common: the replaced database was then not this installation's (a new host, a
# rehearsal), and everybody in the dump would read as erased since.
# $1 = state before the restore, $2 = state after it
access_differences() {
  awk -F '\t' '
    function value(file, key) { return (file, key) in values ? values[file, key] : "absent" }
    function say(section, line) { said[section] = said[section] "    " line "\n" }
    FNR == 1 { file++ }
    $1 == "organization" || $1 == "account" || $1 == "membership" || $1 == "invitation" ||
    $1 == "secured" || $1 == "factor-reset" {
      key = $1 SUBSEP $2 SUBSEP $3
      if (!(key in known)) { known[key]; keys[++count] = key }
      values[file, key] = $4
      if ($1 == "organization") name[$2] = $4
      if (file == 1 && $5 != "") accepted_by[key] = $5
    }
    END {
      for (i = 1; i <= count; i++)
        if (keys[i] ~ /^organization/ && (1, keys[i]) in values && (2, keys[i]) in values) common = 1
      if (!common) exit 3
      done["secured"] = "secured"; command["secured"] = "identity:account:secure"
      done["factor-reset"] = "second factor reset"; command["factor-reset"] = "identity:second-factor:reset"
      for (i = 1; i <= count; i++) {
        key = keys[i]; before = value(1, key); now = value(2, key)
        if (before == now) continue
        if (key ~ /^account/ && (before == "" || now == "")) continue
        split(key, part, SUBSEP)
        if (part[1] in command) {
          if (before == "absent" || (now != "absent" && now >= before)) continue
          if (!((2, "account" SUBSEP part[2] SUBSEP "-") in values)) continue
          say("taken", "account " part[2] ": " done[part[1]] " on " before " UTC. Repeat " command[part[1]] " " (part[1] == "secured" ? part[2] : "<its address>") " --force")
          continue
        }
        subject = part[1] " " part[2] (part[3] == "-" ? "" : " in " part[3] " (" name[part[3]] ")") ": "
        if (part[1] == "invitation") {
          if (before !~ /^open/ && now !~ /^open/) continue
          if (key in accepted_by)
            before = before " by " accepted_by[key] ", membership " value(1, "membership" SUBSEP accepted_by[key] SUBSEP part[3])
          say("invitation", subject before " -> " now)
        } else if (before == "absent") say("backup", subject now)
        else if (now == "absent") say("replaced", subject before)
        else say("both", subject before " -> " now)
      }
      sections = split("taken backup both invitation replaced", order, " ")
      title["taken"] = "Secured, or its second factor reset, after the backup: whoever that was done against has again the password or the\n" \
        "  factor it took from them:"
      title["backup"] = "In the backup and not in the replaced database: erased or removed since, or lost there, or created after it if that\n" \
        "  database was the older one, or came itself from an older backup:"
      title["both"] = "In both, and different (replaced database -> now):"
      title["invitation"] = "Invitations whose link changes (replaced database -> now). Open in both, the link sent with the date of now\n" \
        "  works again and the other one is dead:"
      title["replaced"] = "In the replaced database and not in the backup, so gone now:"
      for (i = 1; i <= sections; i++) if (order[i] in said) printf "  %s\n%s", title[order[i]], said[order[i]]
    }' "$1" "$2"
}
