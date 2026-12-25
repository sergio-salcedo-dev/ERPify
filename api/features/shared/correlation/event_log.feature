Feature: Follow one action from its response to the rows it left behind
  As an operator investigating a request
  In order to read everything one action caused as a single trail
  I need the event log and the audit trail to carry the correlation id the response returned

  # The event_store row and the change row are written in the same transaction by two unrelated
  # mechanisms (the publish middleware and the onFlush capture). The join is the claim: both carry the id
  # the server returned on X-Correlation-Id, so neither has to be found by timestamp.
  Scenario: The stored event and the change row of a created bank share the response's correlation id
    Given I add "Content-Type" header equal to "application/json"
    And I add "Accept" header equal to "application/json"
    When I send a POST request to "/backoffice/banks" with body:
    """
    {"name": "Correlated Bank", "shortName": "COR"}
    """
    Then the response status code should be 201
    And the header "X-Correlation-Id" should be a valid UUID version 7
    And I execute the SQL query "SELECT a.action, e.event_name FROM audit_log a JOIN event_store e ON e.metadata->>'correlation_id' = a.correlation_id::text WHERE a.level = 'change' AND a.correlation_id = '<correlationId>'"
    And the SQL result as JSON should be:
    """
    [
      {
        "action": "BANK_CREATED",
        "event_name": "erpify.backoffice.bank.created"
      }
    ]
    """
