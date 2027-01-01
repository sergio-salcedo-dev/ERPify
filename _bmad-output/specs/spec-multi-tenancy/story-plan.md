# Story plan

Twenty-one stories. Sizes: S up to a day, M two to three days, L about a week. **AP** marks a story that owes a
recorded adversarial pass besides the three review layers; eighteen of twenty-one do, because the epic is
authorization. Gates G1 to G5 are defined in `isolation-gates.md`.

## Order, dependencies, blocks

| Id | Title | Size | AP | Needs | Blocked on |
| --- | --- | --- | --- | --- | --- |
| mt-1 | Tenancy ADR, tenant context, entry-point and table registries | M | yes | PR #1413 | none |
| mt-2 | Two-tenant isolation harness over the route manifest | M | yes | mt-1 | none |
| mt-3 | Bank scoped end to end | L | yes | mt-2, PR #1418 | none |
| mt-4 | Runtime database role and row-level security, proven on Bank | L | yes | mt-3 | none |
| mt-5 | Bank accounts and their evidence | M | yes | mt-4 | none |
| mt-6 | Documents | L | yes | mt-4 | none |
| mt-7 | Images | M | yes | mt-4 | none |
| mt-8 | Identity plane, invitations and administrator invariants per organization | L | yes | mt-4, PR #1417 | none |
| mt-9 | Tenant-scoped audit trail | L | yes | mt-4 | none |
| mt-10 | Realtime topics per organization | M | yes | mt-3, mt-5 | none |
| mt-18 | The event log per organization | L | yes | mt-3, mt-5, mt-8, mt-9 | none |
| mt-19 | No event is lost to a late commit | M | yes | mt-18 | none |
| mt-11 | Provision further organizations; two-organization fixtures; operations record | M | yes | mt-5 to mt-10, mt-12, mt-14, mt-18 | none |
| mt-12 | Several memberships per person and roles per membership | L | yes | mt-8, mt-9 | none |
| mt-13 | Organization switcher in the PWA | M | no | mt-12 | none |
| mt-14 | Removal of a person from one organization | L | yes | mt-9, mt-12 | none |
| mt-20 | No organization retires an account | M | no | mt-11, mt-12, mt-14 | none |
| mt-21 | A restore says what it undoes, in every organization | M | no | mt-11, mt-14 | none |
| mt-16 | Platform operator principal | L | yes | mt-11 | OQ-9 |
| mt-17 | Platform screen: list and register organizations | M | yes | mt-11, mt-16 | none |
| mt-15 | Closure: nothing left unscoped | S | yes | all but mt-16 and mt-17 | none |

**Parallel:** mt-1 then mt-2 then mt-3 then mt-4 are serial (the skeleton). After mt-4: mt-5, mt-6, mt-7,
mt-8 and mt-9 run in parallel, one bounded context each; they meet only in the three registries, one line per
table or route, and in `api/.person-reference-policy`. mt-10 can run beside mt-6 to mt-9, and mt-18 beside mt-7, mt-10 and mt-12. mt-19 follows mt-18 and mt-11 does not wait for it. After all of mt-5 to mt-10, mt-12, mt-14 and
mt-11 are serial, in that order: neither of the first two needs a second organization outside tests, and mt-11, which
registers one, waits for both. mt-13 follows mt-12. mt-16 then mt-17 follow mt-11. mt-15 follows every
isolation story and does not wait for mt-16 and mt-17, which wait for OQ-9; a route or table they add is isolated in their own change.

**Shippable alone** (how it was until mt-15 removed the marks): until a context's story lands, its tables read `unscoped until mt-N` in G1, the clauses of its
routes `until mt-N` in G3 and its commands and handlers in G4; the three lists only shrink. With one organization per
installation, an unscoped context leaks nothing, so `main` is safe at every step. What refuses a second one today
is `ProvisionOrganization`. mt-11, which makes it possible outside tests, therefore depends on every isolation
story (mt-5 to mt-10 and mt-18), on mt-12 and on mt-14, and refuses to provision one while any of the three lists holds a line that owes
something: `unscoped`, `no policy until` or a probe's `until`.

## Acceptance per story

### mt-1. Tenancy ADR, tenant context, registries

- `docs/adr/tenancy-model.md` records the owner's answers to OQ-1 to OQ-8 with discarded alternatives, linked
  from `identity-invitation-lifecycle` D2 and `docs/index.md`.
- `TenantContext` port in `Shared`; set from the admitted session row on each request, from `--organization`
  in a console command, from a stamp on a consumed message; cleared at the end of each. Test: two consecutive
  requests and two consecutive messages in one process, the second without a tenant, see none.
- A message dispatched under an organization is handled under it; a tenant-bound handler receiving no stamp
  fails to the failure transport. Test names: `TenantStampPropagationFunctionalTest`.
- G1 and G4 exist with every one of the 29 tables and every command, handler and schedule message classified;
  `make php.lint.tenancy` is in `php.quality` and `php.quality.dry-run`; each direction is falsified on the
  tree and the falsifications are listed in the story file.
- The organization id travels in the log context beside the correlation id.
- No table changes.

### mt-2. Isolation harness

- G3 registry holds all 72 routes; completeness and staleness against `api/.route-manifest.json` are red on a
  planted route and on a removed one.
- Two organizations are seeded through domain factories with sentinel rows.
- Probes 1 to 5 run from data providers; UUID body properties are derived from `api/openapi.json`.
- Falsification: with Bank unscoped, the bank probes are demonstrated red when their clauses lose `until mt-3`, and
  that output is recorded; the marks then return.
- A second organization exists only in tests; no production path can create one yet.

### mt-3. Bank

- One reversible migration: `bank.organization_id` as in `cross-cutting.md`, uniques on
  `(organization_id, name_normalized)` and `(organization_id, short_name)`, tenant-led variants of the two
  keyset indexes; `bank_count` keyed by organization.
- `Bank::create()` takes the organization; the repository loads by `(organizationId, id)`; search, sort and
  the base query bind `:organizationId`; `KeysetBaseQueryRequestInvarianceGateTest` and `KeysetBaseQueryScopeTest` stay green.
- `event_store.tenant_id` is written for bank events; the stream uniqueness, now armed, is handled; the banks
  projector totals per organization and `event:projection:rebuild` reproduces it.
- `TENANT_SLOT` is the session organization; a cursor of A is refused under B.
- The bank-changed mail goes to administrators of the row's organization only.
- G2 exists and covers Bank; G3 owes this story no clause any more. Beyond the eight bank routes they are the `cursor`
  of every list on the shared engine, which `TENANT_SLOT` settles at once (members, accounts, documents and users; the
  audit timeline has a fingerprint of its own, mt-9's), and an account route naming another organization's bank, in
  its path or its payload. The ninth bank route, the realtime authorization, is mt-10's.
- Plan test over a seeded, `ANALYZE`d two-organization population shows the tenant-led index in use.
- `api/.person-reference-policy`, `docs/architecture-api.md`, `docs/rules/database.md` updated.

### mt-4. Runtime role and row-level security

- An owner role runs migrations; the application, both workers and both test lanes connect as a runtime role
  that is neither superuser nor `BYPASSRLS`; compose (dev, prod, rehearsal), CI and `docs/deployment-guide.md`
  carry it; `PRODUCTION_SECURITY_CHECKLIST.md` gains the role and its rotation.
- A DBAL middleware sets the organization on the connection from `TenantContext` and clears it with the
  context.
- Policy on `bank` and `bank_count` with forced row security. G5 presence, efficacy and reset are green; the
  reset test runs through a FrankenPHP of its own, one worker in `prod` mode: the development stack closes the connection
  between requests and would be green for the wrong reason.
- Platform sweeps use a second, named connection on a bypass role; every service holding it is listed in
  `api/.tenant-bypass-allowlist` and nothing reachable from a controller is.
- `make db.test.prepare`, `make db.test.reset` and `FixturesContext` work under the split.
- The isolation harness reads and empties every organization's rows through the owner's connection:
  `TenantRows::owner()` returns it. Under the runtime role its snapshots would come back empty, which the harness
  reports as a row that was not there to compare.
- Stop condition: if the reset cannot be made reliable the epic stops and returns to the owner. Going on with the
  explicit predicate alone would drop the database half of what the owner decided (OQ-2).

### mt-5. Bank accounts and evidence

- `bank_account` and `bank_account_evidence` carry the organization; IBAN unique per organization; an account
  cannot name a bank, nor evidence a document, of another organization (G3 probe 4).
- `bank-account:gdpr:erase-subject` takes `--organization`; the encryption scope is unchanged.
- G3 owes this story no clause any more (the account routes, less what mt-3 settled, the evidence's document, mt-6's,
  and the realtime authorization, mt-10's); policies added; plan test for the keyset indexes as the runtime role. The
  trigram index on the holder's name is dropped: its operators are not leakproof, the policy is applied before them, and no
  reader behind it ever used the index. An account goes on checking that its bank is the
  organization's own before it is written: the foreign key alone sees every bank.

### mt-6. Documents

- `document`, `document_series`, `document_custody`, `upload_intent` carry the organization, set on insert and
  never updated; idempotency keys unique per organization.
- G3 owes this story no clause any more: the nine document routes, a version filed on another organization's series
  included, and the document an account's evidence names. Declare and the content `PUT` already pass, because an upload and its idempotency key belong to
  the person who declared it; they must go on passing when the key becomes the organization's.
- The scan sweep, reaper, completion sweep, ledger replay and storage probe are `platform` in G4 with their
  bypass lines; `make php.lint.document-custody`, `php.lint.documents-ingest`, `php.lint.replay-erasure` and
  `php.lint.crypto-read-boundary` stay green with no new sanctioned mutation.
- Storage keys unchanged; `docs/adr/documents-custody-log.md` gains the tenancy decision.

### mt-7. Images

- `image.organization_id`; `GET /images/{imageId}` answers an image of another organization as absent;
  `docs/adr/image-read-route-contract.md` D1 amended; the bank logo and avatar write paths stamp it.
- An avatar is a person's and its row is of no organization (`docs/adr/tenancy-model.md` D18): the shared route answers
  it as absent and the person's own route serves it.
- The through-Caddy probes (`BankLogoThroughCaddyTest`, `UserAvatarThroughCaddyTest`) still own only their rows.

### mt-8. Identity plane and invitations

- G3 owes this story no clause any more: ten `/backoffice/users` routes and `backoffice_invitation_create`;
  the other two, which set and remove an avatar, act on the caller alone. They list and act only on identities
  with a membership in the caller's organization; another organization's user id is absent (G3).
- Invitations: creation, resend, revoke and the three CLIs act within one organization; inviting an address
  that belongs to another organization's member answers exactly as a fresh address does. It may write rows of the
  inviting organization that name that person, and changes nothing of the other organization's.
- Accepting an invitation, resetting a password or redeeming a recovery secret while another organization's session
  is live: the invitation's organization decides what is written and never the one in context. Test: a session of A,
  an invitation of B, and every row the acceptance writes is B's.
- The last-administrator invariant and `ActiveAdministratorDirectory` are per organization; lockout and owed
  administrator alerts go to the administrators of the locked person's organization.
- `membership` gains its policy and loses the clause that owed it in G1. A sign-in reads it before it knows the
  organization, so a second policy, for reads alone, shows the rows of the one id the caller has proven; the sweep's
  role cannot serve it, since the server process has no credential for it. The same holds for a session and an invitation.
- `iam_session` and `iam_invitation` gain the foreign key to `organization` and an index led by it, and lose their
  owed suffix in G1; `iam:invitation:create` reads the organization in context, and resend and
  revoke declare `--organization`. The two organization routes read
  `TenantContext` instead of `ResolveCallerOrganizationId`.
- `make php.lint.credential-proof` stays green; the concurrency test that drains an organization to zero
  administrators is repeated with two organizations.

### mt-9. Audit trail

- `audit_log.organization_id` nullable, stamped by the single writer; rows written before the migration are
  backfilled from the sole organization by the migration when an account did them, they describe a change or they are
  about a member; the rest name nobody and stay so (OQ-7).
- Timeline, record history and every filter are tenant-scoped, and the timeline's own cursor fingerprint carries the
  organization; G3 owes this story no clause any more, over the three audit routes, the export among them. A row with
  no organization is returned to no organization, by list, by detail or by export.
- Tenant-led indexes with a plan test. `idx_audit_log_action_trgm` goes by mt-5's rule, and `contains` reads the
  organization's distinct actions first. `AuditPruneStatementGateTest`, `SanctionedLogMutationGateTest`,
  `php.lint.audit-evidence` and `php.lint.audit-resource` stay green; `docs/adr/audit-activity-log.md` updated.

### mt-10. Realtime

- Both realtime authorize routes lose their mark in G3. Topics carry the organization; the authorize routes issue a cookie for the session organization's topics
  only; the publisher reads the organization from the event. `Shared/Realtime` owns the topic, the publisher and the cookie.
- Test: a subscriber of A receives nothing when B's bank changes (hub-level, not a mock).
- PWA subscriptions use the topic the API returns; `make pwa.quality` green.

### mt-18. The event log

- `event_store.tenant_id` has a foreign key to `organization`, and one constraint says which aggregate types may have none. A gate
  compares it with the event classes both ways. Shown red once with an event class of an unlisted type of nobody in `api/src`, not kept.
- A policy per command: an organization reads its own events and nobody those of nobody; an insert names the organization in context or
  nobody; only an erasure rewrites, and only rows that name the person.
- The catch-up from a request, from a worker and the rebuild apply every organization's events in the order of the log, whoever is in
  context. The previous image's statement is shown to lose none over one organization; over two it does, so that image is forbidden there.
- The erasure and its re-sweep rewrite a person's rows in two organizations and in none, by the indexes, with an administrator in context.
- No version repeats in a stream of an organization. The set of sanctioned mutations does not grow.

### mt-19. No event is lost to a late commit

- The defect, reproduced and older than this epic: `sequence` is taken at the insert and seen at the commit, so an event whose
  transaction commits after a later one has been projected stays below the checkpoint and is never projected.
- The page stops below what an open transaction appended: the append holds a shared advisory lock on the last `sequence` given out. The
  id of the transaction with the snapshot's `xmin` was measured and loses events; an exclusive lock makes every writer wait.
- A transaction that appended and stays open is reported, and the guide says how to end it and how to repair what was lost before.
- A scheduled catch-up is part of it, so an event held back is projected without waiting for the next one, with its transport
  consumed in both stacks.
- The trigger `projection_checkpoint_of_this_release` (mt-11) refuses a release older than mt-18 the advance of `last_sequence` over several organizations.
  If the checkpoint moves by another column, the trigger follows it, with its test `OlderReleaseOverTwoOrganizationsFunctionalTest`.
- Test: two transactions that commit in the opposite order of their `sequence`, with a catch-up between them; the total is right with
  no rebuild. Red on the code before it.

### mt-11. Provisioning and operations

- One use case creates an organization, the first or a further one, and refuses while G1, G3 or G4 lists
  anything `unscoped` or, in G1, `no policy until`, its own line in G4 going with this story (`identity:gdpr:erase-subject` keeps it refusing until mt-14); `organization:provision` drives it and is also how an installation bootstraps;
  `organization:administrator:create --organization`. mt-17 calls the same use case.
- **The refusal needs a reader of its own in `api/src`.** The three registries are files of the `api/` root and the
  prod image ships them (`.dockerignore` excludes `tests/`, `docs/` and Markdown, none of which they are), but
  their parser, `TenancyRegistry`, lives in `tests/Support` and does not ship. The story decides between a runtime
  reader and a fact computed when the image is built, and proves it inside the prod image: a registry that is not
  found refuses, and never reads as empty.
- Fixtures seed two organizations; `make db.load.fixtures` replays projections for both.
- In G3 the debt sits on each probe (`method anInvitationOfAPersonKnownElsewhereCanBeAccepted until mt-12`) and not on
  the line, so the refusal reads that `until` too. A test plants one and sees it refuse.
- The guide forbids an image older than mt-18 over two organizations: its catch-up passes the other's events unseen. This story
  owes the check, because it is what makes a second one possible: say what refuses or warns when such an image starts, or argue that nothing can.
- It does not ship before mt-12 nor mt-14, whose mark in G4 it would refuse on. Until then an organization can tell an address another one knows from a fresh one, by
  its own list and its own trail, and the person invited there cannot join.
- `docs/deployment-guide.md`, `docs/vps-deployment.md` and §7 record: whole-database backup and restore, no
  per-organization restore or export, installation-wide erasure ledger.

### mt-12. Several memberships, roles per membership

**Built.** The story file records where it departs from this list: an invitation carries the address and the roles, so
`iam_invitation.provisions_identity` is gone and its three cases cannot occur, and no `until mt-12` mark is left.

- `membership` unique on `(user_id, organization_id)`; `Membership` is the role authority; the session names
  the active membership; `POST /api/v1/sessions/switch-organization` mints a new session row and is classified
  in `api/.credential-proof-policy`.
- Sign-in with several memberships resolves deterministically (last used, else a chooser).
- Switching organization ends the realtime cookie of the one left. `RealtimeCookieListener` does it when the session id changes, and
  so for a request refused because its membership ended; an act that keeps the session id calls `RealtimeSubscription::end()` itself. An open stream of the organization left ends within 15 minutes unless the client closes it:
  mt-13 closes it.
- User administration is split into membership acts and identity acts as specified under the checkpoint;
  `authorization-model-boundaries` and `identity-invitation-lifecycle` are amended.
- G3 gains a third seed: one person in both organizations. What inviting somebody another organization knows may write
  and change is mt-8's decision and holds here.
- **Two clauses of `backoffice_invitation_create` are owed here** (`until mt-12`), both true from the day a second
  organization exists: the link sent to a person another organization knows is refused as a dead one, and the inviting
  organization's list does not show them. mt-11 waits for this story for that reason. The acceptance of such an invitation adds a membership and asks for no new password.
- `iam_invitation.provisions_identity` says which invitation created the identity. Decide what it means once a person
  holds a membership per organization, with three cases: A provisioned an identity and withdrew it while B holds a live
  invitation to it, and A may neither erase nor change it under B's feet; that same identity is `REVOKED`, which today is
  terminal, so B's invitation has to be able to be accepted all the same; and re-inviting an address this organization
  already invited answers 422, which must not say more once the person belongs elsewhere.
- **Images, owed here since mt-7:** acceptance reads one person's avatar from each of the two organizations they belong to and
  gets the same picture. Decide what a switch of organization does to the logos the browser keeps for an hour under
  `Vary: Cookie`: the first organization's must not be shown in the second's session.
- The roles asked for in an invitation to a known person are not kept anywhere (roles live on the identity, which is not
  the inviter's to change), and no audit row states them. They need a place on the invitation or on the membership.
- **An organization cannot tell an address another one knows from a fresh one.** The answer and the mail are already the
  same; three things are not. Acceptance, each with a test that invites one address of each kind and compares:
  - its list shows both the same way: a pending invitation is listed from the invitation, with the address that was
    typed, and nothing of the person until they accept. The address then lives in a second table, so its erasure and
    `api/.person-reference-policy` are part of the story;
  - its trail holds the same rows: today only a fresh address leaves `USER_ROLES_GRANTED`;
  - the time to answer does not separate them. Measured over HTTP, 200 of each and three runs: medians of 92.0 ms known
    and 96.4 ms fresh, and of a pair the known one is the faster 70 times in 100. The difference is the rows only the
    fresh one writes, so writing the same ones is expected to close it: measure it again.
- **Whether a person belongs to the organization is asked again under the lock.** Today every act asks before its
  transaction, which is enough while a person has one membership that ends with a withdrawal or an erasure. Once a person
  can leave one organization and stay in another, an act that had asked would go on over somebody who is no longer its own.

### mt-13. PWA switcher

- `/me` lists the person's organizations and the active one; the switcher appears only with more than one;
  switching reloads data, closes every open stream and authorizes again before opening another; route titles, the copy-language gate and the generated
  API types stay green.

### mt-14. Removal from one organization

- A use case removes the membership, erases the account when it was the last one, and anonymises the person's references in that organization's rows;
  `PersonReferenceSource` and `identity:gdpr:reconcile-subject-references` take the organization axis. That axis is
  a detail of the report and not an isolation debt, so the command's G4 line owes nothing to this story.
- Acceptance: a person in A and B is removed from A; no row of A names them; B's rows, their sign-in and their
  second factor are intact; the reconciler reports zero for both.
- The evidence of an erasure (`GDPR_ERASURE_EXECUTED`) counts the rows of the organization that reads it and no
  others: the sessions, memberships, invitations, events and audit rows. The installation's total, where somebody needs
  it, goes to the operator's log. The mark of `identity:gdpr:erase-subject` in G4 goes with it.
- Removing a person locks what every act on a person asks for, so an act that began before the removal either finishes
  first or finds nobody. Test: two processes, in both orders.
- `api/.person-reference-policy`, `api/.audit-resource-types` and the audit ADR updated; the route is
  `credential-affecting`.

### mt-16. Platform operator principal

- What the operator is, is OQ-9's answer; nothing starts without it.
- An authentication boundary of its own: an organization's session opens no platform route and an operator's
  session opens no route of an organization, both proven over the route manifest rather than a hand-kept list.
- The operator holds no `Role`, belongs to no organization and has no tenant in context, so a tenant-owned read
  under an operator throws; a test proves no tenant-owned table is reached.
- The second factor is required before any platform route answers. Operators are created by command line only;
  the command is `platform` in G4 and the operator's table `platform` in G1.
- `authorization-model-boundaries` D1 is amended: the principal exists, impersonation and support access do not.
  `api/.credential-proof-policy`, `api/.person-reference-policy` and the person's erasure cover the operator.

### mt-17. Platform screen

- Two acts: list the organizations and register one, through mt-11's use case, with its refusals. No route
  takes an organization id, so no screen opens an organization.
- The list shows name, state and first administrator, and nothing else. `Organization` holds no state today and
  the administrator is a member's personal data in tables the operator may not read: the story specifies where
  the record keeps both and who erases the second. It first defines them: which states an organization has and what
  moves it between them, and who the first administrator is once that person is demoted, leaves or is erased.
- Registering is `credential-affecting` (it decides who holds administrative authority) and audited; the new
  administrator signs in and sees empty lists.
- G3 classifies both routes `platform`; the probes of every tenant-scoped route run with an operator's session.
- PWA: a segment of its own, route titles, copy-language and generated-types gates green.

### mt-15. Closure

- G1 and G4 hold no `unscoped` line, G1 no `no policy until` line and G3 no clause with `until`; the marks are removed from the three grammars so it cannot return.
- Every limiter, cache and static is classified in `api/.tenant-shared-state` and gated. The single-organization backfill guard is
  in merged migrations alone, which nobody edits; no other code holds one.
- `docs/saas-production-roadmap.md` Phase H, `docs/product-roadmap.md`, `docs/bounded-contexts.md` and the
  roadmap page state the delivered status.

## Risks

| Risk | Where it bites | Mitigation |
| --- | --- | --- |
| A connection setting survives into the next request on a worker | mt-4 | Reset test through FrankenPHP in `prod` mode, one per way a request ends; fail-closed application check independent of the database |
| The bypass connection becomes the leak | mt-4, mt-6, mt-9 | Allowlist checked for liveness; nothing reachable from a controller may hold it |
| The source gate reads text and Documents assembles SQL | mt-6 | G3 and G5 are the controls there; the story states which statements G2 cannot see |
| Arming the event stream uniqueness surfaces a violation nobody translates | mt-3 | Handled and tested in the story that writes the first tenant |
| Role split breaks the test lanes or CI | mt-4 | Done on one table first; if it fails the epic stops and returns to the owner |
| Registry conflicts between parallel stories | mt-5 to mt-9 | One line per table or route; rebase, never a shared edit |
| A global identity lets one organization's administrator act on another's member | mt-8, mt-12 | Membership acts split from identity acts under a checkpoint |
| An invitation or a 409 reveals another organization's data | mt-3, mt-5, mt-8 | G3 probe 5 and the invitation test |
| Tenancy is built and the owner later prefers a stack per customer | all | OQ-1 was asked first and answered (one shared application) |
| Modules added while the epic runs arrive unscoped | all | From mt-1 a new table or route cannot merge unclassified |
