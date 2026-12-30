Feature: Change a member's status (suspend / reinstate / deactivate)
  As an administrator
  In order to block a member's access while preserving their history
  I need a gated endpoint that suspends or reinstates a member of the organization and closes an account, never leaving the organization without an admin

  # ADMIN-only (users.changeStatus). Suspending and reinstating are of the membership, deactivating is of the account.
  # A same-state PATCH is a 409, not the idempotent no-op a bank account allows. A successful
  # transition records exactly one event, and one that bars somebody revokes the identity's sessions, which records an
  # revocation event only when a live session was there to flip (every target here holds a fixture session);
  # neither is routed to the async worker, so the outbox stays empty (no realtime consumer).
  Background:
    Given I add "Content-Type" header equal to "application/json"
    And I add "Accept" header equal to "application/json"

  # The mutated targets (mallory, trent) are never used as a login in this feature, so a committed transition
  # never poisons a later scenario's session — Behat restores fixtures per feature, not per scenario. The last
  # scenario alone also rewrites two logins by SQL (the administrator, whose account is closed; victor, the viewer, promoted).
  Scenario: An administrator suspends an active member
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "SUSPENDED"
    }
    """
    Then the response status code should be 200
    And I execute the SQL query "SELECT id FROM audit_log WHERE correlation_id = '<correlationId>' AND action = 'SELF_TARGETED_ACT_REFUSED'"
    And there should have 0 records in SQL result
    And the JSON node "data" should have 9 elements
    And the JSON node "data.id" should be equal to "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c"
    And the JSON node "data.email" should be equal to "mallory@erpify.test"
    And the JSON node "data.status" should be equal to "SUSPENDED"
    And there should be 1 event stored named "erpify.organization.membership.suspended"
    And there should be 1 event stored named "erpify.iam.session.organization-revoked"
    # Who did it and to whom is in the trail alone: the event says that it happened.
    And I execute the SQL query "SELECT action, level, actor_id, resource_type, resource_id, metadata FROM audit_log WHERE correlation_id = '<correlationId>' AND resource_id IS NOT NULL"
    And the SQL result as JSON should be:
    """
    [
      {
        "action": "USER_SUSPENDED",
        "level": "security",
        "actor_id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66",
        "resource_type": "User",
        "resource_id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c",
        "metadata": "{}"
      }
    ]
    """
    And 0 outbox events were created on the queue "async"
    # Budget canary: the lock on the organization's row, the identity held, the guard's two reads (who administers the
    # organization, and which of them has an account in service), the membership held, the wrapped write (+2 BEGIN/COMMIT)
    # and the wrapped session revoke (+3: the identity held against an erasure, then one statement that locks its active
    # sessions here in order and ends them). A shift means an added round trip (e.g. an N+1 in the guard) — re-measure.
    # The caller's second step is +4: it runs in a unit of work of its own that commits before the act, so a
    # refused code's count stands however the act ends — START TRANSACTION, the actor's SELECT … FOR UPDATE, the
    # factor's SELECT … FOR UPDATE (no row here) and COMMIT, as measured through the DBAL debug middleware.
    # The detail resource reads the target's second-factor state (enabled, locked) in one statement: +1.
    # Belonging costs a read of its own: whether the target is a person of the caller's organization.
    # Asking again whether the caller administers the organization, once it is held, is +2: its administrators, and which
    # of them has an account in service. The row in the trail is +1.
    # +1 for each of the two events, projected inside the request: how far the log can be read, asked before its page.
    And 39 requests got executed for doctrine connection "default"

  Scenario: An administrator deactivates an active member
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "DEACTIVATED"
    }
    """
    Then the response status code should be 200
    And the JSON node "data.status" should be equal to "DEACTIVATED"
    And there should be 1 event stored for aggregate "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d" named "erpify.iam.identity.deactivated"
    And there should be 1 event stored named "erpify.iam.session.all-revoked"
    And 0 outbox events were created on the queue "async"

  @anonymous
  Scenario: An unauthenticated status change is a 401, not a 403
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "SUSPENDED"
    }
    """
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"

  Scenario: A viewer is refused the status change with 403 — users opts out of tier auto-grant
    Given I am logged in as a viewer
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "SUSPENDED"
    }
    """
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"

  Scenario: The default audit-reader session is refused the status change with 403 — changeStatus is ADMIN-only
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "SUSPENDED"
    }
    """
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"

  # A committed transition revokes every session of its target after the commit, so a stolen administrator
  # session admitted before a recovery-secret redemption evicted it could suspend its own identity and sign out
  # the session that redemption has just established. Refused before any row is touched; no legitimate
  # self-targeted transition exists, because an identity cannot reinstate itself.
  Scenario Outline: An administrator cannot change the status of their own account — 409 self-status-change-forbidden
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/<id>/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "<status>"
    }
    """
    Then the response status code should be 409
    And the header "Content-Type" should be equal to "application/problem+json"
    And the JSON node "type" should be equal to "self-status-change-forbidden"
    And there should be 0 events stored named "erpify.organization.membership.suspended"
    And there should be 0 events stored named "erpify.iam.identity.deactivated"
    And there should be 0 events stored named "erpify.iam.session.organization-revoked"
    And there should be 0 events stored named "erpify.iam.session.all-revoked"
    And I execute the SQL query "SELECT id FROM identity_user WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66' AND status = 'ACTIVE'"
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
        "metadata": "{\"route\": \"backoffice_user_change_status\", \"refusal\": \"self-status-change-forbidden\"}"
      }
    ]
    """

    # The last row spells the actor's own id in upper case: the same identity, which must not slip past.
    Examples:
      | id                                   | status      |
      | 0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66 | SUSPENDED   |
      | 0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66 | DEACTIVATED |
      | 0190A1B2-C3D4-7E5F-8A9B-0C1D2E3F4A66 | SUSPENDED   |

  Scenario: Re-suspending a suspended member is a 409 invalid-membership-transition (not idempotent)
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a61/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "SUSPENDED"
    }
    """
    Then the response status code should be 409
    And the JSON node "type" should be equal to "invalid-membership-transition"
    And there should be 0 events stored named "erpify.organization.membership.suspended"
    And there should be 0 events stored named "erpify.iam.session.organization-revoked"

  Scenario: A suspended member is reinstated
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a61/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "ACTIVE"
    }
    """
    Then the response status code should be 200
    And the JSON node "data.status" should be equal to "ACTIVE"
    And the JSON node "data.roles[0]" should be equal to "MANAGER"
    And there should be 1 event stored named "erpify.organization.membership.reinstated"
    And there should be 0 events stored named "erpify.iam.session.organization-revoked"

  Scenario: Reinstating a member who is not suspended is a 409 invalid-membership-transition
    Given I am logged in as an administrator
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a61/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "ACTIVE"
    }
    """
    Then the response status code should be 409
    And the JSON node "type" should be equal to "invalid-membership-transition"

  Scenario: A reinstated member can be suspended again
    Given I am logged in as an administrator
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a61/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "SUSPENDED"
    }
    """
    Then the response status code should be 200
    And the JSON node "data.status" should be equal to "SUSPENDED"

  # The account is closed whatever the organization had made of the member, so nobody has to be reinstated first. The
  # member list then shows the account's state, which is the one that decides.
  Scenario: A suspended member is deactivated without being reinstated
    Given I am logged in as an administrator
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a61/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "DEACTIVATED"
    }
    """
    Then the response status code should be 200
    And the JSON node "data.status" should be equal to "DEACTIVATED"
    And there should be 1 event stored for aggregate "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a61" named "erpify.iam.identity.deactivated"

  # A closed account is out of every organization's reach: neither state of the membership would let anybody in.
  Scenario Outline: The membership of a closed account cannot change — 409 invalid-identity-transition
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a62/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "<status>"
    }
    """
    Then the response status code should be 409
    And the JSON node "type" should be equal to "invalid-identity-transition"
    And there should be 0 events stored named "erpify.organization.membership.suspended"
    And there should be 0 events stored named "erpify.organization.membership.reinstated"

    Examples:
      | status      |
      | ACTIVE      |
      | SUSPENDED   |
      | DEACTIVATED |

  Scenario Outline: A target outside the three transitions is a 422, before the domain is touched
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "<status>"
    }
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And there should be 0 events stored named "erpify.organization.membership.suspended"

    Examples:
      | status  |
      | FROZEN  |
      | INVITED |

  # A payload that never resolves to a valid target — key missing, null, empty, or wrong-case —
  # is refused at the HTTP mapping boundary as the same 422 validation-failed, before any domain method runs, so
  # no transition event is recorded. Distinct from the outline above, whose values are words the register
  # may show yet no transition leads to; here the value is not even a well-typed status.
  Scenario Outline: A malformed status payload is a 422 validation-failed, before the domain is touched
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/status" with body:
    """
    <body>
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And there should be 0 events stored named "erpify.organization.membership.suspended"

    Examples:
      | body                                                         |
      | {"currentPassword": "admin-password"}                          |
      | {"status": null, "currentPassword": "admin-password"}        |
      | {"status": "", "currentPassword": "admin-password"}          |
      | {"status": "suspended", "currentPassword": "admin-password"} |

  Scenario Outline: A malformed id returns a 400 invalid-uuid Problem Details body
    Given I am logged in as an administrator
    When I send a PATCH request to "/backoffice/users/<id>/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "SUSPENDED"
    }
    """
    Then the response status code should be 400
    And the JSON node "type" should be equal to "invalid-uuid"
    And the JSON node "status" should be equal to the number 400

    Examples:
      | id         |
      | not-a-uuid |
      | 123        |

  Scenario: Changing the status of a well-formed but unknown id is a 404 user-not-found
    Given I am logged in as an administrator
    When I send a PATCH request to "/backoffice/users/2e6d865c-17b0-476a-85f2-037bf6d3b3dc/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "SUSPENDED"
    }
    """
    Then the response status code should be 404
    And the JSON node "type" should be equal to "user-not-found"

  # The permission is decided when the request arrives and asked again once the organization is held, so somebody who
  # stopped administering in between is refused. One request at a time shows it with an account closed beneath a session
  # seated from the closed row (the firewall drops a session whose copy of the identity no longer matches the stored
  # one). That the last administrator stays is drivable only by two at once, and is proven with two processes.
  # It closes the account the other scenarios log in as.
  Scenario: An administrator who stopped being one suspends nobody
    Given I execute the SQL query "UPDATE membership SET roles = jsonb_build_array('ADMIN')::json WHERE user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e'"
    And I execute the SQL query "UPDATE identity_user SET status = 'DEACTIVATED' WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66'"
    And I am logged in as an administrator
    And the stored events are cleared
    And I execute the SQL query "SELECT m.id FROM membership m JOIN identity_user u ON u.id = m.user_id WHERE m.organization_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50' AND m.status = 'ACTIVE' AND u.status = 'ACTIVE' AND m.roles::jsonb @> jsonb_build_array('ADMIN')"
    And there should have 1 records in SQL result
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "SUSPENDED"
    }
    """
    Then the response status code should be 403
    And the header "Content-Type" should be equal to "application/problem+json"
    And the JSON node "type" should be equal to "administration-no-longer-held"
    And there should be 0 events stored named "erpify.organization.membership.suspended"
    And there should be 0 events stored named "erpify.iam.session.organization-revoked"

  # Re-proving the caller's password is what turns "whoever holds the session cookie" into "whoever holds the
  # cookie AND the password": a suspended owner's next redemption is refused, so evicting the session that did
  # the suspending does not give the access back. The proof precedes every write.
  Scenario: A wrong current password is refused before the status is touched
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/status" with body:
    """
    {
      "status": "SUSPENDED",
      "currentPassword": "not-the-admin-password"
    }
    """
    Then the response status code should be 403
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "invalid-current-password"
    And there should be 0 events stored named "erpify.organization.membership.suspended"
    And I execute the SQL query "SELECT id FROM audit_log WHERE correlation_id = '<correlationId>' AND action = 'INVALID_CURRENT_PASSWORD'"
    And there should have 1 records in SQL result

  Scenario: A status change that carries no current password is a 422, never a transition
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/status" with body:
    """
    {
      "status": "SUSPENDED"
    }
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And the JSON node "violations[0].field" should be equal to "currentPassword"
    And there should be 0 events stored named "erpify.organization.membership.suspended"
