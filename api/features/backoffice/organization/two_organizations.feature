@anonymous
Feature: Two companies in one installation
  As a company that shares the installation with another
  In order to keep my business to myself
  I need every page to show what my own people wrote, and nothing of theirs

  # The seed holds two organizations that collide on purpose: a bank of one name and one short code in each, and an
  # account with one IBAN in each. The numbers below are the seed's, so a page that forgot its organization would show
  # 34 banks and 7 accounts to both.
  Background:
    Given I add "Content-Type" header equal to "application/json"
    And I add "Accept" header equal to "application/json"
    And I add "Origin" header equal to "http://localhost"

  Scenario Outline: Each administrator finds the same bank and the same IBAN once, and only their own people
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "<email>",
      "password": "<password>"
    }
    """
    Then the response status code should be 204
    And I send a "GET" request to "/organization"
    And the response status code should be 200
    And the JSON node "data.name" should be equal to "<organization>"
    And I send a "GET" request to "/backoffice/banks?limit=100"
    And the JSON node "data" should have <banks> elements
    And I send a "GET" request to "/backoffice/banks?filters[0][field]=shortName&filters[0][operator]=eq&filters[0][value]=JPM"
    And the JSON node "data" should have 1 elements
    And the JSON node "data[0].id" should be equal to "<bank>"
    And I send a "GET" request to "/backoffice/bank-accounts?limit=100"
    And the JSON node "data" should have <accounts> elements
    And the JSON node "data[0].iban" should be equal to "DE89370400440532013000"
    And the JSON node "data[0].bankId" should be equal to "<bank>"
    And I send a "GET" request to "/backoffice/users?limit=100"
    And the response should contain "<email>"
    And the response should not contain "<somebody else>"

    Examples:
      | email             | password       | organization | banks | accounts | bank                                 | somebody else     |
      | admin@erpify.test | admin-password | ERPify       | 31    | 5        | 11111111-1111-7000-8000-000000000001 | oscar@erpify.test |
      | olga@erpify.test  | olga-password  | Nordwind     | 3     | 2        | 11111111-1111-7000-8000-0000000000b1 | alice@erpify.test |

  Scenario: The id of the other company's bank and of its people find nothing
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "olga@erpify.test",
      "password": "olga-password"
    }
    """
    Then the response status code should be 204
    And I send a "GET" request to "/backoffice/banks/11111111-1111-7000-8000-000000000001"
    And the response status code should be 404
    And I send a PATCH request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/status" with body:
    """
    {
      "currentPassword": "olga-password",
      "status": "SUSPENDED"
    }
    """
    And the response status code should be 404
    And the JSON node "type" should be equal to "user-not-found"
