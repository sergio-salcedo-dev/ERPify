Feature: Change an identity's status (suspend / deactivate)
  As an administrator
  In order to block a member's access while preserving their history
  I need a gated endpoint that transitions an ACTIVE identity, never leaving the organization without an admin

  # ADMIN-only (users.changeStatus). Only an ACTIVE identity can transition — a same-state PATCH is a 409, not
  # the idempotent no-op a bank account allows, because the identity lifecycle is unidirectional. A successful
  # transition records exactly one identity event and revokes the identity's sessions, which records an
  # all-revoked event only when a live session was there to flip (every target here holds a fixture session);
  # neither is routed to the async worker, so the outbox stays empty (no realtime consumer).
  Background:
    Given I add "Content-Type" header equal to "application/json"
    And I add "Accept" header equal to "application/json"

  # The mutated targets (mallory, trent) are never used as a login in this feature, so a committed transition
  # never poisons a later scenario's session — Behat restores fixtures per feature, not per scenario. The last
  # scenario alone also rewrites two logins by SQL (the administrator, suspended; victor, the viewer, promoted).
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
    And there should be 1 event stored for aggregate "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c" named "erpify.iam.identity.suspended"
    And there should be 1 event stored named "erpify.iam.session.all-revoked"
    And 0 outbox events were created on the queue "async"
    # Budget canary: the admission gate read, the active-admin set lock, the guard's own set read, the wrapped write
    # (+2 BEGIN/COMMIT) and the wrapped session revoke (+4: the identity held against an erasure, then the
    # ordered lock on its active sessions). The lock and the guard are two round trips over
    # one statement: the second re-reads under a lock the first already holds, so it costs a read and never a
    # second acquisition. A shift means an added round trip (e.g. an N+1 in the guard) — re-measure.
    # The caller's second step is +4: it runs in a unit of work of its own that commits before the act, so a
    # refused code's count stands however the act ends — START TRANSACTION, the actor's SELECT … FOR UPDATE, the
    # factor's SELECT … FOR UPDATE (no row here) and COMMIT, as measured through the DBAL debug middleware.
    # The detail resource reads the target's second-factor state (enabled, locked) in one statement: +1.
    # Belonging costs reads of its own: +1 whether the target is a member of the caller's organization, +1 the members the
    # active-admin set is taken from for the
    # lock and +1 for the guard, and +1 before the lock and +1 before the revoke of the sessions, which organizations the
    # target holds one of.
    And 35 requests got executed for doctrine connection "default"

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
    And there should be 0 events stored named "erpify.iam.identity.suspended"
    And there should be 0 events stored named "erpify.iam.identity.deactivated"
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

  Scenario: Re-suspending an already-suspended identity is a 409 invalid-identity-transition (not idempotent)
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
    And the JSON node "type" should be equal to "invalid-identity-transition"
    And there should be 0 events stored named "erpify.iam.identity.suspended"
    And there should be 0 events stored named "erpify.iam.session.all-revoked"

  # Deactivating a SUSPENDED identity hits the same `guardTransitionTo(requiredFrom: ACTIVE)` branch as
  # re-suspend: only an ACTIVE identity may be deactivated, so a post-active wall is never crossed a second
  # time. The last-active-admin guard passes first (sam is a MANAGER, and an ACTIVE ADMIN remains), so the
  # 409 is the transition wall, not the admin-protection one.
  Scenario: Deactivating an already-suspended identity is a 409 invalid-identity-transition (not idempotent)
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a61/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "DEACTIVATED"
    }
    """
    Then the response status code should be 409
    And the JSON node "type" should be equal to "invalid-identity-transition"
    And there should be 0 events stored named "erpify.iam.identity.deactivated"
    And there should be 0 events stored named "erpify.iam.session.all-revoked"

  Scenario Outline: A target outside the two legal transitions is a 422, before the domain is touched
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
    And there should be 0 events stored named "erpify.iam.identity.suspended"

    Examples:
      | status  |
      | FROZEN  |
      | ACTIVE  |
      | INVITED |

  # A payload that never resolves to a valid IdentityStatus target — key missing, null, empty, or wrong-case —
  # is refused at the HTTP mapping boundary as the same 422 validation-failed, before any domain method runs, so
  # no transition event is recorded. Distinct from the outline above, whose values ARE valid enum cases yet fall
  # outside the two offered transitions; here the value is not even a well-typed IdentityStatus.
  Scenario Outline: A malformed status payload is a 422 validation-failed, before the domain is touched
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/status" with body:
    """
    <body>
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And there should be 0 events stored named "erpify.iam.identity.suspended"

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

  # Since an actor may not target itself, the last-admin guard can only be met over sequential HTTP by an actor that no
  # longer counts: the seeded administrator is suspended and its session is seated FROM that suspended row (the
  # firewall drops a session whose copy of the identity no longer matches the stored one, status included, so a
  # suspension written beneath a live session would sign it out), and victor is promoted to be the one ACTIVE
  # administrator left. The shape
  # the guard exists for — two administrators acting on each other concurrently — is not drivable here. Kept
  # LAST in the feature: it suspends the identity every other scenario logs in as.
  Scenario: Suspending the last active administrator is refused with 409 and nothing changes
    Given I execute the SQL query "UPDATE identity_user SET roles = jsonb_build_array('ADMIN')::json WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e'"
    And I execute the SQL query "UPDATE identity_user SET status = 'SUSPENDED' WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66'"
    And I am logged in as an administrator
    And the stored events are cleared
    And I execute the SQL query "SELECT u.id FROM identity_user u JOIN membership m ON m.user_id = u.id WHERE m.organization_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50' AND u.status = 'ACTIVE' AND u.roles::jsonb @> jsonb_build_array('ADMIN')"
    And there should have 1 records in SQL result
    When I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/status" with body:
    """
    {
      "currentPassword": "admin-password",
      "status": "SUSPENDED"
    }
    """
    Then the response status code should be 409
    And the header "Content-Type" should be equal to "application/problem+json"
    And the JSON node "type" should be equal to "last-active-administrator-protected"
    And there should be 0 events stored named "erpify.iam.identity.suspended"
    And there should be 0 events stored named "erpify.iam.session.all-revoked"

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
    And there should be 0 events stored named "erpify.iam.identity.suspended"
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
    And there should be 0 events stored named "erpify.iam.identity.suspended"
