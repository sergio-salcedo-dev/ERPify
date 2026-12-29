Feature: Invite a member from the console
  As an administrator
  In order to onboard people without minting credentials directly
  I need one authenticated alta that records whom the organization invites, emails the accept link, and refuses
  anyone but an administrator or a malformed payload before it ever touches the domain

  Background:
    Given I add "Content-Type" header equal to "application/json"
    And I add "Accept" header equal to "application/json"

  Scenario: An administrator invites a new member and nobody exists until they accept
    Given I am logged in as an administrator
    And the stored events are cleared
    And I reset the stats for all doctrine connections
    When I send a POST request to "/backoffice/invitations" with body:
    """
    {
      "email": "newbie@erpify.test",
      "roles": ["EDITOR"]
    }
    """
    Then the response status code should be 201
    And the response should be empty
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE address = 'newbie@erpify.test' AND roles::text LIKE '%EDITOR%' AND status = 'SENT'"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM identity_user WHERE email = 'newbie@erpify.test'"
    And there should have 0 records in SQL result
    And I execute the SQL query "SELECT m.id FROM membership m JOIN iam_invitation i ON i.invited_user_id = m.user_id WHERE i.address = 'newbie@erpify.test'"
    And there should have 0 records in SQL result
    # Both invitation events land on the outbox inside the same transaction that persists the aggregate; the
    # plaintext accept token rides only in the email, never in an event.
    And there should be 1 event stored named "erpify.iam.invitation.created"
    And there should be 1 event stored named "erpify.iam.invitation.sent"
    # The token email is synchronous best-effort post-commit (never a transport), captured by the recorder.
    And 1 notification email was sent
    And The notification email subject should be equal to "Your ERPify invitation"
    And The notification email recipient should be "newbie@erpify.test"
    # The roles an invitation offers are recorded in the shape a change of roles is, so that minting a second
    # administrator off the record is not a matter of inviting one rather than promoting one. The row is about the
    # invitation: there is nobody it could be about yet, and it must not say whether the address has an account.
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'USER_ROLES_REQUESTED' AND level = 'security' AND resource_type = 'Invitation' AND resource_id = (SELECT id FROM iam_invitation WHERE address = 'newbie@erpify.test') AND metadata = jsonb_build_object('previous_roles', jsonb_build_array(), 'new_roles', jsonb_build_array('EDITOR'))"
    And there should have 1 records in SQL result
    And I execute the SQL query "SELECT id FROM audit_log WHERE action = 'INVITATION_CREATED' AND resource_id = (SELECT id FROM iam_invitation WHERE address = 'newbie@erpify.test')"
    And there should have 1 records in SQL result
    # The wrapped write's query budget (auth/admission lookups are excluded from the counter): the address held and
    # looked up among the organization's people, the invitation, its two events appended and projected inside the
    # request, and its two audit rows. An equality, because the address of somebody who has an account elsewhere is
    # asserted below at the same number: one statement more there would be a way to tell the two apart.
    And 27 requests got executed only for doctrine connection "default"
    # The envelope, asserted against the stored row rather than against the emitting code: the subject of an
    # invitation event is whoever is invited, by the id they would be created with, the payload is empty, and the
    # schema version says so. Placed after the query budget above so these reads cannot move it. The empty
    # payload is `{}`: the store writes both JSON columns as an object, never as the `[]` an empty PHP array would encode to.
    And I execute the SQL query "SELECT 1 FROM event_store WHERE event_name = 'erpify.iam.invitation.created' AND aggregate_id = (SELECT invited_user_id FROM iam_invitation WHERE address = 'newbie@erpify.test') AND payload = '{}'::jsonb AND event_version = 2"
    And there should have 1 records in SQL result
    # The half that matters: the invitation id is the selector of the acceptance link and keys its accept
    # budget, so no invitation event may be stored under it. Without this row the assertion above would still
    # pass on an envelope that carried BOTH ids.
    And I execute the SQL query "SELECT 1 FROM event_store WHERE event_name LIKE 'erpify.iam.invitation.%' AND aggregate_id IN (SELECT id FROM iam_invitation)"
    And there should have 0 records in SQL result

  # Handing the invitee ADMIN is a second, narrower act: the controller demands `users.grantAdmin` on top of
  # `users.invite`, but only when the payload actually carries that role. Both permissions are granted to
  # ADMIN and to nothing else — deliberately, since an empty delegation row would make a second administrator
  # impossible to create — so no seeded actor holds one without the other and the REFUSAL cannot be posed
  # here. It is pinned where such an actor can be built: UserPatchRolesFunctionalTest drives the roles
  # endpoint over a policy that withholds the delegation grant, and CreateInvitationControllerTest drives
  # this controller with a denying authorization checker. What this scenario pins is the other half — that
  # the guard is conditional and the grant is real, so legitimate delegation still goes through.
  Scenario: An administrator may invite a second administrator
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a POST request to "/backoffice/invitations" with body:
    """
    {
      "email": "second-admin@erpify.test",
      "roles": ["ADMIN"],
      "currentPassword": "admin-password"
    }
    """
    Then the response status code should be 201
    And the response should be empty
    # `roles::text LIKE` rather than a jsonb containment test, because the step matcher reads its argument
    # from a double-quoted string and a JSON array literal would have to embed quotes inside it.
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE roles::text LIKE '%ADMIN%' AND address = 'second-admin@erpify.test' AND status = 'SENT'"
    And there should have 1 records in SQL result
    And there should be 1 event stored named "erpify.iam.invitation.sent"

  Scenario: A non-administrator is refused the alta with 403 and writes nothing
    Given I am logged in as a viewer
    And the stored events are cleared
    And I reset the stats for all doctrine connections
    When I send a POST request to "/backoffice/invitations" with body:
    """
    {
      "email": "blocked-invite@erpify.test",
      "roles": ["EDITOR"]
    }
    """
    Then the response status code should be 403
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "forbidden"
    And there should be 0 events stored named "erpify.iam.invitation.created"
    And 0 notification emails were sent
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE address = 'blocked-invite@erpify.test'"
    And there should have 0 records in SQL result

  Scenario Outline: A malformed alta is refused 422 before the domain, with no write
    Given I am logged in as an administrator
    And the stored events are cleared
    And I reset the stats for all doctrine connections
    When I send a POST request to "/backoffice/invitations" with body:
    """
    <body>
    """
    Then the response status code should be 422
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "validation-failed"
    And there should be 0 events stored named "erpify.iam.invitation.created"
    And 0 notification emails were sent
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE address = '<email>'"
    And there should have 0 records in SQL result

    # The two object bodies carry a legal role under a key. Every member-level constraint accepts them, so only
    # the list check stands between a JSON object and a variadic spread that would read its keys as named
    # arguments — the "email" key collides with the invitee parameter and would answer 500 instead of 422.
    Examples:
      | case          | email                 | body                                                                                                |
      | bad email     | not-an-email          | { "email": "not-an-email", "roles": ["EDITOR"] }                                                    |
      | empty roles   | candidate@erpify.test | { "email": "candidate@erpify.test", "roles": [] }                                                   |
      | unknown role  | candidate@erpify.test | { "email": "candidate@erpify.test", "roles": ["ROOT"] }                                              |
      | roles object  | candidate@erpify.test | { "email": "candidate@erpify.test", "roles": {"a": "EDITOR"} }                                      |
      | email key     | candidate@erpify.test | { "email": "candidate@erpify.test", "roles": {"email": "EDITOR"} }                                  |
      | over the cap  | candidate@erpify.test | { "email": "candidate@erpify.test", "roles": ["VIEWER","EDITOR","MANAGER","ADMIN","AUDIT_READER","VIEWER"] } |

  # Of the organization's own people: a member and somebody it is waiting for alike.
  Scenario Outline: Inviting an address the organization has already is refused 422 with no partial write
    Given I am logged in as an administrator
    And the stored events are cleared
    And I reset the stats for all doctrine connections
    When I send a POST request to "/backoffice/invitations" with body:
    """
    {
      "email": "<email>",
      "roles": ["VIEWER"]
    }
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And the JSON node "violations[0].message" should be equal to "This email is already in use."
    And there should be 0 events stored named "erpify.iam.invitation.created"
    And 0 notification emails were sent

    Examples:
      | email             |
      | admin@erpify.test |
      | IRIS@erpify.test  |

  # An address that has an account elsewhere is invited like any other: the answer, the mail and what the
  # organization can read afterwards say nothing of the account.
  Scenario: Inviting somebody who has an account in no way of this organization's answers as for anybody
    Given I am logged in as an administrator
    And I execute the SQL query "INSERT INTO identity_user (id, email, password_hash, status, failed_attempts, created_at, updated_at) VALUES ('0190f200-0000-7000-8000-00000000fb02', 'elsewhere@erpify.test', 'x', 'ACTIVE', 0, NOW(), NOW())" on connection "seed"
    And I reset the stats for all doctrine connections
    When I send a POST request to "/backoffice/invitations" with body:
    """
    {
      "email": "elsewhere@erpify.test",
      "roles": ["VIEWER"]
    }
    """
    Then the response status code should be 201
    And the response should be empty
    And 27 requests got executed only for doctrine connection "default"
    And 1 notification email was sent
    And The notification email subject should be equal to "Your ERPify invitation"
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE address = 'elsewhere@erpify.test' AND invited_user_id <> '0190f200-0000-7000-8000-00000000fb02'"
    And there should have 1 records in SQL result
    And I send a "GET" request to "/backoffice/users?limit=100"
    And the response should not contain "0190f200-0000-7000-8000-00000000fb02"
    And I execute the SQL query "SELECT id FROM audit_log WHERE resource_id = '0190f200-0000-7000-8000-00000000fb02'"
    And there should have 0 records in SQL result

  # Handing out ADMIN re-proves the caller's own password, because a stolen administrator session could
  # otherwise plant an administrator that evicting the session does not reach. The proof is asked only when the
  # payload carries ADMIN: the first scenario above invites an EDITOR with none.
  Scenario: Inviting an administrator with a wrong current password is refused and invites nobody
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a POST request to "/backoffice/invitations" with body:
    """
    {
      "email": "planted-admin@erpify.test",
      "roles": ["ADMIN"],
      "currentPassword": "not-the-admin-password"
    }
    """
    Then the response status code should be 403
    And the JSON node "type" should be equal to "invalid-current-password"
    And there should be 0 events stored named "erpify.iam.invitation.sent"
    And 0 notification emails were sent
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE address = 'planted-admin@erpify.test'"
    And there should have 0 records in SQL result

  Scenario: Inviting an administrator without a current password is a 422
    Given I am logged in as an administrator
    And the stored events are cleared
    When I send a POST request to "/backoffice/invitations" with body:
    """
    {
      "email": "planted-admin@erpify.test",
      "roles": ["ADMIN"]
    }
    """
    Then the response status code should be 422
    And the JSON node "type" should be equal to "validation-failed"
    And the JSON node "violations[0].field" should be equal to "currentPassword"
    And 0 notification emails were sent
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE address = 'planted-admin@erpify.test'"
    And there should have 0 records in SQL result

  # Taking an invitation back and sending another mails the same person each time. The budget is primed in the
  # scenario that meets it, because the test pool is emptied at the end of every request.
  Scenario Outline: An address that has been invited too often is refused out loud, whatever its case
    Given I am logged in as an administrator
    And the stored events are cleared
    And the invitation budget is exhausted for the address "invited-too-often@erpify.test"
    When I send a POST request to "/backoffice/invitations" with body:
    """
    {
      "email": "<email>",
      "roles": ["EDITOR"]
    }
    """
    Then the response status code should be 429
    And the header "Content-Type" should contain "application/problem+json"
    And the JSON node "type" should be equal to "rate-limited"
    And the header "Retry-After" should match "/^[1-9]\d*$/"
    And there should be 0 events stored named "erpify.iam.invitation.sent"
    And 0 notification emails were sent
    And I execute the SQL query "SELECT id FROM iam_invitation WHERE address = 'invited-too-often@erpify.test'"
    And there should have 0 records in SQL result

    Examples:
      | email                         |
      | invited-too-often@erpify.test |
      | Invited-Too-Often@Erpify.test |
