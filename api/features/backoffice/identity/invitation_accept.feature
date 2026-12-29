@anonymous
Feature: Accept an invitation
  As a person invited to ERPify
  In order to become operational without a public sign-up
  I need one public write that creates my account with the password I choose, or takes the one I have already,
  joins me to the organization that invited me and establishes my session — while every dead token collapses to a single opaque wall that never reveals why it stopped working

  Background:
    # The invitation token is single-use: each scenario consumes or probes it, so restore the seeded SENT
    # invitation before every scenario (the suite restores only per-feature otherwise).
    Given I reload the fixtures
    And I add "Content-Type" header equal to "application/json"
    And I add "Accept" header equal to "application/json"
    And I add "Origin" header equal to "http://localhost"
    And I add "X-CSRF-Token" header equal to "behat-stateless-csrf-nonce-000000"

  Scenario: A valid token creates the account and its membership, retires the invitation and establishes a session
    When I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.behat-known-invitation-secret",
      "password": "a-brand-new-password"
    }
    """
    Then the response status code should be 204
    And the response should be empty
    And the header "Set-Cookie" should contain "httponly"
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'iris@erpify.test' AND status = 'ACTIVE'"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT m.id FROM membership m JOIN identity_user u ON u.id = m.user_id WHERE u.email = 'iris@erpify.test' AND u.id <> '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70' AND m.roles::text LIKE '%VIEWER%'"
    And there should have 1 records in SQL result
    # Nobody is left with the id the pending row had: it would tell who invited that the address had no account.
    # What was accepted names the person and no longer the address.
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE status = 'ACCEPTED' AND invited_user_id = (SELECT id FROM identity_user WHERE email = 'iris@erpify.test') AND address IS NULL AND roles IS NULL"
    And there should have 1 records in SQL result
    # The trail ties the person to the invitation they came by, and says what they were given.
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'USER_JOINED' AND level = 'security' AND resource_type = 'User' AND resource_id = (SELECT id FROM identity_user WHERE email = 'iris@erpify.test') AND metadata = jsonb_build_object('invitation_id', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90')"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'USER_ROLES_GRANTED' AND resource_id = (SELECT id FROM identity_user WHERE email = 'iris@erpify.test') AND metadata = jsonb_build_object('previous_roles', jsonb_build_array(), 'new_roles', jsonb_build_array('VIEWER'))"
    And there should have 1 records in SQL result

  # Whoever reads the mail of somebody with an account must not be able to choose its password.
  Scenario: The link of a person who has an account already asks for that account and changes nothing of it
    Given I execute the SQL query "INSERT INTO identity_user (id, email, password_hash, status, failed_attempts, created_at, updated_at) SELECT '0190f200-0000-7000-8000-00000000fb01', 'iris@erpify.test', password_hash, 'ACTIVE', 0, NOW(), NOW() FROM identity_user WHERE email = 'alice@erpify.test'" on connection "seed"
    When I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.behat-known-invitation-secret",
      "password": "a-brand-new-password"
    }
    """
    Then the response status code should be 409
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "invitation-for-existing-account"
    And the header "Set-Cookie" should not exist
    And I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.behat-known-invitation-secret",
      "currentPassword": "not-the-password"
    }
    """
    And the response status code should be 403
    And the JSON node "type" should be equal to "invalid-current-password"
    And the header "Set-Cookie" should not exist
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE address = 'iris@erpify.test' AND status = 'SENT'"
    And there should have 1 records in SQL result
    And I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.behat-known-invitation-secret",
      "currentPassword": "alice-password"
    }
    """
    And the response status code should be 204
    And the header "Set-Cookie" should contain "httponly"
    And I execute the SQL query "SELECT m.id FROM membership m JOIN identity_user u ON u.id = m.user_id WHERE u.id = '0190f200-0000-7000-8000-00000000fb01' AND u.password_hash = (SELECT password_hash FROM identity_user WHERE email = 'alice@erpify.test')"
    And there should have 1 records in SQL result

  Scenario: A wrong secret is refused with an opaque invalid-token, minting no session
    When I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.the-wrong-secret",
      "password": "a-brand-new-password"
    }
    """
    Then the response status code should be 400
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "invalid-token"
    And the header "Set-Cookie" should not exist

  Scenario: A non-existent invitation is the SAME opaque invalid-token, never revealing existence
    When I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190ffff-ffff-7fff-8fff-ffffffffffff.any-secret",
      "password": "a-brand-new-password"
    }
    """
    Then the response status code should be 400
    And the JSON node "type" should be equal to "invalid-token"

  Scenario: A malformed token is the SAME opaque invalid-token
    When I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "not-a-valid-token",
      "password": "a-brand-new-password"
    }
    """
    Then the response status code should be 400
    And the JSON node "type" should be equal to "invalid-token"

  Scenario: Re-presenting an already-accepted token is the SAME opaque invalid-token
    When I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.behat-known-invitation-secret",
      "password": "a-brand-new-password"
    }
    """
    Then the response status code should be 204
    And I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.behat-known-invitation-secret",
      "password": "another-password"
    }
    """
    And the response status code should be 400
    And the JSON node "type" should be equal to "invalid-token"

  Scenario: A cross-site accept is refused before mutating anything
    Given I add "Origin" header equal to "https://evil.example"
    When I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.behat-known-invitation-secret",
      "password": "a-brand-new-password"
    }
    """
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'iris@erpify.test'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE address = 'iris@erpify.test' AND status = 'SENT'"
    And there should have 1 records in SQL result

  Scenario: A failed accept emits no InvitationAccepted event and mutates nothing
    Given the stored events are cleared
    When I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.the-wrong-secret",
      "password": "a-brand-new-password"
    }
    """
    Then the response status code should be 400
    And there should be 0 events stored named "erpify.iam.invitation.accepted"

  Scenario: A successful accept emits exactly one InvitationAccepted event
    Given the stored events are cleared
    When I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.behat-known-invitation-secret",
      "password": "a-brand-new-password"
    }
    """
    Then the response status code should be 204
    And there should be 1 event stored named "erpify.iam.invitation.accepted"

  Scenario: A live link that ran out of attempts is told to wait, and is not called dead
    Given the token-action budget is exhausted for selector "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90"
    When I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.behat-known-invitation-secret",
      "password": "a-brand-new-password"
    }
    """
    Then the response status code should be 429
    And the JSON node "type" should be equal to "rate-limited"
    And the header "Retry-After" should match "/^[1-9]\d*$/"
    And the header "Set-Cookie" should not exist
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'iris@erpify.test'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE address = 'iris@erpify.test' AND status = 'SENT'"
    And there should have 1 records in SQL result

  # To whoever does not hold the whole link the budget would confirm that the selector exists.
  Scenario: A saturated selector with a wrong secret is the SAME opaque invalid-token
    Given the token-action budget is exhausted for selector "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90"
    When I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.the-wrong-secret",
      "password": "a-brand-new-password"
    }
    """
    Then the response status code should be 400
    And the JSON node "type" should be equal to "invalid-token"
    And the header "Retry-After" should not exist

  # The third credential-creating surface, refusing on the same policy object as the change and reset ones —
  # the point of having one: the invited person meets the same rule everywhere, and the PWA mirrors it by
  # counting code points rather than UTF-16 units.
  Scenario: A password above the shared policy ceiling is refused before the invitation is read
    When I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.behat-known-invitation-secret",
      "password": "012345678901234567890123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890123456789012345678"
    }
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And the JSON node "violations[0].field" should be equal to "password"
    And the JSON node "violations[0].message" should be equal to "The password must not exceed 128 characters."
    # The token is untouched by a refused mapping, so the single-use invitation is still live.
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90' AND status = 'SENT'"
    And there should have 1 records in SQL result

  Scenario: A password made only of whitespace is refused, non-breaking spaces included
    When I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.behat-known-invitation-secret",
      "password": "        "
    }
    """
    Then the response status code should be 422
    And the JSON node "violations[0].field" should be equal to "password"
    And the JSON node "violations[0].message" should be equal to "The password must contain at least one non-whitespace character."
    And I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.behat-known-invitation-secret",
      "password": "        "
    }
    """
    And the response status code should be 422
    And the JSON node "violations[0].message" should be equal to "The password must contain at least one non-whitespace character."
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'iris@erpify.test'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE address = 'iris@erpify.test' AND status = 'SENT'"
    And there should have 1 records in SQL result

  # The refusal is only worth something if nothing behind it moved: the identity, the invitation, the session
  # registry and the business log are each read back, because a 403 answered AFTER the accept committed would
  # pass a status-only check.
  Scenario: An accept with no CSRF token header is refused before the token is even read
    Given I remove "X-CSRF-Token" header
    And the stored events are cleared
    When I send a POST request to "/backoffice/invitations/accept" with body:
    """
    {
      "token": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90.behat-known-invitation-secret",
      "password": "a-brand-new-password"
    }
    """
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"
    And the header "Set-Cookie" should not exist
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'iris@erpify.test'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE address = 'iris@erpify.test' AND status = 'SENT'"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90' AND status = 'SENT'"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM iam_session WHERE user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70'"
    And there should have 0 records in SQL result
    And there should be 0 events stored named "erpify.iam.invitation.accepted"
    And there should be 0 events stored named "erpify.iam.session.started"
