Feature: Erase an identity (GDPR right to erasure)
  As an administrator
  In order to honour a data-subject's right to erasure without a developer running a CLI
  I need a gated endpoint that de-identifies the subject and their audit trail as one atomic unit

  # ADMIN-only (users.erase), and the caller re-proves their own password in the body. One POST chains, in a single transaction: the identity hard-delete (the module's
  # PII — email and credential hash), the anonymisation of every audit row the subject authored, the hard-delete
  # of the subject's sessions, of the membership that admitted them and of every invitation addressed to them,
  # and the combined compliance self-audit — all attributed to the acting admin, never
  # the subject. Success is a 204. An admin may not erase themselves (409 self-erasure-forbidden) nor a peer who
  # still carries the role (409 administrator-erasure-requires-demotion) — which subsumes the ≥1-active-admin
  # invariant here, since the last active admin necessarily carries it.
  Background:
    Given I add "Content-Type" header equal to "application/json"
    And I add "Accept" header equal to "application/json"

  Scenario: An administrator erases a subject, its audit trail and its sessions in one atomic unit
    # A live session and a past audit row for the subject, seeded on a side connection the query counter ignores.
    Given I execute the SQL query "INSERT INTO iam_session (id, user_id, organization_id, device, ip, expires_at, status, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000ee11', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', 'Behat device', '203.0.113.9', '2027-01-01 00:00:00+00', 'ACTIVE', NOW(), NOW())" on connection "seed"
    And I execute the SQL query "INSERT INTO audit_log (id, level, action, actor_type, actor_id, correlation_id, resource_type, resource_id, metadata, actor_erased, resource_erased, occurred_on) VALUES ('0190f200-0000-7000-8000-00000000ee21', 'change', 'BANK_UPDATED', 'user', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c', '0190f200-0000-7000-8000-00000000ee31', 'Bank', '0190f200-0000-7000-8000-00000000ee41', '{}', false, false, '2026-03-01 12:00:00+00')" on connection "seed"
    # Three event-store rows, one per column that can hold the identifier, because a control that watches
    # only one reads green while the identifier is alive in the column beside it. Each row carries it in
    # exactly ONE place — the aggregate column, then `payload`, then `metadata` — so removing any single
    # clause from the statement, in its SET or in its WHERE, reddens an assertion below and no other row
    # covers for it. The `payload` occurrence is UPPERCASED and under a key nobody enumerates: both JSON
    # columns are jsonb TEXT, the one place Postgres does not case-fold for us.
    And I execute the SQL query "INSERT INTO event_store (event_id, aggregate_id, aggregate_type, aggregate_version, event_name, event_version, payload, metadata, tenant_id, occurred_on, recorded_on) VALUES ('0190f200-0000-7000-8000-00000000ea01', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c', 'Iam.Identity', 1, 'erpify.iam.identity.suspended', 1, '{}', '[]', NULL, '2026-03-01 12:00:00+00', NOW()), ('0190f200-0000-7000-8000-00000000ea02', '0190f200-0000-7000-8000-00000000ea11', 'Iam.Invitation', 1, 'erpify.iam.invitation.created', 1, jsonb_build_object('invitedUserId', '0190A1B2-C3D4-7E5F-8A9B-0C1D2E3F4A5C'), '[]', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', '2026-03-01 12:01:00+00', NOW()), ('0190f200-0000-7000-8000-00000000ea03', '0190f200-0000-7000-8000-00000000ea12', 'Iam.Invitation', 2, 'erpify.iam.invitation.accepted', 1, '{}', jsonb_build_object('actor', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c'), '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', '2026-03-01 12:02:00+00', NOW())" on connection "seed"
    # Seeded, not assumed: the test database is migrated but never provisioned, so an insert that matched
    # nothing would leave every assertion below passing over an empty table.
    And I execute the SQL query "SELECT event_id FROM event_store WHERE event_id IN ('0190f200-0000-7000-8000-00000000ea01', '0190f200-0000-7000-8000-00000000ea02', '0190f200-0000-7000-8000-00000000ea03')" on connection "seed"
    And there should have 3 records in SQL result
    And I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 204
    # Identity hard-deleted.
    And the "Erpify\Iam\Identity\Domain\Entity\User" entity found by "id=0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c" does not exist
    # Sessions dropped — no residual ip/device PII behind a subject that no longer exists.
    And I execute the SQL query "SELECT id FROM iam_session WHERE user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c'"
    And there should have 0 records in SQL result
    # The subject's audit row is anonymised in place (actor_erased) — never deleted.
    And I execute the SQL query "SELECT id FROM audit_log WHERE actor_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE id = '0190f200-0000-7000-8000-00000000ee21' AND actor_erased = TRUE"
    And there should have 1 records in SQL result
    # The two compliance rows survive, attributed to the acting admin (0190…a66), never the subject. Each is found
    # through the pseudonym it shares with the subject's anonymised row, which is this erasure and no other.
    And I execute the SQL query "SELECT c.id FROM audit_log c JOIN audit_log t ON c.resource_id = t.actor_id WHERE t.id = '0190f200-0000-7000-8000-00000000ee21' AND c.action = 'GDPR_SUBJECT_ERASED' AND c.actor_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66'"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT c.id FROM audit_log c JOIN audit_log t ON c.metadata->>'anonymized_actor_id' = t.actor_id::text WHERE t.id = '0190f200-0000-7000-8000-00000000ee21' AND c.action = 'GDPR_ERASURE_EXECUTED' AND c.actor_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66'"
    And there should have 1 records in SQL result
    # The subject's real id survives in NO metadata of any row. Matched over the whole column as text, not by
    # key name: a key holding the id under a different name is the same defect. Matching the column as text
    # also survives its two shapes: rows written before the writer coerced an empty map to `{}` are stored as
    # `[]`, an ARRAY, over which the jsonb key operators abort or skip silently.
    # ILIKE, not LIKE: `resource_id` is a `uuid` and Postgres normalises its case on both sides, but `metadata`
    # is jsonb TEXT and does not, while the route hands the client's exact spelling down uncanonicalised — so a
    # mixed-case request id (proven live further down this file) would hide the same leak from a LIKE.
    And I execute the SQL query "SELECT id FROM audit_log WHERE metadata::text ILIKE '%0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c%'"
    And there should have 0 records in SQL result
    # …and no OTHER person's id is in there either, which the assertion above cannot see: it names one subject,
    # so an id belonging to somebody still alive — the administrator who executed this erasure, say — would
    # pass it. This one declares nothing and reads real rows, so it covers every write path the suite exercises,
    # including the change-data-capture one whose content is a property of the entity model rather than of any
    # reviewed call site. The two are complementary: the erased subject is gone from `identity_user`, so only
    # the query above can catch them, and only this one can catch everybody else.
    And I execute the SQL query "SELECT a.id FROM audit_log a JOIN identity_user u ON a.metadata::text ILIKE '%' || u.id::text || '%'"
    And there should have 0 records in SQL result
    # …and the compliance row is still USABLE evidence: it names the subject as its resource, anonymised in
    # place to the pseudonym, so the record survives the identifier.
    # What the pseudonym buys is a LINK, not an attribution — `audit_log` does not answer WHICH person by
    # design (D4 bans the crosswalk), and the link itself is only as long-lived as the trail it points into.
    And I execute the SQL query "SELECT c.id FROM audit_log c JOIN audit_log t ON c.resource_id = t.actor_id WHERE t.id = '0190f200-0000-7000-8000-00000000ee21' AND c.action = 'GDPR_SUBJECT_ERASED' AND c.resource_type = 'User' AND c.resource_erased = TRUE AND c.resource_id <> '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c'"
    And there should have 1 records in SQL result
    # The evidence is LINKED to the trail it explains: the pseudonym on the compliance row is the same one the
    # subject's anonymised audit row carries. One person, one anonymous identity — which is what makes the
    # record worth keeping at all.
    And I execute the SQL query "SELECT c.id FROM audit_log c JOIN audit_log t ON t.actor_id = c.resource_id WHERE c.action = 'GDPR_SUBJECT_ERASED' AND t.id = '0190f200-0000-7000-8000-00000000ee21'"
    And there should have 1 records in SQL result
    # Neither axis of the business log keeps the subject's identifier. Two assertions, because one statement
    # covering both is exactly what a single-axis assertion would fail to notice.
    And I execute the SQL query "SELECT event_id FROM event_store WHERE aggregate_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT event_id FROM event_store WHERE payload::text ILIKE '%0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c%' OR metadata::text ILIKE '%0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c%'"
    And there should have 0 records in SQL result
    # …and the log survives as a log. The guarantee is not bought by deleting history: each row is still
    # there, under its own event name and stream version, and each still carries the JSON key the identifier
    # was rewritten inside — an implementation that emptied the column instead of rewriting it would satisfy
    # every assertion above while destroying the trace this table exists to keep.
    And I execute the SQL query "SELECT event_id FROM event_store WHERE (event_id = '0190f200-0000-7000-8000-00000000ea01' AND event_name = 'erpify.iam.identity.suspended' AND aggregate_version = 1) OR (event_id = '0190f200-0000-7000-8000-00000000ea02' AND event_name = 'erpify.iam.invitation.created' AND jsonb_exists(payload, 'invitedUserId')) OR (event_id = '0190f200-0000-7000-8000-00000000ea03' AND event_name = 'erpify.iam.invitation.accepted' AND jsonb_exists(metadata, 'actor'))"
    And there should have 3 records in SQL result
    # Budget canary (22 on "default"). In one transaction (+2 BEGIN/COMMIT), in acquisition order: the
    # unlocked administrator-role EXISTS probe, the invitation ordered row lock and its delete, the LOCKED
    # administrator-role reading, the identity find and
    # delete, the reset-token delete, the recovery-secret delete, the two-axis row lock, the actor-axis
    # anonymisation UPDATE, the
    # GDPR_SUBJECT_ERASED insert, the resource-axis anonymisation UPDATE, the event-store anonymisation UPDATE,
    # the ordered lock on the subject's active sessions, the session delete, the membership delete and the
    # GDPR_ERASURE_EXECUTED insert (= 19). The session lock precedes its delete so the delete meets the active
    # rows in the id order a concurrent "sign out my other devices" takes them in, never the scan's own. There are TWO administrator readings and their positions are the point: the unlocked one refuses
    # early and takes no write lock, and the locked one — which is the one that decides — cannot run before
    # the invitation lock without inverting the order the accept path is unable to reverse. Its round trip is
    # the price of the refusal holding at commit rather than only at the instant it was asked. The three table-touching deletes are listed in the order they run because that order is itself an
    # invariant — see ErasureLockOrderTest — so a reader re-deriving the chain from this list gets the lock
    # graph right rather than only the count. The row lock is the one that is pure cost: it rewrites nothing and exists only to fix the order
    # in which the two axis UPDATEs take their rows, so that two concurrent erasures of subjects who acted on
    # each other cannot take the same pair in opposite directions. Paying a round trip per erasure is the
    # price of that, and an erasure is rare enough that the trade is not close.
    # The event-store pass is ONE round trip whatever it matches, which is the cost argument for
    # erasing by value in a single statement rather than per event type — it is not evidence of coverage, since
    # a statement reaching one column or none costs the same +1. What proves the columns are reached are the
    # zero-row assertions above. The order of the middle three
    # is the design and not an accident: the compliance row is written BETWEEN the two UPDATEs, because the
    # actor pass mints the pseudonym the resource pass needs, and the resource pass has to find a row that
    # already exists. Each UPDATE is one round trip regardless of how many rows it matches, and the resource
    # one always matches at least that just-written row — which is how its identifier gets anonymised at all.
    # The remainder is the acting admin and its permissions resolved before the controller, plus the
    # SAVEPOINT/RELEASE pair DBAL emits because EraseIdentitySubject opens a nested transaction — those two
    # go through executeStatement() and are counted like any other round trip. The total is measured; this
    # decomposition is a reading aid, so check it against a real run before trusting any single term. The two reference deletes are one directed DELETE each, which is why they cost
    # exactly one round trip apiece and not one per row. A shift means an added round trip — re-measure,
    # don't just bump the number. The recovery-secret delete is the most recent term and was measured, not
    # assumed: it is one directed DELETE beside the reset-token one, it costs +1 whether it matches a row or
    # none, and it sits last among the identity module's own deletes because nothing else reaches both that
    # table and the reset tokens — its only fixed constraint is that it follows the identity row. The re-sweep
    # scheduling is the last term, measured at +1: one upsert into identity_erasure_resweep, written through the
    # connection so no flush adds a SAVEPOINT/RELEASE pair, whatever the subject held.
    # The Documents rewrite is +3, measured: one UPDATE over the subject's upload intents, one over their
    # documents and one over their custody rows, each a single statement however many rows it matches.
    # The second factor is +1: one `SELECT … FOR UPDATE` of the subject's `identity_totp_factor` row, which matches
    # nothing here, so neither its delete nor its key's tombstone runs; a subject holding a factor adds both.
    # The avatar is +1: the second resource type the trail erases (`UserAvatar`) is its own `UPDATE`, which matches
    # nothing here. Releasing a held avatar adds no statement, since the release is an outbox insert already counted
    # with the compliance entry's, and the identity row is read `FOR UPDATE` in the statement that read it before.
    # The caller's second step is +4: it runs in a unit of work of its own that commits before the act, so a
    # refused code's count stands however the act ends — START TRANSACTION, the actor's SELECT … FOR UPDATE, the
    # factor's SELECT … FOR UPDATE (no row here) and COMMIT, as measured through the DBAL debug middleware.
    # The alerts still owed to the other administrators are +1, measured in CI: one directed DQL DELETE of
    # `identity_owed_administrator_alert` by `user_id`, a single statement whether it matches a row or none.
    # The preferences row is +1 on the same terms: one DQL DELETE of `iam_user_preferences` by `user_id`.
    # Belonging is +3 here: +1 whether the subject is a member of the caller's organization; +1 before the lock on the
    # sessions, before their delete and before the membership's, the organizations that hold one, since each write runs
    # once per organization found; and -1 because nobody invited the subject, so one read of which organizations did
    # stands where the invitations' lock and delete were.
    # The address is +3: the subject's is read, held, and the invitation this organization has pending to it deleted.
    # The Documents references are +3: uploads, documents and custody rows are rewritten organization by
    # organization, in that order, and each of the three asks which organizations there are. The seed holds two
    # organizations, so each of the three rewrites is one statement more (+3).
    # The administrator role is the membership's, so the locked reading is two round trips: the identity's row is held and
    # then the memberships are read. And +3: whether the person is this organization's and nobody else's, asked before
    # anything that would say more about them, and again the second half once their row is held.
    # An administrator's erasure counts its own organization's rows apart, so each pass that reaches several of them runs
    # twice, over this one and then over the rest: +12, measured. +2 for the invitations (this organization's lock and
    # delete run whether or not it invited the subject), +3 for the Documents rewrites, +2 for the two resource types of
    # the trail, +2 for the sessions, and +1 for each of the owed alerts, the actor's rows and the events. The memberships
    # cost the same, one delete and one reading of which organizations are left.
    # +3: whether whoever asks still administers, which is the lock on the organization, who
    # administers it and which of them are in service.
    # +2: the act runs inside the transaction that bounds its time, so its own is a savepoint and its release.
    And 68 requests got executed for doctrine connection "default"

  Scenario: No row an erasure anonymises or writes keeps the id of a request
    # The subject holds an avatar, so the erase request also publishes the release of its image: an event that names
    # the image and not the person, which no erasure pass could find afterwards.
    Given there is a stored image with its canonical bytes
    And the user "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a63" holds that image as its avatar
    # An audit row the subject authored and a business event about them, both written by one request.
    And I execute the SQL query "INSERT INTO audit_log (id, level, action, actor_type, actor_id, correlation_id, resource_type, resource_id, metadata, actor_erased, resource_erased, occurred_on) VALUES ('0190f200-0000-7000-8000-00000000ec21', 'change', 'BANK_UPDATED', 'user', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a63', '0190f200-0000-7000-8000-00000000ec31', 'Bank', '0190f200-0000-7000-8000-00000000ec41', '{}', false, false, '2026-03-01 12:00:00+00')" on connection "seed"
    And I execute the SQL query "INSERT INTO event_store (event_id, aggregate_id, aggregate_type, aggregate_version, event_name, event_version, payload, metadata, tenant_id, occurred_on, recorded_on) VALUES ('0190f200-0000-7000-8000-00000000ec01', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a63', 'Iam.Identity', 1, 'erpify.iam.identity.suspended', 1, '{}', jsonb_build_object('correlation_id', '0190f200-0000-7000-8000-00000000ec31'), NULL, '2026-03-01 12:00:00+00', NOW())" on connection "seed"
    And I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a63/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 204
    # The id is also in the access log beside the request's path — the erase request's own path holds the subject's
    # id — so a pseudonym stored next to it could be read back to the person from two sinks no erasure rewrites.
    And I execute the SQL query "SELECT id FROM audit_log WHERE correlation_id IS NOT NULL AND (actor_erased OR resource_erased OR action IN ('GDPR_SUBJECT_ERASED', 'GDPR_ERASURE_EXECUTED'))"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE id = '0190f200-0000-7000-8000-00000000ec21' AND actor_erased AND correlation_id IS NULL"
    And there should have 1 records in SQL result
    # …nor does any other row of the erase request carry its id, on either log, the release of the avatar included.
    And I execute the SQL query "SELECT event_id FROM event_store WHERE event_name = 'erpify.shared.image.deletion_requested' AND metadata = '{}'"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE correlation_id = '<correlationId>' UNION ALL SELECT event_id FROM event_store WHERE metadata->>'correlation_id' = '<correlationId>'"
    And there should have 0 records in SQL result
    # …nor does the business event, which is still there without it.
    And I execute the SQL query "SELECT event_id FROM event_store WHERE event_id = '0190f200-0000-7000-8000-00000000ec01' AND NOT jsonb_exists(metadata, 'correlation_id')"
    And there should have 1 records in SQL result

  Scenario: Erasure anonymises the subject's document references and never erases the document
    # A document the subject uploaded in the `Erased` state (the one a purge keyed on state would skip), holding
    # an idempotency key hash, a custody row and two live upload intents of theirs: their uploader and actor
    # references are anonymised to the nil UUID, the hashes are nulled, and the document itself is never erased.
    Given I execute the SQL query "INSERT INTO identity_user (id, email, password_hash, status, failed_attempts, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000fb01', 'documents-subject@erpify.test', 'x', 'ACTIVE', 0, NOW(), NOW())" on connection "seed"
    And I execute the SQL query "INSERT INTO membership (id, user_id, organization_id, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000fb02', '0190f200-0000-7000-8000-00000000fb01', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', NOW(), NOW())" on connection "seed"
    And I execute the SQL query "INSERT INTO document_series (id, organization_id, created_at) VALUES ('0190f200-0000-7000-8000-00000000dc01', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', NOW()) ON CONFLICT DO NOTHING"
    And I execute the SQL query "INSERT INTO document (id, organization_id, scope_id, series_id, predecessor_id, uploader_id, state, digest, size_bytes, idempotency_key_hash, next_scan_at, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000dc01', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', '5b1f6a58-3f0e-4d5b-9c43-0f6d2a7e9b01', '0190f200-0000-7000-8000-00000000dc01', NULL, '0190f200-0000-7000-8000-00000000fb01', 'erased', repeat('a', 64), 10, repeat('b', 64), NOW(), NOW(), NOW())" on connection "seed"
    And I execute the SQL query "INSERT INTO document_custody (id, organization_id, document_id, seq, event, actor_id, created_at) VALUES ('0190f200-0000-7000-8000-00000000dc11', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', '0190f200-0000-7000-8000-00000000dc01', 1, 'received', '0190f200-0000-7000-8000-00000000fb01', NOW())" on connection "seed"
    And I execute the SQL query "INSERT INTO upload_intent (id, organization_id, actor_id, scope_id, state, declared_size, declared_sha256, key_hash, retention_reason, legal_basis, created_at, ttl_expires_at) VALUES ('0190f200-0000-7000-8000-00000000ab01', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', '0190f200-0000-7000-8000-00000000fb01', '5b1f6a58-3f0e-4d5b-9c43-0f6d2a7e9b02', 'declared', 10, repeat('c', 64), repeat('d', 64), 'technical-file', 'contract', NOW(), NOW() + INTERVAL '1 day')" on connection "seed"
    And I execute the SQL query "INSERT INTO upload_intent (id, organization_id, actor_id, scope_id, state, declared_size, declared_sha256, key_hash, retention_reason, legal_basis, created_at, ttl_expires_at, claimed_at, lease_expires_at, upload_deadline_at) VALUES ('0190f200-0000-7000-8000-00000000ab02', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', '0190f200-0000-7000-8000-00000000fb01', '5b1f6a58-3f0e-4d5b-9c43-0f6d2a7e9b03', 'streaming', 10, repeat('c', 64), repeat('e', 64), 'technical-file', 'contract', NOW(), NOW() + INTERVAL '1 day', NOW(), NOW() + INTERVAL '90 seconds', NOW() + INTERVAL '10 minutes')" on connection "seed"
    And I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190f200-0000-7000-8000-00000000fb01/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 204
    # No document table holds the subject, the hash is gone, and the document and its digest are still there.
    And I execute the SQL query "SELECT id FROM document WHERE uploader_id = '0190f200-0000-7000-8000-00000000fb01' OR idempotency_key_hash IS NOT NULL" on connection "seed"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM document_custody WHERE actor_id = '0190f200-0000-7000-8000-00000000fb01'" on connection "seed"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM document WHERE id = '0190f200-0000-7000-8000-00000000dc01' AND state = 'erased' AND uploader_id = '00000000-0000-0000-0000-000000000000'" on connection "seed"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM document_custody WHERE id = '0190f200-0000-7000-8000-00000000dc11' AND actor_id = '00000000-0000-0000-0000-000000000000'" on connection "seed"
    And there should have 1 records in SQL result
    # The subject's upload intents keep their rows, lose their actor and their key hash, and a live one is ended.
    And I execute the SQL query "SELECT id FROM upload_intent WHERE actor_id = '0190f200-0000-7000-8000-00000000fb01' OR (id IN ('0190f200-0000-7000-8000-00000000ab01', '0190f200-0000-7000-8000-00000000ab02') AND key_hash IS NOT NULL)" on connection "seed"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM upload_intent WHERE id IN ('0190f200-0000-7000-8000-00000000ab01', '0190f200-0000-7000-8000-00000000ab02') AND actor_id = '00000000-0000-0000-0000-000000000000' AND state = 'expired' AND key_hash IS NULL" on connection "seed"
    And there should have 2 records in SQL result

  Scenario: Erasure forgets the subject where the trail NAMES them, not only where they acted
    # The crosswalk row: the subject is both actor and resource, which is what a self-service role change
    # produces. Erasing only the actor axis would leave the real id beside the fresh pseudonym in one row,
    # and `resourceId` is an indexed, queryable filter — so the pseudonym would be re-linkable to the person.
    Given I execute the SQL query "INSERT INTO audit_log (id, level, action, actor_type, actor_id, correlation_id, resource_type, resource_id, metadata, actor_erased, resource_erased, occurred_on) VALUES ('0190f200-0000-7000-8000-00000000ef01', 'security', 'USER_ROLES_CHANGED', 'user', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f', '0190f200-0000-7000-8000-00000000ef11', 'User', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f', '{}', false, false, '2026-03-02 12:00:00+00')" on connection "seed"
    And I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 204
    # Neither column names the person any more.
    And I execute the SQL query "SELECT id FROM audit_log WHERE resource_type = 'User' AND resource_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f'"
    And there should have 0 records in SQL result
    # Both axes collapsed onto the SAME pseudonym — one person must not become two anonymous identities.
    And I execute the SQL query "SELECT id FROM audit_log WHERE id = '0190f200-0000-7000-8000-00000000ef01' AND actor_id = resource_id AND resource_erased = TRUE"
    And there should have 1 records in SQL result

  Scenario: Erasure redacts the request metadata of a row nobody was authenticated to write
    # A self-service path (a throttled recovery, a failed login) names the subject as its resource while no
    # token exists, so the captured ip is the requester's — and the row records no discriminant for whether
    # that requester was the subject or a stranger acting on them. The actor pass cannot reach it either:
    # it matches `actor_id`, which is NULL wherever nobody was authenticated.
    # Its own subject, because the scenarios above erase the fixture ones.
    Given I execute the SQL query "INSERT INTO identity_user (id, email, password_hash, status, failed_attempts, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000fb01', 'throttled@erpify.test', 'x', 'ACTIVE', 0, NOW(), NOW())" on connection "seed"
    And I execute the SQL query "INSERT INTO membership (id, user_id, organization_id, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000fb02', '0190f200-0000-7000-8000-00000000fb01', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', NOW(), NOW())" on connection "seed"
    And I execute the SQL query "INSERT INTO audit_log (id, level, action, actor_type, actor_id, correlation_id, resource_type, resource_id, metadata, ip, user_agent, actor_erased, resource_erased, occurred_on) VALUES ('0190f200-0000-7000-8000-00000000fb11', 'security', 'PASSWORD_RECOVERY_THROTTLED', 'anonymous', NULL, '0190f200-0000-7000-8000-00000000fb21', 'User', '0190f200-0000-7000-8000-00000000fb01', '{}', '198.51.100.23', 'ProbeAgent/1.0', false, false, '2026-03-03 12:00:00+00')" on connection "seed"
    # Seeded, not assumed. The negative below is satisfied by a row that was never inserted, and this repo
    # has shipped exactly that defect — so the positive claim is made here, before anything is erased.
    And I execute the SQL query "SELECT id FROM audit_log WHERE id = '0190f200-0000-7000-8000-00000000fb11' AND ip = '198.51.100.23' AND user_agent = 'ProbeAgent/1.0'" on connection "seed"
    And there should have 1 records in SQL result
    And I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190f200-0000-7000-8000-00000000fb01/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 204
    # The negative: the captured address is gone from the whole table, not merely from this row.
    And I execute the SQL query "SELECT id FROM audit_log WHERE ip = '198.51.100.23'"
    And there should have 0 records in SQL result
    # The positive, on that exact row id: gone because it was REWRITTEN, not because the row was deleted or
    # never existed. `actor_erased` stays false — this actor was never identified, so it was never erased,
    # and raising the flag would corrupt the one column that answers "was there a person here?".
    And I execute the SQL query "SELECT id FROM audit_log WHERE id = '0190f200-0000-7000-8000-00000000fb11' AND ip = '[REDACTED]' AND user_agent = '[REDACTED]' AND actor_erased = FALSE AND resource_erased = TRUE"
    And there should have 1 records in SQL result
    # …and the row still does not name the person on the axis that named them.
    And I execute the SQL query "SELECT id FROM audit_log WHERE resource_type = 'User' AND resource_id = '0190f200-0000-7000-8000-00000000fb01'"
    And there should have 0 records in SQL result
    # Both halves in ONE statement, which is the claim the two functional tests can only make separately: the
    # erasure writes its own GDPR_SUBJECT_ERASED naming this subject with the ADMIN as actor before the pass
    # runs, so that row is matched by the same UPDATE and must come out with its request metadata intact. The
    # CASE is in the SET and evaluates per row; a guard moved to the WHERE would take both rows or neither.
    And I execute the SQL query "SELECT c.id FROM audit_log c JOIN audit_log t ON t.resource_id = c.resource_id WHERE t.id = '0190f200-0000-7000-8000-00000000fb11' AND c.action = 'GDPR_SUBJECT_ERASED' AND c.actor_type = 'user' AND c.resource_erased = TRUE AND COALESCE(c.ip, '') <> '[REDACTED]' AND COALESCE(c.user_agent, '') <> '[REDACTED]'"
    And there should have 1 records in SQL result

  Scenario: Erasure reaches the references no foreign key would have cascaded
    # membership.user_id and iam_invitation.invited_user_id cross a bounded context, so they are referenced
    # by id. Nothing in the schema references identity_user, so deleting it cascades nowhere and each has to
    # be erased by the context that owns it. An accepted invitation is seeded beside a pending one: the first carries
    # the person's id and the second their address, so neither state buys an exemption.
    #
    # The subject is seeded here rather than taken from the fixtures because the scenarios above erase theirs.
    # Its identity carries no role, and that is load-bearing: a subject still holding ADMIN is refused with a
    # 409 administrator-erasure-requires-demotion (asserted further down this file), so a role seeded here
    # would exercise that refusal instead of the reference sweep this scenario exists for.
    Given I execute the SQL query "INSERT INTO identity_user (id, email, password_hash, status, failed_attempts, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000fa01', 'referenced-subject@erpify.test', 'x', 'ACTIVE', 0, NOW(), NOW())" on connection "seed"
    And I execute the SQL query "INSERT INTO membership (id, user_id, organization_id, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000fa11', '0190f200-0000-7000-8000-00000000fa01', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', NOW(), NOW())" on connection "seed"
    And I execute the SQL query "INSERT INTO iam_invitation (id, organization_id, invited_user_id, token_hash, expires_at, status, address, roles, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000fa21', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', '0190f200-0000-7000-8000-00000000fa41', '70f0759d523f100bb31c67201828646721d77adfb44ce75ab59d9c6c5bf99b29', '2099-01-01 00:00:00', 'SENT', 'referenced-subject@erpify.test', '[]', NOW(), NOW())" on connection "seed"
    And I execute the SQL query "INSERT INTO iam_invitation (id, organization_id, invited_user_id, token_hash, expires_at, status, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000fa31', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', '0190f200-0000-7000-8000-00000000fa01', '70f0759d523f100bb31c67201828646721d77adfb44ce75ab59d9c6c5bf99b29', '2099-01-01 00:00:00', 'ACCEPTED', NOW(), NOW())" on connection "seed"
    And I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190f200-0000-7000-8000-00000000fa01/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 204
    # Neither reference outlives the identity it pointed at.
    And I execute the SQL query "SELECT id FROM membership WHERE user_id = '0190f200-0000-7000-8000-00000000fa01'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE invited_user_id = '0190f200-0000-7000-8000-00000000fa01' OR address = 'referenced-subject@erpify.test'"
    And there should have 0 records in SQL result
    # Scoped to the subject: the acting administrator's own membership is untouched.
    And I execute the SQL query "SELECT id FROM membership WHERE user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66'"
    And there should have 1 records in SQL result

  @anonymous
  Scenario: An unauthenticated erase is a 401, not a 403
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"

  Scenario: A viewer is refused the erase with 403 — users opts out of tier auto-grant
    Given I am logged in as a viewer
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"

  Scenario: The default audit-reader session is refused the erase with 403 — erase is ADMIN-only
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 403
    And the JSON node "type" should be equal to "forbidden"

  Scenario: An administrator cannot erase their own identity — 409 self-erasure-forbidden
    Given I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 409
    And the header "Content-Type" should be equal to "application/problem+json"
    And the JSON node "type" should be equal to "self-erasure-forbidden"
    And there should have 1 "Erpify\Iam\Identity\Domain\Entity\User" entities found by "id=0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66"
    # The refusal is recorded, once, on the actor axis alone: the target is the actor by definition, so the row
    # names no resource, and its metadata is the problem type and the route — never the request body.
    And I execute the SQL query "SELECT action, level, actor_type, actor_id, resource_type, resource_id, metadata FROM audit_log WHERE correlation_id = '<correlationId>'"
    And the SQL result as JSON should be:
    """
    [
      {
        "action": "SELF_TARGETED_ACT_REFUSED",
        "level": "security",
        "actor_type": "user",
        "actor_id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66",
        "resource_type": null,
        "resource_id": null,
        "metadata": "{\"route\": \"backoffice_user_erase\", \"refusal\": \"self-erasure-forbidden\"}"
      }
    ]
    """

  Scenario: Self-erasure is refused even when the admin spells their own id in a different case
    Given I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190A1B2-C3D4-7E5F-8A9B-0C1D2E3F4A66/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 409
    And the JSON node "type" should be equal to "self-erasure-forbidden"
    And there should have 1 "Erpify\Iam\Identity\Domain\Entity\User" entities found by "id=0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66"
    # The actor comes from the session, so the row names it in its canonical lower case.
    And I execute the SQL query "SELECT action, level, actor_type, actor_id, resource_type, resource_id, metadata FROM audit_log WHERE correlation_id = '<correlationId>'"
    And the SQL result as JSON should be:
    """
    [
      {
        "action": "SELF_TARGETED_ACT_REFUSED",
        "level": "security",
        "actor_type": "user",
        "actor_id": "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66",
        "resource_type": null,
        "resource_id": null,
        "metadata": "{\"route\": \"backoffice_user_erase\", \"refusal\": \"self-erasure-forbidden\"}"
      }
    ]
    """

  Scenario Outline: A malformed id returns a 400 invalid-uuid Problem Details body
    Given I am logged in as an administrator
    When I send a POST request to "/backoffice/users/<id>/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 400
    And the JSON node "type" should be equal to "invalid-uuid"
    And the JSON node "status" should be equal to the number 400

    Examples:
      | id         |
      | not-a-uuid |
      | 123        |

  Scenario: An administrator cannot erase a peer administrator — 409 administrator-erasure-requires-demotion
    # Promote Trent on the side connection rather than seeding a second ADMIN fixture: the ≥1-active-admin
    # scenarios elsewhere assert the seeded admin is the last one, and a second fixture would silently defeat
    # them. Erasure is irreversible and pseudonymises the subject's whole attribution, so it refuses anyone
    # still carrying the role — the demotion has to be recorded first, as its own audited act.
    # `json_build_array` rather than a `["ADMIN"]` literal: the step matcher truncates on double quotes.
    Given I execute the SQL query "UPDATE membership SET roles = json_build_array('ADMIN') WHERE user_id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d'" on connection "seed"
    And I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 409
    And the header "Content-Type" should be equal to "application/problem+json"
    And the JSON node "type" should be equal to "administrator-erasure-requires-demotion"
    And there should have 1 "Erpify\Iam\Identity\Domain\Entity\User" entities found by "id=0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d"

  Scenario: Erasing a well-formed but unknown id is a 404 user-not-found
    Given I am logged in as an administrator
    When I send a POST request to "/backoffice/users/2e6d865c-17b0-476a-85f2-037bf6d3b3dc/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 404
    And the JSON node "type" should be equal to "user-not-found"

  # These scenarios target 0190…a5d, a member no earlier scenario erases: fixtures are restored per feature, so
  # the subject of the first scenario is gone by now.
  # The proof comes first, so the answers below never depend on whether the target exists or is well-formed: a
  # caller who has not proved the password learns nothing about the id they named.
  Scenario: A wrong current password is refused before anything is erased
    # Evidence carries no correlation id to scope it by, so what the scenarios above left is removed first.
    Given I execute the SQL query "DELETE FROM audit_log WHERE action IN ('GDPR_SUBJECT_ERASED', 'GDPR_ERASURE_EXECUTED')" on connection "seed"
    And I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/erase" with body:
    """
    {
      "currentPassword": "not-the-admin-password"
    }
    """
    Then the response status code should be 403
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "invalid-current-password"
    And there should have 1 "Erpify\Iam\Identity\Domain\Entity\User" entities found by "id=0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d"
    And I execute the SQL query "SELECT id FROM audit_log WHERE action IN ('GDPR_SUBJECT_ERASED', 'GDPR_ERASURE_EXECUTED')"
    And there should have 0 records in SQL result

  Scenario: An erase that carries no current password is a 422, never an erasure
    Given I am logged in as an administrator
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/erase" with body:
    """
    {}
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And the JSON node "violations[0].field" should be equal to "currentPassword"
    And there should have 1 "Erpify\Iam\Identity\Domain\Entity\User" entities found by "id=0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d"

  Scenario: An id that names nobody is answered as a wrong password, never as a 404
    Given I am logged in as an administrator
    When I send a POST request to "/backoffice/users/2e6d865c-17b0-476a-85f2-037bf6d3b3dc/erase" with body:
    """
    {
      "currentPassword": "not-the-admin-password"
    }
    """
    Then the response status code should be 403
    And the JSON node "type" should be equal to "invalid-current-password"

  Scenario: A malformed id is answered as a wrong password, never as an invalid id
    Given I am logged in as an administrator
    When I send a POST request to "/backoffice/users/not-a-uuid/erase" with body:
    """
    {
      "currentPassword": "not-the-admin-password"
    }
    """
    Then the response status code should be 403
    And the JSON node "type" should be equal to "invalid-current-password"

  # The budget is primed in the SAME scenario as the request that observes it: the test cache pool is the array
  # adapter, reset on every kernel.terminate, so "five succeed and the sixth is refused" cannot be expressed as
  # six sequential HTTP steps. Last in the file because the drained bucket belongs to the administrator.
  Scenario: A drained proof budget refuses even the correct password and erases nobody
    Given I am logged in as an administrator
    And the password-change budget is exhausted for identity "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66"
    When I send a POST request to "/backoffice/users/0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d/erase" with body:
    """
    {
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 429
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "rate-limited"
    And there should have 1 "Erpify\Iam\Identity\Domain\Entity\User" entities found by "id=0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d"
