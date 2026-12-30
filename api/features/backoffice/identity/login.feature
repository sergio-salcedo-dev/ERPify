@anonymous
Feature: Log in through the session firewall
  As the PWA
  In order to reach backoffice endpoints as an authenticated user
  I need to establish an httpOnly session on valid credentials and get a contract-shaped 401 when I fail

  Background:
    Given I add "Content-Type" header equal to "application/json"
    And I add "Accept" header equal to "application/json"
    And I add "Origin" header equal to "http://localhost"

  Scenario: Valid credentials establish a session
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "alice@erpify.test",
      "password": "alice-password"
    }
    """
    Then the response status code should be 204
    And the response should be empty
    And the header "Set-Cookie" should match "/^(?!mercure)\w+=\S+;.* httponly; samesite=lax$/mi"
    And the header "Set-Cookie" should match "/^mercureAuthorization=deleted;/m"

  Scenario: A wrong password is rejected with a 401 Problem Details, not a framework error body
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "alice@erpify.test",
      "password": "wrong-password"
    }
    """
    Then the response status code should be 401
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "unauthenticated"
    And the JSON node "title" should be equal to "Invalid credentials."

  Scenario: An unknown email is indistinguishable from a wrong password
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "nobody@erpify.test",
      "password": "whatever"
    }
    """
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"
    And the JSON node "title" should be equal to "Invalid credentials."

  Scenario: A blank email is a 401, never a 500
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "   ",
      "password": "whatever"
    }
    """
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"
    And the JSON node "title" should be equal to "Invalid credentials."

  Scenario: A cross-site login attempt is refused before any credential check, never establishing a session
    Given I add "Origin" header equal to "https://evil.example"
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "alice@erpify.test",
      "password": "alice-password"
    }
    """
    Then the response status code should be 403
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "forbidden"

  Scenario: A malformed JSON body is a 400 Problem Details, not a framework error body
    When I send a POST request to "/backoffice/login" with body:
    """
    this is not json
    """
    Then the response status code should be 400
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "invalid-input"

  # The account stands and the organization suspended them, so nothing about the account refuses them. They are refused
  # before the password is verified, like a deactivated one: a specific answer to the right password would confirm a guess.
  Scenario: A member suspended by their organization gets the uniform 401 for the right password, minting no session
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "sam@erpify.test",
      "password": "sam-password"
    }
    """
    Then the response status code should be 401
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "unauthenticated"
    And the JSON node "title" should be equal to "Invalid credentials."
    And the header "Set-Cookie" should not exist
    And I execute the SQL query "SELECT id FROM iam_session WHERE user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a61'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'sam@erpify.test' AND failed_attempts = 1"
    And there should have 1 records in SQL result
    And I send a "GET" request to "/me"
    And the response status code should be 401

  # One feature shares its rows, so the count holds the attempt of the scenario before.
  Scenario: A wrong password for a suspended member is the uniform 401 too, and is counted like the right one
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "sam@erpify.test",
      "password": "not-the-password"
    }
    """
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"
    And the JSON node "title" should be equal to "Invalid credentials."
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'sam@erpify.test' AND failed_attempts = 2"
    And there should have 1 records in SQL result

  # A non-ACTIVE identity is refused before its password is verified, so the correct password answers exactly
  # like a wrong one: a specific answer to the right password would confirm a guess, and a non-ACTIVE identity
  # counts no failed attempt to bound the guessing.
  Scenario: A deactivated identity with correct credentials gets the uniform 401, minting no session
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "dan@erpify.test",
      "password": "dan-password"
    }
    """
    Then the response status code should be 401
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "unauthenticated"
    And the JSON node "title" should be equal to "Invalid credentials."
    And the header "Set-Cookie" should not exist

  Scenario: An invited identity that has not set a password is indistinguishable from an unknown email
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "ingrid@erpify.test",
      "password": "any-password"
    }
    """
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"
    And the JSON node "title" should be equal to "Invalid credentials."
    And the header "Set-Cookie" should not exist

  # The right password answers like a wrong one and the lock goes on standing: an answer that differed would
  # confirm a guess instead of stopping it. The wire cannot show that no password was verified (the domain
  # counts nothing while the lock stands either way); LockedIdentityLoginRefusalListenerTest pins that order.
  Scenario: A locked identity with correct credentials gets the uniform 401 and stays locked
    When I execute the SQL query "UPDATE identity_user SET failed_attempts = 20, locked_until = '2099-01-01 00:00:00' WHERE email = 'leo@erpify.test'"
    And I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "leo@erpify.test",
      "password": "leo-password"
    }
    """
    Then the response status code should be 401
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "unauthenticated"
    And the JSON node "title" should be equal to "Invalid credentials."
    And the header "Set-Cookie" should not exist
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'leo@erpify.test' AND failed_attempts = 20 AND locked_until = '2099-01-01 00:00:00'"
    And there should have 1 records in SQL result

  # One feature shares its rows, so the count holds the attempt of the scenario before.
  Scenario: A wrong password on a locked account stays the uniform 401, never revealing the lock to an anonymous caller
    When I execute the SQL query "UPDATE identity_user SET failed_attempts = 20, locked_until = '2099-01-01 00:00:00' WHERE email = 'leo@erpify.test'"
    And I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "leo@erpify.test",
      "password": "wrong-password"
    }
    """
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"
    And the JSON node "title" should be equal to "Invalid credentials."
    And the header "Set-Cookie" should not exist

  Scenario: A suspended identity that also tripped the lockout gets the uniform 401
    When I execute the SQL query "UPDATE identity_user SET failed_attempts = 20, locked_until = '2099-01-01 00:00:00' WHERE email = 'sam@erpify.test'"
    And I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "sam@erpify.test",
      "password": "sam-password"
    }
    """
    Then the response status code should be 401
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "unauthenticated"
    And the JSON node "title" should be equal to "Invalid credentials."
    And the header "Set-Cookie" should not exist

  Scenario: A successful login after a lapsed lock is admitted and clears the counter
    When I execute the SQL query "UPDATE identity_user SET failed_attempts = 20, locked_until = '2000-01-01 00:00:00' WHERE email = 'lena@erpify.test'"
    And I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "lena@erpify.test",
      "password": "lena-password"
    }
    """
    Then the response status code should be 204
    And the header "Set-Cookie" should contain "httponly"
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'lena@erpify.test' AND failed_attempts = 0 AND locked_until IS NULL"
    And there should have 1 records in SQL result

  Scenario: A pre-identity failure on an unknown email records nothing and emits no lockout event
    Given the stored events are cleared
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "nobody@erpify.test",
      "password": "whatever"
    }
    """
    Then the response status code should be 401
    And there should be 0 events stored named "erpify.iam.identity.locked"

  Scenario: Crossing the threshold on a resolved identity emits one UserLocked event while the anonymous response stays 401
    Given the stored events are cleared
    When I execute the SQL query "UPDATE identity_user SET failed_attempts = 9 WHERE email = 'nora@erpify.test'"
    And I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "nora@erpify.test",
      "password": "wrong-password"
    }
    """
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"
    And there should be 1 event stored named "erpify.iam.identity.locked"
    And there should be 1 event stored for aggregate "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a63" named "erpify.iam.identity.locked"

  # Isolated by the correlation id the server minted for this request and returned on the response, rather
  # than by truncating audit_log: the table is emptied once per suite, and the request that trips this lock
  # writes its own access-log row through the same table.
  Scenario: The tripped lockout is projected as one security audit row naming the subject and no actor
    When I execute the SQL query "UPDATE identity_user SET failed_attempts = 9, locked_until = NULL WHERE email = 'nora@erpify.test'"
    And I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "nora@erpify.test",
      "password": "wrong-password"
    }
    """
    Then the response status code should be 401
    And I execute the SQL query "SELECT action, level, actor_type, actor_id, resource_type, resource_id FROM audit_log WHERE correlation_id = '<correlationId>' AND action = 'USER_LOCKED'"
    And the SQL result as JSON should be:
    """
    [
      {
        "action": "USER_LOCKED",
        "level": "security",
        "actor_type": "anonymous",
        "actor_id": null,
        "resource_type": "User",
        "resource_id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a63"
      }
    ]
    """

  # The only scenario that can tell a post-commit projection from an in-transaction one: with audit_log
  # writable, both placements produce the same row and the same lock.
  #
  # audit_log is renamed away and back around the request alone, with no assertion in between, so the
  # only step that can abort before the table is restored is the request itself — and it answers 401
  # rather than throwing. A rename left standing would break every later feature, since the per-feature
  # restore is skipped when nothing wrote through the ORM; the restoring step failing is therefore the
  # one thing that must surface here, loudly, instead of twenty unrelated features going red.
  Scenario: The lockout survives its own audit projection failing
    Given the stored events are cleared
    And I execute the SQL query "UPDATE identity_user SET failed_attempts = 9, locked_until = NULL WHERE email = 'nora@erpify.test'" on connection "seed"
    And I execute the SQL query "ALTER TABLE audit_log RENAME TO audit_log_unavailable" on connection "seed"
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "nora@erpify.test",
      "password": "wrong-password"
    }
    """
    And I execute the SQL query "ALTER TABLE audit_log_unavailable RENAME TO audit_log" on connection "seed"
    Then the response status code should be 401
    And I execute the SQL query "SELECT failed_attempts, locked_until > NOW() AS still_locked FROM identity_user WHERE email = 'nora@erpify.test'" on connection "seed"
    And the SQL result as JSON should be:
    """
    [
      {
        "failed_attempts": 10,
        "still_locked": true
      }
    ]
    """
    And I execute the SQL query "SELECT action FROM audit_log WHERE correlation_id = '<correlationId>' AND action = 'USER_LOCKED'" on connection "seed"
    And the SQL result as JSON should be:
    """
    []
    """
    And there should be 1 event stored for aggregate "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a63" named "erpify.iam.identity.locked"

  Scenario: Text after a NUL is part of the identifier, so it names no account
    When I send a POST request to "/backoffice/login" with body:
    """
    { "email": "alice@erpify.test\u0000x", "password": "alice-password" }
    """
    Then the response status code should be 401
    And the header "Content-Type" should contain "application/problem+json"

  # The framework refuses an identifier over 4096 characters before the throttle is asked, and trimming this one names
  # nora: counted, it would lock her out with none of the budget that bounds such a client spent.
  Scenario: An identifier padded past what is read counts nothing against the account it would trim to
    When I execute the SQL query "UPDATE identity_user SET failed_attempts = 9, locked_until = NULL WHERE email = 'nora@erpify.test'"
    And I send a POST request to "/backoffice/login" with body:
    """
    { "email": "nora@erpify.test                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    ", "password": "wrong-password" }
    """
    Then the response status code should be 401
    And the header "Content-Type" should contain "application/problem+json"
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'nora@erpify.test' AND failed_attempts = 9 AND locked_until IS NULL"
    And there should have 1 records in SQL result

  Scenario: A password longer than a hasher reads counts as one failed attempt and gets the uniform 401
    When I execute the SQL query "UPDATE identity_user SET failed_attempts = 0, locked_until = NULL WHERE email = 'nora@erpify.test'"
    And I send a POST request to "/backoffice/login" with body:
    """
    { "email": "nora@erpify.test", "password": "ppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppppp" }
    """
    Then the response status code should be 401
    And the header "Content-Type" should contain "application/problem+json"
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'nora@erpify.test' AND failed_attempts = 1 AND locked_until IS NULL"
    And there should have 1 records in SQL result
