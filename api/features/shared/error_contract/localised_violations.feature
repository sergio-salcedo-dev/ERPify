Feature: The violations of a refused payload are worded in the language the request asks for
    As a person using the application in Spanish
    In order to correct what I typed
    I need each message in my language, and the page needs the same field and code to place it

  # The feature file is English, so the Spanish it asserts is the catalogue's own sentence.

  Background:
    Given I add "Accept" header equal to "application/json"
    And I add "Content-Type" header equal to "application/json"

  Scenario Outline: The message follows the language, and the field and the code do not
    Given I add "Accept-Language" header equal to "<language>"
    When I send a "GET" request to "http://localhost/api/test/_throw-validation"
    Then the response status code should be 422
    And the header "Content-Language" should be equal to "<language>"
    And the JSON node "title" should be equal to "<title>"
    And the JSON node "violations" should have 3 elements
    And the JSON node "violations[0]" should have 3 elements
    And the JSON node "violations[0].field" should be equal to "name"
    And the JSON node "violations[0].message" should be equal to "<blank>"
    And the JSON node "violations[0].code" should be equal to "c1051bb4-d103-4f74-8988-acbcafc7fdc3"
    And the JSON node "violations[1].field" should be equal to "email"
    And the JSON node "violations[1].message" should be equal to "<email>"
    And the JSON node "violations[1].code" should be equal to "bd79c0ab-ddba-46cc-a703-a7a4b08de310"
    And the JSON node "violations[2].field" should be equal to "age"
    And the JSON node "violations[2].message" should be equal to "<age>"
    And the JSON node "violations[2].code" should be equal to "ea4e51d1-3342-48bd-87f1-9e672cd90cad"

    Examples:
      | language | title                         | blank                           | email                                                     | age                                               |
      | en       | Validation failed.            | This value should not be blank. | This value is not a valid email address.                  | This value should be greater than or equal to 18. |
      | es       | Algunos datos no son válidos. | Este valor no puede estar vacío. | Este valor no es una dirección de correo electrónico válida. | Este valor debería ser mayor o igual que 18.      |

  Scenario Outline: A form refused by a real route keeps its fields and codes in both languages
    Given I add "Accept-Language" header equal to "<language>"
    When I send a POST request to "/backoffice/banks" with body:
    """
    {"name": "", "shortName": "bbva"}
    """
    Then the response status code should be 422
    And the header "Content-Language" should be equal to "<language>"
    And the JSON node "violations" should have 1 element
    And the JSON node "violations[0].field" should be equal to "name"
    And the JSON node "violations[0].message" should be equal to "<message>"
    And the JSON node "violations[0].code" should be equal to "c1051bb4-d103-4f74-8988-acbcafc7fdc3"

    Examples:
      | language | message                     |
      | en       | The name field is required. |
      | es       | El nombre es obligatorio.   |

  Scenario: A value somebody else holds is refused in Spanish without being repeated
    Given I add "Accept-Language" header equal to "es"
    When I send a POST request to "/backoffice/bank-accounts" with body:
    """
    {
      "bankId": "11111111-1111-7000-8000-000000000003",
      "holderName": "Duplicate Holder",
      "iban": "DE89370400440532013000"
    }
    """
    Then the response status code should be 422
    And the header "Content-Language" should be equal to "es"
    And the JSON node "violations[0].field" should be equal to "iban"
    And the JSON node "violations[0].message" should be equal to "Ya existe una cuenta bancaria con ese IBAN."
    And the JSON node "violations[0].code" should be equal to "23bd9dbf-6b9b-41cd-a99e-4844bcf3077f"
    And the JSON node "violations[0].message" should not contain "DE89370400440532013000"

  Scenario: A limit is written into the Spanish sentence
    Given I add "Accept-Language" header equal to "es"
    When I send a "GET" request to "/backoffice/banks?limit=101"
    Then the response status code should be 422
    And the header "Content-Language" should be equal to "es"
    And the JSON node "violations[0].field" should be equal to "limit"
    And the JSON node "violations[0].message" should be equal to "Este valor debería ser menor o igual que 100."

  Scenario: A member the payload does not declare is named and refused in Spanish
    Given I add "Accept-Language" header equal to "es"
    When I send a POST request to "/backoffice/banks" with body:
    """
    {"name": "Test Bank", "shortName": "TB", "colour": "red"}
    """
    Then the response status code should be 422
    And the header "Content-Language" should be equal to "es"
    And the JSON node "violations[0].field" should be equal to "colour"
    And the JSON node "violations[0].message" should be equal to "Este campo no forma parte de esta solicitud."

  Scenario: The admissible values of an enumerated parameter are listed in Spanish
    Given I add "Accept-Language" header equal to "es"
    When I send a "GET" request to "/backoffice/banks?paginationMode=unknownPaginationMode"
    Then the response status code should be 422
    And the header "Content-Language" should be equal to "es"
    And the JSON node "violations[0].field" should be equal to "paginationMode"
    And the JSON node "violations[0].message" should be equal to 'El valor debe ser uno de los siguientes: "detailed", "light"'

  Scenario: A hint is used in Spanish where it says more, and never when it names a class
    Given I add "Accept-Language" header equal to "es"
    When I send a "GET" request to "http://localhost/api/test/_throw-validation-hint"
    Then the response status code should be 422
    And the header "Content-Language" should be equal to "es"
    And the JSON node "violations[0].message" should be equal to 'El valor debe ser uno de los siguientes: "detailed", "light"'
    And the JSON node "violations[1].message" should be equal to "Este valor debería ser de tipo int|string."
    And the JSON node "violations[2].message" should be equal to "Este valor es de un tipo que no se esperaba."
    And the response should not contain "Erpify"

  Scenario: A violation with no translation keeps the whole answer in English
    Given I add "Accept-Language" header equal to "es"
    When I send a "GET" request to "http://localhost/api/test/_throw-validation-untranslated"
    Then the response status code should be 422
    And the header "Content-Language" should be equal to "en"
    And the JSON node "title" should be equal to "Validation failed."
    And the JSON node "violations[0].message" should be equal to "This value should not be blank."
    And the JSON node "violations[1].message" should be equal to "Nobody translated this."

  @anonymous
  Scenario: A sentence the validator ships in Spanish is served in the application's words
    Given I add "Accept-Language" header equal to "es"
    And I add "Origin" header equal to "http://localhost"
    And I add "X-CSRF-Token" header equal to "behat-stateless-csrf-nonce-000000"
    When I send a POST request to "/backoffice/forgot-password" with body:
    """
    { "email": "not-an-address" }
    """
    Then the response status code should be 422
    And the header "Content-Language" should be equal to "es"
    And the JSON node "violations[0].field" should be equal to "email"
    And the JSON node "violations[0].message" should be equal to "Este valor no es una dirección de correo electrónico válida."
