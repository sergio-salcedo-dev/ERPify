Feature: A person's own preferences
  As a signed-in person
  In order that the appearance and the language I chose follow me to every device and session
  I need to read and store my own preferences, and to have them erased with me

  Background:
    Given I add "Content-Type" header equal to "application/json"
    And I add "Accept" header equal to "application/json"
    # The database is restored per feature, not per scenario, so each scenario starts from no row of its own making.
    And I execute the SQL query "DELETE FROM iam_user_preferences" on connection "seed"

  @anonymous
  Scenario: Reading preferences without a session is refused
    When I send a "GET" request to "/me/preferences"
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"

  @anonymous
  Scenario: Writing preferences without a session is refused and stores nothing
    When I send a PUT request to "/me/preferences" with body:
    """
    { "theme": "dark" }
    """
    Then the response status code should be 401
    And I execute the SQL query "SELECT id FROM iam_user_preferences"
    And there should have 0 records in SQL result

  # "Never chose" is told apart from "chose system": nothing stored is a null theme, and reading never creates
  # the row. A client that was handed a default here would apply it over what the device already shows.
  Scenario: A person who never chose reads that nothing is stored
    When I send a "GET" request to "/me/preferences"
    Then the response status code should be 200
    And the JSON node "data.theme" should be null
    And the JSON node "data.language" should be null
    And I execute the SQL query "SELECT id FROM iam_user_preferences"
    And there should have 0 records in SQL result

  Scenario: A person replaces their theme and reads it back
    When I send a PUT request to "/me/preferences" with body:
    """
    { "theme": "dark" }
    """
    Then the response status code should be 200
    And the JSON node "data.theme" should be equal to "dark"
    And I send a "GET" request to "/me/preferences"
    And the response status code should be 200
    And the JSON node "data.theme" should be equal to "dark"
    And I execute the SQL query "SELECT id FROM iam_user_preferences WHERE user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b' AND theme = 'dark'"
    And there should have 1 records in SQL result

  # Two devices, each knowing of one choice: neither write may undo the other one, and choosing a language does
  # not turn a theme nobody chose into a stored one.
  Scenario: A person stores their language and their theme one at a time and keeps both
    When I send a PUT request to "/me/preferences" with body:
    """
    { "language": "es" }
    """
    Then the response status code should be 200
    And the JSON node "data.language" should be equal to "es"
    And the JSON node "data.theme" should be null
    And I send a PUT request to "/me/preferences" with body:
    """
    { "theme": "dark" }
    """
    And the response status code should be 200
    And I send a "GET" request to "/me/preferences"
    And the JSON node "data.language" should be equal to "es"
    And the JSON node "data.theme" should be equal to "dark"

  Scenario: A write that chooses nothing is refused
    When I send a PUT request to "/me/preferences" with body:
    """
    {}
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And I execute the SQL query "SELECT id FROM iam_user_preferences"
    And there should have 0 records in SQL result

  # A preference is a snapshot nobody else reacts to: the write records no business event, queues nothing and
  # leaves no audit row.
  Scenario: Repeating a write keeps one row and records nothing else
    Given the stored events are cleared
    When I send a PUT request to "/me/preferences" with body:
    """
    { "theme": "light" }
    """
    And I send a PUT request to "/me/preferences" with body:
    """
    { "theme": "light" }
    """
    Then the response status code should be 200
    And the JSON node "data.theme" should be equal to "light"
    And I execute the SQL query "SELECT id FROM iam_user_preferences"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT event_id FROM event_store"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE resource_type = 'UserPreferences'"
    And there should have 0 records in SQL result

  Scenario: A theme outside the set is refused at the wire edge
    When I send a PUT request to "/me/preferences" with body:
    """
    { "theme": "sepia" }
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And the JSON node "violations" should have 1 element
    And the JSON node "violations[0].field" should be equal to "theme"
    And I execute the SQL query "SELECT id FROM iam_user_preferences"
    And there should have 0 records in SQL result

  Scenario: A language the application does not speak is refused at the wire edge
    When I send a PUT request to "/me/preferences" with body:
    """
    { "theme": "dark", "language": "fr" }
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And the JSON node "violations" should have 1 element
    And the JSON node "violations[0].field" should be equal to "language"
    And I execute the SQL query "SELECT id FROM iam_user_preferences"
    And there should have 0 records in SQL result

  Scenario: A member the contract does not know is refused
    When I send a PUT request to "/me/preferences" with body:
    """
    { "theme": "dark", "userId": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c" }
    """
    Then the response status code should be 422
    And I execute the SQL query "SELECT id FROM iam_user_preferences"
    And there should have 0 records in SQL result

  # Seeded, not assumed: the row is asserted to exist before the erasure, so the zero after it is a deletion.
  Scenario: Erasing a person deletes their preferences and the reconciler reports nothing
    Given I execute the SQL query "INSERT INTO iam_user_preferences (id, user_id, theme, language, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000ac01', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c', NULL, 'es', NOW(), NOW()), ('0190f200-0000-7000-8000-00000000ac02', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', 'light', NULL, NOW(), NOW())" on connection "seed"
    And I execute the SQL query "SELECT id FROM iam_user_preferences WHERE user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c'"
    And there should have 1 records in SQL result
    And I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 204
    And I execute the SQL query "SELECT id FROM iam_user_preferences WHERE user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM iam_user_preferences"
    And there should have 1 records in SQL result
    And I run the "identity:gdpr:reconcile-subject-references" command
    And the last run should succeed

  # The detective direction: a row naming a person no live identity backs is what the reconciler exists to
  # report, and it names the axis as the registry spells it.
  Scenario: The reconciler reports a preferences row that outlived its person
    Given I execute the SQL query "INSERT INTO iam_user_preferences (id, user_id, theme, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000ac03', '0190f200-0000-7000-8000-0000000dead1', 'dark', NOW(), NOW())" on connection "seed"
    When I run the "identity:gdpr:reconcile-subject-references" command
    Then the last run should fail
    And the last run output should contain "UserPreferences::$userId"
    And the last run output should contain "0190f200-0000-7000-8000-0000000dead1"
