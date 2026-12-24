Feature: Preview the pages of a document through an audited route
  As an administrator who must look at filed evidence without downloading it
  In order to recognise a document before I act on it
  I need a route that shows a page of a ready document as an image and records that I saw it

  # A page is rendered on its first view and kept as a dependent image of the document; a later view reads the kept
  # page. The route is ADMIN-only (`document.download`), answers 404 while `documents.read_enabled` is false, and
  # writes one audit row per view. The renderer here is the scripted double (a labelled page for anything that starts
  # like a PDF, two pages per document); the real one is driven by `make php.renderer.integration`, and the headers
  # and the race matrix are held by the PHPUnit functional tests.

  # The Documents tables are not part of the per-feature fixture backup, so each scenario starts them empty, and so
  # does the set of pages kept for them.
  Background:
    Given I execute the SQL query "TRUNCATE bank_account_evidence, upload_intent, document_custody, document, document_series"
    And I execute the SQL query "DELETE FROM image WHERE origin_type = 'Documents.Document'"
    And I add "Accept" header equal to "application/json"

  Scenario: An administrator views a page as an inert image, the page is kept and the view is audited
    Given a ready document with id "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c01" holding "%PDF-1.7 a contract"
    And I am logged in as an administrator
    When I send a "GET" request to "/documents/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c01/preview/2"
    Then the response status code should be 200
    And the header "Content-Type" should be equal to "image/png"
    And the header "Content-Disposition" should be equal to "inline"
    And the header "X-Content-Type-Options" should be equal to "nosniff"
    And the header "Cross-Origin-Resource-Policy" should be equal to "same-origin"
    And the header "Content-Security-Policy" should contain "default-src 'none'"
    And the header "Content-Security-Policy" should contain "sandbox"
    And the header "Cache-Control" should contain "no-store"
    And the header "ETag" should not exist
    And I execute the SQL query "SELECT level, resource_type, actor_type, metadata->>'page' AS page FROM audit_log WHERE action = 'DOCUMENT_PREVIEW_READ' AND resource_id = '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c01'"
    And the SQL result as JSON should be:
    """
    [
      {
        "level": "security",
        "resource_type": "Document",
        "actor_type": "user",
        "page": "2"
      }
    ]
    """
    And I execute the SQL query "SELECT origin_part, media_type FROM image WHERE origin_type = 'Documents.Document' AND origin_id = '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c01'"
    And the SQL result as JSON should be:
    """
    [
      {
        "origin_part": 2,
        "media_type": "image/png"
      }
    ]
    """
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'ROUTE_DOCUMENTS_PREVIEW'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM document_custody WHERE document_id = '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c01'"
    And there should have 0 records in SQL result

  Scenario: A second view reads the kept page, even once the original can no longer be read, and is audited again
    Given a ready document with id "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c02" holding "%PDF-1.7 a contract"
    And I am logged in as an administrator
    And I send a "GET" request to "/documents/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c02/preview/1"
    And the response status code should be 200
    And the sealed object of document "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c02" is altered
    When I send a "GET" request to "/documents/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c02/preview/1"
    Then the response status code should be 200
    And the header "Content-Type" should be equal to "image/png"
    And I execute the SQL query "SELECT id FROM image WHERE origin_type = 'Documents.Document' AND origin_id = '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c02'"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'DOCUMENT_PREVIEW_READ' AND resource_id = '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c02'"
    And there should have 2 records in SQL result

  Scenario: A viewer may not preview a document, and nothing is rendered or recorded
    Given a ready document with id "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c11" holding "%PDF-1.7 a contract"
    And I am logged in as a viewer
    When I send a "GET" request to "/documents/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c11/preview/1"
    Then the response status code should be 403
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'DOCUMENT_PREVIEW_READ' AND resource_id = '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c11'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM image WHERE origin_type = 'Documents.Document'"
    And there should have 0 records in SQL result

  Scenario: An editor, who may file evidence, may not preview a document, and nothing is rendered or recorded
    Given a ready document with id "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c12" holding "%PDF-1.7 a contract"
    And I am logged in as an editor
    When I send a "GET" request to "/documents/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c12/preview/1"
    Then the response status code should be 403
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'DOCUMENT_PREVIEW_READ' AND resource_id = '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c12'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM image WHERE origin_type = 'Documents.Document'"
    And there should have 0 records in SQL result

  Scenario: A manager, who holds every tier verb, may not preview a document, and nothing is rendered or recorded
    Given a ready document with id "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c13" holding "%PDF-1.7 a contract"
    And I am logged in as a generic-tier user without the audit-reader role
    When I send a "GET" request to "/documents/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c13/preview/1"
    Then the response status code should be 403
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'DOCUMENT_PREVIEW_READ' AND resource_id = '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c13'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM image WHERE origin_type = 'Documents.Document'"
    And there should have 0 records in SQL result

  Scenario: While reads are switched off the route answers as if it did not exist
    Given a ready document with id "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c04" holding "%PDF-1.7 a contract"
    And I am logged in as an administrator
    And document reads are switched off
    When I send a "GET" request to "/documents/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c04/preview/1"
    Then the response status code should be 404
    And the JSON node "type" should be equal to "not-found"
    And I execute the SQL query "SELECT id FROM image WHERE origin_type = 'Documents.Document'"
    And there should have 0 records in SQL result

  Scenario: A document that is not a PDF has no preview, and the answer does not say why
    Given a ready document with id "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c05" holding "a photograph, not a PDF"
    And I am logged in as an administrator
    When I send a "GET" request to "/documents/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c05/preview/1"
    Then the response status code should be 404
    And the JSON node "type" should be equal to "preview-unavailable"
    And the JSON node "reason" should not exist
    And I execute the SQL query "SELECT id FROM image WHERE origin_type = 'Documents.Document'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'DOCUMENT_PREVIEW_READ' AND resource_id = '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c05'"
    And there should have 0 records in SQL result

  Scenario: A page past the last one is not found under its own type
    Given a ready document with id "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c06" holding "%PDF-1.7 a contract"
    And I am logged in as an administrator
    When I send a "GET" request to "/documents/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c06/preview/3"
    Then the response status code should be 404
    And the JSON node "type" should be equal to "preview-page-not-found"
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'DOCUMENT_PREVIEW_READ' AND resource_id = '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c06'"
    And there should have 0 records in SQL result

  Scenario Outline: A page that is not a whole number from 1 to 10 is a bad request
    Given I am logged in as an administrator
    When I send a "GET" request to "/documents/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c07/preview/<page>"
    Then the response status code should be 400
    And the JSON node "type" should be equal to "invalid-preview-page"

    Examples:
      | page  |
      | 0     |
      | 11    |
      | 01    |
      | first |

  Scenario: A malformed id is a bad request and an unknown id is not found
    Given I am logged in as an administrator
    When I send a "GET" request to "/documents/not-a-uuid/preview/1"
    Then the response status code should be 400
    And the JSON node "type" should be equal to "invalid-uuid"
    And I send a "GET" request to "/documents/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c08/preview/1"
    And the response status code should be 404
    And the JSON node "type" should be equal to "document-not-found"

  Scenario: A document that is not ready is refused with a conflict
    Given a document in state "quarantined" with id "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c09"
    And I am logged in as an administrator
    When I send a "GET" request to "/documents/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c09/preview/1"
    Then the response status code should be 409
    And the JSON node "type" should be equal to "document-not-readable"

  Scenario: An erased document is gone
    Given a document in state "erased" with id "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c0a"
    And I am logged in as an administrator
    When I send a "GET" request to "/documents/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c0a/preview/1"
    Then the response status code should be 410
    And the JSON node "type" should be equal to "gone"

  Scenario: A tampered original fails closed, is never rendered into a kept page and is not recorded as viewed
    Given a ready document with id "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c0b" holding "%PDF-1.7 a contract"
    And the sealed object of document "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c0b" is altered
    And I am logged in as an administrator
    When I send a "GET" request to "/documents/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c0b/preview/1"
    Then the response status code should be 500
    And the JSON node "type" should be equal to "document-integrity-failure"
    And I execute the SQL query "SELECT id FROM image WHERE origin_type = 'Documents.Document'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'DOCUMENT_PREVIEW_READ' AND resource_id = '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c0b'"
    And there should have 0 records in SQL result
