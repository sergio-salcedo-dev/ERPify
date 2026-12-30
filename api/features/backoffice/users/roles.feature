Feature: Assign an identity's roles
  As an administrator
  In order to adjust what a member can do without re-inviting them
  I need a gated endpoint that replaces an identity's role set, never leaving the organization without an admin

  # ADMIN-only (users.changeRoles). The payload is the complete resulting set, so re-sending the set an identity
  # already holds is a legitimate no-op — unlike the status endpoint, where a same-state PATCH is a 409, because
  # a role set is not unidirectional. A change that actually replaces the set records exactly one identity event
  # and revokes the identity's sessions, which records an organization-revoked event only when a live session was there
  # to flip; neither is routed to the async worker, so the outbox stays empty (no realtime consumer). The guard is only consulted when the change would demote an
  # active administrator.
  Background:
    Given I add "Content-Type" header equal to "application/json"
    And I add "Accept" header equal to "application/json"

  # Fixtures are restored per feature, not per scenario, so every mutated target below (trent, sam, dan) is one
  # this feature never logs in as — a committed change revokes that identity's registry session, which would
  # strand a later scenario that needs it. The exceptions are the administrator, whose account is closed, and victor — the
  # viewer login — promoted, both by SQL and only in the last scenario for exactly this reason.
  Scenario: An administrator replaces a member's role set
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/roles" with body:
    """
    {
      "currentPassword": "admin-password",
      "roles": ["EDITOR", "AUDIT_READER"]
    }
    """
    Then the response status code should be 200
    And I execute the SQL query "SELECT id FROM audit_log WHERE correlation_id = '<correlationId>' AND action = 'SELF_TARGETED_ACT_REFUSED'"
    And there should have 0 records in SQL result
    And the JSON node "data" should have 9 elements
    And the JSON node "data.id" should be equal to "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d"
    And the JSON node "data.email" should be equal to "trent@erpify.test"
    And the JSON node "data.roles" should have 2 elements
    And the JSON node "data.roles[0]" should be equal to "EDITOR"
    And the JSON node "data.roles[1]" should be equal to "AUDIT_READER"
    And there should be 1 event stored named "erpify.organization.membership.roles-changed"
    And there should be 1 event stored named "erpify.iam.session.organization-revoked"
    And 0 outbox events were created on the queue "async"
    # The compliance record of the change, carrying both role sets and nothing else — `User` stays out of the
    # write-capture CDC (that diff would carry `password_hash`), so this explicit row is the ONLY attributable
    # evidence a role change leaves. The erasure refusal depends on it existing.
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'USER_ROLES_CHANGED' AND level = 'security' AND resource_type = 'User' AND resource_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d' AND actor_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66'"
    And there should have 1 records in SQL result
    # "Both role sets and nothing else" read at the column, not at the port: jsonb equality against a value
    # built key by key fails on a missing key, a surplus one (a credential, an email, a diff of the aggregate)
    # and on a value that is not the canonical — sorted, deduplicated — set. The held set is trent's fixture
    # `[MANAGER]`; the assigned one is the request's, sorted.
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'USER_ROLES_CHANGED' AND resource_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d' AND metadata = jsonb_build_object('previous_roles', jsonb_build_array('MANAGER'), 'new_roles', jsonb_build_array('AUDIT_READER', 'EDITOR'))"
    And there should have 1 records in SQL result
    # Budget canary: the lock on the organization's row, the identity held, its membership held and read, held again by the
    # change, the wrapped write (+2 BEGIN/COMMIT)
    # and the wrapped session revoke (+3: the identity held against an erasure, then one statement that locks its active
    # sessions here in order and ends them), with NO
    # guard read — the target is not an administrator, so the
    # directory is never ASKED its question, only told to take the lock. That lock is unconditional on purpose:
    # two changes of who administers one organization have to meet somewhere, and one that is taken only when the guard
    # happens to run is not met by the other.
    # One of the writes is the USER_ROLES_CHANGED insert, written synchronously because it is `security`.
    # A shift means an added round trip; re-measure rather than nudging the number.
    # The caller's second step is +4: it runs in a unit of work of its own that commits before the act, so a
    # refused code's count stands however the act ends — START TRANSACTION, the actor's SELECT … FOR UPDATE, the
    # factor's SELECT … FOR UPDATE (no row here) and COMMIT, as measured through the DBAL debug middleware.
    # The detail resource reads the target's second-factor state (enabled, locked) in one statement: +1.
    # Belonging costs a read of its own: whether the target is a person of the caller's organization.
    # Asking again whether the caller administers the organization, once it is held, is +2: its administrators, and which
    # of them has an account in service.
    # +1 for each of the two events, projected inside the request: how far the log can be read, asked before its page.
    And 38 requests got executed for doctrine connection "default"

  # Roles are orthogonal to the identity lifecycle, so a suspended member is re-roled like any other — the new
  # set simply stays inert until the identity can act again. sam holds no registry session (the fixtures seat
  # one per login a scenario uses, and a suspended identity is never one), so the revocation the change runs
  # flips no row and records no organization-revoked: that event states that sessions were revoked.
  Scenario: A suspended member can still be re-roled
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a61/roles" with body:
    """
    {
      "currentPassword": "admin-password",
      "roles": ["VIEWER"]
    }
    """
    Then the response status code should be 200
    And the JSON node "data.status" should be equal to "SUSPENDED"
    And the JSON node "data.roles[0]" should be equal to "VIEWER"
    And there should be 1 event stored named "erpify.organization.membership.roles-changed"
    And there should be 0 events stored named "erpify.iam.session.organization-revoked"

  # Duplicates collapse to the set the identity already holds, so this is the redundant-save path: it answers
  # with the detail but must not write, emit or — the reason it matters — tear down live sessions.
  Scenario: Re-sending the set a member already holds changes nothing
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a62/roles" with body:
    """
    {
      "currentPassword": "admin-password",
      "roles": ["MANAGER", "MANAGER"]
    }
    """
    Then the response status code should be 200
    And the JSON node "data.roles" should have 1 element
    And the JSON node "data.roles[0]" should be equal to "MANAGER"
    And there should be 0 events stored named "erpify.organization.membership.roles-changed"
    And there should be 0 events stored named "erpify.iam.session.organization-revoked"
    # The only path on which "a change that did not happen leaves no compliance record" is observable: this one
    # answers 200 and COMMITS, so a row written before the set was compared would still be here to count. On the
    # refusal path the same query proves nothing — the 409 aborts the transaction the audit write shares, so any
    # row it had written would have rolled back with it.
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'USER_ROLES_CHANGED' AND resource_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a62'"
    And there should have 0 records in SQL result
    # Its own budget, far below the change path: the transaction opens and closes around the lock on the organization's row
    # and the reads of the identity and of its membership, with nothing written and no revoke behind it. The lock is here too, and not because this
    # branch could deadlock on its own — holding one row and asking for nothing more never closes a cycle —
    # but because which branch this is only becomes knowable after the target row is locked.
    # The caller's second step is +4: it runs in a unit of work of its own that commits before the act, so a
    # refused code's count stands however the act ends — START TRANSACTION, the actor's SELECT … FOR UPDATE, the
    # factor's SELECT … FOR UPDATE (no row here) and COMMIT, as measured through the DBAL debug middleware.
    # The detail resource reads the target's second-factor state (enabled, locked) in one statement: +1.
    # Belonging costs a read of its own: +1 whether the target is a person of the caller's organization.
    # Asking again whether the caller administers the organization, once it is held, is +2: its administrators, and which
    # of them has an account in service.
    And 14 requests got executed for doctrine connection "default"

  @anonymous
  Scenario: An unauthenticated role change is a 401, not a 403
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/roles" with body:
    """
    {
      "currentPassword": "admin-password",
      "roles": ["EDITOR"]
    }
    """
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"

  Scenario: A viewer is refused the role change with 403 — users opts out of tier auto-grant
    Given I am logged in as a viewer
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c/roles" with body:
    """
    {
      "currentPassword": "admin-password",
      "roles": ["EDITOR"]
    }
    """
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"

  Scenario: The default audit-reader session is refused the role change with 403 — changeRoles is ADMIN-only
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c/roles" with body:
    """
    {
      "currentPassword": "admin-password",
      "roles": ["EDITOR"]
    }
    """
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"

  # A committed change revokes every session of its target after the commit, so a change aimed at oneself signs
  # the actor out everywhere — including a session a recovery-secret redemption has just established, when the
  # request came from a stolen session admitted before the redemption evicted it. Refused before any row is
  # touched, whatever the set: a widening that keeps ADMIN, which the administrator invariant would allow, is
  # refused too.
  Scenario Outline: An administrator cannot change their own roles — 409 self-role-change-forbidden
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/<id>/roles" with body:
    """
    {
      "currentPassword": "admin-password",
      "roles": <roles>
    }
    """
    Then the response status code should be 409
    And the header "Content-Type" should be equal to "application/problem+json"
    And the JSON node "type" should be equal to "self-role-change-forbidden"
    And there should be 0 events stored named "erpify.organization.membership.roles-changed"
    And there should be 0 events stored named "erpify.iam.session.organization-revoked"
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'USER_ROLES_CHANGED' AND resource_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM membership WHERE user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66' AND roles::jsonb = jsonb_build_array('ADMIN')"
    And there should have 1 records in SQL result
    # The refusal is recorded, once, on the actor axis alone: the target is the actor by definition, so the row
    # names no resource, and its metadata is the problem type and the route — never the request body.
    And I execute the SQL query "SELECT action, level, actor_type, actor_id, resource_type, resource_id, metadata FROM audit_log WHERE correlation_id = '<correlationId>'"
    And the SQL result as JSON should be:
    """
    [
      {
        "action": "SELF_TARGETED_ACT_REFUSED",
        "level": "security",
        "actor_type": "user",
        "actor_id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66",
        "resource_type": null,
        "resource_id": null,
        "metadata": "{\"route\": \"backoffice_user_change_roles\", \"refusal\": \"self-role-change-forbidden\"}"
      }
    ]
    """

    # The second row spells the actor's own id in upper case: RFC 4122 hex is case-insensitive, so it is the
    # same identity and must not slip past the refusal.
    Examples:
      | id                                   | roles               |
      | 0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66 | ["EDITOR"]          |
      | 0190A1B2-C3D4-7E5F-8A9B-0C1D2E3F4A66 | ["ADMIN", "EDITOR"] |
      | 0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66 | ["ADMIN"]           |

  Scenario Outline: A malformed set is a 422, before the domain is touched
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/roles" with body:
    """
    {
      "currentPassword": "admin-password",
      "roles": <roles>
    }
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And there should be 0 events stored named "erpify.organization.membership.roles-changed"

    # The two object bodies carry a legal role under a key. Every member-level constraint accepts them, so only
    # the list check stands between a JSON object and a variadic spread that would read its keys as named
    # arguments — the "userId" key collides with the route id and would answer 500 instead of 422.
    Examples:
      | roles                 |
      | []                    |
      | ["ROOT"]              |
      | ["EDITOR", "ROOT"]    |
      | {"a": "EDITOR"}       |
      | {"userId": "EDITOR"}  |

  Scenario: A body carrying a member the payload does not declare is refused, naming it
    # "status" is a legal instruction on a sibling endpoint, so silently discarding it would tell the caller a
    # status change succeeded when only the roles were replaced.
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/roles" with body:
    """
    {
      "currentPassword": "admin-password",
      "roles": ["EDITOR"],
      "status": "SUSPENDED"
    }
    """
    Then the response status code should be 422
    And the header "Content-Type" should be equal to "application/problem+json"
    And the JSON node "type" should be equal to "validation-failed"
    And the JSON node "violations" should have 1 elements
    And the JSON node "violations[0].field" should be equal to "status"
    And there should be 0 events stored named "erpify.organization.membership.roles-changed"
    And there should be 0 events stored named "erpify.iam.session.organization-revoked"

  Scenario: Every surplus member is named, not just the first
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/roles" with body:
    """
    {
      "currentPassword": "admin-password",
      "roles": ["EDITOR"],
      "status": "SUSPENDED",
      "id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a99"
    }
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And the JSON node "violations" should have 2 elements
    And there should be 0 events stored named "erpify.organization.membership.roles-changed"

  Scenario Outline: A malformed id returns a 400 invalid-uuid Problem Details body
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/<id>/roles" with body:
    """
    {
      "currentPassword": "admin-password",
      "roles": ["EDITOR"]
    }
    """
    Then the response status code should be 400
    And the JSON node "type" should be equal to "invalid-uuid"
    And the JSON node "status" should be equal to the number 400
    And there should be 0 events stored named "erpify.organization.membership.roles-changed"
    And there should be 0 events stored named "erpify.iam.session.organization-revoked"

    Examples:
      | id         |
      | not-a-uuid |
      | 123        |

  Scenario: Changing the roles of a well-formed but unknown id is a 404 user-not-found
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/2e6d865c-17b0-476a-85f2-037bf6d3b3dc/roles" with body:
    """
    {
      "currentPassword": "admin-password",
      "roles": ["EDITOR"]
    }
    """
    Then the response status code should be 404
    And the JSON node "type" should be equal to "user-not-found"
    And there should be 0 events stored named "erpify.organization.membership.roles-changed"
    And there should be 0 events stored named "erpify.iam.session.organization-revoked"

  # The permission is decided when the request arrives and asked again once the organization is held, so somebody who
  # stopped administering in between is refused. One request at a time shows it with an account closed beneath a session
  # seated from the closed row (the firewall drops a session whose copy of the identity no longer matches the stored
  # one). That the last administrator stays is drivable only by two at once, and is proven with two processes.
  # It closes the account the other scenarios log in as.
  Scenario: An administrator who stopped being one demotes nobody
    Given I execute the SQL query "UPDATE membership SET roles = jsonb_build_array('ADMIN')::json WHERE user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e'"
    And I execute the SQL query "UPDATE identity_user SET status = 'DEACTIVATED' WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66'"
    And I am logged in as an administrator
    And the stored events are cleared
    And I execute the SQL query "SELECT m.id FROM membership m JOIN identity_user u ON u.id = m.user_id WHERE m.organization_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50' AND m.status = 'ACTIVE' AND u.status = 'ACTIVE' AND m.roles::jsonb @> jsonb_build_array('ADMIN')"
    And there should have 1 records in SQL result
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/roles" with body:
    """
    {
      "currentPassword": "admin-password",
      "roles": ["EDITOR"]
    }
    """
    Then the response status code should be 403
    And the header "Content-Type" should be equal to "application/problem+json"
    And the JSON node "type" should be equal to "administration-no-longer-held"
    And there should be 0 events stored named "erpify.organization.membership.roles-changed"
    And there should be 0 events stored named "erpify.iam.session.organization-revoked"

  # Re-proving the caller's password is what turns "whoever holds the session cookie" into "whoever holds the
  # cookie AND the password": a stolen administrator session can otherwise plant an administrator that
  # evicting the session does not reach. The proof precedes every write, so the target keeps its roles.
  Scenario: A wrong current password is refused before the roles are touched
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/roles" with body:
    """
    {
      "roles": ["ADMIN"],
      "currentPassword": "not-the-admin-password"
    }
    """
    Then the response status code should be 403
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "invalid-current-password"
    And there should be 0 events stored named "erpify.organization.membership.roles-changed"
    And there should be 0 events stored named "erpify.iam.session.organization-revoked"
    And I execute the SQL query "SELECT id FROM audit_log WHERE correlation_id = '<correlationId>' AND action = 'INVALID_CURRENT_PASSWORD'"
    And there should have 1 records in SQL result

  Scenario: A role change that carries no current password is a 422, never a change
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/roles" with body:
    """
    {
      "roles": ["EDITOR"]
    }
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And the JSON node "violations[0].field" should be equal to "currentPassword"
    And there should be 0 events stored named "erpify.organization.membership.roles-changed"
