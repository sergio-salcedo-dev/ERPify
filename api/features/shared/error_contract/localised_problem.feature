Feature: A Problem Details body is worded in the language the request asks for
    As a person using the application in Spanish
    In order to understand why something was refused
    I need the title in my language, and a client needs everything else unchanged

  # The feature file is English, so the Spanish it asserts is the catalogue's own sentence.

  Background:
    Given I add "Accept" header equal to "application/json"

  Scenario Outline: The title is Spanish and the machine-readable members are the English ones
    Given I add "Accept-Language" header equal to "es-ES,es;q=0.9,en;q=0.8"
    When I send a "GET" request to "http://localhost/api/test/<route>"
    Then the response status code should be <status>
    And the header "Content-Type" should be equal to "application/problem+json"
    And the header "Content-Language" should be equal to "es"
    And the header "Vary" should contain "Accept-Language"
    And the JSON node "type" should be equal to "<type>"
    And the JSON node "status" should be equal to the number <status>
    And the JSON node "title" should be equal to "<title>"
    And the JSON node "instance" should be a valid UUID
    And the JSON node "correlation-id" should be a valid UUID

    Examples:
      | route                          | status | type                | title                                                      |
      | _throw-not-found               | 404    | not-found           | No se ha encontrado el recurso solicitado.                 |
      | _throw-invariant-violation     | 422    | invariant-violation | La solicitud incumple una regla de la aplicación.          |
      | _throw-http-401                | 401    | unauthenticated     | No has iniciado sesión o las credenciales no son válidas.  |
      | _throw-security-access-denied  | 403    | forbidden           | No tienes permiso para realizar esta acción.               |
      | _throw-http-418                | 418    | http-error          | No se ha podido atender la solicitud.                      |
      | _throw-runtime                 | 500    | unhandled-exception | Se ha producido un error inesperado.                       |

  Scenario: The extension members of a domain failure are the same in Spanish
    Given I add "Accept-Language" header equal to "es"
    When I send a "GET" request to "http://localhost/api/test/_throw-not-found"
    Then the response status code should be 404
    And the JSON node "title" should be equal to "No se ha encontrado el recurso solicitado."
    And the JSON node "bankId" should be equal to "01JABC"

  Scenario: The violations of a refused payload are the same in Spanish
    Given I add "Accept-Language" header equal to "es"
    When I send a "GET" request to "http://localhost/api/test/_throw-validation"
    Then the response status code should be 422
    And the JSON node "title" should be equal to "La validación ha fallado."
    And the JSON node "violations" should have 3 elements
    And the JSON node "violations[0].field" should be equal to "name"
    And the JSON node "violations[0].message" should be equal to "This value should not be blank."
    And the JSON node "violations[0].code" should be equal to "c1051bb4-d103-4f74-8988-acbcafc7fdc3"

  Scenario Outline: A request that asks for no supported language is answered in English
    Given I add "Accept-Language" header equal to "<asked>"
    When I send a "GET" request to "http://localhost/api/test/_throw-not-found"
    Then the response status code should be 404
    And the header "Content-Language" should be equal to "en"
    And the header "Vary" should contain "Accept-Language"
    And the JSON node "title" should be equal to "Bank not found"

    Examples:
      | asked       |
      | de-DE       |
      | *           |
      | es;q=0      |
      | ../../es    |

  Scenario: A request with no Accept-Language is answered in English
    When I send a "GET" request to "http://localhost/api/test/_throw-not-found"
    Then the response status code should be 404
    And the header "Content-Language" should be equal to "en"
    And the header "Vary" should contain "Accept-Language"
    And the JSON node "title" should be equal to "Bank not found"

  @anonymous
  Scenario: A real route refuses an anonymous reader in Spanish
    Given I add "Accept-Language" header equal to "es"
    When I send a "GET" request to "/backoffice/banks"
    Then the response status code should be 401
    And the header "Content-Language" should be equal to "es"
    And the JSON node "type" should be equal to "unauthenticated"
    And the JSON node "title" should be equal to "No has iniciado sesión o las credenciales no son válidas."
