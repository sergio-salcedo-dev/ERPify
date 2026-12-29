Feature: Set, replace, read and remove the avatar of a user, and lose it with the identity
  As a back-office user
  In order to be recognised by my colleagues
  I need to upload, replace and remove my own avatar, and to have what I replaced, removed or erased stop being retrievable

  # The avatar is the raw body of a PUT on the user's own resource, never a multipart form and never an id handed in by
  # the caller: the module mints the image and the user holds only its opaque id. Only the user themself writes it, an
  # administrator included. A write is a decision, not a business event: nothing is recorded in the event store and
  # nothing is published to the realtime hub; the one trace is the explicit `UserAvatar` audit row of the write, which
  # names the user and never the image. A write aimed at someone else is refused and leaves one row of the caller's own,
  # with no resource, so the id aimed at is recorded nowhere. The avatar is read through the user's own route and never through the shared
  # image route by id, since no response carries that id; that read is allowed to the user themself or a holder of
  # `users.read`, is served `no-store`, and writes no audit row.
  #
  # The users come from the fixtures: edith (EDITOR, 0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f) is the one who writes,
  # victor (VIEWER, ...4a5e) the session that may not read, trent (...4a5d) the identity that is erased, and the
  # administrator (...4a66) the reader with `users.read`. The database is restored once per FEATURE, so every scenario
  # starts by emptying what the previous one left: the images, the avatars held and the avatar audit rows.
  Background:
    Given I execute the SQL query "DELETE FROM image" on connection "seed"
    And I execute the SQL query "UPDATE identity_user SET avatar_image_id = NULL" on connection "seed"
    And I execute the SQL query "DELETE FROM audit_log WHERE resource_type = 'UserAvatar' OR action = 'USER_AVATAR_WRITE_REFUSED'" on connection "seed"
    And I add "Accept" header equal to "application/json"

  Scenario: A user sets their avatar, and the user, the audit trail and the owner route all show it
    Given I am logged in as an editor
    And I add "Content-Type" header equal to "image/png"
    When I send a "PUT" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar" with the bytes of the image fixture "valid.png"
    Then the response status code should be 200
    And the JSON node "imageId" should be a valid UUID
    And I execute the SQL query "SELECT id FROM identity_user WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f' AND avatar_image_id IS NOT NULL"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM image"
    And there should have 1 records in SQL result
    # A decision, not an event: nothing recorded in the event store for the identity (the fixture user has no
    # event of its own, so any row is the write's), nothing queued.
    And I execute the SQL query "SELECT event_id FROM event_store WHERE aggregate_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f'" on connection "seed"
    And there should have 0 records in SQL result
    And 0 outbox events were created on the queue "async"
    # The one trace is a single security row of the avatar type, naming the user and carrying no image id.
    And I execute the SQL query "SELECT id FROM audit_log WHERE resource_type = 'UserAvatar' AND resource_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f' AND action = 'USER_AVATAR_SET' AND level = 'security' AND actor_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f'"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT a.id FROM audit_log a, identity_user u WHERE a.resource_type = 'UserAvatar' AND u.avatar_image_id IS NOT NULL AND a.metadata::text LIKE '%' || u.avatar_image_id::text || '%'"
    And there should have 0 records in SQL result
    # The owner route serves it, unstored by any cache and inert in the browser, and writes no audit row of its own.
    And I send a "GET" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar"
    And the response status code should be 200
    And the header "Content-Type" should contain "image/"
    And the header "Cache-Control" should contain "no-store"
    And the header "Content-Security-Policy" should contain "sandbox"
    And the header "X-Content-Type-Options" should be equal to "nosniff"
    And I execute the SQL query "SELECT id FROM audit_log WHERE action LIKE 'ROUTE_BACKOFFICE_USER_AVATAR%'"
    And there should have 0 records in SQL result

  Scenario: The register and the detail say an avatar is held and never which image it is
    Given I execute the SQL query "INSERT INTO image (id, digest, media_type, width, height, byte_size, created_at) VALUES ('0190f300-0000-7000-8000-000000000001', 'cc', 'image/webp', 16, 16, 27, NOW())" on connection "seed"
    And I execute the SQL query "UPDATE identity_user SET avatar_image_id = '0190f300-0000-7000-8000-000000000001' WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f'" on connection "seed"
    And I am logged in as an administrator
    When I send a "GET" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f"
    Then the response status code should be 200
    And the JSON node "data.hasAvatar" should be true
    And the response should not contain "0190f300-0000-7000-8000-000000000001"
    And I send a "GET" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e"
    And the response status code should be 200
    And the JSON node "data.hasAvatar" should be false
    And I send a "GET" request to "/backoffice/users?filters[0][field]=email&filters[0][operator]=eq&filters[0][value]=edith@erpify.test"
    And the response status code should be 200
    And the JSON node "data[0].hasAvatar" should be true
    And the response should not contain "0190f300-0000-7000-8000-000000000001"

  Scenario: Who-am-I says whether the signed-in user holds an avatar, as of the request, and never which image it is
    Given I am logged in as an editor
    When I send a "GET" request to "/me"
    Then the response status code should be 200
    And the JSON node "data.hasAvatar" should be false
    And I add "Content-Type" header equal to "image/png"
    And I send a "PUT" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar" with the bytes of the image fixture "valid.png"
    And the response status code should be 200
    And I send a "GET" request to "/me"
    And the response status code should be 200
    And the JSON node "data.hasAvatar" should be true
    And the response should not contain "avatarImageId"
    And I send a "DELETE" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar"
    And the response status code should be 204
    And I send a "GET" request to "/me"
    And the JSON node "data.hasAvatar" should be false

  Scenario: Replacing an avatar queues exactly one release of the old image, which stops being retrievable once the queue drains
    Given there is a stored image with its canonical bytes
    And the user "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f" holds that image as its avatar
    And I am logged in as an editor
    # The shared image route serves what belongs to an organization, and this belongs to a person: absent, even to them.
    When I send a "GET" request for that image
    Then the response status code should be 404
    And I send a "GET" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar"
    And the response status code should be 200
    And I add "Content-Type" header equal to "image/png"
    And I send a "PUT" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar" with the bytes of the image fixture "valid.png"
    And the response status code should be 200
    And the JSON node "imageId" should be a valid UUID
    And 1 outbox event was created on the queue "async"
    And I got the event number 1 on queue "async" from the outbox
    And The outbox event should be of type "Erpify\Shared\Images\Domain\Event\ImageDeletionRequested"
    And I consume 1 message from the "async" transport
    And the last run should succeed
    And the canonical bytes of that image should be gone from storage
    And I execute the SQL query "SELECT u.id FROM identity_user u JOIN image i ON i.id = u.avatar_image_id WHERE u.id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f'"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE resource_type = 'UserAvatar' AND action = 'USER_AVATAR_REPLACED'"
    And there should have 1 records in SQL result
    # The release names the image alone, and the path of the request that caused it holds the user's id: its row keeps
    # no correlation id, because the user's erasure could never find it.
    And I execute the SQL query "SELECT event_id FROM event_store WHERE event_name = 'erpify.shared.image.deletion_requested' AND jsonb_exists(metadata, 'correlation_id')"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT event_id FROM event_store WHERE event_name = 'erpify.shared.image.deletion_requested' AND metadata = '{}' ORDER BY sequence DESC LIMIT 1"
    And there should have 1 records in SQL result

  Scenario: Two uploads in a row leave one live image, one release and one audit row each
    Given I am logged in as an editor
    And I add "Content-Type" header equal to "image/png"
    When I send a "PUT" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar" with the bytes of the image fixture "valid.png"
    And I send a "PUT" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar" with the bytes of the image fixture "valid.png"
    Then the response status code should be 200
    And 1 outbox event was created on the queue "async"
    And I execute the SQL query "SELECT id FROM audit_log WHERE resource_type = 'UserAvatar' AND resource_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f'"
    And there should have 2 records in SQL result

  Scenario: Removing an avatar is a 204, clears it, queues one release and writes one row, and removing again is a 204 that does nothing
    Given there is a stored image with its canonical bytes
    And the user "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f" holds that image as its avatar
    And I am logged in as an editor
    When I send a "DELETE" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar"
    Then the response status code should be 204
    And I execute the SQL query "SELECT id FROM identity_user WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f' AND avatar_image_id IS NULL"
    And there should have 1 records in SQL result
    And 1 outbox event was created on the queue "async"
    And I consume 1 message from the "async" transport
    And the last run should succeed
    And I send a "GET" request for that image
    And the response status code should be 404
    And I send a "DELETE" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar"
    And the response status code should be 204
    And 0 outbox events were created on the queue "async"
    And I execute the SQL query "SELECT id FROM audit_log WHERE resource_type = 'UserAvatar' AND action = 'USER_AVATAR_REMOVED'"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE resource_type = 'UserAvatar'"
    And there should have 1 records in SQL result

  Scenario Outline: Nobody but the user changes an avatar, an administrator included, nothing is stored or read, and the refusal is recorded against the caller alone
    Given I am logged in as an administrator
    And I add "Content-Type" header equal to "image/png"
    When I send a "<method>" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar" with the bytes of the image fixture "valid.png"
    Then the response status code should be 403
    And the JSON node "type" should be equal to "avatar-owner-only"
    And I execute the SQL query "SELECT id FROM image"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE resource_type = 'UserAvatar'"
    And there should have 0 records in SQL result
    # One security row authored by the administrator (...4a66), resource-less, carrying the route name and nothing else.
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'USER_AVATAR_WRITE_REFUSED' AND level = 'security' AND actor_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66' AND resource_type IS NULL AND resource_id IS NULL AND metadata = jsonb_build_object('route', '<route>')"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'USER_AVATAR_WRITE_REFUSED'"
    And there should have 1 records in SQL result
    # The id aimed at is in no column of any row the refusal wrote.
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'USER_AVATAR_WRITE_REFUSED' AND audit_log::text LIKE '%0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f%'"
    And there should have 0 records in SQL result

    Examples:
      | method | route                         |
      | PUT    | backoffice_user_avatar_set    |
      | DELETE | backoffice_user_avatar_remove |

  Scenario: A malformed or absent id is refused as someone else's, before anything is looked up or the body read
    Given I am logged in as an editor
    And I add "Content-Type" header equal to "image/png"
    When I send a "PUT" request to "/backoffice/users/not-a-uuid/avatar" with the bytes of the image fixture "valid.png"
    Then the response status code should be 403
    And the JSON node "type" should be equal to "avatar-owner-only"
    And I send a "PUT" request to "/backoffice/users/2e6d865c-17b0-476a-85f2-037bf6d3b3dc/avatar" with the bytes of the image fixture "valid.png"
    And the response status code should be 403
    And I execute the SQL query "SELECT id FROM image"
    And there should have 0 records in SQL result
    # Each refusal is recorded against the editor, the malformed id like the absent one.
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'USER_AVATAR_WRITE_REFUSED' AND actor_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f' AND resource_id IS NULL"
    And there should have 2 records in SQL result

  @anonymous
  Scenario Outline: A caller with no session is refused on every verb and nothing is stored
    Given I add "Content-Type" header equal to "image/png"
    When I send a "<method>" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar" with the bytes of the image fixture "valid.png"
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"
    And I execute the SQL query "SELECT id FROM image"
    And there should have 0 records in SQL result

    Examples:
      | method |
      | PUT    |
      | DELETE |
      | GET    |

  Scenario Outline: A body that is not an acceptable image is a Problem Details refusal that stores nothing
    Given I am logged in as an editor
    And I add "Content-Type" header equal to "<contentType>"
    And I add "Content-Length" header equal to "<length>"
    When I send a "PUT" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar" with the bytes of the image fixture "<fixture>"
    Then the response status code should be <status>
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "<type>"
    And I execute the SQL query "SELECT id FROM image"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM identity_user WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f' AND avatar_image_id IS NULL"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE resource_type = 'UserAvatar'"
    And there should have 0 records in SQL result

    Examples:
      | contentType | length   | fixture       | status | type                   |
      | image/png   | 5        | valid.png     | 411    | image-length-required  |
      | image/png   | 99999999 | valid.png     | 413    | image-too-large        |
      | image/png   | 0        | empty.bin     | 422    | image-invalid          |
      | image/png   | 60       | truncated.png | 422    | image-invalid          |
      | image/png   | 12       | text.bin      | 415    | image-unsupported-type |

  Scenario: A body sent with no Content-Length at all is a 411 and stores nothing
    Given I am logged in as an editor
    And I add "Content-Type" header equal to "image/png"
    When I send a "PUT" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar" with the bytes of the image fixture "valid.png" and no Content-Length
    Then the response status code should be 411
    And the JSON node "type" should be equal to "image-length-required"
    And I execute the SQL query "SELECT id FROM image"
    And there should have 0 records in SQL result

  Scenario: The user and a holder of users.read may read an avatar, and nobody else
    Given there is a stored image with its canonical bytes
    And the user "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f" holds that image as its avatar
    And I am logged in as an administrator
    When I send a "GET" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar"
    Then the response status code should be 200
    And the header "Cache-Control" should contain "no-store"
    And I am logged in as an editor
    And I send a "GET" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar"
    And the response status code should be 200
    And I am logged in as a viewer
    And I send a "GET" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/avatar"
    And the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"

  Scenario: A user who holds no avatar, an absent user and a malformed id are each their own answer on the owner route
    Given I am logged in as an administrator
    When I send a "GET" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5e/avatar"
    Then the response status code should be 404
    And the JSON node "type" should be equal to "user-avatar-not-found"
    And I send a "GET" request to "/backoffice/users/2e6d865c-17b0-476a-85f2-037bf6d3b3dc/avatar"
    And the response status code should be 404
    And the JSON node "type" should be equal to "user-not-found"
    And I send a "GET" request to "/backoffice/users/not-a-uuid/avatar"
    And the response status code should be 400
    And the JSON node "type" should be equal to "invalid-uuid"

  Scenario: Erasing an identity queues the release of its avatar, whose bytes stop being retrievable once the queue drains, and anonymises its avatar rows
    # The witness of the audit axis: a row of the avatar type naming the subject, seeded beside the real image, must
    # not survive the erasure.
    Given there is a stored image with its canonical bytes
    And the user "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d" holds that image as its avatar
    And I execute the SQL query "INSERT INTO audit_log (id, level, action, actor_type, actor_id, correlation_id, resource_type, resource_id, metadata, actor_erased, resource_erased, occurred_on) VALUES ('0190f300-0000-7000-8000-00000000aa01', 'security', 'USER_AVATAR_SET', 'user', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d', '0190f300-0000-7000-8000-00000000aa11', 'UserAvatar', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d', '{}', false, false, '2026-03-02 12:00:00+00')" on connection "seed"
    And I am logged in as an administrator
    # The bytes are retrievable until the queue drains.
    And I send a "GET" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/avatar"
    And the response status code should be 200
    And I add "Content-Type" header equal to "application/json"
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 204
    And I execute the SQL query "SELECT id FROM audit_log WHERE resource_type = 'UserAvatar' AND resource_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE id = '0190f300-0000-7000-8000-00000000aa01' AND actor_id = resource_id AND resource_erased = TRUE AND actor_erased = TRUE"
    And there should have 1 records in SQL result
    # What the erasure reports is a request QUEUED, never a destruction done.
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'GDPR_ERASURE_EXECUTED' AND metadata->>'avatar_release_queued' = '1'"
    And there should have 1 records in SQL result
    And 1 outbox event was created on the queue "async"
    And I got the event number 1 on queue "async" from the outbox
    And The outbox event should be of type "Erpify\Shared\Images\Domain\Event\ImageDeletionRequested"
    And I consume 1 message from the "async" transport
    And the last run should succeed
    And the canonical bytes of that image should be gone from storage
    And I send a "GET" request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/avatar"
    And the response status code should be 404
