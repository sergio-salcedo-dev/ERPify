# =============================================================================
# lib/access.sh — who a restore lets back in
# =============================================================================
# Sourced by restore-prod.sh after lib/common.sh.
#
# A dump holds who could enter every organization at its moment. Loading it undoes each erasure, removal, suspension
# and withdrawn invitation made since, together with the rows of the trail that recorded them. The database about to
# be replaced is the only place that still knows, so its answer is kept and compared with the restored one.
#
# A state is one line per row, tab-separated, ids and codes only: no address and no name of a person. An organization
# carries its name, because once it is gone its id leads to nobody.
#
#   organization <id> <name>
#   account      <id> <status>
#   membership   <account> <organization> <status> <roles, sorted, comma-separated>
#   invitation   <id> <organization> <status, or `open` while its link works>
#   end
#
# shellcheck shell=bash

# The status of an account is read through its row as JSON, so that a release with no such column reads as one where
# nobody's status changed. Every other column has to be there: a database of another shape is an error, never a
# shorter list. An empty one, on a new host, holds no organization and compares with nothing.
# The dollar signs are PostgreSQL's quotes.
# shellcheck disable=SC2016
ACCESS_STATE='SELECT to_regclass($$public.identity_user$$) IS NULL AS blank \gset
\if :blank
\else
SELECT concat_ws(chr(9), $$organization$$, id, regexp_replace(name, $$[[:cntrl:]]$$, $$ $$, $$g$$)) FROM organization
UNION ALL
SELECT concat_ws(chr(9), $$account$$, id, to_jsonb(u) ->> $$status$$) FROM identity_user u
UNION ALL
SELECT concat_ws(chr(9), $$membership$$, user_id, organization_id, status,
  (SELECT string_agg(role, $$,$$ ORDER BY role) FROM json_array_elements_text(roles) role))
FROM membership
UNION ALL
SELECT concat_ws(chr(9), $$invitation$$, id, organization_id,
  CASE WHEN status <> $$SENT$$ THEN status
       WHEN expires_at > now() AT TIME ZONE $$UTC$$ THEN $$open$$
       ELSE $$EXPIRED$$ END)
FROM iam_invitation;
\endif
SELECT $$end$$;'

# The state of the database that is live now. Fails unless it was written whole.
# $1 = file
access_state() {
  # The single quotes are load-bearing: the variables are the container's.
  # shellcheck disable=SC2016
  compose exec -T database sh -c \
    'psql -X -q -At -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f -' <<< "$ACCESS_STATE" > "$1" \
    && [[ "$(tail -n 1 "$1")" == end ]]
}

# What the restore brought back or took away, with the command that repeats each act. Prints nothing when both states
# say the same, and returns 3 when they have no organization in common: the replaced database was then not this
# installation's (a new host, a rehearsal), and everybody in the dump would read as erased since.
#
# An act with no command is the Users page's, where an administrator of that organization does it.
# $1 = state before the restore, $2 = state after it
access_undone() {
  awk -F '\t' '
    function administers(roles) { return ("," roles ",") ~ /,ADMIN,/ }
    # What a demotion leaves: the other roles, or VIEWER.
    function demoted(roles,   parts, count, i, kept) {
      count = split(roles, parts, ",")
      for (i = 1; i <= count; i++) if (parts[i] != "ADMIN") kept = kept (kept == "" ? "" : ",") parts[i]
      return kept == "" ? "VIEWER" : kept
    }
    function say(section, line) { said[section] = said[section] "    " line "\n" }
    function demotion(who, where) { return "identity:membership:demote " who " --organization=" where }
    # A membership newer than the dump is not in it, so nothing there says that the person still works somewhere.
    function joined_since(who,   i, pair) {
      for (i = 1; i <= was_count; i++) {
        split(was_members[i], pair, SUBSEP)
        if (pair[1] != who || was_members[i] in is_member) continue
        if (pair[2] in is_organization)
          say("membership", "  joined since: iam:invitation:create --organization=" pair[2] ", as " was_roles[was_members[i]])
        else say("membership", "  joined since: " pair[2] ", which is gone")
      }
    }
    FNR == 1 { file++ }
    file == 1 {
      if ($1 == "organization") { was_organizations[++was_organization_count] = $2; was_name[$2] = $3 }
      else if ($1 == "account") was_account[$2] = $3
      else if ($1 == "membership") { was_members[++was_count] = $2 SUBSEP $3; was_member[$2, $3] = $4; was_roles[$2, $3] = $5 }
      else if ($1 == "invitation") was_invitation[$2] = $4
      next
    }
    $1 == "organization" { is_organization[$2]; if ($2 in was_name) common = 1 }
    $1 == "account" { accounts[++account_count] = $2; is_account[$2] = $3 }
    $1 == "membership" { members[++count] = $2 SUBSEP $3; is_member[$2, $3] = $4; is_roles[$2, $3] = $5 }
    $1 == "invitation" && $4 == "open" && was_invitation[$2] != "open" {
      say(was_invitation[$2] == "ACCEPTED" ? "accepted" : "invitation", "iam:invitation:revoke " $2 " --organization=" $3)
    }
    END {
      if (!common) exit 3
      for (i = 1; i <= count; i++) {
        key = members[i]; split(key, pair, SUBSEP); who = pair[1]; where = pair[2]; roles = is_roles[key]
        if (!(who in was_account)) {
          if (administers(roles)) say("account", demotion(who, where))
        } else if (!(key in was_member)) {
          if (administers(roles)) say("membership", demotion(who, where))
          say("membership", "identity:membership:remove " who " --organization=" where)
          joined_since(who)
        } else {
          if (administers(roles) && !administers(was_roles[key])) { say("role", demotion(who, where)); roles = demoted(roles) }
          if (roles != was_roles[key] || is_member[key] != was_member[key])
            say("page", who " in " where ": was " was_member[key] ", " was_roles[key])
        }
      }
      for (i = 1; i <= account_count; i++) {
        who = accounts[i]
        if (!(who in was_account)) say("account", "identity:gdpr:erase-subject " who)
        else if (is_account[who] != was_account[who]) say("status", who ": was " was_account[who] ", is " is_account[who])
      }
      for (i = 1; i <= was_organization_count; i++)
        if (!(was_organizations[i] in is_organization)) say("organization", was_organizations[i] "  " was_name[was_organizations[i]])

      sections = split("account membership role page status invitation accepted organization", order, " ")
      title["account"] = "Accounts that are back, erased since or removed from the only organization they had:"
      title["membership"] = "Memberships that are back. Removing somebody no other organization has erases their account: where\n" \
        "  they joined another since, invite them there and wait until they accept before you remove them:"
      title["role"] = "Administrators again:"
      title["page"] = "Members with another state or other roles. An administrator of that organization puts it back on the Users page:"
      title["status"] = "Accounts with another state. An administrator suspends them on the Users page of each organization they are in:"
      title["invitation"] = "Invitations withdrawn or ended since, whose link works again:"
      title["accepted"] = "Invitations accepted since, whose link works again. Leave it for the person to join again, or withdraw it:"
      title["organization"] = "Organizations created since, which are gone with everything in them:"
      for (i = 1; i <= sections; i++) if (order[i] in said) printf "  %s\n%s", title[order[i]], said[order[i]]
    }' "$1" "$2"
}
