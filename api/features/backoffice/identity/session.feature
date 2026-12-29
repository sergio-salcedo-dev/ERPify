Feature: Server-side session registry and admission gate
  As the session subsystem
  In order that "authenticated" means "has a live, revocable session"
  I need login to mint a registry session, the gate to force re-login once it is revoked or expired, and the
  owner to read and revoke their own sessions

  Background:
    Given I add "Accept" header equal to "application/json"

  Scenario: The signed-in user reads their own identity and real roles
    When I send a "GET" request to "/me"
    Then the response status code should be 200
    And the JSON node "data.id" should be equal to "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b"
    And the JSON node "data.email" should be equal to "alice@erpify.test"
    And the JSON node "data.roles" should have 2 elements
    And the JSON node "data.roles[0]" should be equal to "AUDIT_READER"
    And the JSON node "data.roles[1]" should be equal to "MANAGER"
    And the JSON node "data.secondFactorEnabled" should be false

  # Permissions are derived from the roles on every read, never stored: MANAGER earns the bank, bankAccount and
  # document tier verbs, AUDIT_READER adds the audit grant, and bankAccount.changeStatus and document.version arrive
  # through an explicit grant each rather than a tier verb. Neither role reaches the identity plane, so the set holds no
  # `users.*` — pinned exhaustively, since the count alone would not catch one capability swapped for another.
  # Nor does it hold `document.rescan`, `document.erase`, `document.download` or `document.custody`: none is a tier verb, so only the
  # ADMIN wildcard reaches them. `organization.read` is a tier verb MANAGER holds: it opens the organization's
  # PROFILE only, and the member list — a person's email, roles and status — asks `users.read`, which is absent here.
  Scenario: The signed-in user reads the permissions their roles grant
    When I send a "GET" request to "/me"
    Then the response status code should be 200
    And the JSON node "data.permissions" should have 11 elements
    And the JSON nodes should be equal to:
      | data.permissions[0]  | auditTrail.read          |
      | data.permissions[1]  | bank.read                |
      | data.permissions[2]  | bank.write               |
      | data.permissions[3]  | bank.delete              |
      | data.permissions[4]  | bankAccount.read         |
      | data.permissions[5]  | bankAccount.write        |
      | data.permissions[6]  | bankAccount.delete       |
      | data.permissions[7]  | bankAccount.changeStatus |
      | data.permissions[8]  | document.write           |
      | data.permissions[9]  | document.version         |
      | data.permissions[10] | organization.read        |
    # Every index is named above and there is no twelfth: `users.read` is not in the set under any position.
    And the JSON node "data.permissions[11]" should not exist

  # Deriving the set is a catalog walk over an in-memory policy: it must cost nothing at the database. Of the two
  # statements, one is the admission gate's own read of the session; the other is the unlocked read of whether the
  # caller holds an enabled second factor, which the client needs to know whether a re-proof asks for a code. A
  # third would be a lookup the permission derivation added.
  Scenario: Deriving the permission set adds no query
    When I send a "GET" request to "/me"
    Then the response status code should be 200
    And 2 requests got executed only for doctrine connection "default"

  # The query count is the pin for the OTHER half of the admitted-session publication: the gate already loaded
  # this row at `kernel.request`, so the controller reads it off the Request attribute instead of running the
  # identical lookup a second time. Nothing else in the suite can see that — the responses are byte-identical
  # with and without it, so only the cost distinguishes them, and without this assertion both controllers could
  # be reverted to their own lookup with every test green.
  Scenario: My sessions lists the current device, distinguished, without re-reading the admitted session
    When I send a "GET" request to "/sessions"
    Then the response status code should be 200
    And 2 requests got executed only for doctrine connection "default"
    And the JSON node "data" should have 1 elements
    And the JSON node "data[0].current" should be true
    And the JSON node "data[0].device" should be equal to "Behat test client"

  # Caducity is decided per query rather than by a persisted transition, so nothing ever writes an expired
  # session out of `ACTIVE` — the row stays there and only the read predicate keeps it out of the listing. That
  # makes listing a dead session as live an INFORMATION defect the gate cannot catch: it refuses the request
  # carrying that session, while "my sessions" would still show it as a place the account is signed in. The
  # seeded SELECT is what stops the scenario passing vacuously, since an INSERT that matched nothing would
  # leave the count at 1 for the wrong reason.
  Scenario: A session past its expiry is absent from my sessions though its row still reads ACTIVE
    Given I execute the SQL query "INSERT INTO iam_session (id, user_id, organization_id, status, expires_at, device, created_at, updated_at) VALUES ('0190d1e2-f3a4-7b5c-8d6e-1f2a3b4c5dfe', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', 'ACTIVE', NOW() - INTERVAL '1 hour', 'A lapsed device', NOW(), NOW())"
    And I execute the SQL query "SELECT id FROM iam_session WHERE id = '0190d1e2-f3a4-7b5c-8d6e-1f2a3b4c5dfe' AND status = 'ACTIVE' AND expires_at < NOW()"
    And there should have 1 records in SQL result
    When I send a "GET" request to "/sessions"
    Then the response status code should be 200
    And the JSON node "data" should have 1 elements
    And the JSON node "data[0].current" should be true
    And the JSON node "data[0].device" should be equal to "Behat test client"

  Scenario: Signing out other devices revokes them but never the current session
    Given I execute the SQL query "INSERT INTO iam_session (id, user_id, organization_id, status, expires_at, device, created_at, updated_at) VALUES ('0190d1e2-f3a4-7b5c-8d6e-1f2a3b4c5dff', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', 'ACTIVE', NOW() + INTERVAL '1 day', 'A second device', NOW(), NOW())"
    And I send a "GET" request to "/sessions"
    And the JSON node "data" should have 2 elements
    When I send a "POST" request to "/sessions/revoke-others"
    Then the response status code should be 204
    And I send a "GET" request to "/sessions"
    And the response status code should be 200
    And the JSON node "data" should have 1 elements
    And the JSON node "data[0].current" should be true

  # The budget for the OTHER consumer of the admitted session. It gets a scenario of its own because the
  # count resets per SCENARIO and not per request: folded into the sign-out scenario above it would still
  # move on a stray query, but it could not say WHICH of that scenario's three requests moved it.
  #
  # Read what it pins narrowly. Four of the twelve are the revocation — the ordered locked read of the user's
  # active sessions, which is what refuses a session evicted while its request waited, and the bulk UPDATE,
  # each run for every organization the user holds a session of and so preceded by the read of which those are;
  # the rest is the transaction envelope and the event-store write plus projection catch-up that publishing through the
  # outbox costs. No audit row is among them, because the policy audits GETs and lets writes fall through.
  # So the assertion is not a statement about what a sign-out should cost: it is the absence of ONE more
  # query, the one a controller resolving the admitted session for itself would add.
  #
  # It will therefore also move for reasons that have nothing to do with that. A second projector adds its
  # own catch-up, and routing OtherSessionsRevoked to `async` removes it — both are anticipated paths, not
  # regressions. If this reds on a change that touched neither controller, re-derive the number rather than
  # reading the scenario name as a diagnosis.
  #
  # A second device is seeded because the bulk fact is published only over a revocation that flipped a row:
  # with the current session the only one, the event-store write and its catch-up would drop out of the count
  # and the budget would stop covering the path a real sign-out takes.
  Scenario: Signing out other devices reads the admitted session without re-running its lookup
    Given I execute the SQL query "INSERT INTO iam_session (id, user_id, organization_id, status, expires_at, device, created_at, updated_at) VALUES ('0190d1e2-f3a4-7b5c-8d6e-1f2a3b4c5dfd', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50', 'ACTIVE', NOW() + INTERVAL '1 day', 'A second device', NOW(), NOW())"
    And I reset the stats for all doctrine connections
    When I send a "POST" request to "/sessions/revoke-others"
    Then the response status code should be 204
    And 12 requests got executed only for doctrine connection "default"

  Scenario: Signing out this device revokes its session so the cookie is inert
    When I send a "POST" request to "/sessions/revoke-current"
    Then the response status code should be 204
    And I send a "GET" request to "/me"
    And the response status code should be 401

  # The refusal drops the native session, and dropping it regenerates the session id, so this 401 carries a
  # `Set-Cookie` where the admitted request carries none. That header is asserted here because it is the
  # observable half of the refusal and nothing else in the suite watches it: this feature asserts no
  # `Set-Cookie` at all, while `bank/access_control.feature` pins the ABSENCE of one on its own denial, so an
  # analogy drawn from there would write the opposite assertion and be wrong. The flags come with it — a
  # regenerated session cookie that lost `httponly` or `samesite` would be a worse defect than the duplicate
  # query the invalidation exists to save. Beside it goes the realtime hub's cookie, which the hub would otherwise go
  # on accepting without asking this application.
  Scenario: A revoked session is inert on its next request, and the refusal re-mints the cookie
    # Earlier scenarios in this feature revoke the shared registry session; reload so this one starts ACTIVE.
    Given I reload the fixtures
    And I send a "GET" request to "/me"
    And the response status code should be 200
    When I execute the SQL query "UPDATE iam_session SET status = 'REVOKED' WHERE id = '0190d1e2-f3a4-7b5c-8d6e-1f2a3b4c5d01'"
    And I send a "GET" request to "/me"
    Then the response status code should be 401
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "session-expired"
    And the header "Set-Cookie" should match "/^(?!mercure)\w+=\S+;.* httponly; samesite=lax$/mi"
    And the header "Set-Cookie" should match "/^mercureAuthorization=deleted;/m"

  # The refusal drops the session but does NOT de-authenticate: the token survives in storage and
  # `ContextListener` re-serialises it into the regenerated session on the way out, so the caller stays
  # full-fledged and is refused by the gate again rather than falling through to `access_control`.
  #
  # TWO requests, and the count is the whole assertion. The first is the refusal itself, and on it the
  # correlation is still present — every gate that has ever existed here answers it 401, so a scenario ending
  # there pins a property the base already had and no change to `refuse()` can move. Only the SECOND request,
  # carrying the cookie the refusal regenerated, can tell the two readings apart, and `/health` is the route
  # where they differ: it is `PUBLIC_ACCESS`, so a genuinely anonymous caller is served 200 with no query at
  # all, while a caller who merely lost their session row is still full-fledged and refused. Clear the token
  # in `refuse()` and this scenario reds on the second request; that is what makes it a falsifier rather than
  # a restatement.
  Scenario: A refusal does not de-authenticate, so the next request is refused again even on a public route
    Given I reload the fixtures
    And I execute the SQL query "UPDATE iam_session SET status = 'REVOKED' WHERE id = '0190d1e2-f3a4-7b5c-8d6e-1f2a3b4c5d01'"
    And I send a "GET" request to "/me"
    And the response status code should be 401
    And the JSON node "type" should be equal to "session-expired"
    When I send a "GET" request to "/health"
    Then the response status code should be 401
    And the JSON node "type" should be equal to "session-expired"

  Scenario: A time-expired session is inert on its next request
    # Reload first so the session is genuinely ACTIVE before we age it out, isolating the time-expiry path.
    Given I reload the fixtures
    When I execute the SQL query "UPDATE iam_session SET expires_at = NOW() - INTERVAL '1 hour' WHERE id = '0190d1e2-f3a4-7b5c-8d6e-1f2a3b4c5d01'"
    And I send a "GET" request to "/me"
    Then the response status code should be 401
    And the JSON node "type" should be equal to "session-expired"

  # The failed-attempt lockout is weighed on the login path alone (LockedIdentityLoginRefusalListener); the gate reads
  # session status and expiry and nothing else. So a caller already inside keeps their session for its full TTL
  # while the same identity is barred from signing in again. This is pinned because it is the property that
  # bounds the lockout's blast radius: were the gate ever taught to read the lock, whoever can trip it from
  # outside would eject live sessions instead of merely barring new logins, and the seeded SELECT below is what
  # keeps the scenario from passing vacuously if the lock were never actually set.
  Scenario: A lockout bars the door without ejecting a session already inside
    Given I reload the fixtures
    And I send a "GET" request to "/me"
    And the response status code should be 200
    When I execute the SQL query "UPDATE identity_user SET failed_attempts = 10, locked_until = '2099-01-01 00:00:00' WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'"
    And I execute the SQL query "SELECT id FROM identity_user WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b' AND locked_until > NOW()"
    And there should have 1 records in SQL result
    And I send a "GET" request to "/me"
    Then the response status code should be 200
    And the JSON node "data.email" should be equal to "alice@erpify.test"

  # Corrupt persisted identity data is unreachable through the type-safe writer, so it arrives by an
  # out-of-band write or — the realistic one — by an enum that evolves incompatibly with stored rows. Both
  # re-hydration sites are read on EVERY authenticated request, so what they do is a property of the whole
  # authenticated surface rather than of one endpoint. The seeded SELECT is what keeps each scenario from
  # passing vacuously if the corrupting UPDATE ever stopped matching.
  Scenario: An unreadable credential denies the identity instead of raising a 500
    Given I reload the fixtures
    And I send a "GET" request to "/me"
    And the response status code should be 200
    When I execute the SQL query "UPDATE identity_user SET password_hash = '' WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'"
    And I execute the SQL query "SELECT id FROM identity_user WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b' AND password_hash = ''"
    And there should have 1 records in SQL result
    And I send a "GET" request to "/me"
    Then the response status code should be 401
    # A scenario that leaves the credential corrupt poisons the next one, and no opening step can undo it: the
    # session of the following scenario is minted from the database before any of its steps run, so it would
    # carry the corrupt copy into a request its own reload has already repaired. Restoring here is what keeps
    # each credential scenario independent of the order they happen to sit in.
    And I reload the fixtures

  # The credential is re-hydrated at TWO sites and the provider owns only one of them. The firewall reads the
  # copy serialised into the session as well — it compares that copy against the reloaded identity to decide
  # whether the token still stands — and the comparison passes through no provider, so a stored hash the value
  # object refuses escapes from inside the firewall, where it carries no marker and lands as a 500 on every
  # request the cookie is sent with. An unreadable credential cannot be compared, so the session carrying one
  # is equal to nothing and the caller is sent back to the door: the same fail-closed the provider applies.
  #
  # The order of the seeding is the whole scenario. Corrupting BEFORE the session is minted and repairing
  # AFTER is what puts an unreadable copy against a readable row — and the second SELECT is what stops the
  # scenario passing for the wrong reason, since against a still-corrupt row the provider would answer 401 on
  # its own and the assertion below would hold with the session copy never once consulted. That SELECT runs on
  # a named connection because reloading the fixtures re-creates the database from its template, which leaves
  # the connection the earlier queries opened pointing at a database that no longer exists.
  Scenario: A session whose serialised credential is unreadable is refused instead of raising a 500
    Given I reload the fixtures
    And I execute the SQL query "UPDATE identity_user SET password_hash = '' WHERE email = 'victor@erpify.test'"
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'victor@erpify.test' AND password_hash = ''"
    And there should have 1 records in SQL result
    And I am logged in as a viewer
    And I reload the fixtures
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'victor@erpify.test' AND password_hash <> ''" on connection "after-reload"
    And there should have 1 records in SQL result
    When I send a "GET" request to "/me"
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"

  # Both credential-replacement flows swallow a failed session revoke, and the grounds they state for it is that
  # a credential change de-authenticates the old sessions natively. This is that claim made falsifiable: the
  # firewall compares the credential the session carries against the one it just reloaded, and refuses when they
  # part. Without it, a revoke that failed would leave the previous credential's cookie working — which is the
  # containment those flows exist to perform, swallowed on a guarantee nothing was checking.
  #
  # The UPDATE is deliberately out-of-band so the registry is never told: a revoked row would let the admission
  # gate answer `session-expired` and the scenario would prove nothing about the firewall. The seeded SELECT on
  # the still-ACTIVE registry row is what holds that line.
  Scenario: A credential replaced underneath a live session de-authenticates it natively
    Given I reload the fixtures
    And I send a "GET" request to "/me"
    And the response status code should be 200
    When I execute the SQL query "UPDATE identity_user SET password_hash = 'a-different-hash' WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'"
    And I execute the SQL query "SELECT id FROM identity_user WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b' AND password_hash = 'a-different-hash'"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM iam_session WHERE id = '0190d1e2-f3a4-7b5c-8d6e-1f2a3b4c5d01' AND status = 'ACTIVE'"
    And there should have 1 records in SQL result
    And I send a "GET" request to "/me"
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"
    # See the restore above: the replaced credential must not reach the next scenario's session.
    And I reload the fixtures

  # The asymmetry with the credential above is the whole decision, and it is not a preference: the permission
  # model is grant-only, so an unrecognised role can concede nothing and dropping it can only narrow. Failing
  # the identity instead would convert a value that grants nothing into a total loss of authentication — and,
  # for an installation whose administrator carried the retired role, into a lockout with no administrative
  # unlock to undo it.
  #
  # The corrupting UPDATE keeps the identity's known roles and only ADDS the unknown one. That is load-bearing,
  # not incidental: the firewall ejects a session whose refreshed role set differs from the one its token
  # carries (the scenario below pins that), so replacing the set would refuse the request before the filter
  # under test ever ran, and this scenario would report the ejection as if it were the filter. The permission
  # count is what proves the discarded value conceded nothing — it is the same set the uncorrupted identity holds.
  Scenario: A role the enum no longer knows is discarded without taking the others with it
    Given I reload the fixtures
    When I execute the SQL query "UPDATE identity_user SET roles = to_json(ARRAY['AUDIT_READER','MANAGER','GHOST_ROLE']) WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'"
    And I execute the SQL query "SELECT id FROM identity_user WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b' AND roles::text LIKE '%GHOST_ROLE%'"
    And there should have 1 records in SQL result
    And I send a "GET" request to "/me"
    Then the response status code should be 200
    And the JSON node "data.roles" should have 2 elements
    And the JSON node "data.roles[0]" should be equal to "AUDIT_READER"
    And the JSON node "data.roles[1]" should be equal to "MANAGER"
    And the JSON node "data.permissions" should have 11 elements
    # See the credential scenarios above: the next scenario's session is minted from the database before any
    # of its steps run, so a corrupt row left here rides into a request its own reload has already repaired.
    And I reload the fixtures

  # A role change ejects that identity's live sessions: the firewall reloads the user on every request and drops
  # the token when the refreshed role set no longer matches the one the token carries. That is the property that
  # makes a revocation bite immediately instead of at the session's TTL, and it is why the scenario above must
  # not replace the role set. The refusal is `unauthenticated` and NOT the registry gate's `session-expired`,
  # and the seeded SELECT on the still-ACTIVE registry row is what proves the distinction: the row the gate
  # reads is untouched, so what refused is the firewall's own refresh.
  Scenario: Changing the roles of a signed-in identity ejects its live session
    Given I reload the fixtures
    And I send a "GET" request to "/me"
    And the response status code should be 200
    When I execute the SQL query "UPDATE identity_user SET roles = to_json(ARRAY['ADMIN']) WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'"
    And I execute the SQL query "SELECT id FROM identity_user WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b' AND roles::text LIKE '%ADMIN%' AND roles::text NOT LIKE '%MANAGER%'"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM iam_session WHERE id = '0190d1e2-f3a4-7b5c-8d6e-1f2a3b4c5d01' AND status = 'ACTIVE'"
    And there should have 1 records in SQL result
    And I send a "GET" request to "/me"
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"
    # See the credential scenarios above: the next scenario's session is minted from the database before any
    # of its steps run, so the rewritten role set would eject it before its own reload repaired the row.
    And I reload the fixtures

  # A suspension ejects that identity's live sessions through the same refresh, which is what lets the use case's
  # post-commit revoke stay best-effort: a status change touches neither credential nor roles, so without the
  # status in the comparison a revoke that failed after the commit would leave the suspended identity signed in
  # until its session's TTL. Out-of-band for the reason the scenarios above are — the registry row stays ACTIVE,
  # so the refusal is the firewall's and not the gate's `session-expired`.
  Scenario: Suspending a signed-in identity ejects its live session even when no revoke ran
    Given I reload the fixtures
    And I send a "GET" request to "/me"
    And the response status code should be 200
    When I execute the SQL query "UPDATE identity_user SET status = 'SUSPENDED' WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'"
    And I execute the SQL query "SELECT id FROM iam_session WHERE id = '0190d1e2-f3a4-7b5c-8d6e-1f2a3b4c5d01' AND status = 'ACTIVE'"
    And there should have 1 records in SQL result
    And I send a "GET" request to "/me"
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"
    # The suspended identity is the one every later scenario signs in as.
    And I reload the fixtures

  @anonymous
  Scenario: An identity whose stored roles hold a retired value can still sign in
    # The ejection above is survivable only if the door still opens afterwards, and that is the whole
    # anti-lockout argument: were the retired value to refuse the identity, the enum change that retired it
    # would bar whoever carried it, with no administrative unlock — the administrator being the likeliest
    # holder of an ADMIN row. Login re-reads the same filtered accessor the session does, so the survivors
    # come back and the retired value is simply absent.
    Given I reload the fixtures
    And I add "Content-Type" header equal to "application/json"
    And I add "Origin" header equal to "http://localhost"
    And I execute the SQL query "UPDATE identity_user SET roles = to_json(ARRAY['ADMIN','GHOST_ROLE']) WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'"
    And I execute the SQL query "SELECT id FROM identity_user WHERE id = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b' AND roles::text LIKE '%GHOST_ROLE%'"
    And there should have 1 records in SQL result
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "alice@erpify.test",
      "password": "alice-password"
    }
    """
    Then the response status code should be 204
    And I send a "GET" request to "/me"
    And the response status code should be 200
    And the JSON node "data.roles" should have 1 elements
    And the JSON node "data.roles[0]" should be equal to "ADMIN"
    And I reload the fixtures

  @anonymous
  Scenario: A successful login mints a live registry session the gate then admits
    # An earlier scenario seals the lockout on this identity to prove the gate ignores it; reload so the login
    # door under test is genuinely open, or this would read a 403 wall as a broken handshake.
    Given I reload the fixtures
    And I add "Content-Type" header equal to "application/json"
    And I add "Origin" header equal to "http://localhost"
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "alice@erpify.test",
      "password": "alice-password"
    }
    """
    Then the response status code should be 204
    # The minted session carries the request through the gate: without a live registry row the next request
    # would 401, so reaching /me proves login established a real, gate-admissible session.
    And I send a "GET" request to "/me"
    And the response status code should be 200
    And the JSON node "data.email" should be equal to "alice@erpify.test"

  # The provider's fail-closed needs a scenario the session comparison cannot answer for it. Every other
  # corrupt-credential path in this file reaches `SecurityUser::isEqualTo` first, which refuses too — so with
  # the provider's guard deleted they all stay green, and the guard would be free to be removed. Login is the
  # one path that never reaches the comparison: there is no session copy yet, so the only thing standing
  # between a stored hash the value object refuses and a marker-less 500 is `UserProvider` itself.
  @anonymous
  Scenario: An unreadable credential denies the login instead of raising a 500
    Given I reload the fixtures
    And I add "Content-Type" header equal to "application/json"
    And I add "Origin" header equal to "http://localhost"
    And I execute the SQL query "UPDATE identity_user SET password_hash = '' WHERE email = 'alice@erpify.test'"
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'alice@erpify.test' AND password_hash = ''"
    And there should have 1 records in SQL result
    When I send a POST request to "/backoffice/login" with body:
    """
    {
      "email": "alice@erpify.test",
      "password": "alice-password"
    }
    """
    # The correct password, so nothing but the unreadable hash can be refusing — and refused as the uniform
    # `unauthenticated`, indistinguishable from an unknown email, rather than leaking the integrity fault.
    Then the response status code should be 401
    And the JSON node "type" should be equal to "unauthenticated"
    And I reload the fixtures
