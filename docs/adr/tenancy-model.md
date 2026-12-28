# ADR — Tenancy model: one shared application, an organization on every row, and one way to know which is acting

> **Status:** accepted; the tenant context and the registries are implemented, isolation itself is not yet · **Date:** 2026-12-28 · **Scope:** how ERPify serves several organizations from one installation. It is the dedicated tenancy ADR that [`identity-invitation-lifecycle.md`](./identity-invitation-lifecycle.md) D2 deferred to. The work is planned in `_bmad-output/specs/spec-multi-tenancy/`; which table and which entry point is isolated today is read in `api/.tenancy-table-policy` and `api/.tenant-entry-points`, never here.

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

The same person may administer one organization and only read in another, so the role is held on `Membership`. It supersedes, when built, the single role authority of #549 (`identity_user.roles`), as D2 of [`authorization-model-boundaries.md`](./authorization-model-boundaries.md) anticipated.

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

Accepting an invitation, resetting a password or redeeming a recovery secret with another session live runs under **that** session's organization, because the gate admitted it. The context therefore never decides whose invitation or account is acted on: the token does, and from mt-8 the invitation's own organization is what its acceptance writes under.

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

**No second organization may exist outside tests while any of the three lists holds an owed line.** What refuses one today is `ProvisionOrganization`, which accepts a single organization per installation; the story that relaxes it (mt-11) comes after every isolation story (mt-5 to mt-10) and replaces that refusal with one that reads the three lists. Until then an unscoped table leaks nothing.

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
- **An account belongs to the organization of its bank** until its own column exists, so its list and its IBAN lookup are scoped through the join.
- **A notice about a bank goes to every active administrator of the bank's organization**, each in their own language. It replaces the single configured mailbox, which belonged to the installation. One claim covers the event: once it has reached someone it is not sent again, so a mailbox that failed in the same delivery misses it. A mailbox the server turns down does not stop the rest; any other failure does, because the next one would wait for the same timeout. With nobody reached the delivery is retried, and an organization with no active administrator gets no mail and no retry: a `warning` names the event and the organization, never a person. *Discarded:* a claim per person, which would store a person's identifier in a table no erasure reaches. *Discarded:* a message per recipient, which would queue that identifier on a transport no erasure reaches either.

## Consequences

- An organization id is not a person's id. The column is classified `non-person` in `api/.person-reference-policy`, and the stamp on a queued message carries nothing `api/.persistent-transport-policy` forbids.
- The organization id is in `extra.organization_id` of every log record made under one, and in the `organization_id` tag of a Sentry event. With none the key is absent, so a search by it never matches tenant-less work.
- The stamp's class name is part of the queue's wire format, like `CorrelationIdStamp`: drain before rolling back past it ([`deployment-guide.md`](../deployment-guide.md)).
- A bank event with no organization cannot be logged: a constraint per aggregate type refuses it. Reading one fails every projection, and a sign-in runs them in its own transaction, so a single such row would lock everybody out.
- A bank message queued by a release without the stamp is refused by this one. Drain `async`, and settle the bank and bank-account messages in `failed` on the old release, before deploying it. A refused message is kept, and no replay makes it succeed, because it still names no organization.
- Existing banks and their events take the only organization there is, and the migration refuses to run when there are banks and not exactly one organization. Its `down()` refuses once two organizations have banks or bank events: without the column their short codes could collide, and the rows would be nobody's.
- `organization_id` has no default, so the release before this column cannot create a bank against the migrated schema, nor change or delete one, because its event names no organization. Rolling back past it needs the migration's `down()` ([`deployment-guide.md`](../deployment-guide.md)).
- A list cursor minted before the deployment answers as an invalid cursor, and the client starts again from the first page.
