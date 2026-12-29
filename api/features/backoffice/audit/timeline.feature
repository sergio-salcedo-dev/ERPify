Feature: Investigate the audit timeline
  As a security investigator
  In order to reconstruct an actor's journey
  I need a keyset-paginated, filterable timeline over the audit log

  # audit_log is a raw-DBAL append-only table with no Doctrine entity and no fixtures, so each
  # scenario seeds it directly. Four rows, one minute apart, so the default occurred_on DESC order is
  # the deterministic sequence LOGIN, VIEW, SEARCH, DENIED. The wire row is flat and scalar-only:
  # {id, occurredOn, level, action, actorType, actorId, correlationId, resourceType, resourceId,
  # actorErased, resourceErased}. Both erasure axes travel so a consumer can tell an anonymisation
  # pseudonym from a live identifier on either of them.
  Background:
    Given I execute the SQL query "TRUNCATE audit_log RESTART IDENTITY"
    And I execute the SQL query "INSERT INTO audit_log (id, organization_id, level, action, actor_type, actor_id, correlation_id, resource_type, resource_id, metadata, ip, user_agent, actor_erased, resource_erased, occurred_on) VALUES ('0190a001-0000-7000-8000-000000000001','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','security','LOGIN','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000',NULL,NULL,'{}',NULL,NULL,false,false,'2026-03-01 12:00:00+00'), ('0190a001-0000-7000-8000-000000000002','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','activity','VIEW','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000',NULL,NULL,'{}',NULL,NULL,false,false,'2026-03-01 11:59:00+00'), ('0190a001-0000-7000-8000-000000000003','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','activity','SEARCH','anonymous',NULL,'0190c000-0000-7000-8000-000000000000',NULL,NULL,'{}',NULL,NULL,false,false,'2026-03-01 11:58:00+00'), ('0190a001-0000-7000-8000-000000000004','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','security','DENIED','anonymous',NULL,'0190c000-0000-7000-8000-000000000000',NULL,NULL,'{}',NULL,NULL,false,false,'2026-03-01 11:57:00+00')"

  Scenario: The timeline lists newest-first with the constant cursor-only envelope
    When I send a "GET" request to "/backoffice/audit/timeline"
    Then the response status code should be 200
    And the JSON node "data" should have 4 elements
    And the JSON nodes matching "data[*]" should have 11 children
    And the JSON nodes matching "data[*].id" should exist
    And the JSON nodes matching "data[*].occurredOn" should exist
    And the JSON nodes matching "data[*].level" should exist
    And the JSON nodes matching "data[*].action" should exist
    And the JSON nodes matching "data[*].actorType" should exist
    And the JSON nodes matching "data[*].correlationId" should exist
    And the JSON nodes matching "data[*].actorErased" should exist
    And the JSON nodes matching "data[*].resourceErased" should exist
    And the JSON node "data[0].action" should be equal to "LOGIN"
    And the JSON node "data[3].action" should be equal to "DENIED"
    And the JSON node "pagination" should have 4 elements
    And the JSON node "pagination.hasNext" should be false
    And the JSON node "pagination.hasPrev" should be false
    And the JSON node "pagination.count" should be null
    And the JSON node "pagination.links.next" should be null
    And the JSON node "pagination.links.prev" should be null

  Scenario: occurredOn is rendered at microsecond precision
    When I send a "GET" request to "/backoffice/audit/timeline"
    Then the response status code should be 200
    And the JSON node "data[0].occurredOn" should be equal to "2026-03-01T12:00:00.000000+00:00"

  Scenario: Following the next link advances the window and exposes a previous affordance
    Given I send a "GET" request to "/backoffice/audit/timeline?limit=2"
    And the JSON node "data[0].action" should be equal to "LOGIN"
    And the JSON node "data[1].action" should be equal to "VIEW"
    And the JSON node "pagination.hasNext" should be true
    And the JSON node "pagination.hasPrev" should be false
    When I follow the "pagination.links.next" link from the previous response
    Then the response status code should be 200
    And the JSON node "data[0].action" should be equal to "SEARCH"
    And the JSON node "data[1].action" should be equal to "DENIED"
    And the JSON node "pagination.hasNext" should be false
    And the JSON node "pagination.hasPrev" should be true

  Scenario: Filtering by actor id returns only that actor's entries
    When I send a "GET" request to "/backoffice/audit/timeline?filters[0][field]=actorId&filters[0][operator]=eq&filters[0][value]=11111111-1111-7111-8111-111111111111"
    Then the response status code should be 200
    And the JSON node "data" should have 2 elements
    And the JSON node "data[0].action" should be equal to "LOGIN"
    And the JSON node "data[1].action" should be equal to "VIEW"

  # An erasure clears the correlation id of every row it anonymises: the entry is still listed, with no request to follow.
  Scenario: An entry anonymised by an erasure lists without a correlation id
    Given I execute the SQL query "INSERT INTO audit_log (id, organization_id, level, action, actor_type, actor_id, correlation_id, metadata, actor_erased, resource_erased, occurred_on) VALUES ('0190a001-0000-7000-8000-000000000009','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','security','LOGOUT','user','33333333-3333-7333-8333-333333333333',NULL,'{}',true,false,'2026-03-05 12:00:00+00')"
    When I send a "GET" request to "/backoffice/audit/timeline"
    Then the response status code should be 200
    And the JSON node "data[0].id" should be equal to "0190a001-0000-7000-8000-000000000009"
    And the JSON node "data[0].correlationId" should be null

  Scenario: The detail of an entry anonymised by an erasure has no correlation id
    Given I execute the SQL query "INSERT INTO audit_log (id, organization_id, level, action, actor_type, actor_id, correlation_id, metadata, actor_erased, resource_erased, occurred_on) VALUES ('0190a001-0000-7000-8000-000000000019','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','security','LOGOUT','user','33333333-3333-7333-8333-333333333333',NULL,'{}',true,false,'2026-03-05 12:00:00+00')"
    When I send a "GET" request to "/backoffice/audit/events/0190a001-0000-7000-8000-000000000019"
    Then the response status code should be 200
    And the JSON node "data.correlationId" should be null

  # Two entries sit beside the seeded four: one of another organization and one of nobody, which is what a refused
  # sign-in, a schedule or a command leaves. No road shows either.
  Scenario Outline: The timeline lists no entry of another organization, nor of nobody
    Given I execute the SQL query "INSERT INTO organization (id, name, created_at, updated_at) VALUES ('0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a51', 'Another organization', now(), now()) ON CONFLICT (id) DO NOTHING"
    And I execute the SQL query "INSERT INTO audit_log (id, organization_id, level, action, actor_type, actor_id, correlation_id, metadata, occurred_on) VALUES ('0190a001-0000-7000-8000-000000000031','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a51','security','ELSEWHERE','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','{}','2026-03-05 12:00:00+00'), ('0190a001-0000-7000-8000-000000000032',NULL,'security','ELSEWHERE','anonymous',NULL,'0190c000-0000-7000-8000-000000000000','{}','2026-03-05 12:00:00+00')"
    When I send a "GET" request to "/backoffice/audit/timeline<query>"
    Then the response status code should be 200
    And the JSON node "data" should have <count> elements

    Examples:
      | query                                                                                         | count |
      |                                                                                               | 4     |
      | ?filters[0][field]=action&filters[0][operator]=eq&filters[0][value]=ELSEWHERE                 | 0     |
      | ?filters[0][field]=action&filters[0][operator]=contains&filters[0][value]=elsew               | 0     |
      | ?filters[0][field]=correlationId&filters[0][operator]=eq&filters[0][value]=0190c000-0000-7000-8000-000000000000 | 4 |

  Scenario Outline: The detail of an entry of <whose> is that of an entry that does not exist
    Given I execute the SQL query "INSERT INTO organization (id, name, created_at, updated_at) VALUES ('0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a51', 'Another organization', now(), now()) ON CONFLICT (id) DO NOTHING"
    And I execute the SQL query "INSERT INTO audit_log (id, organization_id, level, action, actor_type, actor_id, correlation_id, metadata, occurred_on) VALUES ('0190a001-0000-7000-8000-000000000031','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a51','security','ELSEWHERE','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','{}','2026-03-05 12:00:00+00'), ('0190a001-0000-7000-8000-000000000032',NULL,'security','ELSEWHERE','anonymous',NULL,'0190c000-0000-7000-8000-000000000000','{}','2026-03-05 12:00:00+00')"
    When I send a "GET" request to "/backoffice/audit/events/<id>"
    Then the response status code should be 404
    And the JSON node "type" should be equal to "audit-event-not-found"

    Examples:
      | whose                | id                                   |
      | another organization | 0190a001-0000-7000-8000-000000000031 |
      | nobody               | 0190a001-0000-7000-8000-000000000032 |

  Scenario: The export holds no entry of another organization, nor of nobody
    Given I execute the SQL query "INSERT INTO organization (id, name, created_at, updated_at) VALUES ('0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a51', 'Another organization', now(), now()) ON CONFLICT (id) DO NOTHING"
    And I execute the SQL query "INSERT INTO audit_log (id, organization_id, level, action, actor_type, actor_id, correlation_id, metadata, occurred_on) VALUES ('0190a001-0000-7000-8000-000000000031','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a51','security','ELSEWHERE','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','{}','2026-03-05 12:00:00+00'), ('0190a001-0000-7000-8000-000000000032',NULL,'security','ELSEWHERE','anonymous',NULL,'0190c000-0000-7000-8000-000000000000','{}','2026-03-05 12:00:00+00')"
    When I send a "GET" request to "/backoffice/audit/timeline/export?filters[0][field]=action&filters[0][operator]=eq&filters[0][value]=ELSEWHERE"
    And I execute the SQL query "SELECT metadata->'exported_rows' AS rows FROM audit_log WHERE correlation_id = '<correlationId>'"
    Then the response status code should be 200
    And the SQL result as JSON should be:
    """
    [
      {
        "rows": "0"
      }
    ]
    """

  Scenario: Filtering by level matches the security entries
    When I send a "GET" request to "/backoffice/audit/timeline?filters[0][field]=level&filters[0][operator]=eq&filters[0][value]=security"
    Then the response status code should be 200
    And the JSON node "data" should have 2 elements
    And the JSON node "data[0].action" should be equal to "LOGIN"
    And the JSON node "data[1].action" should be equal to "DENIED"

  Scenario: Filtering action by substring matches case-insensitively
    When I send a "GET" request to "/backoffice/audit/timeline?filters[0][field]=action&filters[0][operator]=contains&filters[0][value]=log"
    Then the response status code should be 200
    And the JSON node "data" should have 1 elements
    And the JSON node "data[0].action" should be equal to "LOGIN"

  # One record's change history is the timeline narrowed by resource type, resource id and the change level.
  # The seed holds what each filter must leave out: another record of the same type, a record of another type
  # carrying the same id, and a read (`activity`) of the record itself.
  Scenario: Filtering by resource type, resource id and level returns only that record's changes
    Given I execute the SQL query "INSERT INTO audit_log (id, organization_id, level, action, actor_type, actor_id, correlation_id, resource_type, resource_id, metadata, ip, user_agent, actor_erased, resource_erased, occurred_on) VALUES ('0190a001-0000-7000-8000-000000000011','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','change','BANK_CREATED','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','Bank','0190b000-0000-7000-8000-000000000001','{}',NULL,NULL,false,false,'2026-03-02 10:00:00+00'), ('0190a001-0000-7000-8000-000000000012','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','change','BANK_UPDATED','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','Bank','0190b000-0000-7000-8000-000000000001','{}',NULL,NULL,false,false,'2026-03-02 11:00:00+00'), ('0190a001-0000-7000-8000-000000000013','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','change','BANK_UPDATED','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','Bank','0190b000-0000-7000-8000-000000000002','{}',NULL,NULL,false,false,'2026-03-02 12:00:00+00'), ('0190a001-0000-7000-8000-000000000014','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','change','BANK_ACCOUNT_UPDATED','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','BankAccount','0190b000-0000-7000-8000-000000000001','{}',NULL,NULL,false,false,'2026-03-02 13:00:00+00'), ('0190a001-0000-7000-8000-000000000015','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','activity','ROUTE_BACKOFFICE_BANK_GET','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','Bank','0190b000-0000-7000-8000-000000000001','{}',NULL,NULL,false,false,'2026-03-02 14:00:00+00')"
    When I send a "GET" request to "/backoffice/audit/timeline?filters[0][field]=resourceType&filters[0][operator]=eq&filters[0][value]=Bank&filters[1][field]=resourceId&filters[1][operator]=eq&filters[1][value]=0190b000-0000-7000-8000-000000000001&filters[2][field]=level&filters[2][operator]=eq&filters[2][value]=change"
    Then the response status code should be 200
    And the JSON node "data" should have 2 elements
    And the JSON node "data[0].action" should be equal to "BANK_UPDATED"
    And the JSON node "data[0].id" should be equal to "0190a001-0000-7000-8000-000000000012"
    And the JSON node "data[1].action" should be equal to "BANK_CREATED"
    And the JSON node "data[0].resourceId" should be equal to "0190b000-0000-7000-8000-000000000001"
    And the JSON node "pagination.hasNext" should be false

  # "Load more" follows the next link as it is, so the link has to carry the three filters itself: rows of another
  # record, of another type and of another level sit between this record's changes, and the second page must hold
  # none of them.
  Scenario: The next link of one record's changes stays within that record
    Given I execute the SQL query "INSERT INTO audit_log (id, organization_id, level, action, actor_type, actor_id, correlation_id, resource_type, resource_id, metadata, ip, user_agent, actor_erased, resource_erased, occurred_on) VALUES ('0190a001-0000-7000-8000-000000000021','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','change','BANK_CREATED','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','Bank','0190b000-0000-7000-8000-000000000001','{}',NULL,NULL,false,false,'2026-03-02 10:00:00+00'), ('0190a001-0000-7000-8000-000000000022','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','change','BANK_UPDATED','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','Bank','0190b000-0000-7000-8000-000000000002','{}',NULL,NULL,false,false,'2026-03-02 11:00:00+00'), ('0190a001-0000-7000-8000-000000000023','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','change','BANK_UPDATED','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','Bank','0190b000-0000-7000-8000-000000000001','{}',NULL,NULL,false,false,'2026-03-02 12:00:00+00'), ('0190a001-0000-7000-8000-000000000024','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','activity','ROUTE_BACKOFFICE_BANK_GET','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','Bank','0190b000-0000-7000-8000-000000000001','{}',NULL,NULL,false,false,'2026-03-02 13:00:00+00'), ('0190a001-0000-7000-8000-000000000025','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','change','BANK_UPDATED','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','Bank','0190b000-0000-7000-8000-000000000001','{}',NULL,NULL,false,false,'2026-03-02 14:00:00+00'), ('0190a001-0000-7000-8000-000000000026','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','change','BANK_ACCOUNT_UPDATED','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','BankAccount','0190b000-0000-7000-8000-000000000001','{}',NULL,NULL,false,false,'2026-03-02 15:00:00+00')"
    And I send a "GET" request to "/backoffice/audit/timeline?filters[0][field]=resourceType&filters[0][operator]=eq&filters[0][value]=Bank&filters[1][field]=resourceId&filters[1][operator]=eq&filters[1][value]=0190b000-0000-7000-8000-000000000001&filters[2][field]=level&filters[2][operator]=eq&filters[2][value]=change&limit=2"
    And the JSON node "data" should have 2 elements
    And the JSON node "data[0].id" should be equal to "0190a001-0000-7000-8000-000000000025"
    And the JSON node "data[1].id" should be equal to "0190a001-0000-7000-8000-000000000023"
    And the JSON node "pagination.hasNext" should be true
    When I follow the "pagination.links.next" link from the previous response
    Then the response status code should be 200
    And the JSON node "data" should have 1 elements
    And the JSON node "data[0].id" should be equal to "0190a001-0000-7000-8000-000000000021"
    And the JSON node "data[0].resourceType" should be equal to "Bank"
    And the JSON node "data[0].resourceId" should be equal to "0190b000-0000-7000-8000-000000000001"
    And the JSON node "pagination.hasNext" should be false

  # The resource type is matched as it is stored: a client that spells it in another case gets an empty page, not
  # the record's rows and not an error.
  Scenario: The resource type filter is case-sensitive
    Given I execute the SQL query "INSERT INTO audit_log (id, organization_id, level, action, actor_type, actor_id, correlation_id, resource_type, resource_id, metadata, ip, user_agent, actor_erased, resource_erased, occurred_on) VALUES ('0190a001-0000-7000-8000-000000000031','0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50','change','BANK_CREATED','user','11111111-1111-7111-8111-111111111111','0190c000-0000-7000-8000-000000000000','Bank','0190b000-0000-7000-8000-000000000001','{}',NULL,NULL,false,false,'2026-03-02 10:00:00+00')"
    When I send a "GET" request to "/backoffice/audit/timeline?filters[0][field]=resourceType&filters[0][operator]=eq&filters[0][value]=bank&filters[1][field]=resourceId&filters[1][operator]=eq&filters[1][value]=0190b000-0000-7000-8000-000000000001&filters[2][field]=level&filters[2][operator]=eq&filters[2][value]=change"
    Then the response status code should be 200
    And the JSON node "data" should have 0 elements

  Scenario: A malformed uuid on the resourceId filter returns 422 invalid-search-value
    When I send a "GET" request to "/backoffice/audit/timeline?filters[0][field]=resourceId&filters[0][operator]=eq&filters[0][value]=not-a-uuid"
    Then the response status code should be 422
    And the header "Content-Type" should be equal to "application/problem+json"
    And the JSON node "type" should be equal to "invalid-search-value"
    And the JSON node "field" should be equal to "resourceId"

  Scenario: A tampered cursor is rejected as 422 invalid-cursor
    When I send a "GET" request to "/backoffice/audit/timeline?after=not-a-real-cursor"
    Then the response status code should be 422
    And the header "Content-Type" should be equal to "application/problem+json"
    And the JSON node "type" should be equal to "invalid-cursor"
    And the JSON node "status" should be equal to the number 422

  Scenario: A filter on a field outside the allow-list returns 422 unknown-search-field
    When I send a "GET" request to "/backoffice/audit/timeline?filters[0][field]=metadata&filters[0][operator]=eq&filters[0][value]=x"
    Then the response status code should be 422
    And the header "Content-Type" should be equal to "application/problem+json"
    And the JSON node "type" should be equal to "unknown-search-field"
    And the JSON node "field" should be equal to "metadata"

  Scenario: A malformed uuid on the actorId filter returns 422 invalid-search-value
    When I send a "GET" request to "/backoffice/audit/timeline?filters[0][field]=actorId&filters[0][operator]=eq&filters[0][value]=not-a-uuid"
    Then the response status code should be 422
    And the header "Content-Type" should be equal to "application/problem+json"
    And the JSON node "type" should be equal to "invalid-search-value"
    And the JSON node "field" should be equal to "actorId"
