Feature: Revoke a pending invitation from the console
  As an administrator
  In order to pull back an invitation that should never have gone out
  I need one authenticated action, keyed by the invited person, that retires their live invitation
  and kills the delivered accept token — without a container shell

  # ADMIN-only (users.revokeInvitation). The endpoint is keyed by the USER, not by the invitation: the console
  # operates on a row of the users register, which is owned by Identity and knows nothing of iam_invitation.
  # An organization has at most one pending invitation to an address, and each one shows a person of its own.
  Background:
    # The seeded invitation is consumed by the scenarios below, so restore it before each one (the suite
    # restores only per-feature otherwise), the same reason the accept feature reloads.
    Given I reload the fixtures
    And I add "Content-Type" header equal to "application/json"
    And I add "Accept" header equal to "application/json"

  Scenario: An administrator revokes a member's pending invitation
    Given I am logged in as an administrator
    And the stored events are cleared
    And I reset the stats for all doctrine connections
    When I send a DELETE request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70/invitation"
    Then the response status code should be 204
    And the response should be empty
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE invited_user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70' AND status = 'REVOKED'"
    And there should have 1 records in SQL result
    And there should be 1 event stored named "erpify.iam.invitation.revoked"
    # It forgets whom it was for, and nobody was created that would have to be withdrawn.
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90' AND address IS NULL AND roles IS NULL"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'iris@erpify.test'"
    And there should have 0 records in SQL result
    # Invitation events are deliberately unrouted — no realtime consumer — so the write leaves async empty.
    And 0 outbox events were created on the queue "async"
    # The event store records the transition, never who pulled the invitation back: the security row is who.
    And I execute the SQL query "SELECT action, level, actor_type, actor_id, resource_type, resource_id FROM audit_log WHERE action = 'INVITATION_REVOKED'"
    And the SQL result as JSON should be:
    """
    [
      {
        "action": "INVITATION_REVOKED",
        "level": "security",
        "actor_type": "user",
        "actor_id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66",
        "resource_type": "Invitation",
        "resource_id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90"
      }
    ]
    """
    # The wrapped write's query budget (auth/admission lookups are excluded from the counter): the invitation read under
    # its row lock and updated, its event appended and projected inside the request, and the audit row. Measured, not
    # derived: a drop here means one of those stopped happening.
    And 15 requests got executed only for doctrine connection "default"

  Scenario: The delivered token stops working the moment the invitation is revoked
    Given I am logged in as an administrator
    When I send a DELETE request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70/invitation"
    Then the response status code should be 204
    And I add "Origin" header equal to "http://localhost"
    And I add "X-CSRF-Token" header equal to "behat-stateless-csrf-nonce-000000"
    # The whole point of the lever: the link that was already emailed collapses into the same opaque wall as
    # a forged one, so revocation is not merely a status change in a table nobody consults.
    And I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.behat-known-invitation-secret",
      "password": "a-brand-new-password"
    }
    """
    And the response status code should be 400
    And the JSON node "type" should be equal to "invalid-token"
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'iris@erpify.test'"
    And there should have 0 records in SQL result

  Scenario: A revoked invitee leaves the register, and the member list never showed them
    Given I am logged in as an administrator
    And I send a "GET" request to "/organization/members?limit=100"
    And the response should not contain "iris@erpify.test"
    And I send a "GET" request to "/backoffice/users?limit=100"
    And the response should contain "iris@erpify.test"
    When I send a DELETE request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70/invitation"
    Then the response status code should be 204
    And I send a "GET" request to "/backoffice/users?limit=100"
    And the response status code should be 200
    And the response should not contain "iris@erpify.test"
    # Another person still pending is untouched.
    And the response should contain "ingrid"

  # Nothing is left of the address, so the way back is a fresh invitation: whose row is another person's.
  Scenario: The address of a revoked invitee can be invited again at once
    Given I am logged in as an administrator
    When I send a DELETE request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70/invitation"
    Then the response status code should be 204
    And I send a POST request to "/backoffice/invitations" with body:
    """
    { "email": "iris@erpify.test", "roles": ["VIEWER"] }
    """
    And the response status code should be 201
    And I send a "GET" request to "/backoffice/users?limit=100"
    And the response should contain "iris@erpify.test"
    And the response should not contain "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70"

  Scenario: Revoking again is a 404 — a spent invitation is not revocable
    Given I am logged in as an administrator
    When I send a DELETE request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70/invitation"
    Then the response status code should be 204
    And I send a DELETE request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70/invitation"
    And the response status code should be 404
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "revocable-invitation-not-found"
    And the JSON node "userId" should be equal to "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70"

  Scenario Outline: Nothing revocable is a 404, whether the person is active or unknown
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a DELETE request to "/backoffice/users/<id>/invitation"
    Then the response status code should be 404
    And the JSON node "type" should be equal to "revocable-invitation-not-found"
    And there should be 0 events stored named "erpify.iam.invitation.revoked"

    # An active member never had an invitation left to pull; a well-formed id naming nobody is the same
    # answer, because the endpoint never confirms whether a person exists.
    Examples:
      | case            | id                                   |
      | active member   | 0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d |
      | unknown person  | 2e6d865c-17b0-476a-85f2-037bf6d3b3dc |

  Scenario Outline: A malformed user id returns a 400 invalid-uuid Problem Details body
    Given I am logged in as an administrator
    When I send a DELETE request to "/backoffice/users/<id>/invitation"
    Then the response status code should be 400
    And the JSON node "type" should be equal to "invalid-uuid"
    And the JSON node "status" should be equal to the number 400

    Examples:
      | id         |
      | not-a-uuid |
      | 123        |

  Scenario: A viewer is refused the revocation with 403 — users opts out of tier auto-grant
    Given I am logged in as a viewer
    And the stored events are cleared
    When I send a DELETE request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70/invitation"
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"
    And there should be 0 events stored named "erpify.iam.invitation.revoked"
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE invited_user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70' AND status = 'SENT'"
    And there should have 1 records in SQL result

  Scenario: The default audit-reader session is refused the revocation with 403
    When I send a DELETE request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70/invitation"
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"

  @anonymous
  Scenario: An unauthenticated revocation is a 401, not a 403
    When I send a DELETE request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70/invitation"
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"
