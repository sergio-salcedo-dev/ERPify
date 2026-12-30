Feature: Remove a person from the organization
  As an administrator
  In order to take somebody who no longer works here out of the organization
  I need a gated endpoint that ends what they have in it, and their account when no other organization has them

  # ADMIN-only (users.erase), and the caller re-proves their own password in the body. What each organization keeps of
  # somebody who belongs to two is the functional suite's; the seed of this one has a single organization, so here the
  # removal ends the account.
  Background:
    Given I add "Content-Type" header equal to "application/json"
    And I add "Accept" header equal to "application/json"

  Scenario: An administrator removes a member no other organization has, and the account goes with it
    Given I execute the SQL query "INSERT INTO identity_user (id, email, password_hash, status, failed_attempts, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000fc01', 'leaver@erpify.test', 'x', 'ACTIVE', 0, NOW(), NOW())" on connection "seed"
    And I execute the SQL query "INSERT INTO membership (id, user_id, organization_id, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000fc02', '0190f200-0000-7000-8000-00000000fc01', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', NOW(), NOW())" on connection "seed"
    And I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190f200-0000-7000-8000-00000000fc01/remove" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 204
    And the "Erpify\Iam\Identity\Domain\Entity\User" entity found by "id=0190f200-0000-7000-8000-00000000fc01" does not exist
    And I execute the SQL query "SELECT id FROM membership WHERE user_id = '0190f200-0000-7000-8000-00000000fc01'"
    And there should have 0 records in SQL result

  @anonymous
  Scenario: An unauthenticated removal is a 401
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/remove" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"

  Scenario: A viewer is refused the removal
    Given I am logged in as a viewer
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/remove" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"

  Scenario: An administrator cannot remove themselves
    Given I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66/remove" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 409
    And the JSON node "type" should be equal to "self-removal-forbidden"
    And there should have 1 "Erpify\Iam\Identity\Domain\Entity\User" entities found by "id=0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66"

  Scenario: A malformed id is a 400 once the password holds
    Given I am logged in as an administrator
    When I send a POST request to "/backoffice/users/not-a-uuid/remove" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 400
    And the JSON node "type" should be equal to "invalid-uuid"

  Scenario: A removal without the caller's password is a 422 on that field
    Given I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/remove" with body:
    """
    {}
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And there should have 1 "Erpify\Iam\Identity\Domain\Entity\User" entities found by "id=0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d"
