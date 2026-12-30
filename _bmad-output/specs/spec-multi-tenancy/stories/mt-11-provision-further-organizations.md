---
title: 'mt-11: Provision further organizations'
type: 'feature'
created: '2026-12-29'
status: 'in-review'
baseline_commit: '761e0367'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/story-plan.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/isolation-gates.md'
  - '{project-root}/docs/adr/tenancy-model.md'
---

## State of this file

The approved plan, followed by **What was built and measured**, which wins where the two differ. The decisions are the director's, under the
owner's delegation, and are in the memlog.

## Intent

**Problem:** an installation accepts one organization. The rule that keeps a second one out counts rows; it does not know whether the
second would be isolated.

**Approach:** one use case creates an organization together with its first administrator, or nothing. From the second on it first reads the
three registries, as shipped in the image, and refuses while any line is owed or cannot be read.

**No migration for creating one.** `organization` keeps its columns. One is for another reason: *The guard against an older release*, below.

## 1. The refusal and its reader

**At run time, from the three files beside the code**, and not a fact computed when the image is built.

- The files and the code that they describe arrive in one image, so a read at run time cannot see another release's answer.
- A computed fact needs a step that can be skipped, and a cached container in development would answer for registries already edited. It buys
  one file read in a command that runs a few times a year.
- Whoever can edit a file inside the container can edit the code that reads it, so computing it earlier protects nothing.

**One parser.** `TenancyRegistry` (read and parse) and `TenancyDeclaration` move from `tests/Support` to
`api/src/Shared/Tenancy/Infrastructure/Registry/`, and the gates use those. What only a gate needs (stories, comparison with the schema, the routes
and the entry points, the grammar of a probe) stays in `tests/Support`. There is no second reader. The port the use case sees is
`Shared/Tenancy/Application/IsolationDebts::outstanding()`: the owed lines, or an exception.

**What refuses.** Creation from the second organization on is refused when, in any of the three files:

| Case | Answer |
| --- | --- |
| not found, unreadable, or without a single line | refused, naming the file |
| a line outside the grammar, a repeated key, a verdict that file does not have | refused, naming the line |
| a line that says `unscoped`, `until` or `no policy`, in any case, or names a story (`mt-<n>`), wherever it says it | refused, naming the line |

`until` becomes a reserved word of the three grammars: today one reason uses it as plain English (`membership`, "until several are allowed"), a line mt-12
rewrites. Reading words and not each grammar's exact mark is deliberate: `untill mt-12` is no mark, and still names a story. A gate
holds that every line using one of those words is a well-formed mark. mt-18's line is read like any other: it needs no code here.

Three lines are owed at the baseline: `organization:administrator:create` (this story settles it), `identity:gdpr:erase-subject` (mt-14) and
`backoffice_invitation_create` (mt-12). `event_store` carries no mark, so if mt-18 were left out nothing here would refuse on it: the order of
the merges is the control, and the last check before this one merges.

**Proof that it holds in the image.** The production image cannot be built here (PECL is blocked) and no workflow builds it. So:

1. `TenancyRegistriesShipGateTest`, in CI: the patterns of `api/.dockerignore` and each `COPY … --exclude` between the build context and the final
   stage of `api/Dockerfile` leave the three files in `/app/api`. Falsified by adding each to `.dockerignore`, by an exclusion in either `COPY`, and by
   dropping the final `COPY`.
2. By hand, recorded here: the same two `COPY` instructions run by Docker itself over the real context and `.dockerignore`, on a small base; and a
   container in `prod` mode assembled from `git archive`, where the command refuses, then creates over settled files, and refuses again
   with each file removed, emptied and garbled.

If the files stopped shipping the command would refuse: the mistake costs a second organization and leaks nothing.

**The directory is not configurable** by environment: `%kernel.project_dir%`, given to the reader's constructor. Tests build the reader over a
directory of settled registries. A gate refuses any other value in `config/`.

**What it does not see:** a classification that is wrong; a database behind the image (every start migrates first, and a command run past the entrypoint
does not); a file cut short at a line's end, which reads as a shorter list.

## 2. One use case

`Organization/Organization/Application/ProvisionOrganization::provision(name, administratorAddress)`. In one transaction:

1. take the installation's provisioning lock (a transaction-scoped advisory lock, behind `OrganizationRepository`);
2. if an organization exists, ask `IsolationDebts`, and refuse with the lines;
3. refuse a name already taken; save the organization;
4. inside `OrganizationScope::within()` the new id, appoint the first administrator and write the audit row.

The mail leaves after the commit. The scope's id is the one the server has just made; the file joins `NAMES_THE_SCOPE` with that reason.

**The first administrator is invited, and never given a password by the operator.** The use case depends on a port of its own,
`FirstAdministrator`, and `Iam/Invitation` implements it over the existing invitation (role `ADMIN`). Iam already depends on Organization and not the reverse, and
this keeps it so.

- The operator never holds the customer's credential. Today the guide has to ask that it be changed at once.
- It is the one path that serves both kinds of address: the invitation proves the mailbox, and after mt-12 a known person also proves their password.
- With no working mail the command prints the link's token, as `iam:invitation:create` does.
- Discarded: the hidden password prompt, which cannot serve a person who already has one, and would put a password in mt-17's form.
- Cost: until the invitation is accepted the organization has no active administrator, and the invitation lasts three days. `iam:invitation:resend`
  and `organization:administrator:create --organization` are the ways out, both from the host.

| Address | Before mt-12 | After mt-12 |
| --- | --- | --- |
| nobody's | an `INVITED` identity, its membership and the invitation | the invitation |
| somebody's | **refused**, nothing written: "This address already has an account, and a person can belong to one organization for now." | the same invitation; they join by proving who they are |
| not an address | refused, nothing written | the same |

The refusal tells the host's operator that an account exists. They hold the database already; the refusal goes before mt-17 gives the use case a screen.

**Input.** `organization:provision <name>` asks for the address at the prompt, or reads it from standard input when piped, so it is never in the arguments, in
the process list or in a record of the console. There is no option for it. It prints the new organization's id, which every other command needs.

`SendInvitation` keeps its own transaction and mail; the part that writes is separated from the part that sends, because here the first has to commit with the
organization. mt-12's second pull request rewrites that class, so this story adapts to it when it lands: the adapter is the only file that knows.

**Two at once** (tests with two processes):

| Race | Outcome |
| --- | --- |
| two first organizations, different names | one is created; the other then finds an organization, asks the registries and is refused or created by them |
| the same name twice | the second is refused by name |
| two organizations naming one fresh address | the address is held by the lock invitations already take; the second is refused before mt-12 and invited after |
| one provision against an invitation or an erasure of that address | they wait on the same address lock and row; no order leaves an organization without its invitation |

Lock order: provisioning, then address, then identity. Nothing else takes the first, so it closes no cycle.

**Who assumed one organization, and what each does at two**

| Process | At two |
| --- | --- |
| `ProvisionOrganization` | section 1 |
| `GrantMembership::grant()` (the installation's only one) | deleted; its one caller names the organization |
| `organization:administrator:create` | declares `--organization`, required from the second on |
| `CommandTenantListener` | already refuses a command that leaves the option out; unchanged |
| `OrganizationRepository::findTheOne()` | one caller left, that listener, behind its own count; renamed so that it says so, and it throws on two |
| `DbalBankCountReadModel::reset()`, `EachOrganization` | already go through every organization |
| the reconcilers, the Documents sweeps, the retentions, the alert sweeps | already installation-wide or one organization at a time |
| `event:projection:rebuild` | one log, each total by the event's organization |
| migrations | `up()` of the isolating ones ran before a second could exist. Their `down()` refuses: **from the second organization on, no rollback crosses them**, which the guide will say in one place |
| the previous image over two organizations | it isolates less and does not know it: never roll back past this release's predecessors once a second exists |
| `restore-prod.sh`, the erasure ledger, backups | the whole installation; section 6 |
| e2e seed (`make/pwa.mk`) | `SELECT id FROM organization` answers two rows and fails: section 4 |
| `RateLimitContext` (Behat), `SeedsAnOrganizationMember` (functional) | the first names the fixtures' organization by id; the second runs over a database with no fixtures and stays |
| health checks, deploy scripts | none reads the organization |

## 3. `organization:administrator:create --organization`

The option of every other command; the membership goes to the organization in context. Its line in `api/.tenant-entry-points` becomes
`tenant-bound :: --organization`. It keeps its password prompt and its optional argument: the e2e seed needs an account with a password, and it is how the
host gives an administrator to an organization that has lost them. It starts writing `USER_ROLES_GRANTED` in that organization's trail, in the same transaction; today the
most powerful account is created without a row.

## 4. Fixtures and seeds

**The development seed has two organizations by default.** An isolation defect is invisible with one, and everybody who builds a module from here on would
only meet it in the harness. What a developer sees:

- `ERPify`, with every person, bank and account of today, unchanged: same ids, same passwords, same totals.
- A second one, with an administrator and a viewer of its own, a few banks and accounts. One bank has the name and short code of one of `ERPify`'s, and one account its
  IBAN: a missing predicate shows as a repeated row or a refused insert.
- After mt-12, one person who belongs to both, which is what mt-13 needs to be worked on. Not one of today's people: their sign-in must not start to choose.
- A command that acts for one organization now asks which: `--organization=0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50` for `ERPify`, in the development guide.

Discarded: one by default and two on request, because the second would be loaded by nobody and rot; and a copy of the 31 banks, which adds rows and shows
nothing more.

**The same files feed Behat**, whose database is cloned from them. The second goes in a file of its own, with ids that no feature inserts by hand. No assertion that counts
rows is loosened: one that turns red was counting every organization's rows, and it gets the predicate it was missing, one by one and listed here.

**Projections.** The seed appends what each aggregate recorded and the rebuild folds it. `SeededProjectionRebuildGateTest` keeps the order; a new test asserts that the fixtures hold at least
two organizations and that each has banks. Loaded three times in a row: 31 and the second's own total, in the log, in `bank_count` and over HTTP signed in to each.

**e2e.** The seed names its organization: it creates `E2E-Test-Organization` if there is none by that name, reads its id and passes it to every account it creates. In CI the database is empty, so
it is the first one, as today. On a developer's machine it lies beside the seeded ones instead of inside `ERPify`. An e2e account left inside `ERPify` by an earlier run is named, with `make db.reset` as the way out,
instead of failing at the login. The seed stops hiding a failure behind `|| true`.

## 5. The life of an organization after its creation

- **Names are unique in the installation**, refused when too close to tell apart (`OrganizationNameLikeness`: case, accents, spaces and look-alike letters of another script), under the provisioning lock. A person of two organizations chooses
  between names (mt-13), and a repeated command must not make a second customer. The refusal reaches the operator alone, so no organization learns another's name. Discarded: a unique index,
  which needs a column and a migration to defend a single writer that a gate already pins and a lock already orders; it is owed the day a second writer or a change of name exists.
- **The same twice:** refused by name, exit 1, nothing written, no mail.
- **Half created:** there is none, because the organization, its administrator's invitation and the audit row commit together. A mail that fails leaves a live invitation and its token on the screen.
- **Suspending, renaming or deleting an organization does not exist**, in any form: said in `docs/adr/tenancy-model.md`.

## 6. The operations record

Guide, VPS guide and `PRODUCTION_SECURITY_CHECKLIST.md` §7, each fact in one place and linked from the others:

- Backup and restore are of the whole database: restoring for one customer takes every other back to the same moment. No restore, export or offboarding of one organization.
- One erasure ledger for the installation, replayed whole after a restore; the entries of a bank account name their organization.
- What one organization can take from the rest: storage (no cap at all: **pending the owner**), database connections, workers, the mail server, 2 exports in all (1 each), 4 upload streams (3 each),
  1000 realtime streams, and the limiters by client address. To be read again from the code when written.
- The rows of §7 whose reopening condition is "a second organization" are each decided again.
- Bootstrap in one command, in place of two.

## 7. Evidence of the creation

One row, `ORGANIZATION_PROVISIONED`, resource `Organization` (`non-person`, `ordinary`), in **the new organization's own trail**, in the creating transaction, with the console's actor, `system`. The
invitation adds its own rows there. In the trail of nobody it would be read by nobody (OQ-7), so it would be evidence for no one. It holds no name and no address. The host does not say which person ran
the command, and the row does not pretend to: naming the operator waits for the principal of mt-16. A refused attempt writes nothing in any trail; it answers with exit 1 and its reason.

No domain event: nothing would consume it.

## What waits for the others

| Lands | What this story does then |
| --- | --- |
| mt-12, first pull request | done: the fixtures give roles to memberships, `grantIn` takes the role, and inviting the first administrator holds the new organization's row, which the console is let through |
| mt-12, second | done: the refusal of a known address went, and the adapter is the ordinary invitation |
| mt-14 | done: its line went |
| mt-18 | done: its line owes nothing |
| all | done: the test over the committed registries creates a second organization, and is red the day a line owes something |

## Acceptance criteria and their tests

| Criterion | Test |
| --- | --- |
| each case of section 1 refuses, in each file, and names the line | `RegistryIsolationDebtsFunctionalTest`, one row per case and file |
| a planted `until` on one probe refuses (story plan) | the same, over the use case |
| the committed registries owe nothing, and a second organization is created over them | `ProvisionOrganizationFunctionalTest`, which reads the files that ship and not the container's reader |
| it is created with its invitation and its rows of the trail in its own organization, and nobody exists yet | the same, as the runtime role |
| the first organization is created whatever the registries say | the same |
| the new administrator accepts, signs in and sees empty lists; the first organization's rows, sessions and administrators are the same bytes | `SecondOrganizationFunctionalTest` (CAP-7) |
| any failure after the organization is saved leaves nothing | `ProvisionOrganizationFunctionalTest`, failing at the invitation and once it is written |
| the four races | two processes, both orders: `ProvisionOrganizationFunctionalTest`, with the invitation and the erasure first and second |
| a known address is invited as a new one is, with the same rows and the same answer | functional |
| an organization with nobody yet: the link that lapsed, the invitation that ended, the host's way in, the rule of the last administrator | `OrganizationWithNobodyYetFunctionalTest`; its register, `SecondOrganizationFunctionalTest` |
| a failure is said under `--quiet` | `ProvisionOrganizationCommandTest` |
| neither address nor password in the arguments; the prompt and standard input both serve | `ProvisionOrganizationCommandTest` |
| `--organization` is required at two, and the account is a member of the one named | `BootstrapCommandsTest` |
| the registries are in the final image | `TenancyRegistriesShipGateTest` and the two runs by hand |
| the use case is still the only creator | `SecondOrganizationGateTest`, its text corrected |
| two seeded organizations, each total its own | `SeededTotalsFunctionalTest`, over HTTP after the load and the rebuild, and the three loads |

## Documentation owed

ADR `tenancy-model` (status, D8, D12, and the life of an organization), `architecture-api`, `development-guide-api`, `deployment-guide`, `vps-deployment`, `claude-code-quickref`, `bounded-contexts`, `source-tree-analysis`,
`rules/database`, §7. Left behind by the epic: the status of mt-1, 2, 5, 6, 7, 8, 9 and 10 to `done` (merged as #1455, #1458, #1469, #1471, #1477, #1472, #1470 and #1475), `docs/product-roadmap.md` lines 80 to 86, `docs/saas-production-roadmap.md`
lines 96 and 252, and the roadmap page's copy.

## What was built and measured

**Where it differs from the plan**

- The **first** organization may have no address, and whoever runs the command says so: `--without-administrator`. With no terminal and neither option it refuses and never
  waits. Before the review it took the silence for "nobody", which dropped an address piped in without its option, exited 0 and could not be repeated.
- What is owed and the name are read before asking for the address, and again under the lock when creating.
- Exits: 0 created and the mail taken, with the resend line; 1 refused, nothing written; 2 a command line to write again; 3 created and the mail did not leave, with the `iam:invitation:resend` that sends it.
- The refusal also asks **the database**: a table without a line, a line without a table, a table said to be held by a policy with row security off, a
  policy missing, a connection that no policy applies to, a migration of the image that has not run, or the trigger against an older release gone. That is how a wrong registry and a database behind the image are both caught.
- Each registry ends with `# end`, so a file cut short refuses.
- The name's refusal says "Choose one that tells the two apart, such as the name with its city". `Organization::$name` is readonly, and a gate holds it.
- `findTheOne()` is `findTheOnlyOne()`: it answers only while there is a single one.
- Names are compared without the characters nobody can see, and one with nothing to see is refused: a name cannot be changed later.
- `CreateUser` is told the roles the membership will hold, at least one, and writes `USER_ROLES_GRANTED`; the command grants both in one transaction.
- The e2e seed creates its organization by SQL and not with `organization:provision`, which would mail somebody.

**In a `prod` container** (`APP_ENV=prod`, debug off), assembled by Docker from the real context, `.dockerignore` and the two `COPY` lines of
`api/Dockerfile`, over the development base and its `vendor`: the three files are there and `tests/` is not. As shipped the command refused with
the three things owed then, before mt-18 was merged into this branch. With each file removed, emptied or cut short it refuses and names that file (nine runs, exit 1, nothing written). Over settled files it creates (exit 0; exit 3 when the mail's sender is refused),
and the same name again is refused. **The production image itself was not built**: PECL is blocked here.

**The seed**, loaded three times in a row: 31 banks and a total of 31 for `ERPify`, 3 and 3 for `Nordwind`, the same over HTTP signed in to each.

**Counts that needed their predicate**: `users/roles.feature` and `users/status.feature` counted the administrators of the installation and now count
those of `ERPify`. `users/erase.feature` allowed three more queries, because the erasure runs three Documents statements once per organization; mt-14 rewrote that act and its count.

**The way out of a refused upgrade.** The migrations that give rows to an organization tell the operator to run `organization:provision` past the entrypoint. This story broke that: the
command writes to `audit_log.organization_id`, which the schemas of the banks and of the audit trail do not have, and grants a role to a membership, which that of the documents does not have. Reproduced on three
throwaway databases, one row to give and no organization in each. The printed text cannot change, so the guide has an owner's `INSERT` (*An upgrade refused for want of an organization*), run on the three, which then migrated to the end;
and the command says that the database is behind the release and names that section. Discarded: teaching the command two older shapes of the trail, code nobody would run again.

**The seed of the end-to-end suite** inserts an organization by SQL and accounts with public passwords, and nothing stopped `ENV=prod make pwa.test.e2e.seed`. It, `db.load.fixtures` and `db.drop` (so `db.reset`) now start with
`guard_dev_database`, which refuses `ENV=prod` and, because `ENV` is `dev` when nobody says anything, asks the running container for its `APP_ENV` too. Proven with a stand-in for `docker` that records its calls: nothing but that question was asked.

## Over the invitation of mt-12 and the removal of mt-14

Merged with main at `4c8dcd0b` on 2026-12-30.

- **Nothing is owed.** The three registries hold no `until` and no `unscoped`; the last line, `organization:administrator:create`, was this story's. So
  **an installation may hold a second organization**, and `organization:provision` creates one over the files as they ship.
- **Nobody exists until they accept.** `SendInvitation::write()` writes the invitation inside the transaction of the creation and `mail()` sends it after. No identity, no membership.
  An address with an account leaves the same rows and the same answer.
- **An organization with nobody.** The rule of the last administrator refuses nothing in it until it has one. The register shows the invitation to whoever the host lets
  in, who can send it again. The link lasts 3 days and the invitation 30 more; after the sweep the resend finds nothing, and another invitation, or
  `organization:administrator:create` with the same address, is the way. That command ends the pending one.
- **Two companies may invite one person at once**, both are written. The locks go names, address, organization; run in two processes against an invitation elsewhere in both orders, another provision and an erasure.
- **A failure is said under `--quiet`**, on the error output, with the resend line that nothing else holds.
- `InviteUser` and `RecordGrantedRoles` are gone, their callers with them.
- **Counts over the merged tree**: `users/erase.feature` asks 63 queries, main's 60 and one for each of the three Documents rewrites, because the seed holds two organizations.
- **In a browser**, against this stack: 77 specs of the users, the invitation, the change of organization, the languages, the second factor, the audit and the banks. The merge had left
  the seed naming a unique key that main removed, and running it is what showed it.
- **Seen red by breaking the code**: the quiet refusals (3 tests), the lock of the address (3), an invitation never marked as sent (13) and its audit row (3).

## The guard against an older release

`Version20261230090000`, a trigger on `projection_checkpoint`. It refuses an advance when the session never set `app.projected_events` and there is more than one
organization. Every image from mt-18 on sends that setting with the first statement of each connection.

- **An accident's guard, not a boundary.** Any session can set it.
- **What it costs.** The condition is in the trigger's `WHEN`, so this release never calls the function. An older one over one organization: 5000 advances in
  335 ms against 250 to 309 without it.
- **Measured with the release before mt-18** (`761e0367`), its own worker, over three organizations. Without the trigger it moved the checkpoint. With it the message failed with
  SQLSTATE 55000 and went to retry, and the checkpoint stayed.
- **Going back to zero is allowed**, so a rebuild may start; the older release's rebuild then stops at its first advance and is rolled back whole.
- **Seeds, purge and restore** need nothing: the purge truncates, the rebuild runs in this release, and a dump puts triggers after the rows, which it inserts.
- **`down()`** refuses with more than one organization.
- **mt-19** (#1482) moves the same column through the same store, also from a tick every minute with no organization in context, on connections that carry the
  setting: `CatchUpTickOverTwoOrganizationsFunctionalTest` runs that tick over two organizations and both totals advance.
- **A rule of the guide only:** not starting an older image, what it reads and writes elsewhere, and undoing an earlier migration by hand.

## Where the review layers ran

Over `f512cbba`, the head of #1483 on 2026-12-29: four reviews run by the director, the three layers among them. No way was found for one organization to see or change another's data. They
returned fifteen items, four of them major (the way out of a refused upgrade, the test over the committed registries, the invitation's id on success, the seed), and SonarCloud eight more. All were applied in the same pull
request, after that head.

Over `bd9d6ad6`, the head of 2026-12-30: two independent reviews run by the director. No GRAVE, two MAJOR and eleven MINOR, all applied in the same pull request:

- **MAJOR: one damaged event of one company stopped every sign-in of every company.** Each event drove every projector, and an event no transport takes runs in the transaction
  of whoever publishes it. Reproduced over two organizations, and so was the wait on a checkpoint an open transaction holds. Now an event drives the projectors that consume it, no
  projector may consume one that is not routed (`ProjectedEventsAreRoutedGateTest`), and the tick starts a projection no run has started.
- **MAJOR: a mistyped address that was accepted could not be undone from the host.** `identity:membership:demote`, and the three steps run end to end by
  `AdministratorInvitedByMistakeFunctionalTest`. Whoever held nothing but `ADMIN` is left `VIEWER`.
- The isolation of the database is judged by the shape of each policy and no longer by there being one; an image without its migrations is a debt.
- The address is shown again and confirmed; the invitation commands ask for it too, and exit 3 when the mail did not leave; the resend line is printed under `--quiet`; a connection lost while it
  commits is not reported as nothing created.

Over `bd9d6ad6..7ad408cd`, on 2026-12-30: one independent read run by the director. No GRAVE, two MAJOR and eight MINOR, all applied in the same pull request, with SonarCloud's coverage and
its three issues:

- **MAJOR: nobody could repair an event that nobody can read.** The error now names the row, the event and its version, never what the row holds, and the guide has the steps, run once.
- **MAJOR: names were never compared as they are written**, so `Ilex` and `llex` passed.
- The debts compare the columns a proven key reads a table by with those its line names; a deadlock is no longer said to be "nobody to demote"; every command that may have lost its commit says
  so; the tick does not wait for a checkpoint that somebody creates meanwhile; the gate of routed events looks at every version of an event.
