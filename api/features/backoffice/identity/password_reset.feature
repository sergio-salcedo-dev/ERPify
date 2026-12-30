@anonymous
Feature: Reset a forgotten password uniformly
  As a user who lost access
  In order to regain access without leaking whether an account exists
  I need a forgot request that answers identically for any email and a reset that consumes a single-use link,
  establishes a fresh session, revokes every prior one and clears any lockout

  Background:
    Given I add "Content-Type" header equal to "application/json"
    And I add "Accept" header equal to "application/json"
    And I add "Origin" header equal to "http://localhost"
    And I add "X-CSRF-Token" header equal to "behat-stateless-csrf-nonce-000000"

  Scenario: A cross-site forgot request is refused before any work
    Given I add "Origin" header equal to "https://evil.example"
    When I send a POST request to "/backoffice/forgot-password" with body:
    """
    { "email": "alice@erpify.test" }
    """
    Then the response status code should be 403
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "forbidden"

  Scenario: Forgot answers identically whether the account exists or not
    When I send a POST request to "/backoffice/forgot-password" with body:
    """
    { "email": "alice@erpify.test" }
    """
    Then the response status code should be 202
    And the response should be empty
    And I send a POST request to "/backoffice/forgot-password" with body:
    """
    { "email": "nobody@erpify.test" }
    """
    And the response status code should be 202
    And the response should be empty

  Scenario Outline: An address that is not one line of printable text is refused before anything is looked up
    When I send a POST request to "/backoffice/forgot-password" with body:
    """
    { "email": "<email>" }
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And the JSON node "violations" should have 1 element
    And the JSON node "violations[0].field" should be equal to "email"
    And the JSON node "violations[0].message" should be equal to "This value is not a valid email address."
    And 0 notification emails were sent

    Examples:
      | email                                                   |
      | \\"a\\r\\nRCPT TO:<thief@evil.test>\\r\\nb\\"@erpify.test |
      | ali\\u0000ce@erpify.test                                |

  Scenario: A forgot for an active account records the request and mints exactly one token; an unknown one records nothing
    Given the stored events are cleared
    When I send a POST request to "/backoffice/forgot-password" with body:
    """
    { "email": "alice@erpify.test" }
    """
    Then the response status code should be 202
    And there should be 1 event stored named "erpify.iam.identity.password-reset-requested"
    And I execute the SQL query "SELECT id FROM identity_password_reset_token WHERE user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'"
    And there should have 1 records in SQL result
    And the stored events are cleared
    And I send a POST request to "/backoffice/forgot-password" with body:
    """
    { "email": "nobody@erpify.test" }
    """
    And the response status code should be 202
    And there should be 0 events stored named "erpify.iam.identity.password-reset-requested"

  Scenario: The reset mail speaks the installation's language to a recipient who stored none
    Given I add "Accept-Language" header equal to "es"
    When I send a POST request to "/backoffice/forgot-password" with body:
    """
    { "email": "alice@erpify.test" }
    """
    Then the response status code should be 202
    And 1 notification email was sent
    And I get the sent notification email number 1
    And The notification email subject should be equal to "Reset your ERPify password"

  Scenario: The reset mail speaks the language its recipient stored, whatever the request asks for
    Given I execute the SQL query "INSERT INTO iam_user_preferences (id, user_id, language, created_at, updated_at) VALUES ('0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5ef6', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', 'es', NOW(), NOW())"
    And I add "Accept-Language" header equal to "en"
    When I send a POST request to "/backoffice/forgot-password" with body:
    """
    { "email": "alice@erpify.test" }
    """
    Then the response status code should be 202
    And 1 notification email was sent
    And I get the sent notification email number 1
    And The notification email recipient should be "alice@erpify.test"
    And The notification email subject should be equal to "Restablece tu contraseña de ERPify"
    And The notification email body should contain "Si no has solicitado este cambio, puedes ignorar este mensaje: tu contraseña no cambiará."

  # The password is the person's, so an organization that suspended them does not bar them from changing it. It bars the
  # session the change would otherwise open.
  Scenario: A member suspended by their organization resets the password and is not signed in
    Given I execute the SQL query "INSERT INTO identity_password_reset_token (id, user_id, token_hash, expires_at, created_at, updated_at) VALUES ('0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e03', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a61', '293faa10ffcf0a61669a7b47a1761ae5a07bfecfbbc2e69e3f90a2723c287948', NOW() + INTERVAL '1 hour', NOW(), NOW())"
    When I send a POST request to "/backoffice/reset-password" with body:
    """
    { "token": "0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e03.behat-suspended-reset-secret", "password": "brand-new-strong-password" }
    """
    Then the response status code should be 200
    And the JSON node "data.reason" should be equal to "access-suspended"
    And I execute the SQL query "SELECT id FROM iam_session WHERE user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a61'"
    And there should have 0 records in SQL result
    And I send a "GET" request to "/me"
    And the response status code should be 401

  Scenario: A valid token for a deactivated identity is walled by a specific 403
    Given I execute the SQL query "INSERT INTO identity_password_reset_token (id, user_id, token_hash, expires_at, created_at, updated_at) VALUES ('0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e04', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a62', '3d13deaeba930a5a7b3e4be6a0ec97cf75b569cef039df85f2d29d972610a022', NOW() + INTERVAL '1 hour', NOW(), NOW())"
    When I send a POST request to "/backoffice/reset-password" with body:
    """
    { "token": "0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e04.behat-deactivated-reset-secret", "password": "brand-new-strong-password" }
    """
    Then the response status code should be 403
    And the JSON node "type" should be equal to "account-deactivated"

  Scenario: An expired, an unknown, a malformed and a non-uuid token are one indistinguishable invalid-token
    Given I execute the SQL query "INSERT INTO identity_password_reset_token (id, user_id, token_hash, expires_at, created_at, updated_at) VALUES ('0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e02', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', '6087b5a9916bc298714197654465b32cc8c5ba37701db4efee880fcd9972e502', NOW() - INTERVAL '1 hour', NOW(), NOW())"
    When I send a POST request to "/backoffice/reset-password" with body:
    """
    { "token": "0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e02.behat-expired-reset-secret", "password": "brand-new-strong-password" }
    """
    Then the response status code should be 400
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "invalid-token"
    And I send a POST request to "/backoffice/reset-password" with body:
    """
    { "token": "0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5eff.some-unknown-secret", "password": "brand-new-strong-password" }
    """
    And the response status code should be 400
    And the JSON node "type" should be equal to "invalid-token"
    And I send a POST request to "/backoffice/reset-password" with body:
    """
    { "token": "not-a-selector-verifier-shape", "password": "brand-new-strong-password" }
    """
    And the response status code should be 400
    And the JSON node "type" should be equal to "invalid-token"
    And I send a POST request to "/backoffice/reset-password" with body:
    """
    { "token": "not-a-uuid-selector.some-secret", "password": "brand-new-strong-password" }
    """
    And the response status code should be 400
    And the JSON node "type" should be equal to "invalid-token"

  Scenario: A failed reset records no events and mutates nothing
    Given the stored events are cleared
    When I send a POST request to "/backoffice/reset-password" with body:
    """
    { "token": "0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5eee.some-unknown-secret", "password": "brand-new-strong-password" }
    """
    Then the response status code should be 400
    And there should be 0 events stored named "erpify.iam.identity.password-reset-completed"
    And there should be 0 events stored named "erpify.iam.session.all-revoked"

  Scenario: A valid reset changes the password, clears the lock, revokes every prior session and signs the user in
    Given I reload the fixtures
    And I execute the SQL query "UPDATE identity_user SET failed_attempts = 10, locked_until = '2099-01-01 00:00:00' WHERE email = 'alice@erpify.test'"
    And I execute the SQL query "INSERT INTO identity_password_reset_token (id, user_id, token_hash, expires_at, created_at, updated_at) VALUES ('0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e01', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', '0b3922c421ab825d3cf5b869305ae41cf748c37316a740c3a70083baa639ab90', NOW() + INTERVAL '1 hour', NOW(), NOW())"
    And the stored events are cleared
    When I send a POST request to "/backoffice/reset-password" with body:
    """
    { "token": "0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e01.behat-valid-reset-secret", "password": "brand-new-strong-password" }
    """
    Then the response status code should be 204
    And the header "Set-Cookie" should contain "httponly"
    And there should be 1 event stored named "erpify.iam.identity.password-reset-completed"
    And there should be 1 event stored named "erpify.iam.session.all-revoked"
    And 0 outbox events were created on the queue "async"
    And 1 notification email was sent
    And I get the sent notification email number 1
    And The notification email recipient should be "alice@erpify.test"
    And The notification email subject should be equal to "Your ERPify password has changed"
    And The notification email body should contain "Your ERPify password has changed."
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'alice@erpify.test' AND failed_attempts = 0 AND locked_until IS NULL"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM iam_session WHERE user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b' AND status = 'ACTIVE'"
    And there should have 1 records in SQL result
    And I send a POST request to "/backoffice/login" with body:
    """
    { "email": "alice@erpify.test", "password": "brand-new-strong-password" }
    """
    And the response status code should be 204
    And I send a POST request to "/backoffice/reset-password" with body:
    """
    { "token": "0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e01.behat-valid-reset-secret", "password": "another-strong-password" }
    """
    And the response status code should be 400
    And the JSON node "type" should be equal to "invalid-token"

  Scenario: A saturated forgot for an existing account still answers the uniform 202 with the work silenced
    Given the stored events are cleared
    And the password-recovery budget is exhausted for email "alice@erpify.test"
    When I send a POST request to "/backoffice/forgot-password" with body:
    """
    { "email": "alice@erpify.test" }
    """
    Then the response status code should be 202
    And the response should be empty
    And there should be 0 events stored named "erpify.iam.identity.password-reset-requested"

  Scenario: A saturated forgot for an unknown account answers identically
    Given the stored events are cleared
    And the password-recovery budget is exhausted for email "nobody@erpify.test"
    When I send a POST request to "/backoffice/forgot-password" with body:
    """
    { "email": "nobody@erpify.test" }
    """
    Then the response status code should be 202
    And the response should be empty
    And there should be 0 events stored named "erpify.iam.identity.password-reset-requested"

  Scenario: A saturated selector folds a live reset link into the same opaque invalid-token wall
    Given I execute the SQL query "INSERT INTO identity_password_reset_token (id, user_id, token_hash, expires_at, created_at, updated_at) VALUES ('0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e05', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', '0b3922c421ab825d3cf5b869305ae41cf748c37316a740c3a70083baa639ab90', NOW() + INTERVAL '1 hour', NOW(), NOW())"
    And the token-action budget is exhausted for selector "0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e05"
    When I send a POST request to "/backoffice/reset-password" with body:
    """
    { "token": "0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e05.behat-valid-reset-secret", "password": "brand-new-strong-password" }
    """
    Then the response status code should be 400
    And the JSON node "type" should be equal to "invalid-token"
    And the header "Set-Cookie" should not exist
    And I execute the SQL query "SELECT id FROM identity_password_reset_token WHERE id = '0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e05'"
    And there should have 1 records in SQL result

  # EVERY scenario below drives exactly ONE request after priming, and that is a hard constraint of the
  # harness rather than a stylistic choice: the test cache pool is `cache.adapter.array` and the
  # `services_resetter` clears it on every `kernel.terminate`, so a primed budget is visible to the very next
  # HTTP step and to no other (`RateLimitContext`'s own docblock says so). A second request in the same
  # scenario would arrive with a full budget, be SERVED, and assert nothing about a refusal.
  #
  # The consequence worth naming: **the once-per-window bound cannot be expressed here at all**, because the
  # audit budget is reset by the same sweep. It is pinned where it can be — `RequestPasswordResetControllerTest`
  # drives eight invocations against one persistent `InMemoryStorage` and asserts a single row.
  #
  # Isolated by the correlation id the server minted for this request and returned on the response, rather
  # than by truncating audit_log: the table is emptied once per suite, and every request here writes
  # through it.
  Scenario: An exhausted recovery budget is projected as one security row naming the target
    Given the password-recovery budget is exhausted for email "nora@erpify.test"
    # Primed in lower case and requested in another casing, so this single request also pins that the two
    # budgets share ONE bucket through the real HTTP path: `RecoveryBudgetKey` end to end, not by unit test.
    When I send a POST request to "/backoffice/forgot-password" with body:
    """
    { "email": "NORA@Erpify.TEST" }
    """
    Then the response status code should be 202
    And the response should be empty
    And I execute the SQL query "SELECT action, level, actor_type, actor_id, resource_type, resource_id FROM audit_log WHERE correlation_id = '<correlationId>' AND action = 'PASSWORD_RECOVERY_THROTTLED'"
    And the SQL result as JSON should be:
    """
    [
      {
        "action": "PASSWORD_RECOVERY_THROTTLED",
        "level": "security",
        "actor_type": "anonymous",
        "actor_id": null,
        "resource_type": "User",
        "resource_id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a63"
      }
    ]
    """

  # The row is written for an address that names nobody, and it is written WITHOUT a resource. Withholding it
  # would carry the same existence bit in its absence while losing the signal of a sweep against addresses
  # that match no identity.
  Scenario: An exhausted budget for an address that names nobody is still recorded, without a resource
    Given the password-recovery budget is exhausted for email "ghost@erpify.test"
    When I send a POST request to "/backoffice/forgot-password" with body:
    """
    { "email": "ghost@erpify.test" }
    """
    Then the response status code should be 202
    And the response should be empty
    And I execute the SQL query "SELECT action, level, resource_type, resource_id FROM audit_log WHERE correlation_id = '<correlationId>' AND action = 'PASSWORD_RECOVERY_THROTTLED'"
    And the SQL result as JSON should be:
    """
    [
      {
        "action": "PASSWORD_RECOVERY_THROTTLED",
        "level": "security",
        "resource_type": null,
        "resource_id": null
      }
    ]
    """

  # A `security` entry propagates by design, so without the swallow this refusal answers 500 and the uniform
  # 202 — the whole control — is broken by its own observability.
  Scenario: The uniform 202 survives its own audit projection failing
    Given the password-recovery budget is exhausted for email "outage@erpify.test"
    And I execute the SQL query "ALTER TABLE audit_log RENAME TO audit_log_unavailable" on connection "seed"
    When I send a POST request to "/backoffice/forgot-password" with body:
    """
    { "email": "outage@erpify.test" }
    """
    And I execute the SQL query "ALTER TABLE audit_log_unavailable RENAME TO audit_log" on connection "seed"
    Then the response status code should be 202
    And the response should be empty
    # Completeness, not falsification: an empty result is also what a projection that never ran would give.
    # The falsifiable half is the 202 above — narrowing the swallow turns this scenario, and only it, into 500.
    And I execute the SQL query "SELECT action FROM audit_log WHERE correlation_id = '<correlationId>'" on connection "seed"
    And the SQL result as JSON should be:
    """
    []
    """

  # The ceiling this endpoint enforces used to be 255 while the other two credential-creating surfaces
  # enforced 128 — a live divergence, in production, that no gate could see. A 200-character password answered
  # 204 here and 422 everywhere else; it is now one policy, so it answers 422 here too.
  Scenario: A reset password above the shared policy ceiling is refused, where it used to be accepted
    When I send a POST request to "/backoffice/reset-password" with body:
    """
    { "token": "0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e01.behat-valid-reset-secret", "password": "012345678901234567890123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890123456789012345679" }
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And the JSON node "violations[0].field" should be equal to "password"
    And the JSON node "violations[0].message" should be equal to "The password must not exceed 128 characters."
    # Mapping fails before the token is read, so the single-use link is not spent by a refused request.
    And there should be 0 events stored named "erpify.iam.identity.password-reset-completed"

  Scenario: A reset password made only of whitespace is refused, non-breaking spaces included
    When I send a POST request to "/backoffice/reset-password" with body:
    """
    { "token": "0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e01.behat-valid-reset-secret", "password": "        " }
    """
    Then the response status code should be 422
    And the JSON node "violations[0].field" should be equal to "password"
    And the JSON node "violations[0].message" should be equal to "The password must contain at least one non-whitespace character."
    And I send a POST request to "/backoffice/reset-password" with body:
    """
    { "token": "0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e01.behat-valid-reset-secret", "password": "        " }
    """
    And the response status code should be 422
    And the JSON node "violations[0].message" should be equal to "The password must contain at least one non-whitespace character."
    And there should be 0 events stored named "erpify.iam.identity.password-reset-completed"

  Scenario: A reset with no CSRF token header is refused before the token is even read
    Given I reload the fixtures
    And I execute the SQL query "INSERT INTO identity_password_reset_token (id, user_id, token_hash, expires_at, created_at, updated_at) VALUES ('0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e01', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', '0b3922c421ab825d3cf5b869305ae41cf748c37316a740c3a70083baa639ab90', NOW() + INTERVAL '1 hour', NOW(), NOW())"
    And the stored events are cleared
    And I remove "X-CSRF-Token" header
    When I send a POST request to "/backoffice/reset-password" with body:
    """
    { "token": "0190e1f2-a3b4-7c5d-8e6f-1a2b3c4d5e01.behat-valid-reset-secret", "password": "brand-new-strong-password" }
    """
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"
    And the header "Set-Cookie" should not exist
    And there should be 0 events stored named "erpify.iam.identity.password-reset-completed"
