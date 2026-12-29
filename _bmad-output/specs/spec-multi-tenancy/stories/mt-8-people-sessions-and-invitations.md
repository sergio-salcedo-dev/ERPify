---
title: 'mt-8: People, sessions and invitations of one organization'
type: 'feature'
created: '2026-12-29'
status: 'in-review'
baseline_commit: 'd845c0b7'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/cross-cutting.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/isolation-gates.md'
  - '{project-root}/docs/adr/tenancy-model.md'
---

## Intent

**Problem:** the console lists, changes and erases every identity of the installation, an invitation to an address already
known says so, administrators are counted over everybody, and the tables that say who is signed in and who belongs where have
no policy, because a request reads them to learn its organization.

**Approach:** an identity stays global and an organization reaches only its own people, through one port. `membership`,
`iam_session` and `iam_invitation` are held by the database, with a second policy that only reads the rows of one proven id.
What acts for several organizations goes through each in turn.

## Decisions

All are (decision by director under the owner's delegation), in the memlog, with the discarded alternatives in ADR
`tenancy-model` D16 and D17. **D17, who an organization may see, is pending the owner.**

1. A second policy, `FOR SELECT`, shows the rows of one proven id. Writes and locks need the organization's policy.
2. `OrganizationScope::within()` is how `Application/` acts for another organization. It refuses to be entered inside `actingFor()`.
3. An organization reaches its members and the identities it provisioned and withdrew (`iam_invitation.provisions_identity`).
4. `provisions_identity` is set with the identity, never updated, keeps `DEFAULT FALSE`, and an advisory lock on the address
   leaves exactly one true among concurrent invitations.
5. An invitation to an address another organization knows answers as a fresh one and writes the inviting organization's invitation
   alone. Two clauses of `backoffice_invitation_create` are owed to mt-12. Whoever invites can still tell the two apart by looking
   at their list and trail afterwards, so mt-11 does not ship before mt-12, nor
   before mt-14, which bounds what the evidence of an erasure counts. The order is mt-12, mt-14, mt-11.
6. The retention of sessions and the reconciler's three readings use the sweep connection. The erasure does not: it runs per organization.

`provisions_identity` was a new question about who may see whose data. Work on it stopped until it was answered.

## Who touches the three tables with nobody in context

| Process | Connection | Organization | Test, as the runtime role |
| --- | --- | --- | --- |
| admission of a session, every request | application | proven session id; the read that locks acts for the session's own | `DoctrineSessionRepositoryTest`, both suites |
| sign-in, password reset, recovery | application | membership by the proven person | Behat `login`, `password_reset`, `recovery_secret_redeem` |
| accepting an invitation | application | the invitation's, through `OrganizationScope` | `AcceptUnderAnotherSessionFunctionalTest` |
| signing out everywhere | application | each one the person is signed in to, ascending | `DoctrineSessionRepositoryTest` |
| session retention, scheduled | sweep | all, one statement | `WorkWithNobodyInContextFunctionalTest` |
| lockout alert and owed alerts, scheduled | application | the locked person's, through `OrganizationScope` | the same |
| `identity:gdpr:erase-subject` | application | each one that holds the person, ascending | the same |
| the re-sweep that repeats an erasure, scheduled | application | the same; the invitations go first | `InvitingAPersonBeingErasedFunctionalTest`, `ResweepErasedSubjectsTest` |
| `identity:second-factor:reset` | application | each one the person is signed in to, ascending | `ResetSecondFactorCommandTest`, `DoctrineSessionRepositoryTest`; the alert it owes, `WorkWithNobodyInContextFunctionalTest` |
| `identity:membership:missing` | sweep | all, one statement | `AccountsOfNoOrganizationFunctionalTest` |
| `identity:membership:grant` | application | `--organization`, always named | the same |
| `identity:gdpr:reconcile-subject-references` | sweep | all, one statement for each table | the same |
| `iam:invitation:create`, `resend`, `revoke` | application | `--organization` | `CreateInvitationCommandTest`, `TenantEntryPointGateTest` |
| `organization:administrator:create` | application | the organization it seats the person in | `CreateInitialAdministratorCommandTest`, `BootstrapCommandsTest` |
| projections | none reads or writes them | | |
| fixtures, dumps, restore | owner | | `make db.load.fixtures` |
| the probes through the running stack | owner | | they left their session behind, and passed; now they fail if they find none |

## Measured

**The cost of admission.** One session read by id, 3500 runs each after 500 discarded, on the development stack:

| | median | p95 |
| --- | --- | --- |
| as the owner, no policy evaluated | 56 to 69 µs | 85 to 138 µs |
| as `erpify_app`, the key already set | 188 to 189 µs | 287 to 288 µs |
| as `erpify_app`, setting the key and clearing it | 265 to 268 µs | 345 to 357 µs |

So about 0.2 ms more on each request.

**Plans.** Over two organizations of 5000 people, and one of 100 beside one of 9900 for the register, as `erpify_app`, `PeoplePlanFunctionalTest` names the index of each read.
The invitations of one person may come from either of two indexes at the same cost. An organization that is most of the
installation has its register read by a scan of `identity_user`, the cheaper plan then.

**A known address against a fresh one**, over HTTP, 200 of each and interleaved, three runs: medians of 95.6 and 100.3, 88.5 and
92.9, 92.0 and 96.4 ms. Handed to mt-12, because the difference is the rows only the fresh one writes.

**The migration**, on data: up, down and up leave the same rows (hash of the three tables), 8, 2 and 8 policies, and 2, 0 and 2
invitation events with an organization. `down()` refuses with a second organization, even one that holds nothing.
`make db.diff` sees no change.

**Query budgets** of the acceptance suite moved: signing out other devices 10 to 12, a role change 30 to 34, a suspension 30 to
35, an erasure 35 to 38, revoking an invitation 27 to 29, the user detail 3 to 4, the register 2 to 4, the members page 4 to 3.
Each scenario says what the new ones are.

## Acceptance criteria and their tests

| Criterion | Test |
| --- | --- |
| Another organization's people are absent from list, count, get, avatar and every act, by id too | `TenantIsolationHarnessTest`, the ten `/backoffice/users` lines and the invitation's |
| An invitation to a known address answers as a fresh one and changes nothing elsewhere | the harness, `accepts email=memberEmail`; `SendInvitationTest`; `InvitingOneAddressFromTwoOrganizationsFunctionalTest` |
| Accepting under another live session writes the invitation's organization only | `AcceptUnderAnotherSessionFunctionalTest` |
| Resetting a password or redeeming a recovery secret under another live session writes nothing of that organization's: events, sessions, audit rows | `RecoverUnderAnotherSessionFunctionalTest` |
| The last administrator, per organization, under concurrency | `AdministratorsOfTwoOrganizationsRaceFunctionalTest` |
| Alerts go to the locked person's administrators | `WorkWithNobodyInContextFunctionalTest`, `AlertAdministratorsOfLockoutsTest`, `DeliverOwedAdministratorAlertsTest` |
| A withdrawn person is still listed and erased by whoever provisioned them, and by nobody else | `PeopleOfAnOrganizationFunctionalTest` |
| Policies, foreign keys, suffixes gone | `TenancyTablePolicyGateTest`, `RowSecurityEfficacyGateTest` |
| Neither the organization, the key nor the people of an erasure outlive a request | `RowSecurityResetGateTest`, seven endings each |
| The key and the reach of an erasure live at once, nested either way, through a rollback | `RowSecurityReachFunctionalTest`, as `erpify_app` |
| A row of the trail about a person is in their organization's, found with nobody in context | `IdentityAuditOrganizationFunctionalTest`, as `erpify_app` |
| The organization routes read the context | the harness; Behat `organization/read.feature` |
| An invitation racing the erasure of the person invited leaves no row that names them, in both orders | `InvitingAPersonBeingErasedFunctionalTest`, two processes |
| An account of no organization is counted by the migration, listed, and given to the organization named and no other, with a row in the trail | `AccountsOfNoOrganizationFunctionalTest` |
| An organization with more members than a statement has parameters keeps its register | `DoctrineUserSearchRepositoryTest`, 65,537 people |
| Each caller of a read by a proven key says where its id comes from | `TenantContextOwnershipGateTest` |
| An event stored with no organization still reads | `InvitationEventsTest` |

## Falsified

Each predicate removed by hand, over the harness and the functional tests of the three contexts.

**Policies on, every organization predicate removed at once: the harness stays green** (50 tests). The policies answer alone.

| Removed | Policies on, tests over the owner's connection | Policies off, everything |
| --- | --- | --- |
| members of an organization (`userIdsOf`) | 1 red | 9 red: register, invitation, the administrators' race, the alert |
| the members page | green | `organization_member_search` red |
| the withdrawn people's organization | green | 8 red: search, get, roles, status, erase |
| `provisions_identity` | 1 red | 1 red |
| `status = 'REVOKED'` on the identity | 1 red, by a test this run asked for | the same |
| `ensureIncludes()` | 3 red | 10 red: every route that names a person. `identity_user` has no policy, so this one is the code's alone |
| the invitation read by id for an organization | 1 red | 1 red |
| whether the organization invited somebody | 1 red | 3 red |
| the invitations of a person | 1 red | 3 red: resend and revoke |

**Nothing turns red, on or off**, for seven: the lock of one session by its id, the lists and writes over all the sessions of a
person (3), and the erasure's lock and delete of invitations and delete of memberships. Each acts on one row by its key, or runs
for every organization that holds the person, so the outcome is the same without it. They stay because the G2 gate asks every
statement for its organization.

Whether a person is a member of the organization in context (`MembershipRepository::includes()`), its organization removed: the
harness stays green with the policies on (113 tests of the isolation filter), and the test over the owner's connection turns
red. The invitation without the lock on the known account, and the repeated erasure without the invitations: 2 red each.

Also seen red: each setting left out of what the connection is sent, over the tests of the three; the membership read without the
proven key when a row of the trail asks whose it is (4 red, each row nobody's); `within()` entered inside `actingFor()`; the key policy without `FOR SELECT`, and a third policy, by G1; a
connection that keeps the key of the request before, by the reset gate. A probe through the running stack left its session
behind (6 rows became 9 with the tests green) before it connected as the owner.

## Known limits, and where each is recorded

- What a proven id shows, and `identity_user` without a policy: `PRODUCTION_SECURITY_CHECKLIST.md` §7.
- The invitation of a person known elsewhere cannot be accepted or listed, and the roles asked for them are not kept: G3's two
  clauses, and mt-12 in `story-plan.md`.
- An identity withdrawn by one organization while another holds a live invitation to it: mt-12 in `story-plan.md`.
- The evidence of an erasure and of its repetition sums the invitations of every organization: held back by the mark of
  `identity:gdpr:erase-subject` in `api/.tenant-entry-points`, and bounded by mt-14 in `story-plan.md`.
- The previous release refuses every sign-in on the migrated schema: `docs/deployment-guide.md`.

## Verification

| Command | Exit | Result |
| --- | --- | --- |
| `make php.unit` | 2, then 0 | 8356 tests, 93142 assertions, 19 skipped, one red: the gate that lists who writes about a person in the trail did not know the new writer. Fixed, then every gate and audit test again (2467 tests, exit 0) |
| `make php.behat` | 0 | 772 scenarios |
| `make php.stan` | 0 | |
| `make -k php.quality`, `make -k php.quality.dry-run` | 2 | one red member, `composer.check.missing-deps`: the local container has no `apcu`; CI arbitrates it |
| `make php.lint.tenancy` | 0 | |
| `make db.diff` | 2 | "No changes detected", which that command reports as an error |
| `npx vitest run`, ESLint, `lint:graph`, `tsc`, Prettier | 0 | 4134 tests, 1 skipped |
| `make secrets.scan` | 0 | |

The table is of the tree that already holds mt-5. Not run here: the browser suite, which CI runs; the opt-in scanner and renderer
integration tests, and a deployment on a real server.

## Where the review layers ran

The three layers (Blind Hunter, Edge Case Hunter, Acceptance Auditor) and an adversarial pass read `7bd36ada` in PR #1472.
Nothing grave, and nobody reached a person of another organization. What they found is fixed in the same pull request, whose
body lists it, except three things that need a second organization to matter and are acceptance of mt-12 or mt-14 in
`story-plan.md`.
