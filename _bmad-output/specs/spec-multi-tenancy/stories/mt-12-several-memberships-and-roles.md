---
title: 'mt-12: Several memberships per person, roles per membership, organization switch'
type: 'feature'
created: '2026-12-29'
status: 'done'
baseline_commit: '80a07cc7'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/story-plan.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/isolation-gates.md'
  - '{project-root}/docs/adr/tenancy-model.md'
  - '{project-root}/docs/adr/authorization-model-boundaries.md'
  - '{project-root}/docs/adr/identity-invitation-lifecycle.md'
---

## State of this file

Three pull requests. The first is merged (#1479): roles and status on the membership, and the read on every request. The
second, 2A, is #1481: several memberships, the switch, the sign-in and the open tab. The third, 2B, is
built on top of it: the invitation carries the address and the roles, and a person exists from the acceptance. The story ends with it, so its status goes to `done` with it.

### Answers to the open questions

By the director under the owner's delegation, 2026-12-29, except where the table says the owner's.

| | Answer | What it adds |
| --- | --- | --- |
| 1 | a person exists here from acceptance | second pull request. It ends D17's clause about withdrawn people: from then on nobody keeps seeing somebody they withdrew |
| 2 | acts on the whole account only while it is the person's sole organization; the operator's commands outside | **the owner's, 2026-12-29**: each organization manages only its own access, without being able to lock or reset the whole account. The class (`AccountActPolicy`), the 409 and the one bit it reveals are the director's; the owner was not asked about them |
| 3 | another organization's pending invitation survives an administrator's erasure | **pending the owner** |
| 4 | `membershipId` in the body and in the guard fits the SPEC's rule | the reading is in the memlog |
| 5, 6, 7 | yes to the three | |

### What the first pull request settled

- **a. The read per request.** A statement of its own (`ActiveMembershipListener`), not folded into the one that admits the
  session: that one belongs to `Iam/Session`, and the two rows are shown by different policies, so folding them makes the
  gate of sessions know memberships. One index scan. Measured on `GET /me` in the development kernel, 200 requests in each of
  three rounds, the read made once and eleven times: 28.2, 28.6 and 34.1 ms against 57.0, 38.7 and 43.0, so about 1 ms each
  (0.9 to 2.9), debug logging included. A read that fails answers 503. **With nothing bound there is no permission**, and
  nobody asks for one outside a request: the authorization checker is called from `DeclareVersionController`,
  `UserPatchRolesController`, `CreateInvitationController`, `UserAvatarVoter` and `#[IsGranted]`, all HTTP. No sweep, handler
  or command does.
- **b. The dropped column.** A dump older than the migration is migrated by `restore-prod.sh` before anything starts, so the
  roles move then. `BankCountProjector` is the only projector and reads no event of a person. `UserRolesChanged` and
  `UserSuspended` keep their classes so stored rows decode; nothing writes them. None of the two is routed, so no queued
  message carries one. The previous worker cannot read an identity, and is stopped first, as for mt-6.
  The view would have
  broken the restore of an older dump, since `pg_restore --clean` drops only what its dump holds. mt-18 made `restore-prod.sh` replace the
  schema whole, and `RestoreOverNewerSchemaGateTest` restores a dump from before the view over a database that has it.
- **c. The organization's row, `FOR NO KEY UPDATE`.** Only `ProvisionOrganization` writes that table, by insert. A foreign key
  takes `KEY SHARE`, which does not conflict. `erpify_app` has the `UPDATE` the lock needs. Two processes prove the three:
  two acts on the last two administrators, in both orders, a demotion against a suspension among them; somebody joining while
  the lock is held; and an act of somebody who loses `ADMIN` while it waits, which is then refused. **Whoever acts is asked
  again under the lock** (`AdministrationLock`), for a change of roles, a suspension, a reinstatement, a deactivation and an
  invitation that carries `ADMIN`: admission weighed them before it, and nothing else would notice. `system` is not asked.
- **h. The guard's header** will carry a value of the session that denotes nobody, not the membership's id: the access log keeps
  headers in clear, and a redaction would be one more list to keep. It belongs to the second pull request.

### Where it departs from the plan

- **The view came first**, with the register that needs it to filter and sort by status, and to show the roles. The columns of the
  membership keep defaults (`[]`, `ACTIVE`): a writer that does not know them creates a member who can do nothing, instead of failing.
- **A suspended person's right password answers the uniform 401**, not `account-suspended` "as today": today it is a 401, by a
  decision that closed the oracle on the password (D4 and D12 of the lifecycle ADR). `SuspendedMemberLoginRefusalListener`
  refuses before the password is verified, when no organization lets the person work. Section 4 reads so.
- **A lockout that an administrator suffered is alerted by who they are at the tick**, not when it happened. Somebody demoted,
  suspended or gone in between is not reported.
- **No gate refuses `roles` over `identity_user`**: the column does not exist, so such a statement fails and a mapping needs a migration.
- **The event log refuses an event of a membership that names no organization** by the one closed constraint of mt-18, which lists
  the aggregates that never name one: this story adds nothing to it.
- **A change of roles still ends every session of the person**, although the next request would already read the new roles:
  it is the safer of the two, and the director's decision. The revoke is best-effort, so one that fails leaves a live session
  whose realtime cookie names the feeds of a lost role for up to 15 minutes. That is what `NarrowedRealtimeCookieListener`
  is for: the browser's session remembers what the cookie was given for, and the first answer after one of those permissions
  is gone takes it away.
- **A suspended person who replaces their password is told that it changed and that no session was opened** (200
  `access-suspended`, where a 204 signs them in), and the page says whom to ask. A reset is the ordinary case; accepting an
  invitation and changing a password reach it only when the suspension lands while the request is in flight. Confirming a
  second factor has the same window, and answers its recovery codes: the next request is a 401.
- **The dates of the register are the membership's**, "Updated" included: a deactivation, an unlock or a new password no longer
  move it. The account's date would say when something of theirs changed in another organization.
- Suspending or reinstating somebody whose account is not in service answers 409 `invalid-identity-transition`, and an act on a
  person who is no longer a member 409 `not-a-member`.

### What the stories merged meanwhile add to the second

- From mt-7: one person's avatar is read from each of the two organizations they belong to, and a logo the browser keeps for an
  hour is looked at across a switch.
- From mt-10: a switch that keeps the session id calls `RealtimeSubscription::end()` itself.

### What the review of the first leaves to the second

- **Belonging and `AccountActPolicy` are asked again under the lock** for an unlock, a second-factor reset, a deactivation and
  an erasure: today the controller asks before it, and one membership per person is what makes that enough.
- `ResetSecondFactor` reads whether the person is an administrator before the policy answers, which would tell that they
  administer another organization. The policy goes first.
- A deactivation looks for another administrator in this organization alone, and `system` skips the policy: the operator's
  deactivation of somebody who is the last administrator elsewhere has to be refused.
- `RevokeAllSessions` reaches every organization of the person. A change of roles or a suspension has to end only the sessions
  of the organization where it happened.
- `DeliverOwedAdministratorAlerts` puts off the first alert of a batch when one fails, not the one that failed.
- The seed of the browser suite (`make/pwa.mk`) inserts memberships `ON CONFLICT (user_id)`, a unique that goes.
- A refusal of `AccountActPolicy` leaves an audit row in the trail of the organization that tried.

## The second pull request, part A: several memberships and the switch

Part one was merged as #1479. What is left is two pull requests: A lets a person belong to several organizations and change
between them; B makes the invitation carry the address and the roles (sections 2 and 6), so an identity is born when it is accepted.
No second organization can be created before mt-11, so A stands alone. The `until mt-12` marks of the isolation registry go with B.

Built as sections 3, 4 and 5 say, with what each review left to it closed. Where it departs from them:

- **`DbalOrganizationSessions` is a port of its own**: the interface of the sessions had no room for two more methods.
- **`RevokeSessionsBestEffort` ends the sessions of one organization** for a change of roles and a suspension, and of all for a
  deactivation, a password and a second factor.
- **No command deactivates an account**, so a deactivation asks about the organization in context alone, which is the person's
  only one. The erasure's command refuses whoever administers any organization and says where the role is held.
- **The unlock asks the policy only of a locked account**, because it needs no password.
- **An audit row about a person of several organizations** goes to the one in context, and to nobody's when there is none.
- **Confirming a second factor while suspended** answers 200 with the codes and `reason: access-suspended`; the page shows them and the way to sign in.
- **The reload after the 409 drops the query** and waits while a credential shown once is on the screen.
- **The session cookie leaves only in the answer of a request that opened, moved or ended a session on purpose**
  (`SessionCookieLeavesOnPurpose`), and the realtime cookie is taken away by the same rule, by the 401 of a session that ended, or
  when the firewall drops an identity, whatever the answer. A request sent beside a switch or a password change is answered after
  it, and the cookie it brought took the place of the good one. What remains is the realtime one: such a late answer can still take
  the new one away, and the page asks for it again when the hub refuses it. Dropping it only with a refusal was tried and is wrong:
  the identity is dropped once, and under a public answer nobody would take the cookie of somebody deactivated afterwards.
- **Signing out says so only when the server confirmed it**, waits for a pending change of session (`sessionChange.ts`) and is asked
  again once after a 401. The wait ends by itself after 35 s, having sent nothing; the server's 3 s count from its turn.
- **Recovery codes nobody has saved stop the sign-out** of that page: it says that the session is still open and why. They are held
  from the moment the code is sent, so no refused request takes the page away before they show.
- **A page of a credential never leaves because of the session the browser had**: it forgets the tag and asks who is signed in.
- **`choice_owed` is a column of the session**, and a session that owes the choice is no sign of where the person works.
  "Last" is the last session opened, not the last used.
- The switch answers `membership-not-found` too when the session ended while it waited for it.

| What is proven | Where |
| --- | --- |
| switch, choice until answered, tag, 404s, same expiry a day later, the realtime cookie gone, sign-out from an old page and beside a change, the picture in both | `SwitchOrganizationFunctionalTest` |
| switch against suspension, revocation and deactivation in both orders, and against another switch; a request admitted before; the four acts against a membership granted meanwhile | `SwitchOrganizationRaceFunctionalTest`, two processes |
| suspension and change of roles here only, the four refused acts and their row | `PersonOfTwoOrganizationsFunctionalTest` |
| one person, administrator of A and viewer of B, over every tenant-scoped route, signed in to each | `OnePersonOfTwoOrganizationsIsolationTest` |
| last opened, by its instant and not its id, without the unanswered ones | `OrganizationsLastOpenedFunctionalTest` |
| the migration down and up over rows; its two refusals | `SeveralMembershipsMigrationFunctionalTest` |
| a lock of an administrator of two is told in each, in its own trail | `PrivilegedLockoutAlertFunctionalTest`, `OwedAdministratorAlertFunctionalTest` |
| nothing tells the memberships before the code | `LoginSecondStepFunctionalTest` |
| the tag is left out where anybody may call | `StalePageGuardRoutesFunctionalTest` |
| a late 200 over a replaced session leaves the cookie alone | `UserAvatarThroughCaddyTest`, the running stack |
| a request under the cookie left behind, after a switch and after a password change; two tabs that switch | `SwitchOrganizationFunctionalTest` |
| suspended while confirming the factor | `TotpEnrolmentFunctionalTest` |
| the two reads of a sign-in come from an index | `PeoplePlanFunctionalTest` |
| a logo the browser holds is not shown after a switch; without `Vary: Cookie` it is | `switch-organization-real-api.spec.ts`, real browser |

### Falsified, in part A

| Removed or changed | Red |
| --- | --- |
| `NOT choice_owed` in the reading of the last one opened | 2 tests, the sign-in and the statement |
| ordering by the instant, leaving the id | `OrganizationsLastOpenedFunctionalTest` |
| the answer of who confirms where they are; the question a renewed session inherits | 2 tests each |
| the person's row held by a switch; the current session read without its lock | the race with a suspension; with another switch and with the end of the sessions |
| both locks of `RevokeAllSessions` (one is enough) | the race where it arrives second |
| the policy asked before the person's row is held, for a reset and for an unlock | its case of the race |
| the old expiry, for a new week | `SwitchOrganizationFunctionalTest`, whose clock moves a day |
| the switch declaring that it changes the session | 9 cases of the same class |
| alerts for the first organization alone | `PrivilegedLockoutAlertFunctionalTest`; `OwedAdministratorAlertFunctionalTest` |
| the roles of whichever membership has most, for those of the session's | 37 of the 48 cases signed in to the second organization; the harness of two people stays green |
| the public routes left out of the tag guard | 3 functional tests and the pinned list |
| the organization left, when the session was another person's | the listener's test, and those of the acceptance, the reset and the recovery |
| the lock around one change of session; the second question of a sign-out | `sessionChange.test.ts`, `ApiSessionsRepository.test.ts` |
| the listener that holds the session cookie back | a late 401 and a late health check, after a switch and after a password change |
| the sign-in saying that it changes the session | acceptance, reset and redemption, by the `GET /me` they end with, and 4 cases more |
| a change of session that does not say so | `SessionChangeDeclarationGateTest` |
| the realtime cookie taken by what is declared; by a dropped identity | 3 tests; 4 cases of `RealtimeCookieEndsWithTheSessionFunctionalTest` |
| the bounce of an expired session waiting for the codes; for a change on its way | `FetchHttpClient.test.ts`; `secondFactorPanel.test.tsx`, `sessionChange.test.ts` |
| `logout()` rejecting when nobody confirmed | 2 tests of `AuthProvider.test.tsx` |
| the layout staying when `logout()` rejects; waiting for a late confirmation | 5 cases and 1 of `backOfficeLayoutClient.test.tsx` |
| the end of the wait for its turn; the codes stopping the sign-out; one repository without its turn | `sessionChange.test.ts` |
| the pages of a credential left alone; asking who is signed in | 7 cases of `FetchHttpClient.sessionTag.test.ts`; `AuthProvider.test.tsx` |

`RevokeAllSessions` without its hold on the person stays green: the ordered lock of the rows is enough alone.

Signing out beside a switch and beside a password change is tested in both orders, one request after the other, over the
real routes. The runs with two processes over the running stack were a script and are not kept: that stack has one account, the
administrator the browser suite signs in as, and changing its password would break whoever else is using it. A password change
that was admitted before the sign-out and finishes after it still opens a session; the lock in the browser is what prevents it.

### Where the reviews ran, in part A

Blind Hunter, Edge Case Hunter, Acceptance Auditor and an adversarial pass, launched by the coordinating session and not by the
author, read #1481 at 214bd332 before it was merged. None found a way for an administrator of one organization to read, take over or erase a person of another.
Their 13 findings are applied in the same pull request. A second read of that round, at 025eef28, found nothing grave or major
and 13 minor points, applied there too.

## The second pull request, part B: the invitation carries the address

Built as sections 2, 6 and 7 say. Where it departs from them:

- **The address is locked before the invitation's row**, in the acceptance as in the invitation and the erasure: an erasure knows the address and not
  which invitations there are.
- **An invitation nobody answered ends as `EXPIRED` and not as `REVOKED`**, 30 days after its link lapsed, and publishes no event: it is one statement over every organization.
- **A lockout of the account is neither cleared nor obeyed by accepting.** Whoever holds the link and the password is the person, and the lock guards the public sign-in.
- **A withdrawn row leaves the register.** So the list takes the focus after it, and the page of a pending row offers to erase it and nothing about roles, access or second factor.
- **`INVITED` and `REVOKED` identities of earlier versions stay in their table**. No organization sees them, `identity:membership:missing` lists them and
  the operator erases them by id.
- **`GET /organization/members` does not show who is invited**: they are members of nothing yet.
- An address can be invited five times a day from one organization (`InvitationCreateThrottle`), because withdrawing and inviting again would go round the limit on sending again.

**Time.** `SendInvitation` alone, 200 known and 200 fresh addresses interleaved, three rounds, median in ms: 14.79 and 14.71, 14.13 and 14.09,
13.32 and 13.49. The known one was the faster of its pair in 96, 97 and 103 of 200. The routes send the same 26 statements for both.

### Falsified, in part B

Each line was planted alone and a test failed: a new password let through for an account; the proof of an account not run; the address not locked by the
invitation (the two processes of the erasure and of two invitations) nor by the acceptance (only its unit test, because the row's lock covers the races there
are today); the budget of proofs not spent; the sweep without its date; a newcomer over an account.

## Intent

**Problem:** a person can belong to one organization only. Roles live on the identity, so a second membership would share
them; several readers throw or fall silent when there are two; an administrator's act on a person changes the whole person;
and whoever invites can tell an address known elsewhere from a fresh one.

**Approach:** `Membership` holds the roles and whether the person may work there. The session names one membership, read on
every request. An invitation keeps what was asked for (address and roles) and touches no identity until it is accepted.

## The proposal that shapes the rest: a person exists here from acceptance, not from the invitation

Today inviting a fresh address creates an `INVITED` identity and a membership, and a known one only an invitation. Every
difference the story has to remove (list, trail, time), `provisions_identity` and its three cases come from that.

Proposed: inviting writes **one invitation with the typed address and the roles, and nothing else, for every address**. It never
asks whether an identity exists. Accepting it finds or creates the identity and inserts the membership.

| | At acceptance (proposed) | At the invitation, as today (fallback) |
| --- | --- | --- |
| list, trail, time | same statements, so the same answers | parity to be built and kept by hand in three places |
| A withdrew the identity it created while B invites it | cannot occur: A withdraws its invitation | `REVOKED` stops being terminal, and a rule about whose it is |
| `provisions_identity` | dropped | kept, with a rule for each case |
| concurrent invitations of a fresh address | independent | advisory lock on the address |
| cost | amends lifecycle ADR D2, D3, D5, D8 and D13 and rewrites the invitation use cases | smaller diff, more rules |

It moves when an identity is born, which is a question of aggregate boundaries: **open question 1**.

`iam_invitation.invited_user_id` stays. While the invitation is pending it is an id minted for the row, the same for a known
and a fresh address, so `/backoffice/users/{id}` and `/{id}/invitation/…` keep their paths and shapes. Acceptance uses it as the new
identity's id, or replaces it with the id of the person who was already here.

## 1. Schema and migrations

Two migrations, one for each pull request (see **Two pull requests**).

**First, the authority of roles.**

- ~~`membership`: `roles JSON NOT NULL` without a default, `status VARCHAR NOT NULL` without one: a writer that does not know them must fail.~~
  Superseded: both have defaults that grant nothing (*Where it departs from the plan*).
- Roles copied from the identity of each membership. `identity_user.roles` is **dropped in the same migration**.
- An identity `SUSPENDED` becomes `ACTIVE` with its membership `SUSPENDED`. `DEACTIVATED` stays on the identity.
- `identity_owed_administrator_alert`: `organization_id` nullable (section 5).
- `up()` counts the accounts of no organization and warns: their roles are lost, and `identity:membership:grant` takes `--role`.
- `down()` puts roles and `SUSPENDED` back. It refuses with more than one organization.

**Second, several memberships and the new invitation.**

- `membership`: unique `(user_id, organization_id)` replaces the unique on `user_id`. Its first column serves the proven read of a person.
- `iam_invitation`: `address VARCHAR NULL`, `roles JSON NULL`; `CHECK` that a `SENT` row has both; partial unique
  `(organization_id, address) WHERE status = 'SENT'`; `provisions_identity` dropped.
- Pending rows take address and roles from their identity and membership; that membership is deleted. The identity row stays, holds no
  credential, and is the one acceptance activates.
- ~~A read-only view `organization_people`, `security_invoker`, for the register (section 7).~~ Superseded: it came with the first migration, over
  members and withdrawn people; this one adds the pending invitations to it.
- `down()` refuses with more than one organization or a pending invitation without an identity of its own ("revoke it first"). Otherwise it restores the
  membership of each pending identity, and `provisions_identity` true, as `Version20261229015900` set it.

**Previous image over the new schema, and the rolling deploy.** Keeping the old column for one release was discarded: an old process
would go on answering with a role somebody lost, which is the window that must not exist. Dropped, the previous image cannot
read an identity at all, so every request and sign-in on it fails, and nobody is an administrator by mistake. The same holds for suspension: an old
image that saw `ACTIVE` could otherwise let a suspended person in. The cost is a short outage between the migration and the new
`php`, which already exists for `Version20261229015900`. Workers stop first; `docs/deployment-guide.md` § Rollback gets both lines. The image itself
was not run over the new schema: its `SELECT` of an identity names `roles`, and PostgreSQL answers that the column does not exist.

**Where the roles are read today, and what each becomes**

| Read | Becomes |
| --- | --- |
| `SecurityUser::getRoles()`, `isEqualTo()` | no roles on the token at all; equality is credential and status |
| `PermissionVoter` | asks `ActiveMembership`, bound to the request; nothing bound means no permission |
| `MeResourceMapper` | the active membership's |
| `UserResourceMapper`, `UserRow`, `DoctrineUserSearchRepository` | the membership's in context, through the view |
| `DbalIdentitySummaries`, `OrganizationMemberSearcher`, `MembershipAdministratorMailboxes` | roles leave the summary; `Membership` answers them |
| `ChangeUserRoles` | `ChangeMembershipRoles`, in `Organization/Membership` |
| `DoctrineActiveAdministratorDirectory`, `DbalAdministratorAddressBook` | published by `Membership` for the organization in context, narrowed to identities that are `ACTIVE` |
| `ResetSecondFactor`, `DeliverOwedAdministratorAlerts::stillOwed` | is this person `ADMIN` in that organization |
| `User::recordFailedAttempt()` (counts a privileged lockout) | counts every lockout, and the sweep decides who is privileged |
| `InviteUser`, `CreateUser`, `CreateInitialAdministratorCommand` | roles go to the invitation or the membership |
| `DbalStoredIdentityIntegrity` and its command | the same check over `membership.roles` |
| e2e seeds in `make/pwa.mk`, fixtures, Behat and functional seeds | insert the membership's columns |

~~A gate refuses `roles` in `User` and in SQL over `identity_user`, so the second source cannot return.~~ Superseded: the column does not exist.

## 2. Whose status

| | Values | Who changes it |
| --- | --- | --- |
| the person's | `ACTIVE`, `DEACTIVATED`; the sign-in lock and the second step's lock; `INVITED` and `REVOKED` only on rows older than this story, `SUSPENDED` on none | the person, the operator, or an administrator under the policy below |
| the membership's | `ACTIVE`, `SUSPENDED` | an administrator of that organization |
| the invitation's | unchanged | the inviting organization |

The register shows one word per row: the invitation's `INVITED`; else the person's `DEACTIVATED`; else the membership's.
`PATCH …/status` accepts `SUSPENDED` and `ACTIVE` (new: today a suspension cannot be undone) as acts on the membership, and `DEACTIVATED` as
an act on the account. `createdAt` and `updatedAt` become the **membership's**: the identity's would say that the person was here before, and
when something of theirs changed in another organization.

### Acts on the account: one policy class

*The rule is the owner's (2026-12-29): each organization manages only its own access, without being able to lock or reset the whole account. How it is
refused is the director's.* `AccountActPolicy::ensureSoleOrganization($userId)`, in `Iam/Identity/Application`: allowed only when the person's only
membership, in any status, is of the organization in context. Asked under the identity's lock, and every insert of a
membership takes that lock, so the answer holds until the commit.

| Act | Today | Becomes |
| --- | --- | --- |
| roles | the person | the membership |
| suspend, reinstate | the person, one way | the membership |
| deactivate, unlock, second-factor reset, erasure | the person | the account, under the policy |
| removal from the organization | none | mt-14 |
| password reset or change of address by an administrator | no such route exists | none; the policy is there for when one does |
| `identity:second-factor:reset`, `identity:gdpr:erase-subject` | the operator's | not under the policy: they act for the installation or for the person |

**What the refusal says and reveals.** 409 `account-not-manageable`: "This account can only be changed by the person it belongs to." It names no
organization. It does reveal one bit, that the account is not only this organization's, and no wording avoids it: an act accepted for some people
and refused for others tells them apart. What bounds it: nothing in the list or the detail announces it; the act needs the administrator's password
(the unlock does not, so it answers "nothing to unlock" first when the account is not locked); and each refusal leaves an audit row in that
organization's trail. Discarded: answering success and doing nothing, which is a lie about a security act; and 404, which
denies a person the list shows.

## 3. The session and the switch

- `iam_session.organization_id` with `user_id` names the membership; it stays immutable. A new listener, right after the tenant is known (request
  priority 5), reads the active membership once and binds it. None, or suspended: the session is retired and the request answers 401. So a demotion,
  suspension or removal acts on the next request, whatever happened to the sessions. Expected cost: one indexed read, to be measured beside mt-8's.
- The token carries no role. `ContextListener` restores a serialized token before the session is admitted, and a role kept there would be a stale copy.
- `POST /api/v1/sessions/switch-organization`, body `{ "membershipId" }`, answers 204. **The client names one of its own memberships and never an
  organization**, so the SPEC's sentence ("no organization id in a path, query string, body or header") holds without an amendment. The organization is
  read from the row, among the memberships of the person signed in.
- `SwitchOrganization`, one transaction: identity `FOR SHARE` as a sign-in does; the current session again, still active; the membership `FOR SHARE`, active;
  retire the old row acting for its organization; insert the new one acting for the other. **The new row keeps the old one's expiry**: a switch
  proves nothing, so it may not prolong a sign-in. Then the cookie's id is regenerated.
- Absent, another person's and suspended all answer the same 404 `membership-not-found`. Switching to the active one is a 204 that writes nothing but the choice.
- The realtime cookie is **cleared**; the client asks for another. Discarded: minting it here, which would make Session know every feed. An open stream of the
  previous organization can live up to 15 minutes (mt-10), and delivers only what the person may still read there.
- `ordinary` in `api/.credential-proof-policy`: it creates, replaces and destroys no credential and decides nobody's authority; the roles
  reached are already this person's, and the same sign-in could have opened either. What it costs: a stolen session reaches every organization of
  the person and not one. That goes to `PRODUCTION_SECURITY_CHECKLIST.md` §7.
- `/sessions` and `revoke-others` stay about the person, in every organization: they are how the owner of the account evicts an intruder.
  A change of roles or a suspension retires only the sessions of that organization.

## 4. Sign-in with several, and the open tab

- Password and code first, as today. Then, among the **active** memberships: the only one; else that of the person's latest session, if still
  active; else the oldest. In the last case `/me` says `chooseOrganization: true` until they switch or confirm, and mt-13 shows the chooser.
  Discarded: a sign-in that stops half way to ask, because it is a second kind of session to defend, or it asks for the password and a single-use
  code twice.
- "Latest" is the latest opened, read from `iam_session` by the proven person. A session that still owes the choice
  (`choice_owed`) does not count. Once those rows are pruned it falls to the chooser.
- No active membership: the uniform 401 before the password is verified; `account-suspended` is told only to who redeems a recovery
  secret. An account of no organization keeps the refusal of today.
- **The tab guard.** The HTTP client sends `X-Session-Tag` with the tag its `/me` answered, a digest of the session's id. A request whose session is another answers 409
  `active-membership-changed` before the controller, and the client reloads the document. The header is only compared, never used to choose.
  It names the session and not the membership: a second sign-in to the same organization is another session too, and no id of a membership goes on every request.
  It also catches a tab left open by another person on the same browser.
  Cost: one header on each request, and one more problem type. Images and streams cannot send it, and they only read.
  Absent, a write is refused to somebody with more than one active membership and admitted to everybody else, and a read is admitted. Signing in, signing
  out and switching are never refused. A PWA test holds that nobody but the client calls the API.

## 5. Administrators, locks and alerts

**The last administrator, per organization:** at least one membership `ACTIVE` with `ADMIN` whose identity is `ACTIVE`.

**Its lock.** Today it reads the members without a lock and then locks the administrators' identities in order. The reason written there, that a person is
a member before they are ever active, stops being true. Read closely, a missed newcomer only makes the count too small, which refuses
and does not drain; but two acts that took different sets can lock the same rows in opposite orders, and deadlock. Proposed: the
**organization's own row, `FOR NO KEY UPDATE`**, as the one lock of "who administers this organization", taken by every act that can remove an administrator. The
count is a plain read made after it. It conflicts with itself and not with the foreign keys' `KEY SHARE`, so nothing else waits.
Discarded: locking the set of memberships, which keeps the ordering rule and the newcomer.

**Order, for everybody:** invitation, organization, identity, its token or factor, membership, session, and then publishing (the checkpoint row). Several
organizations go ascending.

| Act | Takes |
| --- | --- |
| roles, suspend | organization, identity, membership, sessions (of that organization, from the second pull request) |
| reinstate, an invitation with `ADMIN` | organization, identity, membership |
| deactivate, erase | (erase: invitations) organization, identity, policy, sessions |
| unlock, second-factor reset | identity, policy (and factor, sessions) |
| accept | invitation, identity, membership |
| switch, sign-in | identity shared, membership shared, session |

**Belonging is asked again under the lock**: the membership is read `FOR UPDATE`, or for an account act its existence is read after the identity's lock. The check in the
controller stays, to answer 404 before spending anything.

**The erasure by the operator** refuses somebody who is `ADMIN` in any organization, as today, without naming which to anybody but the operator.

**Alerts.** Handover claim confirmed: `AlertAdministratorsOfLockouts` calls `of()` with no `catch`, so one person with two memberships ends the tick for
everybody, on every tick that draws them first. Proposed: one delivery path.

1. The tick turns each lockout still to be told into one owed alert **per organization where the person is an active `ADMIN`**, with the discharge of the lockout, in one
   transaction. Each person in a transaction of their own, and a fault moves on to the next.
2. `DeliverOwedAdministratorAlerts` sends each inside its organization. It already serves in order, puts off what fails and survives one bad row.
3. An alert written with nobody in context (a second step that locks at sign-in, the operator's reset) carries no organization and is fanned out the same way.

A mailbox that fails in B no longer keeps A from hearing, nor the reverse. The mail still names no account.

## 6. Accepting an invitation

`POST /backoffice/invitations/accept` keeps its path and its token. After the token is verified under the lock, and with the address locked:

| The address | The body | What happens |
| --- | --- | --- |
| nobody's, or an identity that never had a credential (`INVITED`, `REVOKED`) | `password` | the identity is created or activated, then the membership |
| a person with a credential | `currentPassword`, and `code` when a factor is enabled | both are verified against theirs; only the membership is added |
| a person with a credential | `password` | 409 `invitation-for-existing-account`; nothing is written; the page asks for the password they have |
| `DEACTIVATED` | either | the same opaque refusal as a dead link |

- **The link alone never takes over an account.** It proves the mailbox, which is enough where there is no credential and not where there is one.
- One proof, whether or not the browser is signed in. Discarded: accepting with the live session, which is a second path to defend and may be somebody
  else's; and signing in first, which a person whose only membership is suspended cannot do.
- The proof is `ProveActorPassword`, after spending `InvitationAccountProofThrottle` for that person: a budget of this route's own, so a link cannot spend the owner's. The 409 tells that the account exists to
  whoever holds the link, who reads that mailbox, and never to whoever invited.
- Stays `anonymous` in the credential registry, with its reason rewritten; the gate does not look inside, so the three refusals have functional tests.
- Then this device is signed in to the organization of the invitation, `SecondStep` stated as what was proven.
- `USER_JOINED` and `USER_ROLES_GRANTED` are written now, about the person, for both kinds.

**The typed address** is stored in clear, canonical, and `#[SensitiveParameter]` wherever it is passed. It is compared on each invitation, which
encryption would prevent, and `identity_user.email` is in clear beside it. It and the roles go when the invitation ends:

- accepted or revoked: nulled in the same write;
- expired: still listed and resendable, as today; 30 days after, a daily sweep marks it `EXPIRED` and nulls the address (sweep connection, one ordered statement that skips a row somebody holds);
- the operator erases the person (`identity:gdpr:erase-subject`, by their id, by the id of a pending row, or with `--by-address`): deleted in every organization, one at a time;
- an administrator erases the account: this organization's go; **another organization's pending invitation stays**, because it is that organization's data and the
  administrator must not affect it. It ends by itself. Director's, pending the owner.

`PersonReferenceSource` of the invitations counts accepted rows only: a pending id denotes nobody.

## 7. The oracle

| | Known and fresh | Test |
| --- | --- | --- |
| answer and mail | the same, mt-8 | kept |
| list | a pending row comes from the invitation: address typed, roles asked, `INVITED`, its own dates, no avatar, no factor | one of each, compared field by field except id and address |
| trail | `INVITATION_CREATED` and `USER_ROLES_REQUESTED`, about the invitation and not a person | the same |
| time | the same statements; the only read of an identity asks whether **this** organization has a member with that address | 200 of each, three runs, against 92.0 and 96.4 ms |

422 on inviting again: only when this organization has a pending invitation to that address or a member with it. Both are its own data. An address whose
invitation ended can be invited again; today it is refused for ever.

**The register** has to page members and pending invitations together, and the search engine admits one `FROM`. Hence the view, mapped read-only, with a schema listener
so `make db.diff` stays empty. Discarded: a list of invitations apart, which is cleaner and changes the console, its filters and two routes.

## 8. Every caller that assumed one membership

Each was checked in the code; `findByUserId()` does throw on two.

| Caller | Becomes |
| --- | --- |
| `DoctrineMembershipRepository::findByUserId()`, `soleOf()`, `FindUserOrganizationId` | deleted; `membershipsOf(person)` answers all |
| `save()` turning any unique violation into `UserAlreadyMember` | only the unique by its name |
| `SessionMintingSuccessListener` | section 4 |
| `GrantMembership` | refuses only a second membership in the same organization; takes roles |
| `SendInvitation` | grants nothing |
| `RevokeInvitation::pull()`, which purges every membership of the person | revokes the invitation and nothing else |
| `GiveAccountToOrganization` | grants with `--role` |
| `CreateInitialAdministratorCommand` | unchanged; `ProvisionOrganization` still refuses a second organization |
| `AlertAdministratorsOfLockouts`, `DeliverOwedAdministratorAlerts` | section 5 |
| `RecordIdentityAudit` | below |
| `FulfilIdentityErasure`, `PurgeUserMembership` | under the policy there is one; the operator's goes through each |
| `DbalOrganizationPeople` and its withdrawn identities | members and pending invitations; the clause of the withdrawn goes |
| `DbalAccountsOfNoOrganization` | also lists the old `INVITED` and `REVOKED` identities, which no organization sees any more |
| `RevokeAllSessions`, `RevokeOtherSessions`, `EvictOtherSessions`, `MySessionsController` | all organizations when a credential changes; a new one for a single organization |

**An audit row about a person of two organizations (OQ-7):** the organization in context, if there is one; else the person's, if it is the only one; else
**nobody**. A failed sign-in, a lockout, a password reset or a recovery names no organization, and a copy to each would show one the
activity in another. An organization stops seeing those rows of somebody who joins another; that is a residual for the ADR.

## 9. Gates

- G3: a third seed, one person in both organizations with different roles, over every tenant-scoped route: signed in to A it reaches A's rows with A's role. Both
  `until mt-12` go. The switch route is probed with a membership of somebody else.
- G1: `membership` and `iam_invitation` lose and change their global uniques. The view needs a class of its own.
- `NAMES_THE_SCOPE`, `.tenant-bypass-allowlist`, `.route-manifest.json`, `.credential-proof-policy`, `.persistent-transport-policy` (`Organization.Membership`, person,
  unrouted), `.audit-resource-types`, `.person-reference-policy`, `.person-address-parameter-policy`, `openapi.json`.
- `AdministratorSetLockStatementGateTest` is rewritten for the new lock.
- No path in production creates a second organization.

## 10. What the PWA receives

`/me` adds `memberships: [{ id, organizationName, active }]` and `chooseOrganization`; `roles` and `permissions` keep their names and become the active
membership's. In the PWA here: the guard, the reload, the acceptance page's second form, reinstating somebody suspended, the text of the new refusals. The
switcher and the chooser are mt-13's. Types are generated; the new fields are `Tolerant`, for a page and an API of different releases.

## What each route becomes

| Route | Becomes |
| --- | --- |
| `POST /backoffice/login` | same shape; section 4 |
| `GET /me` | two more fields |
| `POST /sessions/switch-organization` | new, `ordinary` |
| `GET /sessions`, `revoke-current`, `revoke-others` | unchanged |
| `POST /backoffice/invitations` | same shape; writes an invitation only |
| `POST /backoffice/invitations/accept` | two more optional fields; section 6 |
| `GET /backoffice/users`, `/{id}` | same shape; roles, status and dates of the membership, or the pending invitation |
| `PATCH /backoffice/users/{id}/roles` | the membership |
| `PATCH /backoffice/users/{id}/status` | the membership; `ACTIVE` admitted; `DEACTIVATED` under the policy |
| `POST …/unlock`, `…/second-factor/reset`, `DELETE …/{id}` | under the policy; deleting a pending row deletes the invitation |
| `POST …/invitation/resend`, `…/revoke` | same paths; the invitation only |
| `GET` of the organization's members | roles from the membership |
| reset, recovery, change of password, second factor, avatar, preferences | the person's, unchanged; the sign-in after them picks the organization by section 4 |

## Who touches these tables with nobody in context

| Process | Connection | Organization | Test to write, as the runtime role |
| --- | --- | --- | --- |
| admission and its membership | application | proven session, then the session's own | `ActiveMembershipFunctionalTest` |
| sign-in, reset, recovery | application | memberships of the proven person | `SwitchOrganizationFunctionalTest`, `RecoverUnderAnotherSessionFunctionalTest` |
| the switch | application | proven person, then each of the two | `SwitchOrganizationFunctionalTest` |
| acceptance | application | the invitation's | `AcceptWithAnExistingAccountFunctionalTest` |
| both alert sweeps | application | each one of the person | `WorkWithNobodyInContextFunctionalTest` |
| the end of expired invitations | sweep | all, one statement | the same |
| `identity:gdpr:erase-subject` and its re-sweep | application | each, ascending; by address too | `InvitingAPersonBeingErasedFunctionalTest` |
| reconciler, `identity:membership:missing` | sweep | all | theirs |
| `identity:membership:grant`, `iam:invitation:*` | application | `--organization` | theirs; exit is not 0 when nothing was done |

## Acceptance criteria and their tests

In the first column, the pull request that owes it.

| | Criterion | Test |
| --- | --- | --- |
| 1 | roles copied and restored; `up`, `down`, `up`; each refusal of `down()` | `MembershipRolesMigrationTest` |
| 1 | the previous image cannot read an identity over the new schema | its `SELECT` names a column that is gone; the image was not run |
| 1 | a demotion, suspension and removal act on the next request, with the session alive | `ActiveMembershipFunctionalTest` |
| 1 | no permission without a bound membership | `PermissionVoterTest` |
| 1 | two last administrators of one organization, both orders; a demotion against a suspension; whoever acts loses `ADMIN` while waiting | `AdministratorsOfTwoOrganizationsRaceFunctionalTest`, two processes |
| 1 | a suspended person's new password is saved, and they read why they are not signed in | `password_reset.feature`, `resetWithoutAccess.test.tsx` |
| 2A | roles of the active membership in each organization | `OnePersonOfTwoOrganizationsIsolationTest` |
| 2A | absent, foreign and suspended answer the same bytes to a switch; a switch keeps the expiry, retires the old row, changes the cookie's id, clears the realtime cookie | `SwitchOrganizationFunctionalTest` |
| 2A | a switch against a revocation, a suspension, a deactivation and another switch | `SwitchOrganizationRaceFunctionalTest`, two processes |
| 2A | last opened, chooser, only active ones | `SwitchOrganizationFunctionalTest`, `ChooseSignInOrganizationTest`, `OrganizationsLastOpenedFunctionalTest` |
| 2A | nothing lists memberships before the second factor | `LoginSecondStepFunctionalTest` |
| 2A | a stale tab is refused, and reloads | `SwitchOrganizationFunctionalTest`, `FetchHttpClient.sessionTag.test.ts` |
| 2A | a logo the browser holds is not shown in the other organization | `switch-organization-real-api.spec.ts`, in a browser |
| 2A | administrator of A and B: demoted in A, B is untouched | `PersonOfTwoOrganizationsFunctionalTest` |
| 2A | the refusal names no organization and is audited; the four acts against a membership granted meanwhile | `PersonOfTwoOrganizationsFunctionalTest`, `SwitchOrganizationRaceFunctionalTest` |
| 2A | one person with two memberships does not end the alerts of the others; each organization hears | `PrivilegedLockoutAlertFunctionalTest`, `OwedAdministratorAlertFunctionalTest` |
| 2A | plans: person's memberships, latest session | `PeoplePlanFunctionalTest` |
| 2B | an act on the account against an acceptance elsewhere, both orders | `AccountActAgainstAnAcceptanceElsewhereFunctionalTest`, two processes |
| 2B | list, trail and statements the same for a known address and a fresh one | `TenantIsolationHarnessTest` (`anInvitationOfAPersonKnownElsewhereIsListed`), `invitation_create.feature` (27 statements in both) |
| 2B | the link alone changes nothing on a known account; wrong password; wrong code; spent budget | `AcceptWithAnExistingAccountFunctionalTest`, `tokenActionScreen.test.tsx` |
| 2B | A erases or withdraws while B's invitation is live, and B's is accepted | `InvitingAPersonBeingErasedFunctionalTest`, `InvitingOneAddressFromTwoOrganizationsFunctionalTest` |
| 2B | the address is gone after each of the four ends | `InvitationTest`, `DbalExpiredInvitationsTest`, `InvitingAPersonBeingErasedFunctionalTest`, and the `CHECK` of the table |
| 2B | the end of expired invitations; `iam:invitation:*` with `--organization` | `DbalExpiredInvitationsTest`; `InvitationCliFunctionalTest`, `CommandTenantFunctionalTest` |
| 2B | plans of the register over pending invitations, by each sort | `PeoplePlanFunctionalTest` |
| 2B | the `until mt-12` marks of the isolation registry are gone | `TenantIsolationPolicyGateTest` |

## Two pull requests, as planned; the second became 2A and 2B

1. **Roles and status on the membership**: first migration, sections 1, 2 and 5, the per-request read. Membership stays unique by person and invitations stay as
   they are, with their roles written on the membership they already create. The policy is there and always allows. `main` is correct with one organization.
2. **Several memberships**: second migration, the switch, the sign-in, the guard, invitations, G3.

Why: the first moves an authority and is the one that may need reverting alone; the second opens what mt-11 waits for. The debt of mt-12 closes with the second.

## Open questions, as they were asked

1. **A person exists from acceptance, not from the invitation.** Recommended: yes. The rest of the plan assumes it. With a no, sections 1 (second migration), 6 and 7 are
   rewritten over the fallback column of the table.
2. **An administrator's act on the account of somebody who also belongs elsewhere** (the owner's; answered 2026-12-29, see the table above). Recommended and built: refused, with the one bit it reveals. Confirm that the
   operator's commands stay outside the rule.
3. **Another organization's pending invitation survives an administrator's erasure** (the owner's: whose data it is). Recommended: yes, until it ends by itself.
4. **`membershipId` in the switch's body and in the guard's header.** Recommended: it is the person's own row, compared and never trusted. If the SPEC's rule is
   meant to cover it, the switch has no way to say where to.
5. **No half sign-in for the chooser**: the oldest membership opens and the page asks. Recommended.
6. **Lifting a suspension**, which nobody can do today. Recommended: yes; without it a mistaken suspension ends in an erasure.
7. **Two pull requests.** Recommended.

## Known limits to record

- §7: the bit of the refusal; a stolen session reaches every organization of the person; realtime for up to 15 minutes.
- ADR: rows about a person of two organizations that are nobody's; the id of a pending row changes when a known person accepts.
- `authorization-model-boundaries` D2 to D5, `identity-invitation-lifecycle` D2, D3, D5, D8 and D13, and `tenancy-model` D16 and D17 are amended by the pull request that makes each true.

## Falsified, in the first pull request

| Removed | Red |
| --- | --- |
| the refusal of a suspended member on each request | `ActiveMembershipFunctionalTest`, `ActiveMembershipListenerTest` |
| the lock of the organization's row | the race of the last two administrators |
| the renewal of the realtime cookie after a role is lost (seen before it was written) | `RealtimeCookieEndsWithTheSessionFunctionalTest` |
| the second question to whoever acts, or asked before the lock and not after | the races where they lose `ADMIN` meanwhile |
| the lock call of the administrator directory | 12 of the 14 races |
| in `down()`, the lockout given back; the reset of who is no administrator | `goingBackOwesTheAlertsInFlightAgain…` |
| the refusal of a role the policies filter; the comparison after the copy | one migration test each |
| `hold()` refusing when it locked nothing | `DoctrineOrganizationRepositoryTest` |
| the question to `AccountActPolicy` in the erasure | `FulfilIdentityErasureTest` |
| the predicate on the organization in `DoctrineOrganizationPeople`, `DoctrineUserSearchRepository` or `DoctrineOrganizationMemberSearchRepository` | with the runtime role freed of the policies, 3, 4 and 5 tests; with the policies on, none: each is enough alone |
| either predicate of `DoctrineMembershipRepository` | its test, with the policies on and off |

## Verification of the first pull request

| Command | Exit | Result |
| --- | --- | --- |
| `make php.unit` | 0 | 8794 tests, 19 skipped, with the event log's story merged; after it, only the shape of tests and one `if` changed, and the tests of identities, organizations and the gates ran again |
| `make php.behat` | 0 | 786 scenarios |
| `make php.stan`, `php.md`, `php.cs.dry-run`, `php.deptrac` | 0 | |
| `make -k php.quality.dry-run` | 2 | one red member left, `composer.check.missing-deps`: the local container has no `apcu`; CI arbitrates it |
| the migration down and up over the seeded people | 0 | the same 14 memberships, by a hash of status and roles |
| `make db.diff` | 2 | "No changes detected", which that command reports as an error |
| `npx vitest run`, ESLint, `lint:graph`, `tsc`, Prettier | 0 | 4168 tests, 1 skipped |

Not run here: the browser suite, which CI runs, and a deployment on a real server. The seed of that suite was run on its own.

## Review of 2B

Four reviewers read `a42906c8`: Blind Hunter, Edge Case Hunter, Acceptance Auditor and one on security. No GRAVE. Applied on the same pull request:

- **An invitation told whether an address had an account**, by the id that stayed or changed on acceptance. Whoever joins now always has another id.
- **A link could spend the owner's budget** to prove the password. The accept page has its own.
- **The refused proof was nobody's in the trail**, or was attributed to a session that happened to be in the browser. It is about the account and has no actor.
- **A link out of attempts was called dead.** It answers 429 to whoever holds all of it, and the page says to wait.
- **The invitations of others outlived every way to find them** once an administrator had erased the account. The operator erases by address.
- Withdrawing and inviting again refilled the budget to send; the bootstrap command left a pending invitation behind; the daily end waited for a row
  somebody held; the page left somebody with an account no way to say so.
- The deployment guide said that erasing with the previous image answers 500. It was run over the migrated schema: it reports success and leaves the invitation, address included.

## Falsified, in 2B's review round

| Removed or changed | Red |
| --- | --- |
| the fresh id: register with the pending one | 8 cases of `WhetherAnAddressHadAnAccountFunctionalTest` |
| the route's own budget: the owner's instead | 2 of `AcceptWithAnExistingAccountFunctionalTest` |
| the row about the account; the anonymous actor on the routes that answer before anybody is known | `AcceptWithAnExistingAccountFunctionalTest` |
| the invitation in a row that is nobody's | `AcceptInvitationTest` |
| the check that the whole link opens before the 429; the 429 itself | `AcceptWithAnExistingAccountFunctionalTest`, `invitation_accept.feature` |
| the end of the pending invitation in `organization:administrator:create` | `BootstrapCommandsTest` |
| the exclusion of the invited in `identity:membership:missing` | `AccountsOfNoOrganizationFunctionalTest` |
| `SKIP LOCKED` in the daily end | `DbalExpiredInvitationsTest` |
| each of the three parts of the erasure by address | `EraseSubjectByAddressFunctionalTest` |
| the hold of the address in the erasure by address, and in the acceptance | `EraseSubjectByAddressFunctionalTest`, `AcceptInvitationTest` |
| the budget to send again by address: by the pending id, or without the organization | `InvitationResendThrottleTest` |
| the name of the organization in the mail | `SymfonyInvitationEmailSenderTest` |
| the ceiling of the current password | `AcceptInvitationRequestTest` |
| on the page: the wait, "I already have an account", already a member, a session not confirmed; the words for a pending row | `tokenActionScreen.test.tsx`, `userEraseControl.test.tsx` |

## Second read of 2B

One hostile read of `a42906c8..796de04f`. No GRAVE. Applied in the same push as the merge of `main` at `364db351`:

- **An erasure by address with no account left no evidence.** It writes `GDPR_ERASURE_EXECUTED` with the count of invitations, in the same transaction and
  with neither the address nor a digest of it. With nothing found it writes nothing.
- **`--by-address` read no pipe under `--no-interaction`, `--quiet` or `--silent`.** It reads a line of it now, and `--quiet` still says why it failed.
- The prompt hides the address. An address nobody knows is a warning, and an administrator refused by address is named by id and organizations.
- **A password refused while the rows were held was recorded nowhere.** It goes through the same record, once the transaction is undone.
- The texts said that the budget of a link stops guesses at its secret. The secret's 256 bits do; the budget bounds hashing and proof.
- The page: a way to sign in when the session cannot be confirmed; coming back from the account form empties and focuses the password.

Dismissed: a live link to an account deactivated meanwhile hears "wait" and, later, that it is dead.

| Removed or changed | Red |
| --- | --- |
| the evidence row; the condition that something was erased | `EraseSubjectByAddressFunctionalTest`, one each |
| the reading of a pipe by a run that cannot be asked; the reason under `--quiet`; the warning; the id of a refused administrator | `EraseIdentitySubjectCommandTest`: 3, 1, 1, 1 |
| the record of a refused password | 3 of `AcceptWithAnExistingAccountFunctionalTest`, 1 of `AcceptInvitationTest` |
| the link to sign in; the focus; the emptied password | `tokenActionScreen.test.tsx`, one each |
| the words of the proof step and of the final notice for a pending row | `userEraseControl.test.tsx`: 4, 1 |

That the prompt shows nothing was seen on a real terminal, typing an address, and no test holds it.
