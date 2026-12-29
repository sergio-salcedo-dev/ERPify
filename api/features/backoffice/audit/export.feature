Feature: Export the audit timeline as a CSV file
  As a security investigator
  In order to work on a period of the trail outside the application
  I need the rows my filters match as one file, and the export itself on the trail

  # The body is streamed, so what it holds and the row limit are read by AuditTimelineExportFunctionalTest; here the
  # count on the recorded row says how many entries the filters let through.
  Background:
    Given I execute the SQL query "TRUNCATE audit_log RESTART IDENTITY"
    And I execute the SQL query "INSERT INTO audit_log (id, organization_id, level, action, actor_type, actor_id, correlation_id, resource_type, resource_id, metadata, ip, user_agent, actor_erased, resource_erased, occurred_on) VALUES ('0190a001-0000-7000-8000-000000000001','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','security','LOGIN','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000',NULL,NULL,'{}','203.0.113.7','Mozilla',true,false,'2026-03-01 12:00:00+00'), ('0190a001-0000-7000-8000-000000000002','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','activity','VIEW','anonymous',NULL,'0190c000-0000-7000-8000-000000000000',NULL,NULL,'{}',NULL,NULL,false,false,'2026-03-01 11:59:00+00')"

  Scenario: The matching rows arrive as an inert attachment named after the day
    When I send a "GET" request to "/backoffice/audit/timeline/export?filters[0][field]=level&filters[0][operator]=eq&filters[0][value]=security"
    Then the response status code should be 200
    And the header "Content-Type" should be equal to "text/csv; charset=utf-8"
    And the header "Content-Disposition" should match '/^attachment; filename="audit-trail-\d{4}-\d{2}-\d{2}\.csv"$/'
    And the header "X-Content-Type-Options" should be equal to "nosniff"
    And the header "Cache-Control" should contain "no-store"

  Scenario: The export is itself a security row naming the fields filtered by, never the values
    When I send a "GET" request to "/backoffice/audit/timeline/export?filters[0][field]=actorId&filters[0][operator]=eq&filters[0][value]=11111111-1111-7111-8111-111111111111"
    And I execute the SQL query "SELECT action, level, actor_type, actor_id, metadata->'exported_filters' AS filters, metadata->'exported_rows' AS rows FROM audit_log WHERE correlation_id = '<correlationId>'"
    Then the response status code should be 200
    And the SQL result as JSON should be:
    """
    [
      {
        "action": "AUDIT_TRAIL_EXPORTED",
        "level": "security",
        "actor_type": "user",
        "actor_id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b",
        "filters": "[\"actorId:eq\"]",
        "rows": "1"
      }
    ]
    """

  Scenario: A field the timeline does not filter by is refused with the timeline's own problem
    When I send a "GET" request to "/backoffice/audit/timeline/export?filters[0][field]=ip&filters[0][operator]=eq&filters[0][value]=203.0.113.7"
    Then the response status code should be 422
    And the JSON node "type" should be equal to "unknown-search-field"
