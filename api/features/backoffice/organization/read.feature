Feature: Read the organization and its members
  As a member of an organization
  In order to know which organization I work in and who belongs to it
  I need its profile and its member list, each closed to whoever is not granted it

  # Two routes, two permissions. The profile (`organization.read`) is a tier verb: every role on the
  # privilege ladder reads the organization it belongs to, and an identity with no role on it (mallory) does
  # not. The member list states each member's email, roles and lifecycle state, so it is governed by
  # `users.read`, the permission of the users register: ADMIN only, the default session (alice, a manager who
  # also reads the audit trail) included among the refused. Neither route takes an id — the organization is
  # the caller's, resolved from its membership.
  Background:
    Given I add "Accept" header equal to "application/json"

  @anonymous
  Scenario: An unauthenticated read of the profile is a 401, not a 403
    When I send a "GET" request to "/organization"
    Then the response status code should be 401
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "unauthenticated"

  @anonymous
  Scenario: An unauthenticated read of the members is a 401, not a 403
    When I send a "GET" request to "/organization/members"
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"

  Scenario: An administrator reads the profile, which states only what the organization holds
    Given I am logged in as an administrator
    When I send a "GET" request to "/organization"
    Then the response status code should be 200
    And the JSON node "data" should have 4 elements
    And the JSON node "data.id" should be equal to "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50"
    And the JSON node "data.name" should be equal to "ERPify"
    And the JSON node "data.createdAt" should not be null
    And the JSON node "data.updatedAt" should not be null

  Scenario: A viewer reads the profile — the read tier reaches it
    Given I am logged in as a viewer
    When I send a "GET" request to "/organization"
    Then the response status code should be 200
    And the JSON node "data.name" should be equal to "ERPify"

  Scenario: An editor reads the profile
    Given I am logged in as an editor
    When I send a "GET" request to "/organization"
    Then the response status code should be 200

  Scenario: A manager reads the profile
    Given I am logged in as a generic-tier user without the audit-reader role
    When I send a "GET" request to "/organization"
    Then the response status code should be 200

  Scenario: A role-less member is refused the profile with 403
    Given I am logged in as a user without the audit-reader role
    When I send a "GET" request to "/organization"
    Then the response status code should be 403
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "forbidden"

  # Two statements for the page, however many members it holds: the organization's own memberships, then ONE
  # batch read of the identities they bind through the identity context's published port — never a lookup per
  # member, and never a JOIN across the two contexts. The other two of the four counted precede the page: the
  # read every authenticated request of this suite carries, and the caller's own membership.
  Scenario: An administrator reads the members with the cursor-only envelope
    Given I am logged in as an administrator
    When I send a "GET" request to "/organization/members?limit=100"
    Then the response status code should be 200
    And the JSON node "data" should have 11 elements
    And the JSON nodes matching "data[*]" should have 5 children
    And the JSON nodes matching "data[*].userId" should exist
    And the JSON nodes matching "data[*].email" should exist
    And the JSON nodes matching "data[*].status" should exist
    And the JSON nodes matching "data[*].roles" should exist
    And the JSON nodes matching "data[*].joinedAt" should exist
    And the JSON node "pagination" should have 4 elements
    And the JSON node "pagination.hasNext" should be false
    And the JSON node "pagination.hasPrev" should be false
    And the JSON node "pagination.count" should be null
    And the JSON node "pagination.links.next" should be null
    And the JSON node "pagination.links.prev" should be null
    And a request contains "FROM membership" across all doctrine connections
    And a request contains "FROM identity_user WHERE id IN" across all doctrine connections
    And 4 request got executed only for doctrine connection "default"

  Scenario: A page of one member carries the identity display data and never the credential
    Given I am logged in as an administrator
    When I send a "GET" request to "/organization/members?sort=joinedAt&direction=ASC&limit=1"
    Then the response status code should be 200
    And the JSON node "data" should have 1 element
    And the JSON node "data[0].userId" should not be null
    And the JSON node "data[0].email" should not be null
    And the JSON node "data[0].status" should not be null
    And the JSON node "data[0].id" should not exist
    And the JSON node "data[0].password_hash" should not exist
    And the JSON node "pagination.hasNext" should be true
    And 4 request got executed only for doctrine connection "default"

  # The list publishes no filter and its only sort is the instant a membership was granted, so nothing this
  # route puts in a query string or in a pagination cursor names a person. People are searched in the users
  # register.
  Scenario: Filtering the members is refused — the list publishes no filter
    Given I am logged in as an administrator
    When I send a "GET" request to "/organization/members?filters[0][field]=status&filters[0][operator]=eq&filters[0][value]=ACTIVE"
    Then the response status code should be 422
    And the header "Content-Type" should be equal to "application/problem+json"
    And the JSON node "type" should be equal to "unknown-search-field"

  Scenario: Sorting the members by email is refused — the join date is the only published order
    Given I am logged in as an administrator
    When I send a "GET" request to "/organization/members?sort=email"
    Then the response status code should be 422
    And the JSON node "type" should be equal to "unknown-sort-field"

  Scenario: A viewer is refused the members with 403
    Given I am logged in as a viewer
    When I send a "GET" request to "/organization/members"
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"

  Scenario: An editor is refused the members with 403
    Given I am logged in as an editor
    When I send a "GET" request to "/organization/members"
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"

  Scenario: A manager is refused the members with 403 — the list is governed like the users register
    Given I am logged in as a generic-tier user without the audit-reader role
    When I send a "GET" request to "/organization/members"
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"

  Scenario: A role-less member is refused the members with 403
    Given I am logged in as a user without the audit-reader role
    When I send a "GET" request to "/organization/members"
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"

  Scenario: The default session, a manager who also reads the audit trail, is refused the members with 403
    When I send a "GET" request to "/organization/members"
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"
