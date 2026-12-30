# ADR — Tenancy model: one shared application, an organization on every row, and one way to know which is acting

> **Status:** accepted; the tenant context, the registries and the database half (D15) are implemented; Bank, the people, sessions and invitations of an organization and the audit trail are isolated by both; the other contexts are not yet · **Date:** 2026-12-28 · **Last reviewed:** 2026-12-29 (D15 to D22: a log with rows of nobody, the reach of an erasure, the change of organization, roles and suspension on the membership, and leaving an organization) · **Scope:** how ERPify serves several organizations from one installation. It is the dedicated tenancy ADR that [`identity-invitation-lifecycle.md`](./identity-invitation-lifecycle.md) D2 deferred to. The work is planned in `_bmad-output/specs/spec-multi-tenancy/`; which table and which entry point is isolated today is read in `api/.tenancy-table-policy` and `api/.tenant-entry-points`, never here.

## Context

The domain was born with an organization and never operated more than one: `membership`, `iam_invitation` and `iam_session` carry its id, no business table does, and nothing reads the one on the session. A second customer needs an answer to two questions the code cannot derive: how customers share the software, and what stops one from reading another. The owner settled them, and six that follow, on 2026-12-28.

## Decisions of the owner

### D1 — One shared application for every customer

One installation serves every organization and every business row says whose it is. Registering a customer is quick and there is one system to maintain.

*Discarded:* one stack per customer. It is the strongest isolation there is and needs no code, but every upgrade, backup, certificate and restore drill is repeated per customer, which prices out the small builders the product is for. *Offered and not taken up:* a dedicated stack for a customer who asks for one, on top of the shared application. It is neither chosen nor excluded; the per-project compose naming already allows it.

### D2 — An explicit column in the code, and the database behind it

Every query on a tenant-owned table names `organization_id`, where review and a gate can read it, and PostgreSQL row-level security refuses what a query forgot.

*Discarded:* the predicate alone (a forgotten one leaks and nothing at runtime notices). *Discarded:* a Doctrine SQL filter (blind to raw DBAL, which is over half of the queries, and invisible in the code it governs). *Discarded:* row-level security alone (a missing context reads as an empty list, not as an error). *Discarded:* a schema or database per organization (most of the cost of D1's discarded option without its separation of processes and secrets).

### D3 — One account per person, one membership per organization

A person signs in with one email and works in as many organizations as they are a member of; a session acts for one of them and a switcher changes it.

*Discarded:* one organization per person, as today (an accountant with three clients would need three addresses). *Discarded:* an account per organization with the email unique within each (sign-in, lockout, second factor and recovery would each have to ask which account first).

### D4 — Roles belong to the membership

The same person may administer one organization and only read in another, so the role is held on `Membership`. It supersedes the single role authority of #549 (`identity_user.roles`), as D2 of [`authorization-model-boundaries.md`](./authorization-model-boundaries.md) anticipated. How it is held: D20.

*Discarded:* roles on the account, under which an administrator of one organization administers all of theirs.

### D5 — Every organization keeps its own banks and accounts

Two organizations may hold the same bank or the same IBAN and neither learns it, so uniqueness on a value a client chooses is per organization: a global one answers 409 about somebody else's data.

*Discarded:* a bank catalogue common to the platform (someone would have to own and correct it, and a private note on a bank has nowhere to go).

### D6 — Each organization erases its own data; the account goes last

A person's request to one organization erases them from that organization's rows only. The account goes when no organization remains, or when the person asks for it.

*Discarded:* only the erasure of the whole account (one organization would delete another's records). *Discarded:* only the removal per organization (nobody could ever erase the account).

### D7 — An audit row that names no organization is shown to none

A failed sign-in for an unknown address, anonymous traffic or a scheduled job belongs to nobody. Such a row is shown to no organization and not to the platform operator either, and is attributed only when the acting session or the affected row clearly names one.

*Discarded:* showing them to the platform operator. *Discarded:* showing them to every organization, which publishes one's traffic to the rest.

### D8 — A platform screen registers organizations

Above the organizations there is a platform user who sees each organization's record (its name, its state, its first administrator) and can register one. They never see banks, documents, users or audit of any organization.

*Discarded:* the command line only, which had been the recommendation. *Offered and not chosen:* access to an organization's data for support.

This changes D1 of [`authorization-model-boundaries.md`](./authorization-model-boundaries.md), which keeps the operator out of the application; the change that builds the operator (mt-16) amends that ADR.

### Open — what the platform operator is

An account with a flag, an aggregate of its own with its own firewall and session, or an account plus a separate grant (OQ-9 in the epic's `SPEC.md`, with a recommendation). It is an aggregate boundary, so it is the owner's. It blocks mt-16, and mt-17 through it, and nothing else.

## Decisions of the design

### D9 — One port answers the organization, and throws when there is none

`Shared/Tenancy/Application/TenantContext::organizationId()` returns the id or throws. It has no nullable form in the port: a caller that may receive `null` has to decide what tenant-less means, and one of them will decide "all of them". The writable adapter, `ScopedTenantContext`, holds **one** slot that each entry point replaces. The files that may name it, and the three that may open it, are pinned by `TenantContextOwnershipGateTest`.

*Discarded:* an `?string` port. *Discarded:* one slot per kind of entry point with a fallback order, as the correlation id has: falling back from a delivery to the request that preceded it is the leak, where for a correlation id it is a cosmetic error. *Discarded:* generalising both into one "ambient context" abstraction, since they differ in exactly that rule.

### D10 — The organization comes from the server's own record of the act

| Entry point | Source | None when |
| --- | --- | --- |
| Request | the session row the admission gate loaded | before the gate; not admitted (anonymous, a failed login); a sign-in a controller performs |
| Command | `--organization=<id>`, checked to exist; the only organization when it is left out and there is one | the command does not declare the option, or no organization is provisioned |
| Message | a stamp added on publication from the context, kept through a retry and a redelivery from `failed` | published with none |
| Schedule | none: a tick has no publisher | always |

A successful login already has one: the firewall mints the session (priority 8), the gate admits it (7) and the listener enters (6), all before the controller. A command that does not declare the option enters with none, so one run inside another leaves its caller with none, which fails closed.

Accepting an invitation, resetting a password or redeeming a recovery secret with another session live runs under **that** session's organization, because the gate admitted it. The context therefore never decides whose invitation or account is acted on: the token does. The acceptance of an invitation runs inside the invitation's own organization, and every row it writes is that one's; a reset and a redemption write rows of the person, who belongs to none, and end that person's sessions one organization at a time.

Nothing a client sends is read. Every one closes at the end of its unit of work, on an exception included, because FrankenPHP and Messenger workers reuse the process; the framework's service reset is a second closing and not the first.

*Discarded:* the organization in the path or in a header, checked against the session: a second source that can disagree is a check somebody forgets. *Discarded:* `--organization` always required, which would break every existing operator script while there is one organization; it becomes required with the second.

### D11 — A message that names no organization is refused whole

A handler that acts for one organization carries `#[TenantBound]`. A delivery with no organization that would reach one goes to the failure transport on its first attempt, before **any** handler runs. Failing only the bound handler would leave a dead letter whose effects half happened, and a retry would not help: nothing gives the message an organization afterwards.

A **replay** of a refused message is refused again and kept. Messenger deletes a message that fails for good while it is being replayed from the failure queue, so there the refusal is a recoverable one: the message goes back to `failed`, hidden for one minute. The minute is what makes `messenger:failed:retry` and a worker on `failed` end instead of meeting the same message for ever. Its price is that the backlog count and its alarm do not see the message during that minute, and that its age, for the alarm and for the 30-day prune alike, restarts at each replay, as it does for any message Messenger sends back.

An event of an organization that does not name it is refused there too, whoever handles it, and before the event log's own middleware: the log refuses it as a plain error, which spends the retries and, on a replay, destroys the message.

The cost is that the message's other work waits too. For an event of the log that is the projection it would have triggered, which catches up on the next event or on `event:projection:rebuild`; the event itself is already in the log.

*Discarded:* the same unrecoverable refusal on a replay, which destroys the only copy. *Discarded:* running it with no tenant and letting the port throw, which spends the retries and depends on the handler reading the port.

### D12 — What is not isolated is written down, and the lists only shrink

`api/.tenancy-table-policy` classifies every table of the migrated database and `api/.tenant-entry-points` every command, handler and schedule message; `unscoped until mt-<n>` names the story that owes the rest. `make php.lint.tenancy` compares both with the schema and the code. `api/.tenant-isolation-policy` does the same for every route production serves, and names the probes each one owes: `TenantIsolationHarnessTest` seeds two organizations and sends every probe as one of them against the other's rows. There the mark sits on each probe (`until mt-<n>`) and not on the line: a settled probe must pass and an owed one must fail, so a mark goes the day its probe passes. The header states how.

**No second organization may exist outside tests while any of the three lists holds an owed line.** What refuses one today is `ProvisionOrganization`, which accepts a single organization per installation; the story that relaxes it (mt-11) comes after every isolation story (mt-5 to mt-10) and after the ones that let a person belong to several and leave one (mt-12, mt-14), and replaces that refusal with one that reads the three lists. Until then an unscoped table leaks nothing.

*Discarded:* deriving the tables from Doctrine's metadata, which returns none of the raw-DBAL ones (the log, the trail, the key store, the queues).

### D13 — How the owner's answers are delivered

- **D2: Bank first, and a stop.** Row-level security is proven on Bank before any other context depends on it. If the per-connection setting cannot be reset reliably under FrankenPHP's worker mode, the work **stops and returns to the owner**: going on with the predicate alone would drop half of what was decided.
- **D3: isolation does not wait for it.** Until several memberships are built a person has one, and every isolation story is delivered on that.
- **D5: the email is the exception.** It stays unique in the installation because it belongs to the person. Inviting an address already known elsewhere must therefore answer exactly as a new one does.
- **D8: the command line stays**, and is what bootstraps an installation: the first organization exists before any screen can be opened.

### D14 — How one context is isolated

Bank is the first context carried through, and the shape the others copy. The recipe is in [`docs/rules/database.md`](../rules/database.md); these are its choices.

- **The organization is a parameter.** Repositories and read models take it explicitly; the use case reads the port once. *Discarded:* repositories that read the context themselves, which would make a handler or a rebuild depend on a request that is not there.
- **An event carries its organization in the envelope** (`OrganizationDomainEvent`, `event_store.tenant_id`). *Discarded:* in the payload, which is domain content under a versioned shape; and read from the context by the store, which would stamp a rebuild or a console run with whoever happens to be in context.
- **A query is checked for the predicate, by method.** `TenantPredicateGateTest` asks each owned source of a query for a comparison with a bound value, and refuses an entity or a table it cannot read; a method that must cross organizations is a reasoned line in `api/.tenant-bypass-allowlist`. *Discarded:* an exemption per file, which would cover the next query somebody adds to it.
- **A reference between two owned rows is a key over both ids and the organization**: `bank_account (organization_id, bank_id)` to `bank (organization_id, id)`, and evidence to its account and to its document likewise. The database checks a foreign key past every policy, so one on the id alone accepts another organization's row. It costs a unique index on the referenced table that says nothing new. *Discarded:* the key on the id alone with a check in the use case, which holds only the writers that remember it. The use case checks as well, because it answers that row as absent.
- **An erasure asks the event log whose the record was.** `bank-account:gdpr:erase-subject` also destroys the key of an account already deleted, and that key says nothing of an organization. `BankAccountHistory` finds the organization in the account's events, and another organization's account is answered as one that never existed: a refusal, never "nothing left to erase", which is only for an account the organization did hold. A live key no event accounts for is left alone and reported as one with no known owner, which tells an operator nothing about another organization; one already destroyed is done, whoever held it. *Discarded:* a column on `dek_keystore`, which many kinds of owner share and which would need filling for accounts that no longer exist. *Discarded:* trusting the operator's id, which would let a command run for one organization destroy another's key. It reads on the sweep connection, since the log's policy would hide the very answer it looks for, and only that command reaches it.
- **A document is evidence of one account in the whole installation.** Its unique index stays on the document alone: the document belongs to one organization, so the index led by the organization would allow what the wider one refuses.
- **A notice about a bank goes to every active administrator of the bank's organization**, each in their own language. It replaces the single configured mailbox, which belonged to the installation. One claim covers the event: once it has reached someone it is not sent again, so a mailbox that failed in the same delivery misses it. A mailbox the server turns down does not stop the rest; any other failure does, because the next one would wait for the same timeout. With nobody reached the delivery is retried, and an organization with no active administrator gets no mail and no retry: a `warning` names the event and the organization, never a person. *Discarded:* a claim per person, which would store a person's identifier in a table no erasure reaches. *Discarded:* a message per recipient, which would queue that identifier on a transport no erasure reaches either.

### D15 — The database holds the application to one organization

The stop of D13 did not come: under one FrankenPHP worker with a persistent connection, and across consecutive messages, no statement of a unit of work can run under the organization of the previous one. The evidence is `RowSecurityResetGateTest`: seven ways for a request to end (by itself, an exception, a transaction left open, one rolled back, a savepoint rolled back, a dropped connection, a query once the answer has left), each followed by an anonymous request of the application on the same worker.

- **Three roles.** The owner (`POSTGRES_USER`) changes the schema. `erpify_app` serves requests, messages and commands; it owns no table, has no `BYPASSRLS` and can become no other role. `erpify_sweep` differs from it in `BYPASSRLS` alone and is for a platform sweep that must reach every organization in one statement. *Discarded:* an owner that is not a superuser, which changes the owner of every object of an existing installation and buys nothing for a request.
- **The organization is a setting of the connection**, `app.organization_id`, compared with `TenantContext` before every statement and written when it differs. The end of any transaction makes the comparison forget what it knew, because a rollback undoes a `SET`. *Discarded:* `SET LOCAL`, which does nothing outside a transaction, where most reads run. *Discarded:* setting it when a unit of work begins and clearing it when it ends: measured, a clear inside a transaction that is later rolled back leaves the previous organization in place.
- **Session pooling only.** What the process knows about the setting is true of one server connection. A pooler in transaction mode gives each transaction whichever one is free, holding whichever organization used it last, and the comparison would not notice: a request could read another organization's rows. In session mode a client keeps its server connection, and the pooler has to reset it (`DISCARD ALL`) before the next client.
- **No organization reads as no rows and a refused write**, never as an error or as everybody's rows. A value that is not a UUID reads as none.
- **A policy per table, `USING` and `WITH CHECK`, forced.** Its expression reads the setting inside a subquery, so it is evaluated once per statement and an index led by the organization still serves the query. It is written in the migration that isolates the context.
- **Work that reads its organization from a record uses the same connection** through `RowSecurityOrganization::actingFor()`: the projector and its reset. It moves the database alone, never `TenantContext`, so it wraps statements that take the organization as an argument and never a use case that reads the context: a predicate for one organization under the policy of another matches no row and raises nothing. The seed does not need it: it loads as the owner, because it truncates. *Discarded:* the sweep connection for them, which would write inside another transaction and hold nothing. *Discarded:* `TRUNCATE` for the read model's reset, which ignores policies.
- **A log that also holds rows of nobody has a policy of its own shape**, `audit_log` being the first. Its `USING` shows a row to its organization; its `WITH CHECK` takes a row of the organization in context, or of nobody when there is none, and never the other way round. A sweep over it that has no organization to act for holds the sweep connection.
- **The event log has one policy per command**, because an erasure under a single one reads every row of the organization in context: 15,047 ms against 25 over a million events. A third setting, `app.projected_events`, shows a projector the events it subscribes to in every organization, for one statement and by name; `DbalEventStore::stream()` alone opens it, and no projector may subscribe to an event about a person. An event of nobody is numbered under `provenBy()` with the aggregate it is about, open for its own insert. The choices are in [`event-store-and-projections.md`](event-store-and-projections.md) D4 and D6.
- **The erasure of a person crosses organizations on the application's connection.** A second setting, `app.erased_people`, opens the rows that name the people an erasure is about, for the length of the work (`RowSecurityOrganization::reachingRowsNaming()`), because a request has no other credential and the passes belong to the erasure's transaction. A log whose rows name people joins it by adding the same arm to its policy. *Discarded:* the sweep connection in a request, which would give the process that answers the public a way past every policy, and could not see the open transaction.
- **A use case that acts for another organization runs inside `OrganizationScope::within()`**, which puts it in `TenantContext`, and so on the connection, for the length of the work: an invitation accepted while another organization's session is live, a sweep that goes through several. Its callers are pinned by a gate and never pass an id a client sent. *Discarded:* `actingFor()` around a use case, for the reason above. *Discarded:* a message per organization, which loses the transaction of the caller.
- **A platform sweep lists on the `sweep` connection and writes inside `within()`** on the application's, one row at a time, so the policies judge every write. That connection sets `row_security = off`: a role the policies hold is refused instead of shown an empty queue. The worked case is [`documents-custody-log.md`](documents-custody-log.md) D14.
- **Nothing in `public` reads a table as its owner.** A view without `security_invoker`, a materialized view and a `SECURITY DEFINER` function each answer with the rights of whoever created them, a superuser here, and the policies are not applied. The gate refuses all three. `organization_people` (D20) is the first view, with `security_invoker`.
- **The container provisions the roles at boot**, before and after the migrations, from the URLs it is given. It works on an empty volume, on one that predates the roles, on a restored dump and in both test lanes. *Discarded:* `docker-entrypoint-initdb.d`, which runs on an empty volume only; a migration, which would hold passwords and belongs to one database where a role belongs to the server; a service of its own, which is one more thing to order.
- **It fails closed.** Every PHP process that starts through the entrypoint asks the server what it is connected as and refuses to boot when a policy would not hold it. The process that answers requests is started without the other two credentials.
- **What is read before the organization is known has a second policy, for reads alone** (D16).

### D16 — One proven id may be read before the organization is known

Three rows are what a request learns its organization from: the session of the cookie, the invitation of a link, the membership of whoever has just presented a credential. Held to `current_organization()` alone they would answer nobody, and every sign-in would fail.

- **Each has a second permissive policy, `FOR SELECT`, that shows the rows of `app.proven_key`**: a session by its id or its person, an invitation by its id or the person invited, a membership by its person. `RowSecurityOrganization::provenBy($id, $read)` sets it for one read, and it is compared before every statement and forgotten at the end of a transaction like the organization, so `RowSecurityResetGateTest` runs its seven endings with a key as well.
- **It reads and does nothing else.** `UPDATE`, `DELETE` and `SELECT … FOR UPDATE` need the organization's policy too. What writes reads the row's organization first, acts for it, and decides again under the lock whatever the first read decided; a write over every session or invitation of a person runs once per organization, in ascending order.
- **The key is something proven**, never an id of the path, the query or the body: the session a request was admitted with, a person the server's own rows name, and the id inside an invitation's link, whose row answers nothing until the secret verifies. An id a client sent is asked for with the organization in the statement (`MembershipRepository::includes()`), so the policy and the predicate both hold it. The append of an event of nobody names the aggregate it is writing about, which its publisher holds. A key opened inside another gives the outer one back. The methods that may name a key are pinned, their callers too with where each key comes from, and G1 compares the clause `read by proven key` with the policy, refusing one that is not `FOR SELECT` and any third.
- **A sweep over every organization is the other thing**, on the sweep connection: the retention of sessions and the three readings of the reconciler, none reachable from a request.

*Discarded:* no policy on these three, with the reason written down: the tables that say who is signed in and where would be the ones the database does not hold. *Discarded:* the key policy `FOR ALL`, which would let a stolen or mistaken id change a row of another organization. *Discarded:* a `SECURITY DEFINER` function per lookup, which reads as a superuser past every policy. *Discarded:* the organization in the cookie's session bag or in the token, a second source of a fact the row states.

### D17 — A person is global; an organization reaches its own people

**Decided by the director under the owner's delegation, and pending the owner**, because it says who may see whose data.

`identity_user` has no organization and no policy (D13, D5). What an organization may see is **its members and the addresses it has invited and nobody has answered from**, and never that an address has an account elsewhere. A pending invitation is a row of the register with the status `INVITED`; it is no identity, so an act on a member answers it as somebody who is not there. The view `organization_people` is the one place that says it, `OrganizationPeople` asks it, and the register, its count, every route that names a person and the avatar ask it before they read the person's row; the answer about anybody else is the one an id nobody has gets.

- **Who administers an organization is asked of its members**, so the last-administrator rule, the lockout alert and the owed alerts are each one organization's. A mail sweep takes the organization from the locked person's membership and enters it with `OrganizationScope`.
- **Inviting an address another organization knows is answered as a fresh one is**: 201, the same body, the same mail. Inviting reads no account at all: the same statements run for both, and afterwards the register, the trail and the detail show the same. The invitation carries the address and the roles ([`identity-invitation-lifecycle.md`](./identity-invitation-lifecycle.md) D5).
- **Accepting is where the difference appears, and the person is the one who is told**: the page asks somebody who has an account for its password. The organization sees a member once they join, as it sees anybody, and the date it sees is the membership's. Whoever joins has another id than the pending row had, whether or not they had an account, so nothing answers to the old one and the trail compares it with nobody. A refused password is written about the account, where every row about the person goes (their organization's trail, or nobody's when they have several), and never in that of the one that invited.
- **What is left to compare is the age of an id.** Ids are UUIDv7, so the id of somebody who had an account is older than their invitation (`PRODUCTION_SECURITY_CHECKLIST.md` §7). *Discarded:* naming people by the id of their membership in the register, in every route over them and in the trail, which closes it and changes all three.
- **The operator's erasure ends the pending invitations to the address in every organization, and an administrator's ends its own.** Another organization's survives, and the administrator is not told, because telling would say that there is one.

*Discarded:* members alone, which would leave an administrator unable to see, send again or withdraw what they sent. *Discarded:* going on showing whom an organization withdrew: there is no person behind a withdrawn invitation. *Discarded:* refusing the invitation with a neutral message, which is still an answer a fresh address does not get.

### D18 — A picture of a person belongs to no organization

**Decided by the director under the owner's delegation.** A bank's logo and a document's preview carry their organization. An avatar carries none, and neither does an image nobody holds.

- **An avatar is read through its person and nowhere else** ([`image-read-route-contract.md`](image-read-route-contract.md), `D1:avatar`): the route checks that the caller may see the person, takes the image id from the person's row and proves it. The shared image route answers it as absent, to the person as well.
- **The table takes a row of nobody only from a connection that acts for nobody**, so an insert that forgot its organization is refused and not lost, and shows one only by its proven id, never beside an organization's rows.
- **A release is by id, on the sweep connection**, because a worker may hold no organization. The bytes go first and cannot be brought back, so a message that names an organization is refused when the row is another's.

*Discarded:* the organization in context at the upload, because a person of two has one face, and leaving that organization would take it away. *Discarded:* the organization of the person's membership, for the same reason and because it changes. *Discarded:* a table of avatars, which would double the pipeline, the release and the backup for one column. *Discarded:* a policy that also lets rows of nobody be deleted, which would let any request delete a face.

### D19 — A realtime topic names its organization, and one cookie names every feed

The hub knows nothing of organizations and asks this application nothing: it hands a private update to whoever holds a cookie that names its topic. The topic is therefore all there is.

- **A topic cannot be spelled without its organization.** `RealtimeTopic` becomes a string only through `inOrganization()`, and `RealtimePublisher` takes one organization, the event's, for all the topics of an update. The application's own token publishes on `urn:erpify:org:{organization}:{+topic}` alone, so the hub refuses the rest. *Discarded:* a gate over the spelling of literals, which reads what a type can refuse.
- **One cookie for every feed the caller may read.** A browser holds one, and an open stream shows it again when it reconnects: a cookie for each feed would take the other's topics away. *Discarded:* reading the old cookie to add to it, which carries a grant past the authorization that gave it.
- **The API tells the client its topics.** *Discarded:* giving the client the organization to compose them with, which is two places that know the shape.

- **No stream without a cookie**, except in development, where hot reload publishes in public. An anonymous stream could receive nothing of an organization, but it let anybody write into the hub's log, and it left a page whose cookie was late on a stream that said nothing and raised no error. A refusal is an error the page acts on. *Discarded:* keeping anonymous streams because only private updates are published, which leaves one mistaken update enough to reach everybody.
- **A limit of streams for one cookie and in all, and none for one address.** *Discarded:* the last, since an office shares one address.

What an organization receives is asked of a real hub by `RealtimeIsolationAtTheHubTest`. The answer that ends or changes a session takes the cookie with it, and so does the first answer after a role it was given for is withdrawn, for when the revoke that a change of roles makes has failed; one held by a browser that asks nothing more goes on working for up to 15 minutes (`PRODUCTION_SECURITY_CHECKLIST.md` §7).

### D20 — Roles and suspension are the membership's, and every request reads them

*The owner decided, 2026-12-29, that each organization manages only its own access, without being able to lock or reset the whole account. The rest is the director's, under the owner's delegation.*

`Membership` holds `roles` and `status` (`ACTIVE` or `SUSPENDED`). `identity_user` holds neither: it keeps what is the person's, the credential, the lockout, and whether the account is in service.

- **A signed-in request reads the membership once and binds it** (`ActiveMembershipListener`): one statement by an index, after the session is admitted. Not a member, or suspended, retires the session and answers 401; a store that cannot be read answers 503. So a demotion or a suspension acts on the next request whatever happened to the sessions; a change of roles and a suspension end them all the same. With nothing bound there is no permission, which is what a console command or a worker gets: none of them asks for one. *Discarded:* roles on the security token, which is restored from the browser's session and would be a stale copy. *Discarded:* joining it to the read that admits the session, which belongs to another context and is shown by another policy, to save about a millisecond.
- **The column is dropped in the release that copies it.** A previous image that still found it would go on answering with a role somebody has lost, and one that found every account `ACTIVE` would let a suspended person in. Without the column it refuses everybody, which is a short outage and not a hole ([`deployment-guide.md`](../deployment-guide.md) § Rollback). *Discarded:* keeping it for one release.
- **The register is a view**, `organization_people`: the members with the roles and the state they have here, and the withdrawn people of D17. The state shown is the account's unless the account is `ACTIVE`. *Discarded:* composing the roles after paging, which cannot sort by the state either. *Discarded:* a join from `Iam` to the entity of `Organization`, which crosses the boundary in the code instead of in one reviewed statement.
- **A membership's two columns have defaults that grant nothing**, `[]` and `ACTIVE`: the writer that does not know them creates a member who can do nothing.
- **"Who administers this organization" has one lock, the organization's own row, `FOR NO KEY UPDATE`**, taken by every act that can leave it without an administrator, and by the two that need one: a reinstatement, and an invitation that carries `ADMIN`. Under it, whoever acts is asked again whether they still administer the organization, because admission weighed them before; `system` is not asked. It conflicts with itself and not with the `KEY SHARE` of a foreign key, so inviting and joining never wait for it. The order for everybody is the person's address, the organization, the invitation, the identity, its token or factor, membership, session, and then publishing. *Discarded:* locking the administrators' rows, a set that somebody can join while it is being locked, and that two acts can lock in opposite orders.
- **An act on the whole account asks `AccountActPolicy`**: deactivating, unlocking, resetting the second factor and erasing are allowed to an administrator only while the person belongs to no other organization, and are refused otherwise with 409 `account-not-manageable`, which names nobody. The 409 and what it tells are the director's, and the owner was not asked about them. The refusal does tell one bit, that the person is known elsewhere. It is asked holding the person's row, which whoever grants a membership holds too, and each refusal is a row in the trail of the organization that tried, without the person's id. An operator's command is outside it; the one that erases refuses whoever administers any organization, and names which on the console alone. *Discarded:* answering success and doing nothing, a lie about a security act; 404, which denies somebody the list shows.
- **A lockout is counted for everybody and read at the tick**: which organizations hear of it is asked of the memberships then, and one owed alert is written for each. *Discarded:* deciding it when the tenth attempt fails, which happens with no organization in context.

**Limits.** An invitation to somebody who already has an account cannot be accepted yet. D17's clause about withdrawn people ends with the invitation that creates no identity until it is accepted: from then on nobody keeps seeing somebody they withdrew, and those withdrawn before are erased by the operator.

### D21 — A session is in one organization, and changing it is another session

**Decided by the director under the owner's delegation.** A person may belong to several organizations, once in each (unique on the person and the organization), with other roles in each.

- **The switch replaces the session.** `POST /sessions/switch-organization` names one of the person's own memberships, looked for among theirs. Holding the person's row it opens a session in the other organization and ends the one it leaves, and the browser gets another cookie, so what the old one was admitted to ends with it, the realtime cookie included. *Discarded:* writing the organization on the session that is there: a request already admitted would change organization half way, and a revoked session would be revoked in two. *Discarded:* the organization in the address, in a header or in the token, each a second source of what the session says.
- **It proves nothing again and prolongs nothing.** The new session ends when the old one would have, and neither the password nor the second step is asked for or taken as given. *Discarded:* a sign-in for each organization, which teaches people to type their password often.
- **A request already admitted finishes where it was admitted.** The next one of that page is refused. One sent beside the switch may be answered after it, under the cookie of the session that ended: an answer carries the session cookie only when its request opened, moved or ended a session on purpose, or the browser would put a deletion or a dead id over the good one and be signed out. That holds of every answer, a public route's and a late 200's included. *Discarded:* holding it of a 401 alone: a write that lets go of the browser's session while it works is answered 200 over one that was replaced meanwhile.
- **A page says which session it was drawn for**, by a tag that is a digest of the session's id and no secret. One that does not match is refused before the controller, reads included, and a write with none is refused to whoever may work in several organizations. It is compared and never used to choose: it protects a person from their other tab and stops no attacker. Signing out is never refused and ends the session the cookie names, and neither is a switch: of two tabs that ask, the last one wins. Nor is a route anybody may call, by the access map and not by a list of names: a sign-in, a link out of a mail or the state of the service must not depend on what the page was drawn for. *Discarded:* sending the organization's id, which the rule that no request names one forbids, and which would tell a page of the first session from one of the second in the same organization. *Discarded:* telling the other tabs from the browser alone, which reaches no sleeping tab and no other window's write in time.
- **A sign-in goes where the person last opened a session**, a switch included; where they went on working is not recorded, so of two browsers the one signed in last decides. With nothing to go by it opens the organization they joined first and the session says that the choice is owed (`iam_session.choice_owed`). Such a session is no sign of where they work, so the question comes back at each sign-in until they answer it, by switching or by confirming where they are. A session that only renews another of the same person, after a new password or a second factor, inherits the question; nobody inherits another person's. *Discarded:* the question in the browser's own session, which a new sign-in forgot while the row of the unanswered one counted as an answer. *Discarded:* a sign-in that is half done until they choose, a second kind of session that every route would have to know. *Discarded:* a column with the preferred one, which the sessions already say.
- **Signed out is said only when the server confirmed it.** A sign-out answered beside a change that replaced the session finds nothing under its cookie; the page waits for its own pending change, asks once more with the cookie the browser holds then, and says so when it could not be confirmed. Recovery codes on the page that nobody has saved stop it, because leaving would lose them. *Discarded:* treating the 401 as signed out, which left the new session alive in the browser.
- **Suspending somebody ends their sessions in that organization alone**, and a sign-in in one is not a sign-in in another.

**Limits.** Whoever steals the cookie of somebody with several organizations reaches all of them, as the person does. A realtime cookie a browser kept on purpose goes on being taken by the hub until it expires, 15 minutes at most.

### D22 — Leaving an organization erases its rows, and the account when it was the last

**An organization erases only its own data, and the account goes when no organization is left or when the person asks: the owner's.** Everything else here is the director's, under the owner's delegation, 2026-12-29.

`POST /backoffice/users/{id}/remove` is one act with two ends, decided under the locks. While another organization has the person, their membership, sessions and invitations here go, the ones they accepted and one that waits for their address, and the rows of this organization stop naming them; the account, the sign-in and everything of the other one are not touched. When no other has them, the erasure of the account runs in the same transaction.

- **One transaction for both ends.** A failure half way leaves the person a member, so there is nothing to resume and no account forgotten between two steps. It holds the organization's row meanwhile, which other acts on who administers wait for: 0.4 s for a person with a thousand rows in the trail and a thousand in the event log, 2 s with ten thousand of each, 11 to 12 s with fifty thousand, 21 to 30 s with two hundred thousand and a hundred thousand, among 700,000 rows of others and with the machine shared. A request is limited to 5 s for a lock, 10 s for a statement and 20 s for the whole act, each statement getting what is left of it and the commit refused when nothing is, and then answers that nothing changed. The proof of the password runs before that and outside it: the browser gives up after 30 s, so ten are a margin for the proof and the answer, and nothing holds the proof to them. A request that ends with no answer, or with a server error that is not the application's, is therefore told as an outcome nobody knows, and never as a failure. The operator's command has no limit. *Discarded:* a limit for each statement alone, since an act is dozens of them; a queue or a second transaction for the account, which leaves somebody of no organization until it runs, and forgotten if it does not.
- **Which end it was is answered to nobody**: the same 204, the same words on the screen, which state the rule instead. *Discarded:* saying it, which tells an administrator that the person works elsewhere.
- **The organization can still learn it by looking.** Its own trail has the entry of an erased subject only when the account went. That bit has not been accepted by anybody ([`PRODUCTION_SECURITY_CHECKLIST.md`](../../PRODUCTION_SECURITY_CHECKLIST.md) §7).
- **An administrator is refused until somebody takes the role from them**, suspended ones too, asked under the lock. So the last-administrator rule stays in one act, the change of roles. *Discarded:* a second guard here.
- **Nobody removes themselves.** The row that says who did it would lose its author. Pending the owner.
- **The person's own row is held from the moment the two ends are told apart**, so their sign-in anywhere, and what another organization does to them, wait for the act. A grant elsewhere takes the same row, and without it the account could end while somebody admits its owner. It is taken after the address and the organization, and before anything is rewritten. *Discarded:* taking it later, which decides the end before knowing it.
- **An organization that holds nothing of the person refuses**, the operator's command included: no evidence and no re-sweep of an act that did nothing. *Discarded:* success over zero rows, which hides an operator's wrong organization.
- **Only this organization's audit rows and sessions are locked while the account stays**, in the order the whole erasure uses. A subset taken in ascending order, by an act that takes no more of them later, cannot close a cycle with the whole.
- **Every pass of the erasure takes the organization it reaches**, or none for all of them, and names it in the statement besides the policy. Evidence in an organization's trail counts its own rows; an operator's, which belongs to nobody, counts them all.
- **Two controls compare rows with people.** One finds ids no account backs, over the whole installation. The other finds, for each organization, people who exist and whom it does not have, in its own axes and in both axes of the trail; and the re-sweeps of an organization that should have ended, by their age and whatever became of the person. `identity:membership:remove` repairs the people. An overdue re-sweep is repaired by what made it fail. Neither reads the event log, where an id does not say that it is a person's.
- **The locks go in this order**: the person's address, the organization, the person, the membership, the invitations, the audit rows, the sessions, the events, the rest. Whoever invites, accepts or erases holds the address first, so no two of them meet over an invitation and a removal holds none ahead of the person. The address is read before it is held, since nothing changes it. Two removals, a grant, a sign-in, a switch, a change of role, an acceptance elsewhere, an invitation as administrator and an erasure of the account were each run against it in two processes. *Discarded:* holding the invitations ahead of the person as well, a second lock over what the first already serialises.
- **Another organization's pending invitation survives the end of the account.** It is to an address, names nobody and is not a membership, so it neither keeps the account nor goes with it, and the administrator is not told of it. Whoever has the address may still accept it, and gets a new account with a new id. What an act ends follows the organization it is for and not who asks: this one's when it is for one, the operator's `identity:membership:remove` included, and every one's when the operator erases the person for none.
- **A pending row of the register is nobody to remove**: 404, and the page does not offer it. Withdrawing the invitation is the act. For the same reason an organization that has only invited somebody again does not have them, so the re-sweep goes on, and leaves that invitation.
- **The second control leaves out identities that never had a credential**, which earlier versions made for an invitation nobody accepted. The trail of whoever invited them names them, no organization has them and nobody can be removed from one they never joined, so it would report them for ever. The operator's erasure ends them.

*Limits.* A realtime cookie a browser kept on purpose lives up to 15 minutes, as after a suspension (D21). What a request in flight writes afterwards is taken by the re-sweep ([`audit-activity-log.md`](./audit-activity-log.md), D4.2).

## Consequences

- The application's own role can no longer change the schema or truncate: a command that does runs through `bin/as-database-owner`.
- A test of a repository's own predicate has to connect as the owner, because the policy hides a missing one from anybody else.
- `ON CONFLICT` on another organization's row is refused with 42501 whether or not that row exists. The primary key is the one constraint that answers across organizations, so an id a client may choose would be an oracle; the server mints them.
- A policy's comparison runs before any other condition that is not leakproof, and `LIKE`, `ILIKE` and the trigram operators are not, so a trigram index is never used behind a policy. The one on the account holder's name is gone. A `contains` that matches nothing reads every account of the organization: 2 ms with 10,000 of them, 127 to 195 ms with 200,000, over 2 s with a million ([`docs/rules/database.md`](../rules/database.md) has the table and what to do from there). The one on the audit trail's action went too: it was not used at all, and a short vocabulary read through a tenant-led index replaced it ([`audit-activity-log.md`](./audit-activity-log.md) D5.3).

- An organization id is not a person's id. The column is classified `non-person` in `api/.person-reference-policy`, and the stamp on a queued message carries nothing `api/.persistent-transport-policy` forbids.
- The organization id is in `extra.organization_id` of every log record made under one, and in the `organization_id` tag of a Sentry event. With none the key is absent, so a search by it never matches tenant-less work.
- The stamp's class name is part of the queue's wire format, like `CorrelationIdStamp`: drain before rolling back past it ([`deployment-guide.md`](../deployment-guide.md)).
- A bank event with no organization cannot be logged: a closed constraint names the three aggregates whose events belong to nobody and refuses any other without one. Reading one fails every projection, and a sign-in runs them in its own transaction, so a single such row would lock everybody out.
- A bank message queued by a release without the stamp is refused by this one. Drain `async`, and settle the bank and bank-account messages in `failed` on the old release, before deploying it. A refused message is kept, and no replay makes it succeed, because it still names no organization.
- Bank accounts repeat all of this with their own column, constraint and migration: an account event names its organization, and the previous release cannot write one.
- Existing banks and their events take the only organization there is, and the migration refuses to run when there are banks and not exactly one organization. Its `down()` refuses once two organizations have banks or bank events: without the column their short codes could collide, and the rows would be nobody's.
- `organization_id` has no default, so the release before this column cannot create a bank against the migrated schema, nor change or delete one, because its event names no organization. Rolling back past it needs the migration's `down()` ([`deployment-guide.md`](../deployment-guide.md)).
- A list cursor minted before the deployment answers as an invalid cursor, and the client starts again from the first page.
